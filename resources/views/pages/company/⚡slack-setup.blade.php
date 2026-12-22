<?php

use App\Models\Company;
use App\Services\Slack\SlackAccess;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('会社のSlack接続設定')] class extends Component {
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
        $this->authorize('manageSlack', $this->company);
        if (now()->unix() - (int) session('auth.password_confirmed_at', 0) > (int) config('auth.password_timeout')) {
            abort(redirect()->guest(route('password.confirm')));
        }
    }
}; ?>

@php($connected = app(SlackAccess::class)->status($company)['connected'])

<section class="mx-auto max-w-2xl space-y-6 p-4 text-body text-ink">
    <header class="space-y-3 border-b border-line pb-4">
        <a href="{{ route('company.slack', $company) }}" class="inline-flex min-h-11 items-center gap-2 font-bold text-ink-sub hover:underline">
            <flux:icon.arrow-left variant="mini" /> Slackで送る
        </a>
        <p class="text-note text-ink-sub">{{ $company->name }}　/　社長専用</p>
        <h1 class="text-2xl font-bold">会社のSlack接続設定</h1>
    </header>

    @if (session('slack_message'))
        <p role="status" class="rounded-xl bg-panel p-4 font-bold">{{ session('slack_message') }}</p>
    @endif

    @if ($connected)
        <section class="space-y-2 rounded-xl bg-panel p-4">
            <h2 class="flex items-center gap-2 font-bold text-ok"><flux:icon.check-circle /> 接続情報を登録済み</h2>
            <p>Slackのアプリ設定で「App Manifest」を開き、下記の受信URLを検証（Verify）してください。</p>
            <code class="block select-all font-bold wrap-anywhere" data-test="slack-event-url">https://torudake-app.com/api/slack/events</code>
            <p>確認できたら「Slackで送る」に戻り、自分のSlackと連携します。</p>
            <a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center gap-2 font-bold text-brand-ink underline">
                Slackのアプリ設定を開く <flux:icon.arrow-top-right-on-square variant="mini" />
            </a>
        </section>
    @else
        <section class="space-y-3">
            <h2 class="text-lg font-bold">1. 会社のSlackで専用アプリを確認</h2>
            <p>会社のSlackで専用アプリを作成済みです。アプリ一覧で「丹内建機 帳票受付」を選んでください。</p>
            <a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer"
               class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-ink px-4 font-bold hover:bg-panel">
                Slackのアプリ一覧を開く <flux:icon.arrow-top-right-on-square variant="mini" />
            </a>
        </section>
    @endif

    <details class="space-y-4 rounded-xl border border-line p-4" @if (! $connected) open @endif>
        <summary class="cursor-pointer text-lg font-bold">{{ $connected ? '接続情報を差し替える' : '2. 接続情報を登録' }}</summary>
        @if ($connected)
            <p class="rounded-lg bg-warn-soft p-3 font-bold text-warn">差し替えると、全社員の連携が解除され、処理待ちの帳票は受け付けられません。各自の再連携が必要です。</p>
        @endif
        <p>
            <a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-ink underline">Slackのアプリ設定</a>
            で「丹内建機 帳票受付」を開き、下の3項目を転記してください。署名鍵とトークンは暗号化して保管し、再表示しません。チャットやメールには貼り付けないでください。
        </p>
        {{-- 接続情報はこのフォームからサーバーにだけ送る。Livewireの状態や入力の復元に含めない。 --}}
        <form method="POST" action="{{ route('company.slack.configure', $company) }}" autocomplete="off" class="space-y-4">
            @csrf
            <fieldset class="space-y-4">
                <legend class="font-bold text-ink-sub">Basic Information → App Credentials</legend>
                <label class="block space-y-2">
                    <span class="block font-bold">App ID（アプリID）</span>
                    <input name="app_id" required spellcheck="false" autocapitalize="off" autocomplete="off"
                           class="block min-h-11 w-full rounded-lg border border-muted px-3">
                </label>
                <label class="block space-y-2">
                    <span class="block font-bold">Signing Secret（署名鍵）</span>
                    <input type="password" name="signing_secret" required autocomplete="off"
                           class="block min-h-11 w-full rounded-lg border border-muted px-3">
                </label>
            </fieldset>
            <fieldset class="space-y-4">
                <legend class="font-bold text-ink-sub">OAuth &amp; Permissions</legend>
                <label class="block space-y-2">
                    <span class="block font-bold">Bot User OAuth Token（ボットトークン）</span>
                    <input type="password" name="bot_token" required autocomplete="off"
                           class="block min-h-11 w-full rounded-lg border border-muted px-3">
                </label>
            </fieldset>
            @if ($connected)
                <label class="flex items-center gap-3">
                    <input type="checkbox" required class="size-5 shrink-0">
                    全社員の再連携が必要になることを確認しました
                </label>
            @endif
            <button type="submit" class="min-h-11 w-full rounded-xl bg-ink px-4 py-3 font-bold text-paper">
                {{ $connected ? '接続情報を差し替える' : '接続情報を登録' }}
            </button>
        </form>
    </details>

    @if ($connected)
        <details class="border-t border-line pt-4">
            <summary class="cursor-pointer font-bold text-ng">会社の接続を停止する</summary>
            <form method="POST" action="{{ route('company.slack.stop', $company) }}" class="mt-3 space-y-4">
                @csrf
                <p>全社員の連携を解除し、処理待ちの帳票の取り込みを止めます。受付済みの帳票とタスクは残ります。</p>
                <label class="flex items-center gap-3">
                    <input type="checkbox" required class="size-5 shrink-0">
                    会社全体のSlack受付を停止します
                </label>
                <button type="submit" class="min-h-11 rounded-lg border border-ng px-4 font-bold text-ng">接続を停止</button>
            </form>
        </details>
    @else
        <section class="space-y-2">
            <h2 class="text-lg font-bold">3. Slackで受信URLを検証</h2>
            <p>登録が済んだら、Slack側の「App Manifest」で受信URLを確認します。次の画面に手順が表示されます。</p>
        </section>
    @endif
</section>
