<?php

use App\Enums\AiStatus;
use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Enums\SourceStatus;
use App\Jobs\ImportSlackFile;
use App\Models\OfficeTask;
use App\Models\SourceRecord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../SlackFixtures.php';

beforeEach(function (): void {
    slackIntakeFixture();
    slackIntakeFake();
});

function assertNoSlackUpload(): void
{
    foreach (['source_records', 'evidences', 'journal_entries', 'ai_runs', 'office_tasks'] as $table) {
        test()->assertDatabaseCount($table, 0);
    }
    expect(Storage::disk('evidence')->allFiles())->toBe([]);
    Http::assertNotSent(fn (Request $request) => $request->url() !== 'https://slack.com/api/chat.postMessage' || $request['channel'] !== 'DTEST');
}

test('T69: SlackのURL検証にも署名が必要で、正しい場合だけchallengeを平文で返す', function (): void {
    $payload = ['type' => 'url_verification', 'challenge' => 'test-challenge'];
    $this->postJson('/api/slack/events', $payload)->assertUnauthorized()->assertDontSee('test-challenge');
    slackIntakePost($payload, signingKey: 'invalid')->assertUnauthorized()->assertDontSee('test-challenge');
    $response = slackIntakePost($payload)->assertOk()->assertContent('test-challenge');
    expect($response->headers->get('Content-Type'))->toStartWith('text/plain')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
    $this->assertDatabaseCount('slack_receipts', 0);
    Http::assertNothingSent();
    assertNoSlackUpload();
});

test('T69: Slackの署名不正・改ざん・時刻のずれ・停止済み接続は401で処理しない', function (string $case): void {
    $this->freezeTime();
    $event = slackIntakeEvent();
    $response = match ($case) {
        'unsigned' => $this->postJson('/api/slack/events', $event),
        'wrong key' => slackIntakePost($event, signingKey: 'wrong'),
        'tamper' => slackIntakePost($event, content: json_encode($event, JSON_THROW_ON_ERROR).' '),
        'old' => slackIntakePost($event, timestamp: now()->timestamp - 301),
        'future' => slackIntakePost($event, timestamp: now()->timestamp + 301),
        'stopped' => (function () use ($event) {
            $this->connection->delete();

            return slackIntakePost($event);
        })(),
        'other company' => (function () use ($event) {
            $other = createCompanyWithMember()['company'];
            $this->connection->forceFill(['company_id' => $other->id])->save();

            return slackIntakePost($event);
        })(),
    };

    $response->assertUnauthorized()->assertContent('');
    $this->assertDatabaseCount('slack_receipts', 0);
    Http::assertNothingSent();
    assertNoSlackUpload();
})->with(['unsigned', 'wrong key', 'tamper', 'old', 'future', 'stopped', 'other company']);

test('T69: Slackの正しい署名でも指定組織・アプリの本人DM以外は無応答で破棄する', function (array $message, array $envelope): void {
    slackIntakePost(slackIntakeEvent($message, $envelope))->assertOk()->assertContent('');
    $this->assertDatabaseCount('slack_receipts', 0);
    Http::assertNothingSent();
    assertNoSlackUpload();
})->with([
    '組織が異なる' => [[], ['team_id' => 'TOTHER']],
    'アプリが異なる' => [[], ['api_app_id' => 'AOTHER']],
    'Slack Connect' => [[], ['is_ext_shared_channel' => true]],
    '認可情報なし' => [[], ['authorizations' => []]],
    '個人権限' => [[], ['authorizations' => [['team_id' => 'TTEST', 'user_id' => 'UBOT', 'is_bot' => false]]]],
    '別チームの認可' => [[], ['authorizations' => [['team_id' => 'TOTHER', 'user_id' => 'UBOT', 'is_bot' => true]]]],
    '別ボットの認可' => [[], ['authorizations' => [['team_id' => 'TTEST', 'user_id' => 'UOTHER', 'is_bot' => true]]]],
    'イベントIDなし' => [[], ['event_id' => null]],
    '投稿時刻なし' => [['ts' => null], []],
    '既存ファイルの再共有' => [['upload' => false], []],
    'ボットとして表示' => [['display_as_bot' => true], []],
    '不正なイベント' => [[], ['type' => 'app_rate_limited']],
    'ファイル共有の通知' => [['type' => 'file_shared'], []],
    'チャンネル' => [['channel_type' => 'channel'], []],
    '複数人DM' => [['channel_type' => 'mpim'], []],
    'チャンネルのID' => [['channel' => 'CROOM'], []],
    '別組織の投稿' => [['team' => 'TOTHER'], []],
    '外部の利用者' => [['user_team' => 'TOTHER'], []],
    '外部の投稿元' => [['source_team' => 'TOTHER'], []],
    'ボット自身' => [['user' => 'UBOT'], []],
    '別ボット' => [['bot_id' => 'BOTHER'], []],
    'ボットの情報' => [['bot_profile' => ['id' => 'BOTHER']], []],
    'アプリの投稿' => [['app_id' => 'AOTHER'], []],
    '編集イベント' => [['subtype' => 'message_changed'], []],
    '編集済みの投稿' => [['edited' => ['user' => 'UTEST']], []],
    '取り消した投稿' => [['hidden' => true], []],
]);

