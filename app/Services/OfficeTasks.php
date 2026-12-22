<?php

namespace App\Services;

use App\Enums\SourceStatus;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\OfficeTask;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

class OfficeTasks
{
    private const KINDS = [
        'office' => ['note', 'website', 'handover'],
        'accounting' => ['envelope', 'registration', 'document'],
    ];

    /** @return Builder<OfficeTask> */
    public function query(Company $company, string $board): Builder
    {
        $this->authorize($company, $board);

        return $this->scoped($company, $board);
    }

    public function find(Company $company, string $board, string $id): OfficeTask
    {
        $this->authorize($company, $board);

        return $this->lookup($company, $board, $id);
    }

    /** @param array<string, mixed> $fields */
    public function create(Company $company, string $board, #[SensitiveParameter] array $fields): OfficeTask
    {
        return $this->write($company, $board, function (User $user) use ($company, $board, $fields): OfficeTask {
            $task = new OfficeTask;
            $task->board = $board;
            $task->forceFill($this->validated($board, $fields));
            $company->officeTasks()->save($task);
            AuditLog::record($user, 'office_task.create', $task);

            return $task;
        });
    }

    /** @param array<string, mixed> $fields */
    public function update(Company $company, string $board, string $id, int $version, #[SensitiveParameter] array $fields): OfficeTask
    {
        return $this->write($company, $board, function (User $user) use ($company, $board, $id, $version, $fields): OfficeTask {
            $task = $this->lookup($company, $board, $id, $version);
            $task->forceFill($this->validated($board, $fields));
            $this->save($task, $user, 'office_task.update');

            return $task;
        });
    }

    public function move(Company $company, string $board, string $id, int $version, string $status): void
    {
        $this->write($company, $board, function (User $user) use ($company, $board, $id, $version, $status): void {
            $task = $this->lookup($company, $board, $id, $version);
            if (! in_array($status, ['todo', 'doing', 'waiting', 'done'], true)) {
                throw ValidationException::withMessages(['task' => '移動先の列を選んでください。']);
            }
            $task->status = $status;
            $this->save($task, $user, 'office_task.move');
        });
    }

    /** 原資料の確定・対象外と同じトランザクションで、処理した本人の権限で完了する。 */
    public function completeSlackReceipt(Company $company, User $actor, string $sourceId): void
    {
        // 管理者・承認者は原資料を処理できるが、経理ボードは操作できない。
        if (Auth::id() !== $actor->id || Gate::denies('manageAccountingTasks', $company)) {
            return;
        }

        $this->write($company, 'accounting', function (User $user) use ($company, $sourceId): void {
            $processed = $company->sourceRecords()->select('id')->whereKey($sourceId)
                ->whereIn('status', [SourceStatus::Confirmed, SourceStatus::Ignored]);
            $task = $this->scoped($company, 'accounting')
                ->whereIn('slack_source_id', $processed)
                ->lockForUpdate()->first();
            if ($task === null) {
                return;
            }

            $task->status = 'done';
            $this->save($task, $user, 'office_task.slack_complete');
        });
    }

    public function remove(Company $company, string $board, string $id, int $version): void
    {
        $this->write($company, $board, function (User $user) use ($company, $board, $id, $version): void {
            $task = $this->lookup($company, $board, $id, $version);
            $task->delete();
            AuditLog::record($user, 'office_task.delete', $task);
        });
    }

    private function authorize(Company $company, string $board, bool $lock = false): User
    {
        /** @var User $user */
        $user = Auth::authenticate();
        $membership = $company->memberships()->where('user_id', $user->id)->whereNull('disabled_at');
        if ($lock) {
            $membership->lockForUpdate();
        }
        $membership->firstOrFail();

        Gate::authorize(match ($board) {
            'office' => 'manageTasks',
            'accounting' => 'manageAccountingTasks',
            default => abort(404),
        }, $company);

        return $user;
    }

    /** @return Builder<OfficeTask> */
    private function scoped(Company $company, string $board): Builder
    {
        return $company->officeTasks()->getQuery()->where('board', $board);
    }

    /** 変更時は表示時の版を必ず受け取り、行を確保してから照合する。 */
    private function lookup(Company $company, string $board, string $id, ?int $version = null): OfficeTask
    {
        $query = $this->scoped($company, $board);
        if ($version !== null) {
            $query->lockForUpdate();
        }
        $task = $query->find($id);

        if ($task === null) {
            // 社内の画面から同じ会社の経理専用 ID が来たら、本文は取得せず権限不足を判定する。
            if ($board === 'office' && $this->scoped($company, 'accounting')->whereKey($id)->exists()) {
                Gate::authorize('manageAccountingTasks', $company);
            }
            throw (new ModelNotFoundException)->setModel(OfficeTask::class);
        }

        if ($version !== null && $task->version !== $version) {
            throw ValidationException::withMessages(['task' => '先に変更がありました。カードを開き直してから操作してください。']);
        }

        return $task;
    }

    /**
     * @template T
     *
     * @param  Closure(User): T  $callback
     * @return T
     */
    private function write(Company $company, string $board, Closure $callback): mixed
    {
        try {
            return DB::transaction(fn () => $callback($this->authorize($company, $board, lock: true)), 3);
        } catch (QueryException) {
            // SQL エラーに含まれる自由入力欄をログや応答に残さない。
            throw ValidationException::withMessages(['task' => '保存できませんでした。時間をおいて再度お試しください。']);
        }
    }

    private function save(OfficeTask $task, User $user, string $action): void
    {
        if (! $task->isDirty()) {
            return;
        }
        $task->version++;
        $task->save();
        AuditLog::record($user, $action, $task);
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function validated(string $board, #[SensitiveParameter] array $fields): array
    {
        foreach ($fields as $key => $value) {
            if (is_string($value)) {
                $text = Str::trim($value);
                $fields[$key] = $text === '' ? null : $text;
            }
        }

        return Validator::make($fields, [
            'kind' => ['required', 'string', Rule::in(self::KINDS[$board])],
            'title' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'next_step' => ['nullable', 'string', 'max:250'],
            'assignee' => ['nullable', 'string', 'max:50'],
            'due_date' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:1000-01-01'],
        ], [
            'due_date.date_format' => '期限は実際にある日付で入力してください。',
        ], [
            'kind' => '種類', 'title' => '件名', 'notes' => 'メモ', 'next_step' => '次の作業',
            'assignee' => '担当', 'due_date' => '期限',
        ])->validate();
    }
}
