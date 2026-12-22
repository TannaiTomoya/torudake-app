<?php

use App\Enums\AiStatus;
use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Jobs\ImportSlackFile;
use App\Jobs\RecheckSlackAttachment;
use App\Models\OfficeTask;
use App\Models\SourceRecord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SlackFixtures.php';

beforeEach(function (): void {
    $this->freezeTime();
    slackIntakeFixture();
    slackIntakeFake();
    $this->travel(10)->seconds();
    $this->posted = now()->timestamp.'.123456';
    $this->messages = [[
        'type' => 'message', 'subtype' => 'file_share', 'user' => 'UTEST', 'upload' => true,
        'ts' => $this->posted, 'text' => 'PRIVATE_HISTORY_MARKER',
        'files' => [['id' => 'FTEST', 'user' => 'UTEST', 'created' => now()->timestamp]],
    ]];
    Http::fake(['https://slack.com/api/conversations.history*' => fn () => Http::response(['ok' => true, 'messages' => $this->messages])]);
    $this->travel(10)->seconds();
});

function slackRecheckDm(?string $text = null): array
{
    $payload = slackIntakeEvent(['text' => $text ?? '再確認 p'.str_replace('.', '', test()->posted)]);
    unset($payload['event']['files'], $payload['event']['subtype']);

    return $payload;
}

function assertNoRecheckedFile(): void
{
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'files.info') || str_contains($r->url(), 'files.slack.com')
        || ($r->url() === 'https://slack.com/api/chat.postMessage' && ($r['channel'] !== 'DTEST' || str_contains($r['text'], 'PRIVATE_HISTORY_MARKER'))));
    foreach (['source_records', 'evidences', 'journal_entries', 'ai_runs', 'office_tasks'] as $table) {
        test()->assertDatabaseCount($table, 0);
    }
    expect(Storage::disk('evidence')->allFiles())->toBe([]);
}

test('T69: 本人の再確認は同じDMの指定時刻1件だけを取得し、本人のAI下書きと経理カードだけを作る', function (Role $role, bool $submitOnly): void {
    $this->membership->forceFill(['role' => $role, 'submit_only' => $submitOnly])->save();
    if ($submitOnly) {
        $this->messages[0] += ['channel' => 'DTEST', 'team' => 'TTEST'];
    }
    $command = slackRecheckDm();
    slackIntakePost($command)->assertOk()->assertContent('');
    slackIntakePost($command)->assertOk();
    $history = Http::recorded(fn (Request $r) => str_starts_with($r->url(), 'https://slack.com/api/conversations.history?'))->sole()[0];
    parse_str(parse_url($history->url(), PHP_URL_QUERY), $params);
    expect($history->method())->toBe('GET')
        ->and($params)->toEqual(['channel' => 'DTEST', 'oldest' => $this->posted, 'latest' => $this->posted, 'inclusive' => 'true', 'limit' => '1']);
    $source = SourceRecord::query()->sole();
    $task = OfficeTask::withTrashed()->sole();
    expect($source->submitted_by)->toBe($this->user->id)
        ->and($source->company_id)->toBe($this->company->id)
        ->and($source->ai_status)->toBe(AiStatus::Done)
        ->and($source->journalEntry()->sole()->status)->toBe(EntryStatus::Draft)
        ->and($task->slack_source_id)->toBe($source->id)
        ->and($task->board)->toBe('accounting')
        ->and($task->status)->toBe('todo');
    $reply = Http::recorded(fn (Request $r) => $r->url() === 'https://slack.com/api/chat.postMessage')->sole()[0];
    expect($reply['channel'])->toBe('DTEST')->and($reply['text'])->toContain('帳票を1件受け付けました');
    foreach (['source_records', 'office_tasks', 'slack_receipts', 'audit_logs'] as $table) {
        expect(DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE))->not->toContain('PRIVATE_HISTORY_MARKER', $command['event']['text']);
    }
    expect($reply['text'])->not->toContain('PRIVATE_HISTORY_MARKER', $command['event']['text']);
})->with([[Role::Owner, false], [Role::Admin, false], [Role::Approver, false], [Role::Editor, false], [Role::Editor, true]]);

test('T69: 通常受付と再確認が重なっても同じ内容の帳票は1件だけ', function (): void {
    slackIntakePost(slackIntakeEvent(['files' => [['id' => 'FOTHER']]], ['event_id' => 'EvOTHER']))->assertOk();
    slackIntakePost(slackRecheckDm())->assertOk();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'conversations.history'));
    foreach (['source_records', 'evidences', 'journal_entries', 'office_tasks'] as $table) {
        $this->assertDatabaseCount($table, 1);
    }
    $this->assertDatabaseCount('ai_runs', 3);
});

test('T69: 本人の通常の新規添付はボット欄が空文字でも受け付ける', function (): void {
    slackIntakePost(slackIntakeEvent([
        'upload' => true, 'bot_id' => '', 'app_id' => '', 'files' => [['id' => 'FTEST', 'user' => 'UTEST']],
    ]))->assertOk();
    $this->assertDatabaseCount('source_records', 1);
    $source = SourceRecord::query()->sole();
    expect($source->submitted_by)->toBe($this->user->id)
        ->and($source->journalEntry()->sole()->status)->toBe(EntryStatus::Draft)
        ->and(OfficeTask::query()->sole()->slack_source_id)->toBe($source->id);
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'conversations.history'));
});

