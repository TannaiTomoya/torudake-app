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

@php
    $setup = app(SlackAccess::class)->setupStatus($company);
    $error = session('slack_setup_error');
@endphp

<section class="mx-auto max-w-2xl space-y-6 p-4 text-body text-ink"
         x-data x-on:pageshow.window="if ($event.persisted) window.location.reload()">
    <header class="space-y-3 border-b border-line pb-4">
        <a href="{{ route('company.slack', $company) }}" class="inline-flex min-h-11 items-center gap-2 font-bold text-ink-sub hover:underline">
            <flux:icon.arrow-left variant="mini" /> Slackで送る
        </a>
        <p class="text-note text-ink-sub">{{ $company->name }}　/　社長専用</p>
        <h1 class="text-2xl font-bold">会社のSlack接続設定</h1>
    </header>

    @if ($error)
        <p role="alert" class="rounded-xl bg-warn-soft p-4 font-bold text-warn">今回の入力は保存されていません。{{ $error }}</p>
    @elseif (session('slack_message'))
        <p role="status" class="rounded-xl bg-panel p-4 font-bold">{{ session('slack_message') }}</p>
    @endif

    @if ($setup['connected'])
        <section class="space-y-2 rounded-xl bg-panel p-4">
            <h2 class="flex items-center gap-2 font-bold text-ok">
                <flux:icon.check-circle /> {{ $error ? '以前の接続情報を使用中です' : '接続情報を登録済み' }}
            </h2>
            <p>帳簿に保存した会社と専用アプリが一致しています。次はSlackの「Event Subscriptions」で受信URLを確認します。</p>
            <code class="block select-all font-bold wrap-anywhere" data-test="slack-event-url">https://torudake-app.com/api/slack/events</code>
            <p>「Retry」があれば押してください。「Verified」と表示されたら「Slackで送る」で本人連携を確認します。</p>
            <a href="{{ $setup['events_url'] }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center gap-2 font-bold text-brand-ink underline">
                Slackで受信URLを確認 <flux:icon.arrow-top-right-on-square variant="mini" />
            </a>
            <a href="{{ route('company.slack', $company) }}" class="flex min-h-11 items-center font-bold underline">Slackで送る（本人連携）</a>
        </section>
    @elseif ($setup['stored'])
        <section role="alert" class="space-y-2 rounded-xl bg-warn-soft p-4 text-warn">
            <h2 class="font-bold">保存済みの接続先が一致しません</h2>
            <p>指定のワークスペースまたはアプリと異なるため受付を停止しています。差し替えの前に、専用アプリの設定を確認してください。</p>
        </section>
    @else
        <section class="space-y-3">
            <h2 class="text-lg font-bold">帳簿に接続情報が保存されていません</h2>
            <p>会社のSlackで専用アプリを作成した後に、帳簿への登録が必要です。すでにインストールしている場合は作り直す必要はありません。</p>
            <p>1. Slackのアプリ一覧で「丹内建機 帳票受付」を選んでください。</p>
            <a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer"
               class="inline-flex min-h-11 items-center gap-2 rounded-lg border border-ink px-4 font-bold hover:bg-panel">
                Slackのアプリ一覧を開く <flux:icon.arrow-top-right-on-square variant="mini" />
            </a>
        </section>
    @endif

    <details class="space-y-4 rounded-xl border border-line p-4" @if (! $setup['stored']) open @endif>
        <summary class="cursor-pointer text-lg font-bold">{{ $setup['stored'] ? '接続情報を差し替える' : '2. 接続情報を登録' }}</summary>
        @if ($setup['stored'])
            <p class="rounded-lg bg-warn-soft p-3 font-bold text-warn">差し替えると、全社員の連携が解除され、処理待ちの帳票は受け付けられません。各自の再連携が必要です。</p>
        @endif
        <p>
            <a href="https://api.slack.com/apps" target="_blank" rel="noopener noreferrer" class="font-bold text-brand-ink underline">Slackのアプリ設定</a>
            で「丹内建機 帳票受付」を開き、下の3項目をコピーして貼り付けてください。署名鍵とトークンは暗号化して保管し、再表示しません。チャットやメールには貼り付けないでください。
        </p>
        <p class="font-bold">ログイン用のメールアドレスやパスワードが自動入力されたら、消してから貼り付けてください。</p>
        {{-- 接続情報はこのフォームからサーバーにだけ送る。Livewireの状態や入力の復元に含めない。 --}}
        <form method="POST" action="{{ route('company.slack.configure', $company) }}" autocomplete="off" class="space-y-4">
            @csrf
            <input type="hidden" name="revision" value="{{ $setup['revision'] }}">
            <fieldset class="space-y-4">
                <legend class="font-bold text-ink-sub">Basic Information → App Credentials</legend>
                <div class="space-y-2">
                    <label for="slack-app" class="block font-bold">App ID（アプリID）</label>
                    <input id="slack-app" type="text" name="app_id" required pattern="A[A-Z0-9]{2,39}"
                           spellcheck="false" autocapitalize="off" autocomplete="off" data-1p-ignore data-lpignore="true"
                           placeholder="Aで始まるID" aria-describedby="slack-app-error"
                           class="peer block min-h-11 w-full rounded-lg border border-muted px-3">
                    <p id="slack-app-error" role="alert" class="hidden text-ng peer-[:invalid:not(:placeholder-shown)]:block peer-user-invalid:block">
                        Aで始まる半角英大文字と数字のApp IDを貼り付けてください。
                    </p>
                </div>
                <div class="space-y-2">
                    <label for="slack-signing" class="block font-bold">Signing Secret（署名鍵）</label>
                    <input id="slack-signing" type="password" name="signing_secret" required pattern="[a-f0-9]{32}"
                           autocomplete="new-password" data-1p-ignore data-lpignore="true"
                           placeholder="32文字の署名鍵" aria-describedby="slack-signing-error"
                           class="peer block min-h-11 w-full rounded-lg border border-muted px-3">
                    <p id="slack-signing-error" role="alert" class="hidden text-ng peer-[:invalid:not(:placeholder-shown)]:block peer-user-invalid:block">
                        Signing Secretを32文字すべて貼り付けてください。使える文字は0〜9と小文字のa〜fです。
                    </p>
                </div>
            </fieldset>
            <fieldset class="space-y-4">
                <legend class="font-bold text-ink-sub">OAuth &amp; Permissions</legend>
                <div class="space-y-2">
                    <label for="slack-bot" class="block font-bold">Bot User OAuth Token（ボットトークン）</label>
                    <input id="slack-bot" type="password" name="bot_token" required pattern="xoxb-[A-Za-z0-9_\-]{1,507}"
                           autocomplete="new-password" data-1p-ignore data-lpignore="true"
                           placeholder="xoxb-で始まるトークン" aria-describedby="slack-bot-error"
                           class="peer block min-h-11 w-full rounded-lg border border-muted px-3">
                    <p id="slack-bot-error" role="alert" class="hidden text-ng peer-[:invalid:not(:placeholder-shown)]:block peer-user-invalid:block">
                        xoxb-で始まるBot User OAuth Tokenを最後まで貼り付けてください。
                    </p>
                </div>
            </fieldset>
            @if ($setup['stored'])
                <label class="flex items-center gap-3">
                    <input type="checkbox" required class="size-5 shrink-0">
                    全社員の再連携が必要になることを確認しました
                </label>
            @endif
            <button type="submit" class="min-h-11 w-full rounded-xl bg-ink px-4 py-3 font-bold text-paper">
                {{ $setup['stored'] ? '接続情報を差し替える' : '接続情報を登録' }}
            </button>
        </form>
    </details>

    @if ($setup['stored'])
        <details class="border-t border-line pt-4">
            <summary class="cursor-pointer font-bold text-ng">会社の接続を停止する</summary>
            <form method="POST" action="{{ route('company.slack.stop', $company) }}" class="mt-3 space-y-4">
                @csrf
                <input type="hidden" name="revision" value="{{ $setup['revision'] }}">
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
            <p>帳簿に保存できたら、この画面にSlackの受信URLと検証手順が表示されます。</p>
        </section>
    @endif
</section>
