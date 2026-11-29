<?php

namespace App\Actions\Reports;

use App\Actions\FiscalYears\GetPreferredFiscalYearAction;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;

/**
 * Resolves default filter values so report pages can show data on first open
 * (issue #651). The defaults mirror the demo data: the preferred fiscal year,
 * the active budget in that year, the first cash/bank account with posted
 * entries, and the customer with the most outstanding invoices.
 */
class GetReportDefaultFiltersAction
{
    /**
     * @return array{fiscal_year_id: int|null, budget_id: int|null, account_id: int|null, customer_id: int|null}
     */
    public function execute(): array
    {
        $fiscalYears = FiscalYear::query()->orderByDesc('start_date')->get();
        $fiscalYear = app(GetPreferredFiscalYearAction::class)->execute($fiscalYears);
        $fiscalYearId = $fiscalYear?->id;

        return [
            'fiscal_year_id' => $fiscalYearId,
            'budget_id' => $this->preferredBudgetId($fiscalYearId),
            'account_id' => $this->preferredAccountId($fiscalYearId),
            'customer_id' => $this->preferredCustomerId(),
        ];
    }

    private function preferredBudgetId(?int $fiscalYearId): ?int
    {
        $approved = Budget::query()
            ->when($fiscalYearId !== null, fn ($query) => $query->where('fiscal_year_id', $fiscalYearId))
            ->where('status', 'approved')
            ->orderByDesc('approved_at')
            ->orderByDesc('created_at')
            ->value('id');

        if ($approved !== null) {
            return (int) $approved;
        }

        $latest = Budget::query()
            ->when($fiscalYearId !== null, fn ($query) => $query->where('fiscal_year_id', $fiscalYearId))
            ->orderByDesc('created_at')
            ->value('id');

        return $latest !== null ? (int) $latest : null;
    }

    private function preferredAccountId(?int $fiscalYearId): ?int
    {
        $cashAccounts = Account::query()
            ->where('is_active', true)
            ->where('type', 'asset')
            ->where('is_cash_flow', true)
            ->whereDoesntHave('children');

        $withPostedEntries = (clone $cashAccounts)
            ->whereHas('journalLines.journalEntry', function ($query) use ($fiscalYearId): void {
                $query->where('status', 'posted');

                if ($fiscalYearId !== null) {
                    $query->where('fiscal_year_id', $fiscalYearId);
                }
            })
            ->orderBy('code')
            ->value('id');

        if ($withPostedEntries !== null) {
            return (int) $withPostedEntries;
        }

        $firstCashAccount = (clone $cashAccounts)->orderBy('code')->value('id');

        if ($firstCashAccount !== null) {
            return (int) $firstCashAccount;
        }

        $fallback = Account::query()
            ->where('is_active', true)
            ->where('type', 'asset')
            ->whereDoesntHave('children')
            ->whereHas('journalLines.journalEntry', fn ($query) => $query->where('status', 'posted'))
            ->orderBy('code')
            ->value('id');

        return $fallback !== null ? (int) $fallback : null;
    }

    private function preferredCustomerId(): ?int
    {
        $customerWithInvoices = CustomerInvoice::query()
            ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
            ->where('amount_due', '>', 0)
            ->select('customer_id')
            ->selectRaw('COUNT(*) as invoice_count')
            ->groupBy('customer_id')
            ->orderByDesc('invoice_count')
            ->orderBy('customer_id')
            ->first();

        if ($customerWithInvoices !== null) {
            return (int) $customerWithInvoices->customer_id;
        }

        $firstCustomer = Customer::query()->orderBy('id')->value('id');

        return $firstCustomer !== null ? (int) $firstCustomer : null;
    }
}
