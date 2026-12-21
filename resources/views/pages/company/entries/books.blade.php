@php
    $month = $report['month'];
    $selected = $report['selected'];
    $lines = $report['lines'];
    $index = route('company.entries.index', $company);
    $books = [$company, 'view' => 'books', 'month' => $bookMonth];
@endphp

@if ($selected === null)
    <div class="flex flex-wrap items-center justify-between gap-3">
        <form action="{{ $index }}" method="get" class="flex flex-wrap items-center gap-2">
            <input type="hidden" name="view" value="books" />
            <label for="books-month" class="font-bold">対象月</label>
            <input id="books-month" type="month" name="month" value="{{ $bookMonth }}" required min="1000-01" max="9999-12"
                   class="min-w-0 rounded-lg border border-muted px-3 py-2 text-body" />
            <button class="rounded-lg bg-ink px-4 py-2 font-bold text-paper" type="submit">表示</button>
        </form>
        <nav aria-label="補助簿の月を移動" class="flex items-center gap-1 font-bold">
            @if ($bookMonth !== '1000-01')
                <a href="{{ route('company.entries.index', [$company, 'view' => 'books', 'month' => $month->subMonth()->format('Y-m')]) }}" wire:navigate class="rounded-lg px-3 py-2 hover:bg-panel">← 前月</a>
            @endif
            <a href="{{ route('company.entries.index', [$company, 'view' => 'books']) }}" wire:navigate class="rounded-lg border border-line px-3 py-2 hover:bg-panel">今月</a>
            @if ($bookMonth !== '9999-12')
                <a href="{{ route('company.entries.index', [$company, 'view' => 'books', 'month' => $month->addMonth()->format('Y-m')]) }}" wire:navigate class="rounded-lg px-3 py-2 hover:bg-panel">翌月 →</a>
            @endif
        </nav>
    </div>

    <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h2 class="text-xl font-bold">{{ $month->isoFormat('YYYY年M月') }}の支払い元別補助簿</h2>
        <p class="text-note text-ink-sub">確定した通常仕訳のみ。繰越残高は含みません。</p>
    </div>
    @if ($report['accounts']->isEmpty())
        <div class="space-y-3 rounded-xl border border-line bg-panel px-4 py-8 text-center">
            <p class="font-bold">この月に確定した仕訳はありません。</p>
            @can('editDraft', $company)
                <a href="{{ route('company.sources.index', $company) }}" wire:navigate class="font-bold text-brand-ink underline">原資料を確認する</a>
            @endcan
        </div>
    @else
        @if ($report['payments']->isEmpty())
            <p class="text-ink-sub">支払い元と科目が一致する明細がありません。下の科目別集計から確認できます。</p>
        @else
            <div class="grid gap-3 sm:grid-cols-2">
                @foreach ($report['payments'] as $payment)
                    <a href="{{ route('company.entries.index', $books + ['payment' => $payment->id]) }}" wire:navigate
                       class="min-w-0 space-y-3 rounded-xl border border-line bg-panel p-4 hover:border-brand" data-test="payment-book-row">
                        <div class="flex flex-wrap items-baseline justify-between gap-2">
                            <h3 class="text-xl font-bold">{{ $payment->book }}</h3>
                            <span class="font-bold text-brand-ink">明細を見る →</span>
                        </div>
                        <p class="break-words text-ink-sub">{{ $payment->name }}・{{ number_format($payment->line_count) }}行</p>
                        <dl class="flex flex-wrap gap-x-6 gap-y-2 border-t border-line pt-3 tabular-nums">
                            <div><dt class="text-note text-ink-sub">借方合計</dt><dd class="font-bold">{{ number_format($payment->debit) }}円</dd></div>
                            <div><dt class="text-note text-ink-sub">貸方合計</dt><dd class="font-bold">{{ number_format($payment->credit) }}円</dd></div>
                        </dl>
                    </a>
                @endforeach
            </div>
        @endif
        <h2 class="pt-3 text-xl font-bold">{{ $month->isoFormat('YYYY年M月') }}の科目別集計</h2>
        <div class="divide-y divide-line rounded-xl border border-line" data-test="books-list">
            <div class="hidden grid-cols-4 gap-3 rounded-t-xl bg-panel px-4 py-3 text-note font-bold text-ink-sub sm:grid">
                <span>科目・明細</span><span class="text-right">借方合計</span><span class="text-right">貸方合計</span>
            </div>
            @foreach ($report['accounts'] as $account)
                <a href="{{ route('company.entries.index', $books + ['account' => $account->id]) }}" wire:navigate
                   class="grid grid-cols-2 items-center gap-3 px-4 py-4 hover:bg-panel sm:grid-cols-4" data-test="book-row">
                    <div class="col-span-2 min-w-0 break-words sm:col-span-1">
                        <span class="block font-bold">{{ $account->name }}</span>
                        <span class="text-note text-ink-sub">{{ $account->code }}・{{ number_format($account->line_count) }}行</span>
                    </div>
                    <div class="break-words font-bold tabular-nums sm:text-right">
                        <span class="block text-note font-normal text-ink-sub sm:hidden">借方合計</span>{{ number_format($account->debit) }}円
                    </div>
                    <div class="break-words font-bold tabular-nums sm:text-right">
                        <span class="block text-note font-normal text-ink-sub sm:hidden">貸方合計</span>{{ number_format($account->credit) }}円
                    </div>
                    <span class="col-span-2 text-right font-bold text-brand-ink sm:col-span-1">明細を見る →</span>
                </a>
            @endforeach
        </div>
    @endif
