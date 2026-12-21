<?php

use App\Enums\EntryStatus;
use App\Enums\Role;
use App\Services\JournalLineWriter;
use App\Services\JournalSubsidiaryBooks;
use App\Services\OpeningEntryService;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(fn () => $this->travelTo(now()->setDate(2026, 8, 24)->setTime(12, 0)));

test('T61 補助簿は自社の対象月の確定した通常仕訳だけを科目別に集計し、元の仕訳を開ける', function (): void {
    ['company' => $company, 'user' => $owner] = createCompanyWithMember();
    ['user' => $viewer] = createCompanyWithMember(Role::Viewer, company: $company);
    ['company' => $other] = createCompanyWithMember();
    $cash = $company->accounts()->where('code', '101')->sole();
    $capital = $company->accounts()->where('code', '301')->sole();
    $company->forceFill(['bookkeeping_start_date' => '2026-08-01', 'fiscal_year_end_month' => 7])->save();
    app(OpeningEntryService::class)->save($company, $owner, [
        ['account_id' => $cash->id, 'side' => 'debit', 'amount' => 860_000],
        ['account_id' => $capital->id, 'side' => 'credit', 'amount' => 860_000],
    ]);
    putEntry($company, '2026-07-31', '燃料', 129, vendor: '先月分');
    putEntry($company, '2026-09-01', '燃料', 248, vendor: '翌月分');
    putEntry($company, '2026-08-04', '燃料', 359, EntryStatus::Draft, vendor: '未確定店');
    putEntry($company, '2026-08-05', '燃料', 470, EntryStatus::Returned, vendor: '差戻し店');
    putEntry($other, '2026-08-03', '燃料', 77_777, vendor: '別の会社の仕訳');
    $first = putEntry($company, '2026-08-01', '燃料', 3500, vendor: '架空給油所');
    putEntry($company, '2026-08-11', '売上', 12_000, vendor: '架空販売店');
    putEntry($company, '2026-08-31', '燃料', 650, vendor: '月末の燃料店');
    $transfer = putEntry($company, '2026-08-12', '通信', 1800, vendor: '架空通信社');
    app(JournalLineWriter::class)->rewrite($transfer, $transfer->category, $company->bankAccounts()->where('kind', 'bank')->sole(), 1800);

    $report = app(JournalSubsidiaryBooks::class)->forMonth($company, '2026-08');
    expect($report['accounts']->map(fn ($row) => [$row->name, (int) $row->debit, (int) $row->credit])->all())->toBe([
        ['現金', 12_000, 4150], ['普通預金', 0, 1800], ['売上高', 0, 12_000], ['車両費', 4150, 0], ['通信費', 1800, 0],
    ]);

    $books = [$company, 'view' => 'books', 'month' => '2026-08'];
    $details = route('company.entries.index', $books + ['account' => $cash->id]);
    $this->actingAs($viewer)->get(route('company.entries.index', $company))
        ->assertOk()->assertSee('data-test="entries-books"', false);
    $this->get(route('company.entries.index', $books))->assertOk()
        ->assertSee('補助簿一覧')->assertSee('普通預金')->assertSee('4,150円')
        ->assertSee($details)->assertDontSee('860,000円')->assertDontSee('77,777円');
    $this->get($details)->assertOk()->assertSee('現金の明細')
        ->assertSeeInOrder(['架空給油所', '架空販売店', '月末の燃料店'])
        ->assertSee(route('company.entries.show', [$company, $first]))
        ->assertDontSee(['先月分', '翌月分', '未確定店', '差戻し店', '別の会社の仕訳', '架空通信社', '860,000円']);
});