test('T69: Slack連携の前後をまたぐイベントは新しい連携に引き継がない', function (bool $beforeConnection): void {
    if (! $beforeConnection) {
        $this->connection->forceFill(['created_at' => now()->subMinutes(5)])->save();
    }
    slackIntakePost(slackIntakeEvent([], ['event_time' => now()->subMinute()->timestamp]))->assertOk();
    if ($beforeConnection) {
        $this->assertDatabaseCount('slack_receipts', 0);
        Http::assertNothingSent();
    }
    assertNoSlackUpload();
})->with([true, false]);

test('T69: Slackに紐付けた本人が提出できないときはファイルを取得せずジョブにも渡さない', function (string $case): void {
    Queue::fake([ImportSlackFile::class]);
    match ($case) {
        'unlinked' => $this->link->delete(),
        'other user' => $this->link->forceFill(['slack_user_id' => 'UOTHER'])->save(),
        'other company' => $this->link->forceFill(['membership_id' => createCompanyWithMember()['membership']->id])->save(),
        'viewer' => $this->membership->forceFill(['role' => Role::Viewer])->save(),
        'disabled' => $this->membership->forceFill(['disabled_at' => now()])->save(),
        'unverified' => $this->user->forceFill(['email_verified_at' => null])->save(),
        'no answer' => $this->user->forceFill(['security_answer_hash' => null])->save(),
    };
    // 同時に社長のWebセッションが存在しても、その権限を借りられない。
    $this->actingAs(createCompanyWithMember(company: $this->company)['user']);
    slackIntakePost(slackIntakeEvent())->assertOk()->assertContent('');
    Queue::assertNotPushed(ImportSlackFile::class);
    assertNoSlackUpload();
})->with(['unlinked', 'other user', 'other company', 'viewer', 'disabled', 'unverified', 'no answer']);

test('T69: Slackの不正な添付は一部だけでも受け付けない', function (array $files): void {
    slackIntakePost(slackIntakeEvent(['files' => $files]))->assertOk();
    assertNoSlackUpload();
})->with([
    '多数' => [array_fill(0, 11, ['id' => 'FTEST'])],
    '他人の添付を含む' => [[['id' => 'FTEST'], ['id' => 'FOTHER', 'user' => 'UOTHER']]],
    '不正IDを含む' => [[['id' => 'FTEST'], ['id' => '../private']]],
    'URLだけ' => [[['url_private' => 'https://invalid.test/receipt']]],
]);

