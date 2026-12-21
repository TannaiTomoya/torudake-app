<?php

use App\Enums\Role;
use App\Models\Company;
use App\Models\OfficeTask;
use Illuminate\Support\Str;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

function waitingRepairFixture(Company $company, string $title, array $overrides = []): OfficeTask
{
    $task = new OfficeTask;
    $task->forceFill($overrides + [
        'board' => 'office', 'kind' => 'website', 'status' => 'todo',
        'repair_event_id' => (string) Str::uuid(), 'title' => $title,
    ]);
    $company->officeTasks()->save($task);

    return $task;
}

test('T67: 受付待ちは社内共有の自動登録・HP対応・未着手だけ。担当が付いても残り、経理や他社のカードは数えない', function (Role $role): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember($role);
    $task = waitingRepairFixture($company, '自社の修理相談', ['assignee' => '担当者あり']);
    $excluded = [
        waitingRepairFixture($company, '手入力の相談', ['repair_event_id' => null]),
        waitingRepairFixture($company, '引継ぎへ変更', ['kind' => 'handover']),
        waitingRepairFixture($company, '修理を開始', ['status' => 'doing']),
        waitingRepairFixture($company, '返事待ちの件', ['status' => 'waiting']),
        waitingRepairFixture($company, '作業終了', ['status' => 'done']),
        waitingRepairFixture($company, '削除された相談'),
        waitingRepairFixture($company, '経理のデータ', ['board' => 'accounting']),
        waitingRepairFixture(Company::factory()->create(), '別の会社の修理相談'),
    ];
    $excluded[5]->delete();

    $page = Livewire::actingAs($user)->test('pages::company.tasks', ['company' => $company, 'board' => 'office'])
        ->assertSee('修理の受付待ち 1件')->assertDontSee(['経理のデータ', '別の会社の修理相談'])
        ->call('toggleRepairs')->assertSee(['修理の受付待ち 1件', '自社の修理相談', '担当者あり', '元のボードに戻る'])
        ->assertDontSeeHtml($task->repair_event_id);

    foreach ($excluded as $hidden) {
        $page->assertDontSeeHtml([$hidden->title, $hidden->id]);
    }
})->with([Role::Owner, Role::Admin, Role::Editor]);

test('T67: 通常の種類・検索・期限が一致しなくても新着順で開ける。13件目を表示して戻しても元の条件を保つ', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Admin);
    waitingRepairFixture($company, '通常表示で探す連絡', ['kind' => 'note', 'repair_event_id' => null, 'due_date' => today()]);
    foreach (range(1, 13) as $i) {
        waitingRepairFixture($company, sprintf('相談番号%02d', $i), [
            'created_at' => today()->addMinutes($i),
            'updated_at' => today()->addMinutes(100 - $i),
            'due_date' => $i === 1 ? today() : null,
        ]);
    }

    Livewire::actingAs($user)->test('pages::company.tasks', ['company' => $company, 'board' => 'office'])
        ->set('search', '通常表示')->set('filter', 'note')->set('urgent', true)
        ->assertSee(['修理の受付待ち 13件', '通常表示で探す連絡'])->assertDontSee('相談番号13')
        ->call('toggleRepairs')->assertSeeHtmlInOrder(['相談番号13', '相談番号12', '相談番号02'])
        ->assertDontSee(['相談番号01', '通常表示で探す連絡'])->assertSee('さらに表示')
        ->call('more', 'todo')->assertSee('相談番号01')->assertDontSee('さらに表示')
        ->call('toggleRepairs')->assertSet('search', '通常表示')->assertSet('filter', 'note')->assertSet('urgent', true)
        ->assertSee(['通常表示で探す連絡', '修理の受付待ち 13件'])->assertDontSee('相談番号');
});