test('T61 他社の科目ID、他社のURL、形が違う月は404。所属の異なる行や科目も集計しない', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    ['company' => $other] = createCompanyWithMember();
    $foreign = $other->accounts()->where('code', '101')->sole();
    $cash = $company->accounts()->where('code', '101')->sole();
    $entry = putEntry($company, '2026-08-10', '燃料', 7300);
    $entry->lines()->where('line_no', 1)->sole()->forceFill(['company_id' => $other->id])->save();
    $entry->lines()->where('line_no', 2)->sole()->forceFill(['account_id' => $foreign->id])->save();
    $otherEntry = putEntry($other, '2026-08-12', '燃料', 7900);
    $otherEntry->lines()->where('line_no', 2)->sole()->forceFill(['company_id' => $company->id, 'account_id' => $cash->id])->save();

    $books = [$company, 'view' => 'books'];
    $this->actingAs($user)->get(route('company.entries.index', $books))
        ->assertOk()->assertSee('この月に確定した仕訳はありません。')->assertDontSee(['7,300円', '7,900円']);
    $this->get(route('company.entries.index', $books + ['account' => $foreign->id]))->assertNotFound();
    $this->get(route('company.entries.index', [$other, 'view' => 'books']))->assertNotFound();
    $this->get(route('company.entries.index', $books + ['month' => '2026-13']))->assertNotFound();
});

test('T61 補助簿一覧と明細は仕訳一覧を見られる人だけ', function (Role $role, bool $submitOnly, int $expected): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember($role, $submitOnly);
    putEntry($company, '2026-08-07', '通信', 800);
    $cash = $company->accounts()->where('code', '101')->sole();
    $books = [$company, 'view' => 'books'];
    $this->actingAs($user)->get(route('company.entries.index', $books))->assertStatus($expected);
    $this->get(route('company.entries.index', $books + ['account' => $cash->id]))->assertStatus($expected);
})->with([
    '社長' => [Role::Owner, false, 200],
    '管理者' => [Role::Admin, false, 200],
    '経理' => [Role::Editor, false, 200],
    '承認者' => [Role::Approver, false, 200],
    '閲覧のみ' => [Role::Viewer, false, 200],
    '送るだけ' => [Role::Editor, true, 403],
]);

test('T61 未ログイン・メール未確認・質問未設定・無効な所属は補助簿を開けない', function (): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember();
    ['user' => $unset] = createCompanyWithMember(withSecurityAnswer: false, company: $company);
    $url = route('company.entries.index', [$company, 'view' => 'books']);
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($unset)->get($url)->assertRedirect(route('security-answer.setup'));
    $unset->forceFill(['email_verified_at' => null])->save();
    $this->actingAs($unset)->get($url)->assertRedirect(route('verification.notice'));
    $membership->forceFill(['disabled_at' => now()])->save();
    $this->actingAs($user)->get($url)->assertNotFound();
});

test('T61 明細はページをまたいでも月合計が変わらず、送るだけに変更された後のページ送りは403', function (): void {
    ['company' => $company, 'user' => $user, 'membership' => $membership] = createCompanyWithMember(Role::Editor);
    foreach (range(1, 26) as $day) {
        putEntry($company, sprintf('2026-08-%02d', $day), '燃料', 100, vendor: sprintf('架空店%02d', $day));
    }
    $cash = $company->accounts()->where('code', '101')->sole();
    $page = Livewire::actingAs($user)->withQueryParams(['view' => 'books', 'account' => $cash->id])
        ->test('pages::company.entries.index', ['company' => $company])
        ->assertSee('2,600円')->assertSee('架空店01')->assertDontSee('架空店26')
        ->call('nextPage')->assertSee('2,600円')->assertSee('架空店26')->assertDontSee('架空店01');

    $membership->forceFill(['submit_only' => true])->save();
    $page->call('previousPage')->assertForbidden();
});

test('T61 別会社の人に切り替わった後の補助簿再表示は404', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    ['user' => $other] = createCompanyWithMember();
    $page = Livewire::actingAs($user)->withQueryParams(['view' => 'books'])
        ->test('pages::company.entries.index', ['company' => $company])->assertSee('補助簿一覧');
    $this->actingAs($other);
    $page->call('$refresh')->assertNotFound();
});

