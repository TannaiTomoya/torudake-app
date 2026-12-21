const templates = {
    note: '伝えること　\n確認先　\n完了の目安　',
    website: '機械名・型式　\n症状　\n市町村　\n次に使う日　\n持ち込み・出張の希望　\n候補日　',
    handover: 'いつ行うか　\n手順　\n判断の基準　\n例外時の確認先　\n完了の目安　\n資料の場所　',
    envelope: '受取日　\n書類の種類　\n原本の場所　\n確認先　',
    registration: '登録先　\n必要な書類　\n手順　\n完了を確かめる方法　',
    document: '対象月　\n不足しているもの　\n保管場所　\n照合方法　',
};

// ドラッグ中だけ DOM が動く。Livewire の差分適用前に戻し、保存された状態だけを表示する。
export function moveCard({ from, to, item, oldIndex }, move) {
    if (from === to) return;
    from.insertBefore(item, from.children[oldIndex] ?? null);
    move(item.dataset.card, Number(item.dataset.version), to.dataset.lane);
}

export function taskBoard() {
    let lists = [];
    let timer;
    let disposed = false;

    return {
        notice: '',
        async init() {
            const { default: Sortable } = await import('sortablejs');
            if (disposed) return;
            for (const lane of this.$root.querySelectorAll('[data-lane]')) {
                lists.push(new Sortable(lane, {
                    group: 'office-tasks',
                    draggable: '[data-card]',
                    handle: '[data-handle]',
                    sort: false,
                    ghostClass: 'opacity-50',
                    onEnd: event => moveCard(event, (id, version, status) => this.$wire.move(id, version, status)),
                }));
            }
        },
        destroy() {
            disposed = true;
            for (const list of lists) list.destroy();
            lists = [];
            clearTimeout(timer);
        },
        notify(message) {
            this.notice = message;
            clearTimeout(timer);
            timer = setTimeout(() => this.notice = '', 3500);
        },
        async copyBoard(url) {
            try {
                await navigator.clipboard.writeText(url);
                this.notify('ボードのURLだけをコピーしました');
            } catch {
                window.prompt('ボードのURLをコピーしてください', url);
            }
        },
        importMemo(input) {
            const memo = parseRepairMemo(input.value);
            if (!memo || this.$wire.notes) return false;
            if (!this.$wire.title) this.$wire.title = [...memo.title].slice(0, 120).join('');
            this.$wire.notes = memo.notes;
            input.value = '';
            return true;
        },
        fillNotes() {
            if (!this.$wire.notes) this.$wire.notes = templates[this.$wire.kind] ?? '';
        },
    };
}

// 公開サイトの「修理の相談メモ」だけを扱う。貼り付け元のメール全文や署名を保存しない。
export function parseRepairMemo(text) {
    const allowed = ['機械名・型式', 'ご相談内容', '場所', '使用希望日'];
    const fields = new Map();
    let current = null;
    for (const line of text.replace(/\r\n?/g, '\n').split('\n')) {
        const value = line.trim();
        const heading = value.match(/^【([^】]+)】(.*)$/);
        if (heading) {
            current = allowed.includes(heading[1]) ? heading[1] : null;
            if (current) {
                if (fields.has(current)) return null;
                fields.set(current, heading[2].trim());
            }
        } else if (/^(?:返信先|連絡先|電話番号|メールアドレス|氏名|お名前|会社名|住所|[-─━=]{2,})/.test(value)) {
            current = null;
        } else if (current) {
            fields.set(current, fields.get(current) + '\n' + value);
        }
    }
    for (const [label, value] of fields) {
        const clean = value.trim();
        // 空行の後が本文の続きか、署名かは決められない。手動での確認を求める。
        if (!clean || clean.includes('\n\n')) return null;
        fields.set(label, clean);
    }
    if (!fields.get('ご相談内容')) return null;
    const notes = Array.from(fields, ([label, value]) => label + '　' + value).join('\n');
    if (notes.length > 2000 || /@|＠|(?:[0-9０-９][ 　‐ー()（）-]*){10,}/.test(notes)) return null;
    return {
        title: (fields.get('機械名・型式') || '修理') + 'の相談',
        notes,
    };
}
