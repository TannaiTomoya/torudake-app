<?php

use App\Enums\Role;
use App\Models\Membership;
use App\Models\SlackConnection;
use App\Models\SlackLink;
use App\Services\OfficeTasks;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Drawer\Utils;
use Livewire\Livewire;

beforeEach(function (): void {
    ['company' => $this->company, 'user' => $this->owner, 'membership' => $this->member] = createCompanyWithMember();
    config([
        'slack.company_digest' => hash('sha256', $this->company->id),
        'slack.app_digest' => hash('sha256', 'AEXAMPLE'),
        'slack.team_digest' => hash('sha256', 'TTEST'),
        'repair.company_candidates' => [hash('sha256', $this->company->id), hash('sha256', (string) Str::uuid())],
    ]);
    DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => 1, 'company_id' => $this->company->id]);
    $this->credentials = [
        'app_id' => 'AEXAMPLE',
        'signing_secret' => bin2hex(random_bytes(16)),
        'bot_token' => 'xoxb-'.bin2hex(random_bytes(20)),
    ];
    $this->team = 'TTEST';
    Http::preventStrayRequests();
    Http::fake(['https://slack.com/api/auth.test' => fn () => Http::response([
        'ok' => true, 'team_id' => $this->team, 'bot_id' => 'BTEST', 'user_id' => 'UBOT',
    ], 200, ['x-oauth-scopes' => 'chat:write,files:read,im:history'])]);
});

/** 設定の事前状態だけを用意し、試験対象の操作とは独立させる。 */
function slackSettingsConnection(): SlackConnection
{
    $connection = new SlackConnection;
    $connection->forceFill([
        ...test()->credentials, 'company_id' => test()->company->id, 'team_id' => 'TTEST', 'bot_user_id' => 'UBOT',
    ])->save();

    return $connection;
}

function slackSettingsLink(SlackConnection $connection, Membership $membership, string $sender = 'UOWNER'): SlackLink
{
    $link = new SlackLink;
    $link->forceFill([
        'connection_id' => $connection->id, 'membership_id' => $membership->id, 'slack_user_id' => $sender,
    ])->save();

    return $link;
}

function refreshSlackPage(TestResponse $page): TestResponse
{
    $snapshot = Utils::extractAttributeDataFromHtml($page->getContent(), 'wire:snapshot');
    app('livewire')->flushState();

    return test()->postJson(app('livewire')->getUpdateUri(), ['components' => [[
        'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR),
        'updates' => [],
        'calls' => [['path' => '', 'method' => '$refresh', 'params' => []]],
    ]]], ['X-Livewire' => 'true', 'Accept' => 'text/html']);
}

test('T69: 再認証した社長だけが接続を登録・差し替え・停止でき、秘密は暗号化して再表示しない', function (): void {
    $page = route('company.slack', $this->company);
    $setup = route('company.slack.setup', $this->company);
    $save = route('company.slack.configure', $this->company);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->get($page)->assertOk()->assertSee(['会社のSlack接続設定', '会社のSlack接続を準備中です'])
        ->assertDontSee('連携コードを発行');
    $this->get($setup)->assertOk()->assertSee(['Slackで専用アプリを作成', 'Signing Secret', 'Bot User OAuth Token']);
    $this->post($save, $this->credentials)->assertRedirect($setup);
    Http::assertSentCount(1);

    $first = SlackConnection::query()->sole();
    expect($first->company_id)->toBe($this->company->id)->and($first->team_id)->toBe('TTEST')
        ->and($first->app_id)->toBe('AEXAMPLE')->and($first->bot_user_id)->toBe('UBOT');
    foreach (['signing_secret', 'bot_token'] as $key) {
        $value = $this->credentials[$key];
        expect($first->getRawOriginal($key))->not->toContain($value)
            ->and($first->{$key})->toBe($value)->and($first->toArray())->not->toHaveKey($key);
        $this->get($page)->assertOk()->assertDontSee($value);
        $this->get($setup)->assertOk()->assertSee('接続情報を登録済み')->assertDontSee($value);
        expect($this->company->auditLogs()->get()->toJson())->not->toContain($value);
    }

    slackSettingsLink($first, $this->member);
    $changed = [...$this->credentials, 'signing_secret' => bin2hex(random_bytes(16))];
    $this->post($save, $changed)->assertRedirect($setup);
    $second = SlackConnection::query()->sole();
    expect($second->id)->not->toBe($first->id)->and($second->signing_secret)->toBe($changed['signing_secret']);
    $this->assertDatabaseCount('slack_links', 0);
    slackSettingsLink($second, $this->member);
    $this->post(route('company.slack.stop', $this->company))->assertRedirect($setup);
    $this->assertDatabaseCount('slack_connections', 0);
    $this->assertDatabaseCount('slack_links', 0);
});

