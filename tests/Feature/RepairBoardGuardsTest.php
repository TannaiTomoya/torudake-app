<?php

use App\Enums\Role;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('T67: 送るだけの場合は会社のミドルウェアを経由せずに判定しても社内共有と経理専用を拒む', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Editor, true);

    expect($user->can('member', $company))->toBeTrue()
        ->and($user->can('manageTasks', $company))->toBeFalse()
        ->and($user->can('manageAccountingTasks', $company))->toBeFalse();
});

test('T67: 経理専用の内部操作でも受付待ちへの切替自体が403となる', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Owner);
    $board = Livewire::actingAs($user)->test('pages::company.tasks', [
        'company' => $company, 'board' => 'accounting',
    ])->instance();

    try {
        $board->toggleRepairs();
        $this->fail('経理専用から切り替えられました。');
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe(403);
    }
    expect($board->repairsOnly)->toBeFalse();
});

test('T67: 反映中にまだ受付用の列がないときも従来のボードは開ける', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Admin);
    Schema::shouldReceive('hasColumn')->with('office_tasks', 'repair_event_id')->andReturnFalse();
    Livewire::actingAs($user)->test('pages::company.tasks', [
        'company' => $company, 'board' => 'office',
    ])->assertOk()->assertSee('社内共有')->assertDontSee('修理の受付待ち');
});
