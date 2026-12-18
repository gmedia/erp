<?php

namespace App\Actions\AccountBalances;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\JournalEntryLine;
use App\Support\Accounting\BookQueryScope;
use App\Support\Company\CompanyQueryScope;

class RecalculateAccountBalancesAction
{
    /**
     * @param  int|null  $companyId  Hitung & simpan saldo hanya dari jurnal perusahaan ini (T4D-PR3a, #1082).
     *                               Null = perusahaan default (instalasi single-company tidak berubah).
     */
    public function execute(int $fiscalYearId, int $periodMonth, int $periodYear, ?int $companyId = null, string $bookCode = 'STATUTORY'): void
    {
        $companyId ??= app(CompanyScopeResolver::class)->defaultCompanyId();
        $bookCode = BookQueryScope::normalizeBookCode($bookCode);

        Account::query()->each(function (Account $account) use (
            $fiscalYearId,
            $periodMonth,
            $periodYear,
            $companyId,
            $bookCode,
        ): void {
            $openingQuery = AccountBalance::query()
                ->where('company_id', $companyId)
                ->where('account_id', $account->id)
                ->where('fiscal_year_id', $fiscalYearId)
                ->where(function ($query) use ($periodMonth, $periodYear): void {
                    $query->where('period_year', '<', $periodYear)
                        ->orWhere(fn ($q) => $q
                            ->where('period_year', $periodYear)
                            ->where('period_month', '<', $periodMonth));
                });
            BookQueryScope::applyLayerOnly($openingQuery, 'book_code', $bookCode);
            $opening = $openingQuery
                ->orderByDesc('period_year')
                ->orderByDesc('period_month')
                ->value('closing_balance') ?? 0;

            $totalsQuery = JournalEntryLine::query()
                ->join('journal_entries', 'journal_entry_lines.journal_entry_id', '=', 'journal_entries.id')
                ->where('journal_entries.fiscal_year_id', $fiscalYearId)
                ->where('journal_entries.status', 'posted')
                ->where('journal_entry_lines.account_id', $account->id)
                ->whereYear('journal_entries.entry_date', $periodYear)
                ->whereMonth('journal_entries.entry_date', $periodMonth);
            CompanyQueryScope::applyColumn($totalsQuery, 'journal_entries.company_id', $companyId);
            BookQueryScope::applyLayerOnly($totalsQuery, 'journal_entries.book_code', $bookCode);
            $totals = $totalsQuery
                ->selectRaw('COALESCE(SUM(debit), 0) as debit_total, COALESCE(SUM(credit), 0) as credit_total')
                ->first();

            $debit = (float) ($totals->debit_total ?? 0);
            $credit = (float) ($totals->credit_total ?? 0);
            $movement = $account->normal_balance === 'credit' ? $credit - $debit : $debit - $credit;

            AccountBalance::updateOrCreate(
                [
                    'company_id' => $companyId,
                    'book_code' => $bookCode,
                    'account_id' => $account->id,
                    'fiscal_year_id' => $fiscalYearId,
                    'period_month' => $periodMonth,
                    'period_year' => $periodYear,
                ],
                [
                    'opening_balance' => $opening,
                    'debit_total' => $debit,
                    'credit_total' => $credit,
                    'movement' => $movement,
                    'closing_balance' => (float) $opening + $movement,
                    'last_recalculated_at' => now(),
                ],
            );
        });
    }
}
