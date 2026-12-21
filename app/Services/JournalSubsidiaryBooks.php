<?php

namespace App\Services;

use App\Enums\BankAccountKind;
use App\Enums\EntryStatus;
use App\Enums\Side;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use stdClass;

/**
 * 仕訳一覧の支払い元別・科目別表示。開始仕訳や通帳の残高は使わず、当月の動きだけを出す。
 */
class JournalSubsidiaryBooks
{
    /**
     * @return array{month: CarbonImmutable, accounts: Collection<int, stdClass>, payments: Collection<int, stdClass>, selected: stdClass|null, lines: LengthAwarePaginator<int, stdClass>|null}
     */
    public function forMonth(Company $company, string $month, ?string $accountId = null, ?string $paymentId = null): array
    {
        abort_if($accountId !== null && $paymentId !== null, 404);
        abort_unless(preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D', $month) === 1, 404);
        $start = CarbonImmutable::parse($month.'-01');

        // 集計と明細を同じ範囲から引く。仕訳に加え、行と科目の所属も照合する。
        $lines = $company->journalEntries()
            ->where('journal_entries.status', EntryStatus::Confirmed->value)
            ->whereBetween('journal_entries.entry_date', [$start->toDateString(), $start->endOfMonth()->toDateString()])
            ->join('journal_lines as line', 'line.journal_entry_id', '=', 'journal_entries.id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('line.company_id', $company->id)
            ->where('account.company_id', $company->id)
            ->toBase();

        $totals = (clone $lines)
            ->selectRaw('COUNT(*) AS line_count')
            ->selectRaw('SUM(CASE WHEN line.side = ? THEN line.amount_yen ELSE 0 END) AS debit', [Side::Debit->value])
            ->selectRaw('SUM(CASE WHEN line.side = ? THEN line.amount_yen ELSE 0 END) AS credit', [Side::Credit->value]);

        $accounts = (clone $totals)
            ->addSelect(['account.id', 'account.code', 'account.name'])
            ->groupBy('account.id', 'account.code', 'account.name')
            ->orderBy('account.code')
            ->get();

        // 未払金など、同じ科目を使うカード・請求書も支払い元の ID で分ける。
        // kind は journalEntries() の通常仕訳条件と重ならないよう別名にする。
        $sources = $company->bankAccounts()->select(['id', 'name', 'account_id', 'kind as payment_kind'])->toBase();
        $paymentLines = (clone $totals)
            ->joinSub($sources, 'payment', 'payment.id', '=', 'journal_entries.bank_account_id')
            ->whereColumn('payment.account_id', 'line.account_id');
        $payments = (clone $paymentLines)
            ->addSelect(['payment.id', 'payment.name', 'payment.payment_kind'])
            ->groupBy('payment.id', 'payment.name', 'payment.payment_kind')
            ->orderBy('payment.name')
            ->orderBy('payment.id')
            ->get();
        foreach ($payments as $payment) {
            $payment->book = match (BankAccountKind::from($payment->payment_kind)) {
                BankAccountKind::Cash => '現金出納帳',
                BankAccountKind::Bank => '預金出納帳',
                BankAccountKind::Card => 'カード利用帳',
                BankAccountKind::Reimbursement => '立替帳',
                BankAccountKind::Invoice => '未払帳',
            };
        }

        $selected = null;
        $details = null;
        if ($accountId !== null || $paymentId !== null) {
            $selected = ($paymentId !== null ? $payments : $accounts)->firstWhere('id', '===', $paymentId ?? $accountId);
            abort_if($selected === null, 404);

            $detailLines = $paymentId !== null
                ? $paymentLines->where('payment.id', $paymentId)
                : $lines->where('line.account_id', $accountId);
            $details = $detailLines
                ->select(['journal_entries.id as entry_id', 'journal_entries.entry_date', 'journal_entries.vendor',
                    'journal_entries.description', 'line.id', 'line.side', 'line.amount_yen'])
                ->orderBy('journal_entries.entry_date')
                ->orderBy('journal_entries.id')
                ->orderBy('line.line_no')
                ->orderBy('line.id')
                ->paginate(25);
        }

        return ['month' => $start, 'accounts' => $accounts, 'payments' => $payments, 'selected' => $selected, 'lines' => $details];
    }
}
