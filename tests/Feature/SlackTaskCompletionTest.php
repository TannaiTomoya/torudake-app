<?php

use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Enums\SourceStatus;
use App\Models\AuditLog;
use App\Models\OfficeTask;
use App\Models\SourceRecord;
use App\Models\User;
use App\Services\OfficeTasks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

require_once __DIR__.'/../SlackFixtures.php';

beforeEach(function (): void {
    slackIntakeFixture();
    slackIntakeFake();
    slackIntakePost(slackIntakeEvent())->assertOk();
    $this->source = SourceRecord::query()->sole();
    $this->task = OfficeTask::query()->sole();
    expect($this->task->slack_source_id)->toBe($this->source->id)
        ->and($this->task->status)->toBe('todo');
});

function slackReceiptPage(User $actor)
{
    return Livewire::actingAs($actor)
        ->test('pages::company.sources.show', ['company' => test()->company, 'source' => test()->source->id])
        ->set('ignoreReason', '架空帳票のため');
}

function assertSlackReceiptPending(): void
{
    expect(test()->source->refresh()->status)->toBe(SourceStatus::Drafted)
        ->and(test()->source->journalEntry?->status)->toBe(EntryStatus::Draft)
        ->and(test()->task->refresh()->status)->toBe('todo')
        ->and(test()->task->version)->toBe(1);
    test()->assertDatabaseMissing('audit_logs', ['action' => 'office_task.slack_complete']);
}

test('T69: Slack自動完了は社長と経理の確定・対象外で未完了のカードだけを更新し処理者を記録する', function (Role $role, string $action, string $status): void {
    ['user' => $actor] = createCompanyWithMember($role, company: $this->company);
    $this->task->forceFill(['status' => $status, 'version' => 3, 'assignee' => '担当甲', 'notes' => '原本を保管'])->save();
    $unrelated = $this->task->replicate();
    $unrelated->slack_source_id = null;
    $unrelated->save();

    slackReceiptPage($actor)->call($action)->assertHasNoErrors()->assertRedirect();
    expect($this->source->refresh()->status)->toBe($action === 'confirm' ? SourceStatus::Confirmed : SourceStatus::Ignored)
        ->and($this->task->refresh()->status)->toBe('done')
        ->and($this->task->version)->toBe(4)
        ->and($this->task->assignee)->toBe('担当甲')
        ->and($this->task->notes)->toBe('原本を保管')
        ->and($unrelated->refresh()->status)->toBe($status)
        ->and($unrelated->version)->toBe(3);
    $log = AuditLog::where('action', 'office_task.slack_complete')->sole();
    expect($log->user_id)->toBe($actor->id)
        ->and($log->company_id)->toBe($this->company->id)
        ->and($log->subject_id)->toBe($this->task->id)
        ->and($log->toJson())->not->toContain('原本を保管');
})->with([Role::Owner, Role::Editor])->with(['confirm', 'ignore'])->with(['todo', 'doing', 'waiting']);

test('T69: Slack自動完了は重複の保留では動かず、対象外にした側だけを完了にする', function (): void {
    $other = sendReceipt($this->company, $this->user, 450);
    $second = $this->task->replicate();
    $second->slack_source_id = $other->id;
    $second->save();

    $page = slackReceiptPage($this->user);
    $page->call('decideDuplicate', $other->journal_entry_id, 'hold')->assertHasNoErrors();
    assertSlackReceiptPending();
    $page->set('duplicateReason', '同じ帳票を撮り直した')
        ->call('decideDuplicate', $other->journal_entry_id, 'duplicate')->assertHasNoErrors();

    expect($this->source->refresh()->status)->toBe(SourceStatus::Ignored)
        ->and($this->task->refresh()->status)->toBe('done')
        ->and($other->refresh()->status)->toBe(SourceStatus::Drafted)
        ->and($second->refresh()->status)->toBe('todo');
});

test('T69: Slack自動完了はライブ画面でも有効で古い版の手動移動を拒む', function (): void {
    ['user' => $owner] = createCompanyWithMember(Role::Owner, company: $this->company);
    $board = Livewire::actingAs($owner)->test('pages::company.tasks', ['company' => $this->company, 'board' => 'accounting'])
        ->assertSee('紐づくカードは自動で完了します')->assertSee('カードを手動で完了にしても仕訳は確定しません');
    Livewire::test('pages::company.live', ['company' => $this->company])
        ->call('save', $this->source->id)->assertHasNoErrors();
    $board->call('move', $this->task->id, 1, 'doing')->assertHasErrors('task');
    expect($this->task->refresh()->status)->toBe('done')->and($this->task->version)->toBe(2);
});

test('T69: Slack自動完了は管理者・承認者による原資料の処理を妨げずカードを変えない', function (Role $role, string $action): void {
    $page = slackReceiptPage($this->user);
    $this->membership->forceFill(['role' => $role])->save();
    $page->call($action)->assertHasNoErrors()->assertRedirect();
    expect($this->source->refresh()->status)->toBe($action === 'confirm' ? SourceStatus::Confirmed : SourceStatus::Ignored)
        ->and($this->task->refresh()->status)->toBe('todo')
        ->and($this->task->version)->toBe(1);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'office_task.slack_complete']);
})->with([Role::Admin, Role::Approver])->with(['confirm', 'ignore']);

test('T69: Slack自動完了は閲覧のみ・送るだけへの切替後に直接呼んでも原資料ごと拒否する', function (bool $submitOnly, string $action): void {
    $page = slackReceiptPage($this->user);
    ['user' => $other] = createCompanyWithMember($submitOnly ? Role::Editor : Role::Viewer, $submitOnly, company: $this->company);
    $this->actingAs($other);
    $page->call($action)->assertForbidden();
    assertSlackReceiptPending();
})->with([false, true])->with(['confirm', 'ignore']);

