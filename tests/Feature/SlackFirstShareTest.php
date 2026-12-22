<?php

use App\Enums\AiStatus;
use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Jobs\ImportSlackFile;
use App\Models\OfficeTask;
use App\Models\SourceRecord;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/../SlackFixtures.php';

beforeEach(function (): void {
    $this->freezeTime();
    slackIntakeFixture();
    $this->bytes = "%PDF-1.4\n% TEST ONLY\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
    $this->travel(10)->seconds();
    slackFirstShareFile();
    Http::preventStrayRequests();
    Http::fake([
        'https://slack.com/api/conversations.history*' => fn () => Http::response(['ok' => true, 'messages' => [$this->shareMessage]]),
        'https://slack.com/api/files.info*' => fn () => Http::response(['ok' => true, 'file' => $this->shareInfo]),
        'https://files.slack.com/files-pri/*' => fn () => Http::response($this->bytes),
        'https://slack.com/api/chat.postMessage' => Http::response(['ok' => true]),
    ]);
});

/** アップロードとDM投稿が別の時刻になり、投稿時に upload=false が届く場合。 */
function slackFirstShareFile(string $id = 'FTEST', int $delay = 3): void
{
    $file = [
        'id' => $id, 'user' => 'UTEST', 'user_team' => 'TTEST', 'created' => now()->timestamp,
        'mode' => 'hosted', 'is_external' => false,
    ];
    test()->travel($delay)->seconds();
    $ts = now()->timestamp.'.000000';
    test()->shareMessage = [
        'type' => 'message', 'subtype' => 'file_share', 'user' => 'UTEST', 'upload' => false,
        'ts' => $ts, 'text' => 'PRIVATE_FIRST_SHARE', 'files' => [$file],
    ];
    test()->shareInfo = $file + [
        'is_public' => false, 'public_url_shared' => false, 'size' => strlen(test()->bytes),
        'shares' => ['private' => ['DTEST' => [['ts' => $ts]]]],
        'url_private_download' => "https://files.slack.com/files-pri/TTEST-{$id}/download/receipt.pdf",
    ];
}

function slackFirstShareRequest(bool $recheck): array
{
    if (! $recheck) {
        return slackIntakeEvent(test()->shareMessage);
    }

    // 5分の起点は再確認コマンドの時刻ではなく、対象の添付投稿の時刻。
    test()->travel(15)->minutes();
    $command = slackIntakeEvent(['text' => '再確認 p'.str_replace('.', '', test()->shareMessage['ts'])], ['event_id' => 'EvCHECK']);
    unset($command['event']['files'], $command['event']['subtype']);

    return $command;
}

function assertFirstShareRejected(): void
{
    Http::assertNotSent(fn (Request $request) => str_starts_with($request->url(), 'https://files.slack.com/'));
    foreach (['source_records', 'evidences', 'journal_entries', 'ai_runs', 'office_tasks'] as $table) {
        test()->assertDatabaseCount($table, 0);
    }
    expect(Storage::disk('evidence')->allFiles())->toBe([]);
}

