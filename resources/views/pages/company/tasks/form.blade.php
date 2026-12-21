<flux:modal wire:model.live="dialog" :dismissible="false" class="w-full max-w-xl text-body text-ink">
    <form wire:submit="save" class="space-y-4" autocomplete="off">
        <div>
            <p class="text-note font-bold text-brand-ink">{{ $finance ? '経理専用' : '社内共有' }}</p>
            <h2 class="text-2xl font-bold">{{ $editingId ? 'カードを編集' : 'カードを追加' }}</h2>
        </div>
        @if ($dialog && $editingId && $repairCount !== null)
            <button type="button" wire:click="toggleRepairs" wire:loading.attr="disabled" wire:target="toggleRepairs"
                aria-pressed="{{ $repairsOnly ? 'true' : 'false' }}" data-test="repair-waiting-edit"
                class="flex min-h-11 w-full flex-wrap items-center justify-between gap-2 rounded-lg bg-panel px-3 py-2 text-left">
                <span class="font-bold tabular-nums">修理の受付待ち {{ number_format($repairCount) }}件</span>
                <span class="text-note font-bold text-brand-ink underline">{{ $repairsOnly ? '閉じたら元のボードを表示' : '閉じたら受付待ちだけ表示' }}</span>
            </button>
        @endif
        @if ($errors->any())
            <div role="alert" class="space-y-1 rounded-lg bg-ng-soft p-3 text-ng">
                @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
            </div>
        @endif
        @unless ($finance)
            <template x-if="$wire.dialog && $wire.kind === 'website' && !$wire.notes">
                <details class="rounded-lg bg-panel p-3" x-data="{ invalid: false }">
                    <summary class="cursor-pointer font-bold">HPの「修理の相談メモ」から下書き</summary>
                    <p class="my-2 text-note text-ink-sub">氏名・連絡先を除き、【ご相談内容】などの見出しが付いたメモだけを貼り付けます。転記後に内容をご確認ください。</p>
                    <textarea x-ref="memo" rows="4" maxlength="2500" class="w-full rounded-lg border border-muted bg-white p-2" aria-label="HPの相談メモ" placeholder="【機械名・型式】&#10;油圧ショベル&#10;&#10;【ご相談内容】&#10;バケットの補修"></textarea>
                    <button type="button" x-on:click="invalid = !importMemo($refs.memo)" class="mt-2 rounded-lg bg-ink px-3 py-2 font-bold text-paper">下書きに反映</button>
                    <p x-show="invalid" class="mt-2 text-ng" role="alert">見出し・本文中の空行・連絡先をご確認ください。読み取れない場合は下の欄に手入力できます。</p>
                </details>
            </template>
        @endunless
        <div class="grid gap-3 sm:grid-cols-[8rem_1fr]">
            <label class="space-y-1 font-bold">
                <span>種類</span>
                <select wire:model="kind" class="block min-h-12 w-full rounded-lg border border-muted px-2 font-normal">
                    @foreach ($kinds as $value => $caption)<option value="{{ $value }}">{{ $caption }}</option>@endforeach
                </select>
            </label>
            <label class="min-w-0 space-y-1 font-bold">
                <span>件名 <span class="text-note text-brand-ink">必須</span></span>
                <input type="text" wire:model="title" maxlength="120" required autofocus class="block min-h-12 w-full rounded-lg border border-muted px-3 font-normal"
                    placeholder="{{ $finance ? '例　届いた請求書を確認する' : '例　修理の日程を相談する' }}" />
            </label>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <label class="space-y-1 font-bold">
                <span>担当</span>
                <input type="text" wire:model="assignee" maxlength="50" class="block min-h-12 w-full rounded-lg border border-muted px-3 font-normal" placeholder="名前・部署" />
            </label>
            <label class="space-y-1 font-bold">
                <span>期限</span>
                <input type="date" wire:model="due_date" min="1000-01-01" max="9999-12-31" class="block min-h-12 w-full min-w-0 rounded-lg border border-muted px-3 font-normal" />
            </label>
        </div>
        <label class="block space-y-1 font-bold">
            <span>次の作業</span>
            <input type="text" wire:model="next_step" maxlength="250" class="block min-h-12 w-full rounded-lg border border-muted px-3 font-normal" placeholder="{{ $finance ? '例　原本と下書きを照合する' : '例　工場に空き日を確認する' }}" />
        </label>
        <div class="space-y-2">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <label for="task-notes" class="font-bold">メモ・引継ぎ</label>
                <button type="button" x-on:click="fillNotes()" class="font-bold text-brand-ink underline underline-offset-4" x-show="!$wire.notes">種類に合うひな形を入れる</button>
            </div>
            <textarea id="task-notes" rows="6" wire:model="notes" maxlength="2000" class="block w-full rounded-lg border border-muted p-3" placeholder="手順や判断の理由を残します。"></textarea>
            <p class="text-note text-ink-sub">{{ $finance ? '原本の置き場所や確認先を残せます。' : 'HPの相談内容を転記するときは、連絡先などの個人情報を省いてください。' }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-3 border-t border-line pt-4">
            @if ($editingId)
                <button type="button" wire:click="remove" wire:confirm="このカードをボードから削除しますか？ 仕訳や原資料は変わりません。" class="mr-auto flex min-h-11 items-center gap-1 font-bold text-ng"><flux:icon.trash variant="mini" />削除</button>
            @else
                <span class="mr-auto"></span>
            @endif
            <flux:modal.close><button type="button" class="min-h-11 font-bold text-ink-sub">閉じる</button></flux:modal.close>
            <button type="submit" class="min-h-12 rounded-lg bg-ink px-5 font-bold text-paper disabled:opacity-50" wire:loading.attr="disabled">{{ $editingId ? '変更を保存' : '追加する' }}</button>
        </div>
    </form>
</flux:modal>
