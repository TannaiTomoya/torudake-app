<?php

use App\Enums\Role;
use App\Models\Company;
use App\Models\OfficeTask;
use App\Services\OfficeTasks;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * 一覧を開けなくても、画面経由と同じ処理を直接呼んで拒否と変更なしを確認する。
 *
 * @param  class-string<Throwable>  $exception
 */
function assertOfficeTaskDenied(Company $company, string $board, string $id, string $exception, bool $all = true): void
{
    $service = app(OfficeTasks::class);
    $fields = ['kind' => $board === 'office' ? 'note' : 'envelope', 'title' => '書き換え'];
    $original = OfficeTask::query()->findOrFail($id)->getRawOriginal();
    $count = OfficeTask::withTrashed()->count();
    $auditCount = $company->auditLogs()->count();

    if ($all) {
        expect(fn () => $service->query($company, $board)->get())->toThrow($exception);
        expect(fn () => $service->create($company, $board, $fields))->toThrow($exception);
    }
    expect(fn () => $service->find($company, $board, $id))->toThrow($exception);
    expect(fn () => $service->update($company, $board, $id, 1, $fields))->toThrow($exception);
    expect(fn () => $service->move($company, $board, $id, 1, 'done'))->toThrow($exception);
    expect(fn () => $service->remove($company, $board, $id, 1))->toThrow($exception);

    expect(OfficeTask::query()->findOrFail($id)->getRawOriginal())->toBe($original)
        ->and(OfficeTask::withTrashed()->count())->toBe($count)
        ->and($company->auditLogs()->count())->toBe($auditCount);
}

test('T62: 社内は社長・管理者・経理、経理専用は社長・経理だけが全操作できる', function (Role $role, bool $submitOnly, bool $office, bool $accounting): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $user] = createCompanyWithMember($role, $submitOnly, company: $company);
    $service = app(OfficeTasks::class);
    $this->actingAs($owner);
    $common = $service->create($company, 'office', ['kind' => 'note', 'title' => '社内の申し送り']);
    $private = $service->create($company, 'accounting', ['kind' => 'envelope', 'title' => '封筒を確認']);

    $this->actingAs($user);
    expect(Gate::allows('manageTasks', $company))->toBe($office)
        ->and(Gate::allows('manageAccountingTasks', $company))->toBe($accounting);

    foreach ([[$common, $office], [$private, $accounting]] as [$task, $allowed]) {
        $board = $task->board;
        if (! $allowed) {
            assertOfficeTaskDenied($company, $board, $task->id, AuthorizationException::class);

            continue;
        }
        expect($service->query($company, $board)->pluck('id')->all())->toBe([$task->id]);
        expect($service->find($company, $board, $task->id)->title)->toBe($task->title);
        $fields = ['title' => '受け取る', 'kind' => $task->kind, 'assignee' => '担当者B'];
        $new = $service->create($company, $board, $fields);
        expect($new->status)->toBe('todo')->and($new->version)->toBe(1);
        $edited = $service->update($company, $board, $task->id, 1, $fields);
        expect($edited->assignee)->toBe('担当者B')->and($edited->version)->toBe(2);
        $service->move($company, $board, $task->id, 2, 'done');
        expect($task->refresh()->status)->toBe('done');
        $service->move($company, $board, $task->id, 3, 'doing');
        expect($task->refresh()->status)->toBe('doing');
        $service->remove($company, $board, $task->id, 4);
        $this->assertSoftDeleted($task);
        expect($service->query($company, $board)->pluck('id')->all())->toBe([$new->id]);
        expect(fn () => $service->find($company, $board, $task->id))->toThrow(ModelNotFoundException::class);
        expect(fn () => $service->update($company, $board, $task->id, 4, $fields))->toThrow(ModelNotFoundException::class);
    }
})->with([
    '社長' => [Role::Owner, false, true, true],
    '管理者' => [Role::Admin, false, true, false],
    '承認者' => [Role::Approver, false, false, false],
    '経理' => [Role::Editor, false, true, true],
    '閲覧のみ' => [Role::Viewer, false, false, false],
    '送るだけ' => [Role::Editor, true, false, false],
    '送るだけの社長' => [Role::Owner, true, false, false],
]);

test('T62: 社内から経理専用IDを渡しても管理者は403、両方を扱える人でも別ボードのまま操作できない', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $admin] = createCompanyWithMember(Role::Admin, company: $company);
    $this->actingAs($owner);
    $service = app(OfficeTasks::class);
    $private = $service->create($company, 'accounting', ['kind' => 'document', 'title' => '原本を保管']);
    $office = $service->create($company, 'office', ['kind' => 'website', 'title' => '問い合わせ']);
    assertOfficeTaskDenied($company, 'office', $private->id, ModelNotFoundException::class, all: false);
    assertOfficeTaskDenied($company, 'accounting', $office->id, ModelNotFoundException::class, all: false);

    $this->actingAs($admin);
    assertOfficeTaskDenied($company, 'office', $private->id, AuthorizationException::class, all: false);
    expect(fn () => $service->query($company, 'ACCOUNTING'))->toThrow(NotFoundHttpException::class);
});

test('T62: 他社のカードは検索しても出ない。会社を偽った一覧・登録と他社IDでの操作は404', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['company' => $other, 'user' => $outsider] = createCompanyWithMember();
    $this->actingAs($outsider);
    $service = app(OfficeTasks::class);
    $tasks = [
        $service->create($other, 'office', ['kind' => 'website', 'title' => '他社の修理依頼']),
        $service->create($other, 'accounting', ['kind' => 'registration', 'title' => '他社の更新登録']),
    ];
    $this->actingAs($owner);
    foreach ($tasks as $task) {
        expect($service->query($company, $task->board)->where('title', 'like', '%他社%')->exists())->toBeFalse();
        assertOfficeTaskDenied($other, $task->board, $task->id, ModelNotFoundException::class);
        assertOfficeTaskDenied($company, $task->board, $task->id, ModelNotFoundException::class, all: false);
    }
});

