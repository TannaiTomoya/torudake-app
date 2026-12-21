<?php

use App\Enums\Role;
use App\Services\OfficeTasks;
use App\Support\OfficeLinks;
use Illuminate\Support\Facades\Route;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

test('T64: 本番更新中に旧ルートが残っている間もホームを開ける', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Editor);
    $routes = Route::getRoutes();
    $board = $routes->getByName('company.tasks');
    $action = $board->getAction();
    unset($action['as']);
    $board->setAction($action);
    $routes->refreshNameLookups();
    expect(Route::has('company.tasks'))->toBeFalse();

    $this->actingAs($user)->get(route('company.home', $company))
        ->assertOk()->assertSee('補助簿一覧')->assertDontSee('タスクボード');
});

test('T64: 会社のボードの入口は本人の役割ごとに分ける', function (Role $role, bool $only, int $office, int $finance): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember($role, $only);
    $this->actingAs($user);
    $officeUrl = route('company.tasks', [$company, 'office']);
    $accountingUrl = route('company.tasks', [$company, 'accounting']);
    $response = $this->get($officeUrl)->assertStatus($office);
    $this->get($accountingUrl)->assertStatus($finance);
    if (! $only) {
        $home = $this->get(route('company.home', $company))->assertOk();
        $office === 200 ? $home->assertSee($officeUrl) : $home->assertDontSee($officeUrl);
        $finance === 200 ? $home->assertSee($accountingUrl) : $home->assertDontSee($accountingUrl);
    }
    if ($office === 200 && $finance === 403) {
        $response->assertDontSee([$accountingUrl, '経理専用', '封筒']);
    }
})->with([
    [Role::Owner, false, 200, 200], [Role::Admin, false, 200, 403],
    [Role::Viewer, false, 403, 403], [Role::Approver, false, 403, 403],
    [Role::Editor, false, 200, 200], [Role::Editor, true, 403, 403],
]);

test('T64: 他社・所属を外れた人・未認証・初期設定前はカードを取得できない', function (): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember();
    ['user' => $outsider] = createCompanyWithMember();
    ['user' => $unset] = createCompanyWithMember(withSecurityAnswer: false, company: $company);
    $membership->forceFill(['disabled_at' => now()])->save();
    foreach (['office', 'accounting'] as $board) {
        $url = route('company.tasks', [$company, $board]);
        $this->actingAsGuest()->get($url)->assertRedirect(route('login'));
        $this->actingAs($outsider)->get($url)->assertNotFound();
        $this->actingAs($user)->get($url)->assertNotFound();
        $this->actingAs($unset)->get($url)->assertRedirect(route('security-answer.setup'));
    }
    $unset->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($unset)->get(route('company.tasks', [$company, 'office']))->assertRedirect(route('verification.notice'));
});

test('T64: 封筒を登録・検索・編集し、完了して削除しても帳簿は変わらない', function (): void {
    ['company' => $company, 'user' => $editor] = createCompanyWithMember(Role::Editor);
    $page = Livewire::actingAs($editor)->test('pages::company.tasks', ['company' => $company, 'board' => 'accounting'])
        ->call('compose', 'envelope')->assertSet('assignee', '経理')
        ->set('title', '納品書の原本を保管')->set('due_date', today()->toDateString())
        ->set('notes', '青い棚')->call('save')->assertHasNoErrors()
        ->assertSee('納品書の原本を保管')->set('search', '別の書類')->assertDontSee('納品書の原本を保管')
        ->set('search', '青い棚')->assertSee('納品書の原本を保管')->set('search', '');
    $task = $company->officeTasks()->sole();
    $page->call('edit', $task->id)->assertSet('notes', '青い棚')
        ->set('assignee', '担当B')->call('save')->assertSee('担当B')->set('urgent', true)->assertSee('納品書の原本を保管')
        ->call('move', $task->id, 2, 'done')->assertDontSee('納品書の原本を保管')
        ->set('urgent', false)->assertSee('納品書の原本を保管')
        ->call('edit', $task->id)->call('remove')->assertHasNoErrors()->assertDontSee('納品書の原本を保管');
    $this->assertSoftDeleted($task);
    expect($company->journalEntries()->count())->toBe(0);
});