test('T69: 別ワークスペースや不正な入力は既存の接続と連携を変更せず、秘密を再表示しない', function (string $field): void {
    $connection = slackSettingsConnection();
    $link = slackSettingsLink($connection, $this->member);
    $original = $connection->fresh()->getRawOriginal();
    $data = $this->credentials;
    if ($field === 'team') {
        $this->team = 'TOTHER';
        $data['team_id'] = 'TTEST';
    } else {
        $data[$field] = 'invalid';
    }
    $setup = route('company.slack.setup', $this->company);
    $this->actingAs($this->owner)->withSession(['auth.password_confirmed_at' => now()->timestamp])
        ->post(route('company.slack.configure', $this->company), $data)
        ->assertRedirect($setup)->assertSessionMissingInput('bot_token')->assertSessionMissingInput('signing_secret');
    $this->get($setup)->assertOk()->assertDontSee([$this->credentials['signing_secret'], $this->credentials['bot_token']]);
    expect(SlackConnection::query()->sole()->getRawOriginal())->toBe($original)
        ->and(SlackLink::query()->sole()->id)->toBe($link->id);
})->with(['team', 'app_id', 'signing_secret', 'bot_token']);

test('T69: 社長でもパスワードの再確認前や期限切れに会社のSlack設定は操作できない', function (): void {
    $connection = slackSettingsConnection();
    $link = slackSettingsLink($connection, $this->member);
    $setup = route('company.slack.setup', $this->company);
    $destination = route('password.confirm');
    $this->actingAs($this->owner)->get($setup)->assertRedirect($destination);
    $open = $this->withSession(['auth.password_confirmed_at' => now()->timestamp])->get($setup)->assertOk();
    session(['auth.password_confirmed_at' => 0]);
    refreshSlackPage($open)->assertRedirect($destination);
    $this->post(route('company.slack.configure', $this->company), $this->credentials)->assertRedirect($destination);
    $this->post(route('company.slack.stop', $this->company))->assertRedirect($destination);
    Http::assertNothingSent();
    expect(SlackConnection::query()->sole()->id)->toBe($connection->id)->and(SlackLink::query()->sole()->id)->toBe($link->id);
});

test('T69: 社長以外は会社の設定を直接要求しても参照・差し替え・停止できない', function (Role $role, bool $submitOnly): void {
    $connection = slackSettingsConnection();
    $link = slackSettingsLink($connection, $this->member);
    ['user' => $user] = createCompanyWithMember($role, $submitOnly, company: $this->company);
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $this->get(route('company.slack.setup', $this->company))->assertForbidden();
    $this->post(route('company.slack.configure', $this->company), $this->credentials)->assertForbidden();
    $this->post(route('company.slack.stop', $this->company))->assertForbidden();
    Http::assertNothingSent();
    expect(SlackConnection::query()->sole()->id)->toBe($connection->id)->and(SlackLink::query()->sole()->id)->toBe($link->id);
})->with([
    [Role::Admin, false], [Role::Approver, false], [Role::Editor, false], [Role::Viewer, false], [Role::Owner, true],
]);

test('T69: 提出できる本人だけが連携コードを発行し、本人の連携だけを解除できる', function (Role $role, bool $submitOnly): void {
    $connection = slackSettingsConnection();
    $other = slackSettingsLink($connection, $this->member);
    ['user' => $user, 'membership' => $membership] = createCompanyWithMember($role, $submitOnly, company: $this->company);
    $page = route('company.slack', $this->company);
    $issue = route('company.slack.issue', $this->company);
    $this->actingAs($user)->get(route('company.submit', $this->company))->assertOk()->assertSee('data-test="submit-slack"', false);
    $response = $this->get($page)->assertOk()->assertSee('連携コードを発行')->assertDontSee(['連携済み', 'UOWNER', $other->id]);
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    if ($role !== Role::Owner || $submitOnly) {
        $response->assertDontSee('会社のSlack接続設定');
    }
    $forged = ['membership_id' => $this->member->id, 'user_id' => $this->owner->id, 'slack_user_id' => 'UOWNER', 'id' => $other->id];
    $response = $this->post($issue, $forged)->assertRedirect($page)->assertSessionHas('slack_code');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    $code = Crypt::decryptString(session('slack_code'));
    expect(session('slack_code'))->not->toContain($code);
    $pending = SlackLink::query()->where('membership_id', $membership->id)->sole();
    expect($code)->toBeString()->not->toBeEmpty()
        ->and($pending->slack_user_id)->toBeNull()
        ->and($pending->code_digest)->not->toBeNull()->not->toBe($code)
        ->and($pending->expires_at->isFuture())->toBeTrue()
        ->and($pending->expires_at->lte(now()->addMinutes(5)))->toBeTrue();
    $this->get($page)->assertOk()->assertSee($code)->assertSee('data-test="slack-dm"', false);
    $this->get($page)->assertOk()->assertDontSee($code);
    $this->post($issue)->assertRedirect($page)->assertSessionHas('slack_code');
    expect(Crypt::decryptString(session('slack_code')))->not->toBe($code);
    $issued = SlackLink::query()->where('membership_id', $membership->id)->sole();
    expect($issued->code_digest)->not->toBe($pending->code_digest);
    $issued->forceFill(['slack_user_id' => 'UME', 'code_digest' => null, 'expires_at' => null])->save();

    $this->get($page)->assertOk()->assertSee('連携済み')->assertDontSee(['連携コードを発行', 'UOWNER', 'UME']);
    $this->post($issue)->assertRedirect($page)->assertSessionMissing('slack_code');
    expect($issued->refresh()->slack_user_id)->toBe('UME');
    $this->post(route('company.slack.unlink', $this->company), $forged)->assertRedirect($page);
    expect(SlackLink::query()->sole()->id)->toBe($other->id)->and($other->refresh()->slack_user_id)->toBe('UOWNER');
})->with([
    [Role::Owner, false], [Role::Admin, false], [Role::Approver, false], [Role::Editor, false], [Role::Editor, true],
]);