test('T69: Slack自動完了の元の画面は未ログイン・他社・失効時に開けない', function (): void {
    $url = route('company.sources.show', [$this->company, $this->source]);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs(createCompanyWithMember()['user'])->get($url)->assertNotFound();
    $this->membership->forceFill(['disabled_at' => now()])->save();
    $this->actingAs($this->user)->get($url)->assertNotFound();
    assertSlackReceiptPending();
});

test('T69: Slack自動完了は他社・別ボード・削除済み・完了済み・手動・別原資料のカードを変えない', function (string $case): void {
    $task = $this->task;
    match ($case) {
        'foreign' => $task->forceFill(['company_id' => createCompanyWithMember()['company']->id])->save(),
        'office' => $task->forceFill(['board' => 'office', 'kind' => 'note'])->save(),
        'deleted' => $task->delete(),
        'done' => $task->forceFill(['status' => 'done'])->save(),
        'manual' => $task->forceFill(['slack_source_id' => null])->save(),
        'other source' => $task->forceFill(['slack_source_id' => sendReceipt($this->company, $this->user, 460)->id])->save(),
    };
    $before = $task->refresh()->getAttributes();
    slackReceiptPage($this->user)->call('ignore')->assertHasNoErrors();
    expect($this->source->refresh()->status)->toBe(SourceStatus::Ignored)
        ->and($task->refresh()->getAttributes())->toBe($before);
    $this->assertDatabaseCount('office_tasks', 1);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'office_task.slack_complete']);
})->with(['foreign', 'office', 'deleted', 'done', 'manual', 'other source']);

test('T69: Slack自動完了では同じ仕訳に誤って紐づいた他社の原資料も確定しない', function (): void {
    ['company' => $company, 'user' => $actor] = createCompanyWithMember();
    $foreign = sendReceipt($company, $actor, 470);
    $foreign->forceFill(['journal_entry_id' => $this->source->journal_entry_id])->save();
    slackReceiptPage($this->user)->call('confirm')->assertHasNoErrors();
    expect($this->task->refresh()->status)->toBe('done')
        ->and($foreign->refresh()->status)->toBe(SourceStatus::Drafted);
});

test('T69: Slack自動完了は入力エラーのとき何も変えない', function (): void {
    $page = slackReceiptPage($this->user);
    $page->set('amountYen', '0')->call('confirm')->assertHasErrors('amountYen');
    $page->set('ignoreReason', '')->call('ignore')->assertHasErrors('ignoreReason');
    assertSlackReceiptPending();
});

test('T69: Slack自動完了の経理権限はトランザクション内で所属の最新行をロックして判定する', function (): void {
    $this->actingAs($this->user);
    DB::enableQueryLog();
    try {
        $allowed = DB::transaction(fn () => Gate::allows('manageAccountingTasks', $this->company));
        $queries = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'memberships'));
        expect($allowed)->toBeTrue()->and(strtolower($queries->last()))->toContain('for update');
    } finally {
        DB::disableQueryLog();
        DB::flushQueryLog();
    }
});

test('T69: Slack自動完了の内部処理も本人・所属・原資料の会社と処理状態を照合する', function (string $case): void {
    $actor = $this->user;
    $source = $this->source;
    if ($case !== 'guest') {
        $this->actingAs($actor);
    }
    if ($case === 'foreign source') {
        ['company' => $company, 'user' => $submitter] = createCompanyWithMember();
        $source = sendReceipt($company, $submitter, 480);
        $this->task->forceFill(['slack_source_id' => $source->id])->save();
    }
    if ($case !== 'draft') {
        $source->forceFill(['status' => SourceStatus::Ignored])->save();
    }
    if ($case === 'different actor') {
        $actor = createCompanyWithMember(Role::Owner, company: $this->company)['user'];
    }
    if ($case === 'disabled') {
        $this->membership->forceFill(['disabled_at' => now()])->save();
    }

    app(OfficeTasks::class)->completeSlackReceipt($this->company, $actor, $source->id);
    expect($this->task->refresh()->status)->toBe('todo')->and($this->task->version)->toBe(1);
    $this->assertDatabaseMissing('audit_logs', ['action' => 'office_task.slack_complete']);
})->with(['guest', 'different actor', 'disabled', 'foreign source', 'draft']);

test('T69: Slack自動完了は再実行しても別の処理済み原資料や完了済みの版を変えない', function (): void {
    $other = sendReceipt($this->company, $this->user, 490);
    $other->forceFill(['status' => SourceStatus::Ignored])->save();
    $this->actingAs($this->user);
    $tasks = app(OfficeTasks::class);
    slackReceiptPage($this->user)->call('ignore')->assertHasNoErrors();
    $tasks->completeSlackReceipt($this->company, $this->user, $this->source->id);
    expect($this->task->refresh()->status)->toBe('done')->and($this->task->version)->toBe(2);
    $tasks->move($this->company, 'accounting', $this->task->id, 2, 'waiting');
    $tasks->completeSlackReceipt($this->company, $this->user, $other->id);
    expect($this->task->refresh()->status)->toBe('waiting')->and($this->task->version)->toBe(3);
    expect(AuditLog::where('action', 'office_task.slack_complete')->count())->toBe(1);
});

test('T69: Slack自動完了の監査記録が失敗したら仕訳・原資料とカードを一緒に戻す', function (string $action): void {
    AuditLog::created(function (AuditLog $log): void {
        if ($log->action === 'office_task.slack_complete') {
            throw ValidationException::withMessages(['task' => 'テスト用の中断']);
        }
    });
    slackReceiptPage($this->user)->call($action)->assertHasErrors('task');
    assertSlackReceiptPending();
})->with(['confirm', 'ignore']);
