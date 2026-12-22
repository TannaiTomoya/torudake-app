<?php

use App\Models\Company;
use App\Services\Slack\SlackAccess;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Slackで送る')] class extends Component {
    #[Locked]
    public Company $company;

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->checkAccess();
    }

    public function hydrate(): void
    {
        $this->checkAccess();
    }

    private function checkAccess(): void
    {
        abort_unless(Gate::allows('member', $this->company) && app(SlackAccess::class)->isTarget($this->company), 404);
        $this->authorize('submit', $this->company);
    }
}; ?>

@php
    $status = app(SlackAccess::class)->status($company);
    $code = $status['code'];
@endphp

<section class="mx-auto max-w-lg space-y-6 p-4 text-body text-ink"
         x-data x-on:pageshow.window="if ($event.persisted) window.location.reload()"
         @if (! $status['connected']) wire:poll.20s.visible @endif>
    <header class="space-y-3 border-b border-line pb-4">
        <a href="{{ route('company.submit', $company) }}" class="inline-flex min-h-11 items-center gap-2 font-bold text-ink-sub hover:underline">
            <flux:icon.arrow-left variant="mini" /> レシートを送る
        </a>
        <p class="text-note text-ink-sub">{{ $company->name }}</p>
        <h1 class="text-2xl font-bold">Slackで送る</h1>
    </header>

    @if (session('slack_message'))
        <p role="status" class="rounded-xl bg-panel p-4 font-bold">{{ session('slack_message') }}</p>
    @endif

    @if (! $status['connected'])
        <div role="status" class="space-y-2 rounded-xl bg-panel p-4">
            <h2 class="text-lg font-bold">会社のSlack接続を準備中です</h2>
            <p>この会社で利用できる接続情報が見つかりません。今は「レシートを送る」から写真やPDFを送ってください。</p>
            <p class="text-ink-sub">この画面を開いている間は20秒ごとに確認します。</p>
            <a href="{{ route('company.slack', $company) }}" class="inline-flex min-h-11 items-center font-bold underline">今すぐ接続状態を確認</a>
        </div>
    @else
        <p class="font-bold text-ok">会社の接続情報を登録済み</p>
        @if ($status['linked'])
            <div class="space-y-3">
                <h2 class="flex items-center gap-2 font-bold text-ok"><flux:icon.check-circle /> 連携済み</h2>
                <p>「丹内建機 帳票受付」とのダイレクトメッセージ（DM）に写真かPDFを添付してください。金額や取引先の入力は不要です。</p>
                <p class="text-ink-sub">送信後は、同じDMに届く受付結果をご確認ください。</p>
            </div>
        @else
            <div class="space-y-3">
                <h2 class="text-lg font-bold">初回だけ、ご自分のSlackとつなぎます</h2>
                <p>会社のSlackで「丹内建機 帳票受付」を開き、ダイレクトメッセージ（DM）に連携コードだけを送ります。コードをほかの人に教えないでください。</p>
                @if ($code)
                    <div class="space-y-3 rounded-xl bg-panel p-4 text-center" x-data="{ copied: false }">
                        <p class="text-note font-bold text-ink-sub">連携コード（発行から5分間、1回限り）</p>
                        <code class="block select-all text-2xl font-bold wrap-anywhere" data-test="slack-code" x-ref="code">{{ $code }}</code>
                        <button type="button" class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-muted px-4 font-bold"
                            x-on:click="navigator.clipboard.writeText($refs.code.textContent).then(() => copied = true).catch(() => window.getSelection()?.selectAllChildren($refs.code))"
                            x-show="navigator.clipboard" x-cloak>
                            <flux:icon.clipboard-document variant="mini" />
                            <span aria-live="polite" x-text="copied ? 'コピーしました' : 'コードをコピー'">コードをコピー</span>
                        </button>
                    </div>
                @endif
                <form method="POST" action="{{ route('company.slack.issue', $company) }}">
                    @csrf
                    <button type="submit" @class([
                        'min-h-11 w-full rounded-xl font-bold',
                        'bg-ink px-4 py-3 text-paper' => ! $code,
                        'text-ink-sub underline' => $code,
                    ])>{{ $code ? 'コードを再発行' : '連携コードを発行' }}</button>
                </form>
                <p>ボットから連携完了の返信が届いたら、同じDMに写真かPDFを送ってください。連携前の添付は取り込まれません。</p>
                <a href="{{ route('company.slack', $company) }}" class="inline-flex min-h-11 items-center font-bold underline">本人の連携状態を確認</a>
            </div>
        @endif

        <a href="https://slack.com/app_redirect?app={{ urlencode($status['app_id']) }}&amp;team={{ urlencode($status['team_id']) }}"
           rel="noopener noreferrer" target="_blank" data-test="slack-dm"
           class="flex min-h-11 items-center justify-center gap-2 rounded-xl border-2 border-ink p-3 font-bold hover:bg-panel">
            帳票受付ボットのDMを開く <flux:icon.arrow-top-right-on-square variant="mini" />
        </a>
        <aside class="space-y-2 text-ink-sub">
            <p>JPEG・PNG・WebP・PDFを1ファイル10MBまで送れます。HEICの写真は「レシートを送る」をお使いください。</p>
            <p>添付したファイルはSlackにも残ります。社内ルールに従ってご利用ください。</p>
        </aside>
        @if ($status['linked'])
            <details class="border-t border-line pt-4">
                <summary class="cursor-pointer font-bold">自分の連携を解除する</summary>
                <p class="my-3">解除すると、次に連携するまでSlackから送れません。受付済みの帳票は会社の帳簿に残ります。</p>
                <form method="POST" action="{{ route('company.slack.unlink', $company) }}">
                    @csrf
                    <button type="submit" class="min-h-11 rounded-lg border border-ng px-4 font-bold text-ng">連携を解除</button>
                </form>
            </details>
        @endif
    @endif

    @can('manageSlack', $company)
        <footer class="border-t border-line pt-4">
            <a href="{{ route('company.slack.setup', $company) }}" class="inline-flex min-h-11 items-center gap-2 font-bold text-ink-sub underline">
                <flux:icon.lock-closed variant="mini" /> 会社のSlack接続設定
            </a>
        </footer>
    @endcan
</section>