test('T69: 権限が失われた後も連携の全入口で拒否し、データを残す', function (string $state, int|string $expected): void {
    $connection = slackSettingsConnection();
    $link = slackSettingsLink($connection, $this->member);
    $target = $this->company;
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    if ($state !== 'guest') {
        $this->actingAs($this->owner);
    }
    if ($state === 'other') {
        ['user' => $outsider] = createCompanyWithMember();
        $this->actingAs($outsider);
    } elseif ($state === 'not-target') {
        ['company' => $target, 'user' => $otherOwner] = createCompanyWithMember();
        $this->actingAs($otherOwner)->get(route('company.submit', $target))->assertOk()->assertDontSee('Slackで送る');
    } elseif ($state === 'disabled') {
        $this->member->forceFill(['disabled_at' => now()])->save();
    } elseif ($state === 'viewer') {
        $this->member->forceFill(['role' => Role::Viewer])->save();
    } elseif ($state === 'email' || $state === 'answer') {
        $this->owner->forceFill([($state === 'email' ? 'email_verified_at' : 'security_answer_hash') => null])->save();
        $this->actingAs($this->owner->fresh());
    }

    foreach (['company.slack', 'company.slack.setup', 'company.slack.configure', 'company.slack.stop', 'company.slack.issue', 'company.slack.unlink'] as $name) {
        $response = in_array($name, ['company.slack', 'company.slack.setup'], true)
            ? $this->get(route($name, $target))
            : $this->post(route($name, $target), $name === 'company.slack.configure' ? $this->credentials : []);
        is_int($expected) ? $response->assertStatus($expected) : $response->assertRedirect(route($expected));
        $response->assertSessionMissing('slack_code');
    }
    Http::assertNothingSent();
    expect(SlackConnection::query()->sole()->id)->toBe($connection->id)
        ->and(SlackLink::query()->sole()->id)->toBe($link->id)->and($link->refresh()->slack_user_id)->toBe('UOWNER');
})->with([
    ['guest', 'login'], ['other', 404], ['not-target', 404], ['disabled', 404],
    ['viewer', 403], ['email', 'verification.notice'], ['answer', 'security-answer.setup'],
]);

test('T69: 開いた後に別の社員に切り替えた連携画面の更新でも再認可する', function (string $view, bool $outside): void {
    ['user' => $other] = createCompanyWithMember(Role::Viewer, company: $outside ? null : $this->company);
    $this->withSession(['auth.password_confirmed_at' => now()->timestamp]);
    $page = Livewire::actingAs($this->owner)->test('pages::company.'.$view, ['company' => $this->company])->assertOk();
    $this->actingAs($other);
    $page->call('$refresh')->assertStatus($outside ? 404 : 403);
})->with([['slack', false], ['slack', true], ['slack-setup', false], ['slack-setup', true]]);

test('T69: 経理のカードだけが自社の原資料を開けて、社内にはリンクも原資料IDも出さない', function (): void {
    Storage::fake('evidence');
    $company = $this->company;
    ['user' => $editor] = createCompanyWithMember(Role::Editor, company: $company);
    ['user' => $admin] = createCompanyWithMember(Role::Admin, company: $company);
    ['company' => $elsewhere, 'user' => $outsider] = createCompanyWithMember();
    $local = sendReceipt($company, $editor);
    $foreign = sendReceipt($elsewhere, $outsider);
    $this->actingAs($this->owner);
    $service = app(OfficeTasks::class);
    foreach ([$local, $foreign] as $source) {
        $task = $service->create($company, 'accounting', ['kind' => 'document', 'title' => '帳票の確認']);
        $task->slack_source_id = $source->id;
        $task->save();
    }
    $accounting = route('company.tasks', [$company, 'accounting']);
    $office = route('company.tasks', [$company, 'office']);
    $url = route('company.sources.show', [$company, $local]);
    foreach ([$this->owner, $editor] as $allowed) {
        $this->actingAs($allowed)->get($accounting)->assertOk()->assertSee(['原資料と仕訳を開く', $url])->assertDontSee($foreign->id);
        $this->get($url)->assertOk();
        $this->get($office)->assertOk()->assertDontSee([$local->id, $foreign->id, '原資料と仕訳を開く']);
    }
    $this->actingAs($admin)->get($accounting)->assertForbidden();
    $this->get($office)->assertOk()->assertDontSee([$local->id, $foreign->id, '原資料と仕訳を開く']);
    $this->actingAs($outsider)->get($url)->assertNotFound();
});
