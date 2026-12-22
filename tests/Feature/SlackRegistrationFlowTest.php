<?php

use App\Enums\AiStatus;
use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Models\OfficeTask;
use App\Models\SourceRecord;
use Database\Factories\UserFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require_once __DIR__.'/../SlackFixtures.php';

test('T69: 社長の再認証と初回接続から経理本人のDM提出まで通し、再配信でも下書きと未着手カードは各1件', function (): void {
    Storage::fake('evidence');
    Http::preventStrayRequests();
    Http::fake(['https://slack.com/api/auth.test' => Http::response([
        'ok' => true, 'team_id' => 'TTEST', 'bot_id' => 'BTEST', 'user_id' => 'UBOT',
    ], 200, ['x-oauth-scopes' => 'im:history, files:read, chat:write'])]);
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $editor, 'membership' => $member] = createCompanyWithMember(Role::Editor, company: $company);
    config([
        'slack.company_digest' => hash('sha256', $company->id),
        'slack.app_digest' => hash('sha256', 'AEXAMPLE'),
        'slack.team_digest' => hash('sha256', 'TTEST'),
        'repair.company_candidates' => [hash('sha256', $company->id), hash('sha256', (string) Str::uuid())],
    ]);
    DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => 1, 'company_id' => $company->id]);
    $secret = bin2hex(random_bytes(16));
    $credentials = ['app_id' => 'AEXAMPLE', 'signing_secret' => $secret, 'bot_token' => 'xoxb-'.bin2hex(random_bytes(20))];
    $challenge = ['type' => 'url_verification', 'challenge' => 'test-registration'];
    $page = route('company.slack', $company);
    $setup = route('company.slack.setup', $company);
    $save = route('company.slack.configure', $company);

    slackIntakePost($challenge, signingKey: $secret)->assertUnauthorized()->assertDontSee($challenge['challenge']);
    $this->actingAs($editor)->post($save, $credentials)->assertForbidden();
    $this->assertDatabaseCount('slack_connections', 0);
    Http::assertNothingSent();

    // 確認時刻をセッションに直接与えず、実際のFortifyの再確認と戻り先を通す。
    $this->actingAs($owner)->get($page)->assertOk()->assertDontSee('連携コードを発行');
    $this->get($setup)->assertRedirect(route('password.confirm'))->assertSessionHas('url.intended', $setup);
    $this->get(route('password.confirm'))->assertOk();
    $this->post(route('password.confirm.store'), ['password' => UserFactory::DEV_PASSWORD])
        ->assertRedirect($setup)->assertSessionHas('auth.password_confirmed_at');
    $this->get($setup)->assertOk()->assertSee('Signing Secret');
    $this->post($save, $credentials)->assertRedirect($setup);
    Http::assertSentCount(1);
    $this->assertDatabaseCount('slack_connections', 1);
    $this->get($setup)->assertOk()->assertSee('接続情報を登録済み');
    $this->get($page)->assertOk()->assertSee('連携コードを発行');
    $this->actingAs($editor)->get($page)->assertOk()->assertSee('連携コードを発行')->assertDontSee('会社のSlack接続設定');
    slackIntakePost($challenge, signingKey: $secret)->assertOk()->assertContent($challenge['challenge']);

    $this->post(route('company.slack.issue', $company))->assertRedirect($page)->assertSessionHas('slack_code');
    $code = Crypt::decryptString(session('slack_code'));
    $this->get($page)->assertOk()->assertSee($code);
    auth()->logout();
    slackIntakeFake();
    $this->bytes = "%PDF-1.4\n% TEST ONLY\n1 0 obj\n<<>>\nendobj\n%%EOF\n";
    $pair = slackIntakeEvent(['text' => $code], ['event_id' => 'EvPAIR']);
    unset($pair['event']['files'], $pair['event']['subtype']);
    slackIntakePost($pair, signingKey: $secret)->assertOk();
    $this->assertDatabaseHas('slack_links', ['membership_id' => $member->id, 'slack_user_id' => 'UTEST', 'code_digest' => null]);

    $other = slackIntakeEvent(['user' => 'UOTHER', 'channel' => 'DOTHER'], ['event_id' => 'EvOTHER']);
    slackIntakePost($other, signingKey: $secret)->assertOk();
    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'files.info'));
    $this->assertDatabaseCount('source_records', 0);
    $this->assertDatabaseCount('office_tasks', 0);

    $pdf = slackIntakeEvent(['files' => [['id' => 'FTEST', 'user' => 'UTEST', 'name' => 'TEST.pdf']]], ['event_id' => 'EvPDF']);
    slackIntakePost($pdf, signingKey: $secret)->assertOk();
    $source = SourceRecord::query()->sole();
    $draft = $source->journalEntry()->sole();
    $task = OfficeTask::withTrashed()->sole();
    expect($source->company_id)->toBe($company->id)
        ->and($source->submitted_by)->toBe($editor->id)
        ->and($source->evidence->mime)->toBe('application/pdf')
        ->and($source->ai_status)->toBe(AiStatus::Done)
        ->and($draft->status)->toBe(EntryStatus::Draft)
        ->and($draft->confirmed_by)->toBeNull()
        ->and($task->company_id)->toBe($company->id)
        ->and($task->slack_source_id)->toBe($source->id)
        ->and($task->board)->toBe('accounting')
        ->and($task->kind)->toBe('document')
        ->and($task->status)->toBe('todo')
        ->and($task->deleted_at)->toBeNull();
    Http::assertSent(fn (Request $request) => $request->url() === 'https://slack.com/api/chat.postMessage'
        && $request['channel'] === 'DTEST' && str_contains($request['text'], '帳票を1件受け付けました'));

    $sent = Http::recorded()->count();
    slackIntakePost($pdf, signingKey: $secret)->assertOk();
    Http::assertSentCount($sent);
    foreach (['source_records', 'evidences', 'journal_entries', 'office_tasks'] as $table) {
        $this->assertDatabaseCount($table, 1);
    }
    $this->actingAs($editor)->get(route('company.tasks', [$company, 'accounting']))
        ->assertOk()->assertSee([$task->title, route('company.sources.show', [$company, $source])]);
});