test('T67: 編集中も切替で内容を失わない。担当変更だけなら受付待ち、着手と削除で減り、未着手への移動と新着で増える', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Editor);
    $task = waitingRepairFixture($company, '確認する修理相談');
    $page = Livewire::actingAs($user)->test('pages::company.tasks', ['company' => $company, 'board' => 'office'])
        ->call('edit', $task->id)->set('assignee', '窓口担当')->set('notes', '対応手順を確認')
        ->assertSeeHtml('data-test="repair-waiting-edit"')->assertDontSeeHtml('wire:poll.30s.visible')
        ->call('toggleRepairs')->assertSet('dialog', true)->assertSet('editingId', $task->id)
        ->assertSet('assignee', '窓口担当')->assertSet('notes', '対応手順を確認')
        ->call('save')->assertHasNoErrors()->assertSeeHtml('wire:poll.30s.visible')
        ->assertSee(['修理の受付待ち 1件', '窓口担当', '元のボードに戻る'])
        ->call('move', $task->id, 2, 'doing')->assertSee(['修理の受付待ち 0件', '受付待ちの修理相談はありません'])
        ->assertDontSee('確認する修理相談')->call('toggleRepairs')->assertSee('確認する修理相談')
        ->call('move', $task->id, 3, 'todo')->assertSee('修理の受付待ち 1件')
        ->call('toggleRepairs')->call('edit', $task->id)->call('remove')->assertSee('修理の受付待ち 0件');

    waitingRepairFixture($company, '新しい修理相談');
    $page->call('$refresh')->assertSee(['修理の受付待ち 1件', '新しい修理相談']);
    $this->assertSoftDeleted($task);
});

test('T67: 経理専用から直接切り替えても拒否し、表示状態の改ざんもできない', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Owner);
    $task = waitingRepairFixture($company, '修理受付の件名');
    $make = fn () => Livewire::actingAs($user)->test('pages::company.tasks', ['company' => $company, 'board' => 'accounting']);
    $make()->assertDontSeeHtml(['修理の受付待ち', 'toggleRepairs', $task->title, $task->id, $task->repair_event_id])
        ->call('toggleRepairs')->assertForbidden();
    expect(fn () => $make()->set('repairsOnly', true))->toThrow(CannotUpdateLockedPropertyException::class);
    expect(fn () => $make()->set('limits.repairs', 999))->toThrow(CannotUpdateLockedPropertyException::class);
});

test('T67: 未ログイン・未所属・閲覧のみ・承認者・送るだけには修理の件数も見せない', function (): void {
    ['company' => $company] = createCompanyWithMember();
    $task = waitingRepairFixture($company, '見えない修理相談');
    $url = route('company.tasks', [$company, 'office']);
    $hidden = ['修理の受付待ち', $task->title, $task->id, $task->repair_event_id];
    $this->get($url)->assertRedirect(route('login'))->assertDontSee($hidden);
    ['user' => $outsider] = createCompanyWithMember();
    $this->actingAs($outsider)->get($url)->assertNotFound()->assertDontSee($hidden);
    foreach ([[Role::Approver, false], [Role::Viewer, false], [Role::Editor, true]] as [$role, $only]) {
        ['user' => $user] = createCompanyWithMember($role, $only, company: $company);
        $this->actingAs($user)->get($url)->assertForbidden()->assertDontSee($hidden);
    }
});

test('T67: 表示後に権限を失った場合は受付待ち切替・再表示・追加読み込みを拒む', function (string $action, bool $disabled): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember(Role::Admin);
    $task = waitingRepairFixture($company, '権限失効後に見せない相談');
    $page = Livewire::actingAs($user)->test('pages::company.tasks', ['company' => $company, 'board' => 'office'])
        ->call('toggleRepairs')->assertSee('修理の受付待ち 1件');
    $membership->forceFill($disabled ? ['disabled_at' => now()] : ['role' => Role::Viewer])->save();
    $page->call($action, ...($action === 'more' ? ['todo'] : []))->assertStatus($disabled ? 404 : 403);
    expect($task->refresh()->status)->toBe('todo')->and($task->version)->toBe(1);
})->with(['toggleRepairs', 'more', '$refresh'])->with([false, true]);