test('T62: 未認証・質問未設定・メール未確認・無効な所属は操作できず、退職しても会社にカードが残る', function (): void {
    ['company' => $company, 'user' => $owner, 'membership' => $membership] = createCompanyWithMember();
    ['user' => $unset] = createCompanyWithMember(withSecurityAnswer: false, company: $company);
    ['user' => $editor] = createCompanyWithMember(Role::Editor, company: $company);
    $this->actingAs($owner);
    $service = app(OfficeTasks::class);
    $task = $service->create($company, 'office', ['kind' => 'handover', 'title' => '業務の引き継ぎ']);
    $this->actingAsGuest();
    assertOfficeTaskDenied($company, 'office', $task->id, AuthenticationException::class);
    $this->actingAs($unset);
    assertOfficeTaskDenied($company, 'office', $task->id, AuthorizationException::class);
    $editor->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($editor);
    assertOfficeTaskDenied($company, 'office', $task->id, AuthorizationException::class);
    $membership->forceFill(['disabled_at' => now()])->save();
    $this->actingAs($owner);
    assertOfficeTaskDenied($company, 'office', $task->id, ModelNotFoundException::class);
    $editor->forceFill(['email_verified_at' => now()])->save();
    $this->actingAs($editor);
    expect($service->find($company, 'office', $task->id)->title)->toBe('業務の引き継ぎ');
});

test('T62: ボード・会社・進捗・版の偽装を受け付けず、監査には本文や担当を残さない', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    $this->actingAs($user);
    $service = app(OfficeTasks::class);
    $fields = [
        'board' => 'office', 'company_id' => Company::factory()->create()->id, 'status' => 'done',
        'version' => 90, 'kind' => 'registration', 'title' => ' 登録を確認 ', 'assignee' => '架空の担当',
        'notes' => '書類の保管場所', 'next_step' => '登録の期限を確認', 'due_date' => '2028-02-29',
        'deleted_at' => now(), 'role' => 'admin',
    ];
    expect(fn () => (new OfficeTask)->fill(['company_id' => $company->id]))->toThrow(MassAssignmentException::class);
    $task = $service->create($company, 'accounting', $fields);
    expect($task->refresh()->title)->toBe('登録を確認')->and($task->version)->toBe(1);
    $service->update($company, 'accounting', $task->id, 1, ['title' => '期限を確認'] + $fields);
    expect($task->refresh()->company_id)->toBe($company->id)
        ->and($task->board)->toBe('accounting')->and($task->status)->toBe('todo')
        ->and($task->version)->toBe(2)->and($task->deleted_at)->toBeNull()
        ->and($task->due_date->toDateString())->toBe('2028-02-29');
    $service->move($company, 'accounting', $task->id, 2, 'waiting');
    $service->remove($company, 'accounting', $task->id, 3);
    $logs = $company->auditLogs()->where('subject_id', $task->id)->get();
    expect($logs->pluck('action')->sort()->values()->all())->toBe(['office_task.create', 'office_task.delete', 'office_task.move', 'office_task.update']);
    foreach ($logs as $log) {
        expect($log->user_id)->toBe($user->id)->and($log->before)->toBeNull()->and($log->after)->toBeNull();
    }
});

test('T62: 表示後に別の人が変更したカードは古い版で編集・移動・削除できない', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $editor] = createCompanyWithMember(Role::Editor, company: $company);
    $this->actingAs($owner);
    $service = app(OfficeTasks::class);
    $fields = ['kind' => 'note', 'title' => '連絡'];
    $task = $service->create($company, 'office', $fields);
    $this->actingAs($editor);
    $service->move($company, 'office', $task->id, 1, 'doing');
    $this->actingAs($owner);
    expect(fn () => $service->update($company, 'office', $task->id, 1, ['assignee' => '別担当'] + $fields))->toThrow(ValidationException::class);
    expect(fn () => $service->move($company, 'office', $task->id, 1, 'done'))->toThrow(ValidationException::class);
    expect(fn () => $service->remove($company, 'office', $task->id, 1))->toThrow(ValidationException::class);
    expect($service->find($company, 'office', $task->id)->status)->toBe('doing')
        ->and($task->refresh()->version)->toBe(2)->and($task->assignee)->toBeNull();
});

test('T62: ボード違いの種類・空欄・文字数超過・存在しない日・不正な移動先を拒む', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    $this->actingAs($owner);
    $service = app(OfficeTasks::class);
    $fields = ['kind' => 'note', 'title' => '連絡'];
    $task = $service->create($company, 'office', $fields);
    foreach ([
        ['kind' => 'envelope'], ['title' => '　 '], ['title' => str_repeat('長', 121)],
        ['notes' => str_repeat('長', 2001)], ['next_step' => str_repeat('長', 251)],
        ['assignee' => str_repeat('長', 51)], ['due_date' => '2027-02-29'],
    ] as $invalid) {
        expect(fn () => $service->create($company, 'office', $invalid + $fields))->toThrow(ValidationException::class);
        expect(fn () => $service->update($company, 'office', $task->id, 1, $invalid + $fields))->toThrow(ValidationException::class);
    }
    expect(fn () => $service->create($company, 'accounting', $fields))->toThrow(ValidationException::class);
    expect(fn () => $service->move($company, 'office', $task->id, 1, 'unknown'))->toThrow(ValidationException::class);
    expect($company->officeTasks()->count())->toBe(1)->and($task->refresh()->version)->toBe(1);
});
