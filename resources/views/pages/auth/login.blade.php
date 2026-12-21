<x-layouts::auth :title="__('Log in')">
    <div class="flex flex-col gap-6 text-body text-ink">
        <div class="text-center">
            <h1 class="text-2xl font-bold">{{ config('app.name') }}</h1>
            <p class="mt-2 text-ink-sub">メールアドレスとパスワードでログイン</p>
        </div>

        <x-auth-session-status class="text-center" :status="session('status')" />

        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-5">
            @csrf
            <flux:input name="email" label="メールアドレス" :value="old('email')" type="email"
                class="[&_input]:!h-12 [&_input]:!text-body" required autofocus inputmode="email"
                autocapitalize="none" spellcheck="false" autocomplete="username" enterkeyhint="next"
                placeholder="name@example.com" />
            <flux:input name="password" label="パスワード" type="password"
                class="[&_input]:!h-12 [&_input]:!text-body" required autocomplete="current-password"
                enterkeyhint="go" viewable />

            <div class="space-y-2 rounded-xl bg-panel p-4">
                <flux:checkbox name="remember" value="1" :checked="old('email') === null || old('remember') !== null"
                    label="ログイン状態を保持する（30日）" data-test="remember" />
                <p class="text-note text-ink-sub">自分専用なら次回から入力を省けます。共用の端末ではチェックを外してください。</p>
            </div>

            <flux:button variant="primary" type="submit" class="w-full !h-14 !text-lg" data-test="login-button">
                ログイン
            </flux:button>
        </form>

        @if (Route::has('password.request'))
            <flux:link class="text-center text-body" :href="route('password.request')" wire:navigate>パスワードを忘れた方</flux:link>
        @endif
        <details class="border-t border-line pt-4 text-ink-sub">
            <summary class="cursor-pointer font-bold text-ink">次からすぐに開くには</summary>
            <p class="mt-2">このブラウザで<a class="font-bold text-brand-ink underline" href="{{ route('home') }}">アプリの入口</a>をブックマークするか、ホーム画面に追加してください。ログイン中はそのまま仕事に戻れます。</p>
        </details>
    </div>
</x-layouts::auth>
