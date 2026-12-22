<?php

use App\Enums\Role;
use App\Jobs\ImportSlackFile;
use App\Jobs\ProcessEvidenceWithAi;
use App\Jobs\ReplyToSlack;
use App\Models\OfficeTask;
use App\Models\SlackLink;
use App\Services\Slack\SlackSubmission;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../SlackFixtures.php';

beforeEach(function (): void {
    slackIntakeFixture();
    slackIntakeFake();
});

function slackCodeDm(string $code, string $sender = 'UTEST'): array
{
    $event = slackIntakeEvent(['text' => $code, 'user' => $sender], ['event_id' => 'Ev'.Str::random(12)]);
    unset($event['event']['files'],$event['event']['subtype']);

    return $event;
}

test('T69: 本人DMのコードは1回だけ有効で、再発行前の値や別人による再利用を拒む', function (): void {
    $this->link->delete();
    $url = route('company.slack.issue', $this->company);
    $this->actingAs($this->user)->post($url)->assertSessionHas('slack_code');
    $old = Crypt::decryptString(session('slack_code'));
    $this->post($url)->assertSessionHas('slack_code');
    $code = Crypt::decryptString(session('slack_code'));
    auth()->logout();
    slackIntakePost(slackCodeDm($old))->assertOk();
    expect(SlackLink::query()->sole()->slack_user_id)->toBeNull();
    slackIntakePost(slackCodeDm($code))->assertOk();
    $link = SlackLink::query()->sole();
    expect($link->slack_user_id)->toBe('UTEST')->and($link->code_digest)->toBeNull()->and($link->expires_at)->toBeNull();
    slackIntakePost(slackCodeDm($code, 'UOTHER'))->assertOk();
    expect(SlackLink::query()->sole()->slack_user_id)->toBe('UTEST')
        ->and($this->company->auditLogs()->get()->toJson())->not->toContain($code)
        ->and(DB::table('slack_receipts')->get()->toJson())->not->toContain($code);
    slackIntakePost(slackIntakeEvent())->assertOk();
    $this->assertDatabaseHas('source_records', ['company_id' => $this->company->id, 'submitted_by' => $this->user->id]);
});

test('T69: コード発行後の失効・権限変更・期限切れ・紐付け済みのSlackは連携できない', function (string $state): void {
    $this->link->delete();
    $this->actingAs($this->user)->post(route('company.slack.issue', $this->company));
    $code = Crypt::decryptString(session('slack_code'));
    $pending = SlackLink::query()->sole();
    auth()->logout();
    if ($state === 'expired') {
        $this->travel(6)->minutes();
    } elseif ($state === 'viewer') {
        $this->membership->forceFill(['role' => Role::Viewer])->save();
    } elseif ($state === 'disabled') {
        $this->membership->forceFill(['disabled_at' => now()])->save();
    } else {
        ['membership' => $other] = createCompanyWithMember(company: $this->company);
        (new SlackLink)->forceFill(['membership_id' => $other->id, 'connection_id' => $this->connection->id, 'slack_user_id' => 'UTEST'])->save();
    }
    slackIntakePost(slackCodeDm($code))->assertOk();
    expect($pending->fresh()->slack_user_id)->toBeNull();
})->with(['expired', 'viewer', 'disabled', 'taken']);

test('T69: 処理待ち中の本人解除・失効・接続停止・会社違いを取り込み直前にも拒否する', function (string $state): void {
    Queue::fake();
    slackIntakePost(slackIntakeEvent())->assertOk();
    Queue::assertPushed(ImportSlackFile::class, 1);
    $job = Queue::pushed(ImportSlackFile::class)->sole();
    match ($state) {
        'unlink' => $this->link->delete(),
        'sender' => $this->link->forceFill(['slack_user_id' => 'UOTHER'])->save(),
        'disabled' => $this->membership->forceFill(['disabled_at' => now()])->save(),
        'viewer' => $this->membership->forceFill(['role' => Role::Viewer])->save(),
        'email' => $this->user->forceFill(['email_verified_at' => null])->save(),
        'security' => $this->user->forceFill(['security_answer_hash' => null])->save(),
        'stop' => $this->connection->delete(),
        'foreign' => config(['repair.company_candidates' => []]),
        'other-app' => config(['slack.app_digest' => hash('sha256', 'AOTHER')]),
    };
    app()->call([$job, 'handle']);
    Http::assertNothingSent();
    $this->assertDatabaseCount('source_records', 0);
    $this->assertDatabaseCount('office_tasks', 0);
    Queue::assertNotPushed(ProcessEvidenceWithAi::class);
})->with(['unlink', 'sender', 'disabled', 'viewer', 'email', 'security', 'stop', 'foreign', 'other-app']);

