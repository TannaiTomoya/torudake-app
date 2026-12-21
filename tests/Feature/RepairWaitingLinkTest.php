<?php

use App\Enums\Role;
use App\Models\Company;
use App\Models\OfficeTask;
use App\Models\User;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function (): void {
    $this->target = Company::factory()->create();
    config(['repair.company_candidates' => [
        hash('sha256', $this->target->id), hash('sha256', (string) Str::uuid()),
    ]]);
    DB::table('repair_targets')->insert(['id' => 1, 'candidate_number' => 1, 'company_id' => $this->target->id]);
    $this->waiting = route('company.tasks', [$this->target, 'office', 'repairs' => 'waiting']);
});

test('T68: 通知はログインと秘密の質問を経て社内の未着手だけを開く。転送先や他社は指定できない', function (Role $role): void {
    ['company' => $other, 'user' => $user] = createCompanyWithMember($role);
    ['membership' => $second] = createCompanyWithMember($role, company: $this->target);
    $second->forceFill(['user_id' => $user->id])->save();
    foreach (['受付中の修理' => 'todo', '完了した修理' => 'done'] as $title => $status) {
        $task = new OfficeTask;
        $task->forceFill([
            'title' => $title, 'board' => 'office', 'kind' => 'website',
            'repair_event_id' => (string) Str::uuid(), 'status' => $status,
        ]);
        $this->target->officeTasks()->save($task);
    }

    $this->withSession([User::CURRENT_COMPANY_SESSION_KEY => $other->id, 'url.intended' => 'https://example.invalid/'])
        ->get('/repairs/waiting?company='.$other->id.'&board=accounting&next=https://example.invalid/')
        ->assertRedirect(route('login'))->assertDontSee($this->target->id);
    $this->post(route('login.store'), ['email' => $user->email, 'password' => UserFactory::DEV_PASSWORD])
        ->assertRedirect(route('security-question.show'));
    $this->assertGuest();
    $this->post(route('security-question.store'), ['answer' => UserFactory::DEV_SECURITY_ANSWER])
        ->assertRedirect(route('dashboard'))->assertSessionMissing('url.intended');
    $this->get(route('dashboard'))->assertRedirect($this->waiting);
    $this->get($this->waiting)->assertOk()
        ->assertSee(['修理の受付待ち 1件', '未着手の修理相談・新着順', '受付中の修理', '元のボードに戻る'])
        ->assertDontSee('完了した修理');
    $this->get(route('dashboard'))->assertRedirect(route('company.home', $this->target));
    $this->get(route('company.tasks', [$this->target, 'office']))->assertSee('完了した修理')->assertDontSee('元のボードに戻る');
})->with([Role::Owner, Role::Admin, Role::Editor]);

test('T68: ログイン済みは再ログイン不要。0件でも受付待ちが開き経理画面には適用しない', function (): void {
    ['user' => $user] = createCompanyWithMember(company: $this->target);

    $this->actingAs($user)->get('/repairs/waiting')->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertRedirect($this->waiting);
    $this->get($this->waiting)->assertOk()->assertSee('受付待ちの修理相談はありません');
    $this->get(route('company.tasks', [$this->target, 'accounting', 'repairs' => 'waiting']))
        ->assertOk()->assertDontSee('修理の受付待ち')->assertDontSee('元のボードに戻る');
});

test('T68: 閲覧・承認・送るだけに通知からの会社URLを返さず直接開いても403', function (Role $role, bool $submitOnly): void {
    ['user' => $user] = createCompanyWithMember($role, $submitOnly, company: $this->target);
    $this->actingAs($user)->get('/repairs/waiting')->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertForbidden()->assertDontSee($this->target->id);
    $this->get($this->waiting)->assertForbidden();
    $this->get(route('dashboard'))->assertRedirect(route($submitOnly ? 'company.submit' : 'company.home', $this->target));
})->with([[Role::Viewer, false], [Role::Approver, false], [Role::Editor, true]]);

test('T68: 他社と通知を開いた後の所属失効は404。会社IDを開示しない', function (bool $disabled): void {
    ['user' => $user, 'membership' => $membership] = createCompanyWithMember(company: $disabled ? $this->target : null);
    $this->actingAs($user)->get('/repairs/waiting')->assertRedirect(route('dashboard'));
    if ($disabled) {
        $membership->forceFill(['disabled_at' => now()])->save();
    }
    $this->get(route('dashboard'))->assertNotFound()->assertDontSee($this->target->id);
    $this->get($this->waiting)->assertNotFound();
})->with([false, true]);

test('T68: 通知で振り分けた後に役割を失えば受付待ちを開けない', function (): void {
    ['user' => $user, 'membership' => $membership] = createCompanyWithMember(company: $this->target);
    $this->actingAs($user)->get('/repairs/waiting');
    $this->get(route('dashboard'))->assertRedirect($this->waiting);
    $membership->forceFill(['role' => Role::Viewer])->save();
    $this->get($this->waiting)->assertForbidden();
});

test('T68: 登録先の不一致やデモへの変更では別の所属に転送せず503', function (bool $demo): void {
    ['user' => $user] = createCompanyWithMember();
    if ($demo) {
        $this->target->forceFill(['is_demo' => true])->save();
    } else {
        config(['repair.company_candidates' => []]);
    }
    $this->actingAs($user)->get('/repairs/waiting')->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertStatus(503)->assertDontSee($this->target->id);
})->with([false, true]);

test('T68: メール確認と初回の秘密の質問がそろうまで通知の遷移を保留する', function (): void {
    ['user' => $user] = createCompanyWithMember(withSecurityAnswer: false, company: $this->target);
    $user->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($user)->get('/repairs/waiting');
    $this->get(route('dashboard'))->assertRedirect(route('verification.notice'));
    $user->forceFill(['email_verified_at' => now()])->save();
    $this->get(route('dashboard'))->assertRedirect(route('security-answer.setup'));
    Livewire::test('pages::setup.security-answer')->set('answer', 'かくう')->call('save')
        ->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertRedirect($this->waiting);
});

test('T68: 15分を過ぎた通知は残さず、通常の入り口に戻る', function (): void {
    ['user' => $user] = createCompanyWithMember(company: $this->target);
    $this->actingAs($user)->get('/repairs/waiting');
    $this->travel(15)->minutes();
    $this->get(route('dashboard'))->assertRedirect(route('company.home', $this->target));
});

test('T68: セッションの24時間期限切れに開いた通知も再認証後だけ有効', function (): void {
    ['user' => $user] = createCompanyWithMember(company: $this->target);
    $this->actingAs($user)->withSession(['auth.login_at' => now()->subDay()->timestamp])
        ->get('/repairs/waiting')->assertRedirect(route('login'));
    $this->assertGuest();
    $this->post(route('login.store'), ['email' => $user->email, 'password' => UserFactory::DEV_PASSWORD])
        ->assertRedirect(route('security-question.show'));
    $this->post(route('security-question.store'), ['answer' => UserFactory::DEV_SECURITY_ANSWER])
        ->assertRedirect(route('dashboard'));
    $this->get(route('dashboard'))->assertRedirect($this->waiting);
});