test('T69: 初回共有を照合し本人のPDFを通常受付と再確認で下書きと経理カードに紐付ける', function (Role $role, bool $submitOnly, bool $recheck): void {
    $this->membership->forceFill(['role' => $role, 'submit_only' => $submitOnly])->save();
    if ($submitOnly) {
        $this->shareMessage += ['bot_id' => '', 'app_id' => ''];
        $this->shareMessage['files'][0]['skipped_shares'] = true;
        $this->shareInfo += ['ims' => ['DTEST'], 'teams_shared_with' => ['TTEST'], 'skipped_shares' => false];
        $this->shareInfo['shares']['private']['DTEST'][0] += ['team_id' => 'TTEST', 'share_user_id' => 'UTEST'];
    }
    slackIntakePost(slackFirstShareRequest($recheck))->assertOk()->assertContent('');

    $this->assertDatabaseCount('source_records', 1);
    $this->assertDatabaseCount('journal_entries', 1);
    $this->assertDatabaseCount('office_tasks', 1);
    $source = SourceRecord::query()->sole();
    $task = OfficeTask::withTrashed()->sole();
    expect($source->company_id)->toBe($this->company->id)
        ->and($source->submitted_by)->toBe($this->user->id)
        ->and($source->evidence->mime)->toBe('application/pdf')
        ->and($source->ai_status)->toBe(AiStatus::Done)
        ->and($source->journalEntry()->sole()->status)->toBe(EntryStatus::Draft)
        ->and($source->journalEntry()->sole()->confirmed_by)->toBeNull()
        ->and($task->company_id)->toBe($source->company_id)
        ->and($task->slack_source_id)->toBe($source->id)
        ->and($task->board)->toBe('accounting')
        ->and($task->status)->toBe('todo')
        ->and($task->deleted_at)->toBeNull()
        ->and($task->toJson())->not->toContain('PRIVATE_FIRST_SHARE');
    expect(Http::recorded(fn (Request $r) => str_contains($r->url(), 'conversations.history')))->toHaveCount($recheck ? 1 : 0);
    Http::assertSent(fn (Request $r) => $r->url() === 'https://slack.com/api/files.info?file=FTEST');
    Http::assertSent(fn (Request $r) => $r->url() === 'https://slack.com/api/chat.postMessage'
        && $r['channel'] === 'DTEST' && str_contains($r['text'], '帳票を1件受け付けました'));
})->with([[Role::Owner, false], [Role::Admin, false], [Role::Approver, false], [Role::Editor, false], [Role::Editor, true]])->with([false, true]);

test('T69: 初回共有の重複は再配信・別IDの同じPDF・再確認でも1件に保つ', function (): void {
    $event = slackFirstShareRequest(false);
    slackIntakePost($event)->assertOk();
    $this->assertDatabaseCount('source_records', 1);
    $sent = Http::recorded()->count();
    slackIntakePost($event)->assertOk();
    Http::assertSentCount($sent);
    slackFirstShareFile('FSECOND');
    slackIntakePost(slackIntakeEvent($this->shareMessage, ['event_id' => 'EvSECOND']))->assertOk();
    slackIntakePost(slackFirstShareRequest(true))->assertOk();
    expect(Http::recorded(fn (Request $r) => $r->url() === 'https://slack.com/api/chat.postMessage'
        && str_contains($r['text'], '重複登録しませんでした')))->toHaveCount(2);
    foreach (['source_records', 'evidences', 'journal_entries', 'office_tasks'] as $table) {
        $this->assertDatabaseCount($table, 1);
    }
    $this->assertDatabaseCount('ai_runs', 3);
    expect(Storage::disk('evidence')->allFiles())->toHaveCount(1);
});

test('T69: 初回共有のファイル情報から同一DMの1投稿と特定できなければ取得しない', function (string $case): void {
    $file = &$this->shareInfo;
    $ts = $this->shareMessage['ts'];
    match ($case) {
        'owner' => $file['user'] = 'UOTHER',
        'team' => $file['user_team'] = 'TOTHER',
        'created' => $file['created'] -= 1,
        'missing time' => $file['created'] = null,
        'external' => $file['is_external'] = true,
        'public' => $file['is_public'] = true,
        'public link' => $file['public_url_shared'] = true,
        'more' => $file['has_more_shares'] = true,
        'skipped' => $file['skipped_shares'] = true,
        'missing shares' => $file = array_diff_key($file, ['shares' => true]),
        'empty shares' => $file['shares'] = [],
        'wrong dm' => $file['shares']['private'] = ['DOTHER' => [['ts' => $ts]]],
        'another dm' => $file['shares']['private']['DOTHER'] = [['ts' => $ts]],
        'another channel' => $file['shares']['public']['COTHER'] = [['ts' => $ts]],
        'another post' => $file['shares']['private']['DTEST'][] = ['ts' => now()->timestamp.'.000001'],
        'time' => $file['shares']['private']['DTEST'][0]['ts'] = now()->timestamp.'.000001',
        'share user' => $file['shares']['private']['DTEST'][0]['share_user_id'] = 'UOTHER',
        'share team' => $file['shares']['private']['DTEST'][0]['team_id'] = 'TOTHER',
        'other im' => $file['ims'] = ['DOTHER'],
        'group' => $file['groups'] = ['GOTHER'],
        'channel' => $file['channels'] = ['COTHER'],
    };
    slackIntakePost(slackFirstShareRequest(false))->assertOk();
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'files.info'));
    assertFirstShareRejected();
})->with(['owner', 'team', 'created', 'missing time', 'external', 'public', 'public link', 'more', 'skipped',
    'missing shares', 'empty shares', 'wrong dm', 'another dm', 'another channel', 'another post', 'time',
    'share user', 'share team', 'other im', 'group', 'channel']);