test('T69: 取得中の権限失効も保存前に検出し、添付・カードを作らない', function (): void {
    Queue::fake();
    Http::globalRequestMiddleware(function ($request) {
        $this->membership->forceFill(['disabled_at' => now()])->save();

        return $request;
    });
    app(SlackSubmission::class)->receive($this->connection->id, $this->link->id, 'UTEST', 'DTEST', 'FTEST');
    expect($this->membership->fresh()->disabled_at)->not->toBeNull();
    $this->assertDatabaseCount('source_records', 0);
    $this->assertDatabaseCount('office_tasks', 0);
    Queue::assertNotPushed(ProcessEvidenceWithAi::class);
});

test('T69: 経理カードの保存失敗で原資料・証憑・ファイル・AIジョブを残さない', function (): void {
    config(['queue.default' => 'database']);
    OfficeTask::creating(function (): never {
        throw new RuntimeException('試験用の中断');
    });
    expect(fn () => app(SlackSubmission::class)->receive($this->connection->id, $this->link->id, 'UTEST', 'DTEST', 'FTEST'))
        ->toThrow(RuntimeException::class, '試験用の中断');
    foreach (['evidences', 'source_records', 'office_tasks', 'jobs'] as $table) {
        $this->assertDatabaseCount($table, 0);
    }
    expect(Storage::disk('evidence')->allFiles())->toBe([]);
});

test('T69: 本番相当のDBキューで再配信は1回だけ処理して添付やDM本文・鍵を平文で残さない', function (): void {
    config(['queue.default' => 'database']);
    $event = slackIntakeEvent(['text' => 'PRIVATE_COMMENT_TO_IGNORE', 'files' => [['id' => 'FTEST'], ['id' => 'FTEST']]]);
    slackIntakePost($event)->assertOk();
    slackIntakePost($event)->assertOk();
    Http::assertNothingSent();
    $payload = DB::table('jobs')->sole()->payload;
    expect($payload)->not->toContain('PRIVATE_COMMENT_TO_IGNORE', 'FTEST', 'UTEST', $this->connection->bot_token, $this->connection->signing_secret);
    $this->artisan('queue:work', ['--once' => true, '--tries' => 1])->assertExitCode(0);
    $this->assertDatabaseCount('source_records', 1);
    $this->assertDatabaseCount('office_tasks', 1);
    $pending = DB::table('jobs')->pluck('payload')->map(fn ($s) => json_decode($s, true)['displayName'])->all();
    expect($pending)->toHaveCount(2)->toContain(ProcessEvidenceWithAi::class, ReplyToSlack::class);
});

test('T69: 連携前に投稿したDMが遅配されても現在の連携へ引き継がない', function (): void {
    $this->connection->forceFill(['created_at' => now()->subHour()])->save();
    slackIntakePost(slackIntakeEvent(['ts' => now()->subMinutes(4)->timestamp.'.123456']))->assertOk();
    $this->assertDatabaseCount('source_records', 0);
    $this->assertDatabaseCount('office_tasks', 0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'files.info'));
});

test('T69: 会社照合先が入れ替わっても許可した会社以外では接続・提出できない', function (): void {
    config(['slack.company_digest' => hash('sha256', (string) Str::uuid())]);
    $this->actingAs($this->user)->get(route('company.slack', $this->company))->assertNotFound();
    slackIntakePost(slackIntakeEvent())->assertUnauthorized();
    $this->assertDatabaseCount('source_records', 0);
    Http::assertNothingSent();
});

test('T69: コード発行直後に別の社員に切り替わっても本人のコードを表示しない', function (): void {
    ['user' => $other] = createCompanyWithMember(company: $this->company);
    $this->link->delete();
    $this->actingAs($this->user)->post(route('company.slack.issue', $this->company))->assertSessionHas('slack_code');
    $plain = Crypt::decryptString(session('slack_code'));
    $this->actingAs($other)->get(route('company.slack', $this->company))->assertOk()->assertDontSee($plain)->assertDontSee('data-test="slack-code"', false);
});
