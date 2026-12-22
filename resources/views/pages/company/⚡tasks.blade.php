<?php

use App\Models\Company;
use App\Services\OfficeTasks;
use App\Support\OfficeLinks;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('タスクボード')] class extends Component {
    private const LABELS = [
        'office' => ['note' => '社内連絡', 'website' => 'HP対応', 'handover' => '引継ぎ'],
        'accounting' => ['envelope' => '封筒', 'registration' => '登録', 'document' => '書類'],
    ];

    private const COLUMNS = ['todo' => '未着手', 'doing' => '対応中', 'waiting' => '確認待ち', 'done' => '完了'];

    private const CARD_FIELDS = ['id', 'title', 'kind', 'assignee', 'due_date', 'next_step', 'version'];

    #[Locked]
    public Company $company;

    #[Locked]
    public string $board;

    #[Locked]
    public ?string $editingId = null;

    #[Locked]
    public int $version = 0;

    #[Locked]
    public array $limits = [];

    #[Locked]
    public bool $repairsOnly = false;

    public string $search = '';
    public string $filter = '';
    public bool $urgent = false;
    public bool $dialog = false;
    public string $kind = '';
    public string $title = '';
    public string $assignee = '';
    public string $due_date = '';
    public string $notes = '';
    public string $next_step = '';

    public function mount(Company $company, string $board): void
    {
        $this->company = $company;
        $this->board = $board;
        $this->checkBoard();
        $this->repairsOnly = $board === 'office' && request()->query('repairs') === 'waiting';
        $this->kind = array_key_first(self::LABELS[$board]);
    }

    public function hydrate(): void
    {
        $this->checkBoard();
    }

    private function checkBoard(): void
    {
        abort_unless(Gate::allows('member', $this->company), 404);
        $this->authorize(match ($this->board) {
            'office' => 'manageTasks',
            'accounting' => 'manageAccountingTasks',
            default => abort(404),
        }, $this->company);
    }

    #[Computed]
    public function kinds(): array
    {
        return self::LABELS[$this->board];
    }

    private function checkRepairBoard(): void
    {
        abort_unless($this->board === 'office', 403);
        $this->checkBoard();
    }

    public function toggleRepairs(): void
    {
        $this->checkRepairBoard();
        $this->repairsOnly = ! $this->repairsOnly;
    }

    /** 担当・期限の入力だけでは受付済みにしない。通常の絞り込みや表示件数とは独立。 */
    #[Computed]
    public function repairQueue(): array
    {
        $this->checkRepairBoard();
        // デプロイ中はコードの更新が DB 移行より先。従来のボードは使える状態に保つ。
        if (! Schema::hasColumn('office_tasks', 'repair_event_id')) {
            return ['total' => null, 'cards' => collect()];
        }

        $query = app(OfficeTasks::class)->query($this->company, 'office')
            ->whereNotNull('repair_event_id')
            ->where('kind', 'website')
            ->where('status', 'todo');

        return [
            'total' => $query->count(),
            'cards' => $this->repairsOnly
                ? $query->latest('created_at')->latest('id')->limit($this->limits['repairs'] ?? 12)->get(self::CARD_FIELDS)
                : collect(),
        ];
    }

    #[Computed]
    public function columns(): array
    {
        if ($this->repairsOnly) {
            // 通常表示に戻したときもドラッグ操作ができるよう、列の DOM は維持する。
            $columns = array_map(fn ($label) => ['label' => $label, 'total' => 0, 'cards' => collect()], self::COLUMNS);
            $columns['todo'] = ['label' => self::COLUMNS['todo'], ...$this->repairQueue];

            return $columns;
        }

        $query = app(OfficeTasks::class)->query($this->company, $this->board);
        if ($this->filter !== '') {
            $query->where('kind', $this->filter);
        }
        if ($this->urgent) {
            $query->where('status', '!=', 'done')->where('due_date', '<=', today()->toDateString());
        }
        $term = mb_substr(trim($this->search), 0, 100);
        if ($term !== '') {
            $query->where(function ($search) use ($term): void {
                foreach (['title', 'assignee', 'notes', 'next_step'] as $field) {
                    $search->orWhereRaw("LOCATE(?, {$field}) > 0", [$term]);
                }
            });
        }
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $query->select(self::CARD_FIELDS);
        if ($this->board === 'accounting' && Schema::hasColumn('office_tasks', 'slack_source_id')) {
            // 経理専用のカードに、同じ会社に実在する原資料のIDだけを載せる。
            $query->addSelect(['slack_source_id' => $this->company->sourceRecords()
                ->select('source_records.id')->whereColumn('source_records.id', 'office_tasks.slack_source_id')]);
        }
        $columns = [];
        foreach (self::COLUMNS as $key => $label) {
            $items = (clone $query)->where('status', $key);
            if ($key !== 'done') {
                $items->orderByRaw('due_date IS NULL')->orderBy('due_date');
            }
            $columns[$key] = [
                'label' => $label,
                'total' => (int) ($counts[$key] ?? 0),
                'cards' => $items->latest('updated_at')->latest('id')->limit($this->limits[$key] ?? 12)->get(),
            ];
        }

        return $columns;
    }

    public function more(string $status): void
    {
        $this->checkBoard();
        abort_unless(isset(self::COLUMNS[$status]), 404);
        $key = $this->repairsOnly ? 'repairs' : $status;
        $this->limits[$key] = ($this->limits[$key] ?? 12) + 12;
    }

    public function compose(string $kind): void
    {
        $this->checkBoard();
        abort_unless(isset(self::LABELS[$this->board][$kind]), 404);
        $this->clearForm();
        $this->kind = $kind;
        $this->assignee = $this->board === 'accounting' ? '経理' : '';
        $this->dialog = true;
    }

    public function edit(string $id, OfficeTasks $tasks): void
    {
        $this->checkBoard();
        $task = $tasks->find($this->company, $this->board, $id);
        $this->clearForm();
        $this->editingId = $task->id;
        $this->version = $task->version;
        $this->kind = $task->kind;
        $this->title = $task->title;
        $this->assignee = $task->assignee ?? '';
        $this->due_date = $task->due_date?->toDateString() ?? '';
        $this->notes = $task->notes ?? '';
        $this->next_step = $task->next_step ?? '';
        $this->dialog = true;
    }

    public function save(OfficeTasks $tasks): void
    {
        $this->checkBoard();
        $fields = $this->only(['kind', 'title', 'assignee', 'due_date', 'next_step', 'notes']);
        if ($this->editingId === null) {
            $tasks->create($this->company, $this->board, $fields);
            $this->reset('search', 'filter', 'urgent', 'limits', 'repairsOnly');
            $this->dispatch('board-notice', message: '未着手に追加しました');
        } else {
            $tasks->update($this->company, $this->board, $this->editingId, $this->version, $fields);
            $this->dispatch('board-notice', message: '変更を保存しました');
        }
        $this->clearForm();
    }

    public function move(string $id, int $version, string $status, OfficeTasks $tasks): void
    {
        $this->checkBoard();
        $this->resetErrorBag();
        $tasks->move($this->company, $this->board, $id, $version, $status);
        $this->dispatch('board-notice', message: '「'.self::COLUMNS[$status].'」に移動しました');
    }

    public function remove(OfficeTasks $tasks): void
    {
        $this->checkBoard();
        abort_if($this->editingId === null, 404);
        $tasks->remove($this->company, $this->board, $this->editingId, $this->version);
        $this->clearForm();
        $this->dispatch('board-notice', message: 'ボードから削除しました');
    }

    public function updatedDialog(bool $open): void
    {
        if (! $open) {
            $this->clearForm();
        }
    }

    private function clearForm(): void
    {
        $this->resetErrorBag();
        $this->reset('editingId', 'version', 'title', 'assignee', 'due_date', 'notes', 'next_step', 'dialog');
    }
}; ?>