test('T61 表示後に科目IDを差し替えられない', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    ['company' => $other] = createCompanyWithMember();
    $page = Livewire::actingAs($user)->withQueryParams(['view' => 'books'])
        ->test('pages::company.entries.index', ['company' => $company]);

    expect(fn () => $page->set('bookAccountId', $other->accounts()->firstOrFail()->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('T61 支払い元ごとに確定した該当科目の行だけを集め、同じ未払金のカードと請求書も分ける', function (): void {
    ['company' => $company, 'user' => $viewer] = createCompanyWithMember(Role::Viewer);
    $sources = $company->bankAccounts()->get()->keyBy(fn ($source) => $source->kind->value);
    foreach (['cash' => 1200, 'bank' => 2300, 'card' => 3400, 'reimbursement' => 4500, 'invoice' => 5600] as $kind => $amount) {
        $entry = putEntry($company, '2026-08-10', '燃料', $amount, vendor: '架空店-'.$kind);
        $entry->forceFill(['bank_account_id' => $sources[$kind]->id])->save();
        app(JournalLineWriter::class)->rewrite($entry, $entry->category, $sources[$kind], $amount);
    }
    putEntry($company, '2026-08-11', '売上', 8400);
    putEntry($company, '2026-08-12', '燃料', 810, EntryStatus::Draft);
    putEntry($company, '2026-08-13', '燃料', 820, EntryStatus::Returned);
    putEntry($company, '2026-09-01', '燃料', 830);
    $report = app(JournalSubsidiaryBooks::class)->forMonth($company, '2026-08');
    $payments = $report['payments']->keyBy('payment_kind');
    expect($payments)->toHaveCount(5)
        ->and((int) $payments['cash']->debit)->toBe(8400)
        ->and((int) $payments['cash']->credit)->toBe(1200)
        ->and((int) $payments['card']->credit)->toBe(3400)
        ->and((int) $payments['invoice']->credit)->toBe(5600)
        ->and((int) $payments['card']->line_count)->toBe(1);
    $books = [$company, 'view' => 'books', 'month' => '2026-08'];
    $card = route('company.entries.index', $books + ['payment' => $sources['card']->id]);
    $this->actingAs($viewer)->get(route('company.entries.index', $books))->assertOk()
        ->assertSee(['現金出納帳', '預金出納帳', 'カード利用帳', '立替帳', '未払帳', $card]);
    $this->get($card)->assertOk()->assertSee('架空店-card')->assertSee('3,400円')
        ->assertDontSee(['架空店-invoice', '5,600円', '架空店-cash']);
});

test('T61 他社の支払い元や明細のない口座は表示せず、IDを渡しても404', function (): void {
    ['company' => $company, 'user' => $user] = createCompanyWithMember();
    ['company' => $other] = createCompanyWithMember();
    $cash = $company->bankAccounts()->where('kind', 'cash')->sole();
    $unused = $company->bankAccounts()->where('kind', 'bank')->sole();
    $foreign = $other->bankAccounts()->where('kind', 'cash')->sole();
    $foreign->forceFill(['name' => '他社専用口座', 'account_id' => $cash->account_id])->save();
    putEntry($company, '2026-08-05', '通信', 700)->forceFill(['bank_account_id' => $foreign->id])->save();
    putEntry($company, '2026-08-06', '通信', 800);
    $books = [$company, 'view' => 'books'];
    $this->actingAs($user)->get(route('company.entries.index', $books))->assertOk()
        ->assertSee('現金出納帳')->assertDontSee(['他社専用口座', $foreign->id, $unused->name]);
    $this->get(route('company.entries.index', $books + ['payment' => $foreign->id]))->assertNotFound();
    $this->get(route('company.entries.index', $books + ['payment' => $unused->id]))->assertNotFound();
    $this->get(route('company.entries.index', $books + ['payment' => $cash->id, 'account' => $cash->account_id]))->assertNotFound();
});