@else
    <a href="{{ route('company.entries.index', $books) }}" wire:navigate class="inline-block py-1 font-bold text-brand-ink underline">← {{ $month->isoFormat('YYYY年M月') }}の補助簿一覧へ</a>
    <div class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-line bg-panel p-4">
        <div>
            <p class="text-note text-ink-sub">{{ $month->isoFormat('YYYY年M月') }}・確定分 {{ number_format($selected->line_count) }}行</p>
            <h2 class="break-words text-xl font-bold">{{ isset($selected->book) ? $selected->book.'・' : '' }}{{ $selected->name }}の明細</h2>
        </div>
        <dl class="flex flex-wrap gap-5 tabular-nums">
            <div><dt class="text-note text-ink-sub">借方合計</dt><dd class="text-xl font-bold">{{ number_format($selected->debit) }}円</dd></div>
            <div><dt class="text-note text-ink-sub">貸方合計</dt><dd class="text-xl font-bold">{{ number_format($selected->credit) }}円</dd></div>
        </dl>
    </div>
    <ul class="divide-y divide-line rounded-xl border border-line" data-test="book-detail">
        @foreach ($lines as $line)
            <li wire:key="book-line-{{ $line->id }}">
                <a href="{{ route('company.entries.show', [$company, $line->entry_id]) }}" wire:navigate
                   class="flex flex-wrap items-center justify-between gap-3 p-4 hover:bg-panel">
                    <div class="min-w-0 flex-1 basis-48 break-words">
                        <p class="text-note text-ink-sub">{{ \Carbon\CarbonImmutable::parse($line->entry_date)->isoFormat('M月D日(ddd)') }}</p>
                        <p class="font-bold">{{ $line->vendor ?: '取引先なし' }}</p>
                        @if ($line->description)
                            <p class="text-ink-sub">{{ $line->description }}</p>
                        @endif
                    </div>
                    <div class="flex flex-wrap items-center gap-3 text-right font-bold">
                        <span class="rounded-md bg-panel px-2 py-1 text-note text-ink-sub">{{ \App\Enums\Side::from($line->side)->label() }}</span>
                        <span class="tabular-nums">{{ number_format($line->amount_yen) }}円</span>
                        <span class="text-brand-ink">仕訳へ →</span>
                    </div>
                </a>
            </li>
        @endforeach
    </ul>
    @if ($lines->hasPages())
        <nav class="flex items-center justify-between gap-2" aria-label="補助簿のページ送り">
            <button type="button" wire:click="previousPage" @disabled($lines->onFirstPage()) class="rounded-lg border border-line px-4 py-2 font-bold disabled:opacity-50">前へ</button>
            <span>{{ $lines->currentPage() }} / {{ $lines->lastPage() }}ページ</span>
            <button type="button" wire:click="nextPage" @disabled(! $lines->hasMorePages()) class="rounded-lg border border-line px-4 py-2 font-bold disabled:opacity-50">次へ</button>
        </nav>
    @endif
@endif