@php
    $finance = $board === 'accounting';
    $kinds = $this->kinds;
    $columns = $this->columns;
    $repairCount = $finance ? null : $this->repairQueue['total'];
    $links = OfficeLinks::for($company);
    $boardUrl = route('company.tasks', [$company, $board]);
@endphp

<section class="mx-auto max-w-screen-2xl space-y-6 text-body text-ink" data-test="task-board" @if (! $dialog) wire:poll.30s.visible @endif
    x-data="taskBoard" x-on:board-notice.window="notify($event.detail.message)">
    <header class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <p class="mb-1 text-note font-medium text-ink-sub">{{ $company->name }}　/　{{ today()->isoFormat('M月D日(ddd)') }}</p>
            <h1 class="text-3xl font-bold tracking-tight">タスクボード</h1>
        </div>
        <div class="flex flex-wrap items-center gap-3">
            <button type="button" class="flex min-h-11 items-center gap-1.5 rounded-lg border border-line px-3 font-bold hover:bg-panel" data-url="{{ $boardUrl }}" x-on:click="copyBoard($el.dataset.url)">
                <flux:icon.link variant="mini" /> リンクをコピー
            </button>
            <a href="{{ $links['space'] }}" rel="noopener noreferrer" target="_blank" class="flex min-h-11 items-center gap-1.5 font-bold text-ink-sub hover:underline">
                Google Chat <flux:icon.arrow-top-right-on-square variant="micro" />
            </a>
        </div>
    </header>
    <nav aria-label="共有範囲" class="flex flex-wrap gap-6 border-b border-line">
        @foreach (['office' => '社内共有', 'accounting' => '経理専用'] as $key => $caption)
            @can($key === 'office' ? 'manageTasks' : 'manageAccountingTasks', $company)
                <a wire:navigate href="{{ route('company.tasks', [$company, $key]) }}"
                    @if ($key === $board) aria-current="page" @endif
                    @class(['flex items-center gap-2 border-b-4 px-2 pb-3 font-bold', 'border-brand text-ink' => $key === $board, 'border-transparent text-ink-sub hover:border-line' => $key !== $board])>
                    @if ($key === 'office') <flux:icon.user-group variant="mini" /> @else <flux:icon.lock-closed variant="mini" /> @endif
                    {{ $caption }}
                </a>
            @endcan
        @endforeach
    </nav>
    @if ($repairCount !== null)
        <button type="button" wire:click="toggleRepairs" wire:loading.attr="disabled" wire:target="toggleRepairs"
            aria-pressed="{{ $repairsOnly ? 'true' : 'false' }}" data-test="repair-waiting"
            @class(['sticky top-2 z-10 flex min-h-14 w-full flex-wrap items-center justify-between gap-2 rounded-xl border px-4 py-3 text-left font-bold shadow-sm hover:ring-2 hover:ring-brand',
                'border-brand bg-brand-soft' => $repairCount > 0 || $repairsOnly,
                'border-line bg-panel' => $repairCount === 0 && ! $repairsOnly])>
            <span class="inline-flex items-center gap-2">
                <flux:icon.inbox-arrow-down variant="mini" />
                <span class="tabular-nums" aria-live="polite">修理の受付待ち {{ number_format($repairCount) }}件</span>
            </span>
            <span class="inline-flex items-center gap-1 text-ink-sub">
                @if ($repairsOnly)
                    <flux:icon.arrow-left variant="mini" /> 元のボードに戻る
                @else
                    受付待ちだけ見る <flux:icon.chevron-right variant="mini" />
                @endif
            </span>
        </button>
    @endif
    <div @class(['flex-wrap items-center justify-between gap-3', 'hidden' => $repairsOnly, 'flex' => ! $repairsOnly])>
        <div class="flex flex-wrap gap-2">
            @foreach ($kinds as $key => $label)
                <button type="button" wire:click="compose('{{ $key }}')" data-test="add-{{ $key }}"
                    @class(['flex min-h-11 items-center gap-1.5 rounded-lg border px-3 font-bold hover:ring-2 hover:ring-brand', 'bg-ink text-paper border-ink' => $loop->first, 'border-line' => ! $loop->first])>
                    <flux:icon.plus variant="mini" />{{ $label }}
                </button>
            @endforeach
        </div>
        <div class="flex flex-wrap gap-2">
            <label class="flex w-full items-center gap-2 rounded-lg border border-line px-3 focus-within:ring-2 focus-within:ring-brand sm:w-56">
                <flux:icon.magnifying-glass variant="mini" />
                <input type="search" maxlength="100" aria-label="件名・担当・メモで検索" class="min-h-11 min-w-0 flex-1 outline-none" placeholder="件名・担当・メモ" wire:model.live.debounce.350ms="search" />
            </label>
            <select class="min-h-11 rounded-lg border border-line px-3" aria-label="種類で絞る" wire:model.live="filter">
                <option value="">全種類</option>
                @foreach ($kinds as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
            </select>
            <label class="flex min-h-11 cursor-pointer items-center gap-2 px-1"><input type="checkbox" wire:model.live="urgent" class="size-4 accent-ink" />今日まで</label>
        </div>
    </div>
    <div class="flex flex-wrap items-center gap-x-5 gap-y-2 text-note text-ink-sub">
        @if ($finance)
            <span>社長と経理だけに表示。仕訳を確定するか原資料を対象外にすると、紐づくカードは自動で完了します。カードを手動で完了にしても仕訳は確定しません。</span>
            <a wire:navigate href="{{ route('company.submit', $company) }}" class="font-bold text-brand-ink underline">写真・PDFを送る</a>
            <a wire:navigate href="{{ route('company.sources.index', $company) }}" class="font-bold text-brand-ink underline">下書きを確認</a>
            <a wire:navigate href="{{ route('company.entries.index', [$company, 'view' => 'books']) }}" class="font-bold text-brand-ink underline">補助簿一覧</a>
        @else
            <span>社長・管理者・経理で共有。経理書類や個人情報は書かないでください。</span>
            @if ($links['website'])
                <a href="{{ $links['website'] }}" rel="noopener noreferrer" target="_blank" class="inline-flex items-center gap-1 font-bold text-brand-ink underline">HPの相談窓口 <flux:icon.arrow-top-right-on-square variant="micro" /></a>
            @endif
        @endif
    </div>
    @if (! $dialog)
        @error('task') <p role="alert" class="rounded-lg bg-ng-soft p-3 text-ng">{{ $message }}</p> @enderror
    @endif
    <div @class(['grid items-stretch gap-4', 'sm:grid-cols-2 xl:grid-cols-4' => ! $repairsOnly]) wire:key="task-columns-{{ $board }}">
        @foreach ($columns as $status => $column)
            <section @class(['min-w-0 flex-col rounded-2xl bg-panel p-3', 'flex' => ! $repairsOnly || $status === 'todo', 'hidden' => $repairsOnly && $status !== 'todo']) wire:key="lane-{{ $status }}">
                <header class="mb-3 flex items-center gap-2 px-1 py-1">
                    <span @class(['size-2.5 rounded-full', 'bg-muted' => $status === 'todo', 'bg-brand' => $status === 'doing', 'bg-warn' => $status === 'waiting', 'bg-ok' => $status === 'done'])></span>
                    <h2 class="font-bold">{{ $repairsOnly && $status === 'todo' ? '未着手の修理相談・新着順' : $column['label'] }}</h2>
                    <span class="ml-auto text-note font-bold tabular-nums text-ink-sub">{{ number_format($column['total']) }}件</span>
                </header>
                <div data-lane="{{ $status }}" @class(['min-h-28 flex-1', 'space-y-3' => ! $repairsOnly, 'grid items-start gap-3 sm:grid-cols-2 xl:grid-cols-3' => $repairsOnly])>
                    @forelse ($column['cards'] as $card)
                        @include('pages.company.tasks.card')
                    @empty
                        @if (! $repairsOnly || $status === 'todo')
                            <div class="col-span-full flex min-h-28 items-center justify-center rounded-xl border border-dashed border-muted px-2 text-center text-note text-ink-sub">
                                {{ $repairsOnly ? '受付待ちの修理相談はありません' : ($search || $filter || $urgent ? '該当なし' : 'カードはありません') }}
                            </div>
                        @endif
                    @endforelse
                </div>
                @if ($column['total'] > $column['cards']->count())
                    <button type="button" wire:click="more('{{ $status }}')" class="mt-3 min-h-11 rounded-lg border border-line py-2 font-bold">さらに表示</button>
                @endif
            </section>
        @endforeach
    </div>
    <p class="text-note text-ink-sub">
        @if ($repairsOnly)
            件名を押すと編集できます。担当を決めた後も、進み具合を「未着手」から変更するまで受付待ちに残ります。
        @else
            件名を押すと編集できます。進み具合はカード下の選択欄か、右上のつまみを別の列へドラッグして変更できます。
        @endif
    </p>
    @include('pages.company.tasks.form')
    <div role="status" aria-live="polite" x-cloak x-show="notice" x-transition.opacity x-text="notice" class="fixed bottom-6 left-1/2 z-50 w-max max-w-full -translate-x-1/2 rounded-xl bg-ink px-5 py-3 text-paper shadow-lg"></div>
</section>