test('T69: 再確認の署名不正・不正な番号・接続前・連携前・範囲外では投稿を取得しない', function (string $case): void {
    Queue::fake();
    match ($case) {
        'connection' => $this->connection->forceFill(['created_at' => now()->subSecond()])->save(),
        'link' => $this->link->forceFill(['updated_at' => now()->subSecond()])->save(),
        'same second' => $this->link->forceFill(['updated_at' => now()->subSeconds(10)])->save(),
        'expired' => $this->travel(25)->hours(),
        'future' => $this->posted = now()->addSecond()->timestamp.'.123456',
        'after command' => $this->posted = now()->timestamp.'.123456',
        default => null,
    };
    $event = slackRecheckDm(match ($case) {
        'short' => '再確認 p123',
        'extra' => '再確認 p'.str_replace('.', '', $this->posted).' DOTHER',
        default => null,
    });
    if ($case === 'channel') {
        $event['event']['channel'] = 'COTHER';
    } elseif ($case === 'future') {
        $event['event']['ts'] = now()->addSeconds(2)->timestamp.'.000001';
    }
    slackIntakePost($event, signingKey: $case === 'signature' ? 'wrong' : null)->assertStatus($case === 'signature' ? 401 : 200);
    Queue::assertNotPushed(RecheckSlackAttachment::class);
    Http::assertNothingSent();
    assertNoRecheckedFile();
})->with(['signature', 'channel', 'short', 'extra', 'connection', 'link', 'same second', 'expired', 'future', 'after command']);

test('T69: 再確認の受付時と処理時に連携と提出権限を再照合し、無効なら履歴を取得しない', function (string $state, bool $queued): void {
    Queue::fake();
    if ($queued) {
        slackIntakePost(slackRecheckDm())->assertOk();
        $job = Queue::pushed(RecheckSlackAttachment::class)->sole();
    }
    match ($state) {
        'unlink' => $this->link->delete(),
        'sender' => $this->link->forceFill(['slack_user_id' => 'UOTHER'])->save(),
        'foreign' => $this->link->forceFill(['membership_id' => createCompanyWithMember()['membership']->id])->save(),
        'disabled' => $this->membership->forceFill(['disabled_at' => now()])->save(),
        'viewer' => $this->membership->forceFill(['role' => Role::Viewer])->save(),
        'stop' => $this->connection->delete(),
    };
    if ($queued) {
        app()->call([$job, 'handle']);
    } else {
        slackIntakePost(slackRecheckDm())->assertStatus($state === 'stop' ? 401 : 200);
        Queue::assertNotPushed(RecheckSlackAttachment::class);
    }
    Queue::assertNotPushed(ImportSlackFile::class);
    Http::assertNothingSent();
    assertNoRecheckedFile();
})->with(['unlink', 'sender', 'foreign', 'disabled', 'viewer', 'stop'])->with([false, true]);

test('T69: 再確認の投稿照合中に失効したら添付を取り込むジョブに渡さない', function (): void {
    Queue::fake([ImportSlackFile::class]);
    Http::globalRequestMiddleware(function ($request) {
        if ($request->getUri()->getPath() === '/api/conversations.history') {
            $this->membership->forceFill(['disabled_at' => now()])->save();
        }

        return $request;
    });
    slackIntakePost(slackRecheckDm())->assertOk();
    expect($this->membership->fresh()->disabled_at)->not->toBeNull();
    Queue::assertNotPushed(ImportSlackFile::class);
    assertNoRecheckedFile();
});

test('T69: 再確認で同じ本人DMの指定した新規投稿だけに絞れなければ添付を取得しない', function (string $case): void {
    $message = &$this->messages[0];
    match ($case) {
        'empty' => $this->messages = [],
        'multiple' => $this->messages[] = $message,
        'time' => $message['ts'] = now()->subSeconds(10)->timestamp.'.123457',
        'channel' => $message['channel'] = 'DOTHER',
        'team' => $message['team'] = 'TOTHER',
        'user' => $message['user'] = 'UOTHER',
        'bot' => $message['bot_id'] = 'BOTHER',
        'edited' => $message['edited'] = ['user' => 'UTEST'],
        'reshare' => $message['upload'] = false,
        'missing' => $message = array_diff_key($message, ['upload' => true]),
        'unknown' => $message['upload'] = null,
        'forward' => $message['attachments'] = [['is_msg_unfurl' => true]],
        'other file' => $message['files'][0]['user'] = 'UOTHER',
        'old file' => $message['files'][0]['created'] = now()->subHour()->timestamp,
    };
    slackIntakePost(slackRecheckDm())->assertOk();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'conversations.history'));
    assertNoRecheckedFile();
})->with(['empty', 'multiple', 'time', 'channel', 'team', 'user', 'bot', 'edited', 'reshare', 'missing', 'unknown', 'forward', 'other file', 'old file']);