test('T64: 経理の検索結果・他社の本文が社内に混ざらず、別ボードや他社IDを操作できない', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $admin] = createCompanyWithMember(Role::Admin, company: $company);
    ['company' => $other, 'user' => $outsider] = createCompanyWithMember();
    $tasks = app(OfficeTasks::class);
    $this->actingAs($owner);
    $private = $tasks->create($company, 'accounting', ['kind' => 'registration', 'title' => '登録の原本', 'notes' => '特別な保管場所']);
    $this->actingAs($outsider);
    $foreign = $tasks->create($other, 'office', ['kind' => 'handover', 'title' => '他社の原本']);
    $make = fn () => Livewire::actingAs($admin)->test('pages::company.tasks', ['company' => $company, 'board' => 'office']);
    $make()->set('search', '原本')->assertDontSee([$private->id, $foreign->id, $private->title, $foreign->title, '特別な保管場所'])
        ->call('edit', $private->id)->assertForbidden();
    $make()->call('move', $foreign->id, 1, 'done')->assertNotFound();
    expect($foreign->refresh()->status)->toBe('todo');
    expect(fn () => $make()->set('board', 'accounting'))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $make()->set('editingId', $private->id))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('T64: 開いた後の役割変更・他社への切替で直接送った操作も失敗し元のカードを保つ', function (string $action): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember(Role::Editor);
    ['user' => $outsider] = createCompanyWithMember();
    $this->actingAs($user);
    $task = app(OfficeTasks::class)->create($company, 'accounting', ['kind' => 'envelope', 'title' => '変更前']);
    $page = Livewire::test('pages::company.tasks', ['company' => $company, 'board' => 'accounting'])
        ->call('edit', $task->id)->set('title', '書き換え');
    if ($action === 'remove') {
        $this->actingAs($outsider);
        $page->call($action)->assertNotFound();
    } else {
        $membership->forceFill(['role' => Role::Admin])->save();
        $page->call($action)->assertForbidden();
    }
    expect($task->refresh()->title)->toBe('変更前')->and($task->trashed())->toBeFalse();
})->with(['save', 'remove', '$refresh']);

test('T64: 会社固有のHPとスペースは対象会社だけに表示し、送信用のURLは出さない', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['company' => $other, 'user' => $second] = createCompanyWithMember();
    $hp = 'https://example.org/contact#repair';
    $space = 'https://chat.google.com/room/SpaceA';
    config(['torudake.office' => ['company_id' => $company->id, 'website' => $hp, 'space' => $space]]);
    $this->actingAs($owner)->get(route('company.tasks', [$company, 'office']))->assertOk()->assertSee([$hp, $space]);
    $this->actingAs($second)->get(route('company.tasks', [$other, 'office']))->assertOk()->assertDontSee([$hp, $space]);
    config(['torudake.office.space' => 'https://chat.googleapis.com/v1/spaces/a/messages?token=example', 'torudake.office.website' => 'javascript:alert(1)']);
    expect(OfficeLinks::for($company))->toBe(['website' => null, 'space' => 'https://chat.google.com/']);
});

test('T64: 編集を閉じると入力を破棄して自動更新を再開し、元のカードを変更しない', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    $this->actingAs($owner);
    $task = app(OfficeTasks::class)->create($company, 'accounting', ['title' => '受取記録', 'kind' => 'envelope']);
    Livewire::test('pages::company.tasks', ['company' => $company, 'board' => 'accounting'])
        ->call('edit', $task->id)->set('notes', '未保存メモ')->assertDontSeeHtml('wire:poll.30s.visible')
        ->set('dialog', false)->assertSet('editingId', null)->assertSet('notes', '')->assertSet('title', '')
        ->assertSeeHtml('wire:poll.30s.visible')->assertSee('下書きを確認');
    expect($task->refresh()->notes)->toBeNull();
});