test('T69: 提出できる各役割のSlack本人DMはAI下書きと経理専用の未完了カードを1件ずつ作る', function (Role $role, bool $submitOnly, string $mime): void {
    $this->membership->forceFill(['role' => $role, 'submit_only' => $submitOnly])->save();
    if ($mime === 'application/pdf') {
        $this->bytes = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
    }

    $payload = slackIntakeEvent([
        'bot_id' => null, 'text' => '非公開のメモ',
        'files' => [['id' => 'FTEST', 'user' => 'UTEST', 'name' => '非公開の名前', 'url_private' => 'https://invalid.test/']],
        'board' => 'office', 'user_id' => 999, 'company_id' => (string) Str::uuid(), 'status' => 'done',
    ]);
    if ($submitOnly) {
        unset($payload['event']['subtype']);
    }

    slackIntakePost($payload)->assertOk()->assertContent('');
    $this->assertGuest();
    $source = SourceRecord::query()->sole();
    $task = OfficeTask::withTrashed()->sole();
    $draft = $source->journalEntry()->sole();

    expect($source->submitted_by)->toBe($this->user->id)
        ->and($source->company_id)->toBe($this->company->id)
        ->and($source->status)->toBe(SourceStatus::Drafted)
        ->and($source->ai_status)->toBe(AiStatus::Done)
        ->and($source->note)->toBeNull()
        ->and($source->evidence->uploaded_by)->toBe($this->user->id)
        ->and($source->evidence->mime)->toBe($mime)
        ->and($draft->status)->toBe(EntryStatus::Draft)
        ->and($draft->confirmed_by)->toBeNull()
        ->and($task->slack_source_id)->toBe($source->id)
        ->and($task->company_id)->toBe($this->company->id)
        ->and($task->board)->toBe('accounting')
        ->and($task->kind)->toBe('document')
        ->and($task->status)->toBe('todo')
        ->and($task->deleted_at)->toBeNull()
        ->and($task->toArray())->not->toHaveKey('slack_source_id')
        ->and(Storage::disk('evidence')->get($source->evidence->storage_key))->toBe($this->bytes);

    $this->assertDatabaseCount('evidences', 1);
    $this->assertDatabaseCount('journal_entries', 1);
    $this->assertDatabaseCount('ai_runs', 3);
    $this->assertDatabaseCount('slack_receipts', 1);
    $replies = Http::recorded(fn (Request $request) => $request->url() === 'https://slack.com/api/chat.postMessage');
    expect($replies)->toHaveCount(1);
    $reply = $replies->first()[0];
    expect($reply['channel'])->toBe('DTEST');
    foreach ([$task->toJson(JSON_UNESCAPED_UNICODE), $reply['text']] as $visible) {
        foreach ([$this->user->name, '非公開のメモ', '非公開の名前', $source->vendor, '3,850円', '3850円', $this->connection->bot_token] as $private) {
            expect($visible)->not->toContain($private);
        }
    }
})->with([
    [Role::Owner, false, 'image/jpeg'], [Role::Admin, false, 'application/pdf'],
    [Role::Approver, false, 'image/jpeg'], [Role::Editor, false, 'application/pdf'],
    [Role::Editor, true, 'image/jpeg'],
]);

test('T69: Slackの再配信・同じID・同じ内容の別添付はカードやAI処理を増やさない', function (): void {
    $first = slackIntakeEvent(['files' => [['id' => 'FTEST'], ['id' => 'FTEST']]]);
    slackIntakePost($first)->assertOk();
    $task = OfficeTask::query()->sole();
    $task->delete();
    slackIntakePost($first)->assertOk();
    $this->assertDatabaseCount('slack_receipts', 1);
    Http::assertSentCount(3);

    slackIntakePost(slackIntakeEvent(['files' => [['id' => 'FNEW']]], ['event_id' => 'EvNEXT']))->assertOk();
    $this->assertDatabaseCount('slack_receipts', 2);
    $this->assertDatabaseCount('source_records', 1);
    $this->assertDatabaseCount('evidences', 1);
    $this->assertDatabaseCount('journal_entries', 1);
    $this->assertDatabaseCount('ai_runs', 3);
    $this->assertDatabaseCount('office_tasks', 1);
    $this->assertSoftDeleted($task);
    expect(Storage::disk('evidence')->allFiles())->toHaveCount(1);
});
