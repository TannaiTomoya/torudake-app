<?php

use App\Enums\Role;
use Livewire\Livewire;

test('T65: 仕訳の一覧と詳細では紐づけを誤った他社の分類・口座・明細・確定者・原資料を出さない', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember(Role::Editor);
    ['company' => $other, 'user' => $outsider] = createCompanyWithMember();
    $bank = $other->bankAccounts()->firstOrFail();
    $account = $other->accounts()->firstOrFail();
    $category = $other->categories()->firstOrFail();
    $outsider->forceFill(['name' => '別会社の担当名'])->save();
    $bank->forceFill(['name' => '別会社の口座名'])->save();
    $category->forceFill(['name' => '別会社の分類名'])->save();
    $account->forceFill(['name' => '別会社の科目名'])->save();
    $source = sendReceipt($other, $outsider);
    $entry = putEntry($company, '2026-08-05', '通信', 9842, vendor: '自社の伝票');
    $entry->forceFill(['category_id' => $category->id, 'bank_account_id' => $bank->id, 'confirmed_by' => $outsider->id])->save();
    $entry->lines()->where('line_no', 1)->sole()->forceFill(['company_id' => $other->id])->save();
    $entry->lines()->where('line_no', 2)->sole()->forceFill(['account_id' => $account->id])->save();
    $source->forceFill(['journal_entry_id' => $entry->id])->save();
    $this->actingAs($user);
    foreach ([route('company.entries.index', $company), route('company.entries.show', [$company, $entry])] as $url) {
        $this->get($url)->assertOk()->assertSee('自社の伝票')
            ->assertDontSee(['別会社の担当名', '別会社の口座名', '別会社の分類名', '別会社の科目名', '9,842円', $source->id]);
    }
});

test('T65: 自社の仕訳は口座と金額を表示し、送るだけに変わった後の再表示を拒否する', function (): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember(Role::Editor);
    $entry = putEntry($company, '2026-08-06', '通信', 7602);
    $entry->forceFill(['confirmed_by' => $user->id])->save();
    $page = Livewire::actingAs($user)->test('pages::company.entries.show', ['company' => $company, 'entry' => $entry->id])
        ->assertSee(['通信費', '現金', '7,602円', $user->name]);
    $membership->forceFill(['submit_only' => true])->save();
    $page->call('$refresh')->assertForbidden();
});

test('T65: 仕訳の詳細を開いた後に他社へ切り替えると404', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    ['user' => $other] = createCompanyWithMember();
    $entry = putEntry($company, '2026-08-06', '通信', 100);
    $page = Livewire::actingAs($user)->test('pages::company.entries.show', ['company' => $company, 'entry' => $entry->id]);
    $this->actingAs($other);
    $page->call('$refresh')->assertNotFound();
});