test('T69: 初回共有の時刻は作成から300秒以内だけを許可する', function (int $delay, bool $recheck): void {
    slackFirstShareFile('FBOUNDARY', $delay);
    slackIntakePost(slackFirstShareRequest($recheck))->assertOk();
    if ($delay === 300) {
        $this->assertDatabaseCount('source_records', 1);
    } else {
        assertFirstShareRejected();
    }
})->with([300, 301])->with([false, true]);

test('T69: 初回共有の投稿条件を満たさないファイルは通常受付と再確認で拒否する', function (string $case, bool $recheck): void {
    $message = &$this->shareMessage;
    match ($case) {
        'before connection' => $this->connection->forceFill(['created_at' => now()->subSecond()])->save(),
        'before link' => $this->link->forceFill(['updated_at' => now()->subSecond()])->save(),
        'future file' => $message['files'][0]['created'] = $this->shareInfo['created'] = now()->timestamp + 1,
        'edited' => $message['edited'] = ['user' => 'UTEST'],
        'forwarded' => $message['attachments'] = [['is_msg_unfurl' => true]],
        'other owner' => $message['files'][0]['user'] = 'UOTHER',
        'other team' => $message['files'][0]['user_team'] = 'TOTHER',
        'message team' => $message['team_id'] = 'TOTHER',
        'external dm' => $message['is_ext_shared_channel'] = true,
        'other im in event' => $message['files'][0]['ims'] = ['DOTHER'],
        'other share in event' => $message['files'][0]['shares']['private']['DOTHER'] = [['ts' => $message['ts']]],
        'shared outside' => $this->shareInfo['teams_shared_with'] = ['TTEST', 'TOTHER'],
        'private access' => $this->shareInfo['private_channels_with_file_access_count'] = 1,
        'external access' => $this->shareInfo['private_external_workspaces_with_read_access_count'] = 1,
        'external space' => $this->shareInfo['external_workspaces_with_read_access'] = ['TOTHER'],
        'other post' => $this->shareInfo['shares']['private']['DTEST'][0]['ts'] = now()->timestamp.'.000002',
        'viewer' => $this->membership->forceFill(['role' => Role::Viewer])->save(),
        'disabled' => $this->membership->forceFill(['disabled_at' => now()])->save(),
        'foreign' => $this->link->forceFill(['membership_id' => createCompanyWithMember()['membership']->id])->save(),
    };
    slackIntakePost(slackFirstShareRequest($recheck))->assertOk();
    assertFirstShareRejected();
})->with(['before connection', 'before link', 'future file', 'edited', 'forwarded', 'other owner', 'other team',
    'message team', 'external dm', 'shared outside', 'private access', 'external access', 'external space',
    'other im in event', 'other share in event',
    'other post', 'viewer', 'disabled', 'foreign'])->with([false, true]);

test('T69: 初回共有の失効を処理時に再判定しSlackへの問い合わせも止める', function (): void {
    Queue::fake();
    slackIntakePost(slackFirstShareRequest(false))->assertOk();
    Queue::assertPushed(ImportSlackFile::class, 1);
    $this->membership->forceFill(['disabled_at' => now()])->save();
    app()->call([Queue::pushed(ImportSlackFile::class)->sole(), 'handle']);
    Http::assertNothingSent();
    assertFirstShareRejected();
});
