@php
    $late = $status !== 'done' && $card->due_date?->isBefore(today());
    $due = $status !== 'done' && $card->due_date?->isToday();
@endphp
<article wire:key="task-{{ $card->id }}-{{ $card->version }}" data-card="{{ $card->id }}" data-version="{{ $card->version }}"
         class="space-y-3 rounded-xl border border-line bg-white p-3 shadow-sm hover:border-muted">
    <div class="flex items-center justify-between">
        <span @class(['rounded-md px-2 py-1 text-note font-bold', 'bg-brand-soft text-ink' => $card->kind === 'website' || $card->kind === 'envelope', 'bg-panel text-ink-sub' => ! in_array($card->kind, ['website', 'envelope'], true)])>{{ $kinds[$card->kind] }}</span>
        @unless ($repairsOnly)
            <span class="flex size-8 touch-none cursor-grab items-center justify-center rounded-md text-ink-sub hover:bg-panel" data-handle title="別の列へ移動"><flux:icon.bars-3 variant="mini" /></span>
        @endunless
    </div>
    <button type="button" wire:click="edit('{{ $card->id }}')" class="block w-full space-y-2 text-left wrap-anywhere hover:underline" data-test="edit-task">
        <span class="block text-lg font-bold leading-snug">{{ $card->title }}</span>
        @if ($card->next_step)
            <span class="block text-body text-ink-sub"><span class="mr-1 font-bold text-brand-ink">次</span>{{ $card->next_step }}</span>
        @endif
    </button>
    @if ($finance && isset($card->slack_source_id))
        <a href="{{ route('company.sources.show', [$company, $card->slack_source_id]) }}" wire:navigate
           class="flex min-h-11 items-center gap-2 rounded-lg bg-panel px-3 font-bold text-brand-ink hover:underline" data-test="slack-source">
            <flux:icon.document-text variant="mini" /> 原資料と仕訳を開く
        </a>
    @endif
    <div class="flex flex-wrap items-center gap-2 text-note text-ink-sub">
        <span class="inline-flex min-w-0 items-center gap-1 wrap-anywhere"><flux:icon.user variant="micro" class="shrink-0" />{{ $card->assignee ?: '担当未定' }}</span>
        @if ($card->due_date)
            <span @class(['inline-flex items-center gap-1 rounded px-1', 'font-bold bg-ng-soft text-ng' => $late, 'font-bold bg-warn-soft text-warn' => $due])>
                <flux:icon.calendar-days variant="micro" />{{ $late ? '期限超過 ' : '' }}{{ $due ? '今日' : $card->due_date->isoFormat('M月D日(ddd)') }}
            </span>
        @endif
    </div>
    <div class="border-t border-line pt-2">
        <select class="min-h-10 w-full rounded-md px-2 font-medium hover:bg-panel" aria-label="{{ $card->title }}の進み具合"
                wire:change="move('{{ $card->id }}', {{ $card->version }}, $event.target.value)" wire:loading.attr="disabled" wire:target="move">
            @foreach ($columns as $to => $lane)
                <option value="{{ $to }}" @selected($status === $to)>{{ $lane['label'] }}</option>
            @endforeach
        </select>
    </div>
</article>
