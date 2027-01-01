<?php

namespace App\Actions\Reports;

use App\Actions\FiscalYears\GetPreferredFiscalYearAction;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Support\Company\CompanyQueryScope;

/**
 * Resolves default filter values so report pages can show data on first open
 * (issue #651). The defaults mirror the demo data: the preferred fiscal year,
 * the active budget in that year, the first cash/bank account with posted
 * entries, and the customer with the most outstanding invoices.
 *
 * The response also carries human-readable `labels` and the fiscal year period
 * (`start_date`/`end_date`) so the report toolbar can show which
 * account/budget/customer/period the data belongs to.
 */
class GetReportDefaultFiltersAction
{
    /**
     * @return array{
     *     fiscal_year_id: int|null,
     *     budget_id: int|null,
     *     account_id: int|null,
     *     customer_id: int|null,
     *     start_date: string|null,
     *     end_date: string|null,
     *     labels: array{
     *         fiscal_year_id: string|null,
     *         budget_id: string|null,
     *         account_id: string|null,
     *         customer_id: string|null,
     *     }
     * }
     */
    public function execute(int $companyId): array
    {
        $fiscalYears = FiscalYear::query()->orderByDesc('start_date')->get();
        $fiscalYear = app(GetPreferredFiscalYearAction::class)->execute($fiscalYears);
        $customer = $this->preferredCustomer();
        $periodFiscalYear = $this->periodFiscalYear($fiscalYear, $customer);

        $budget = $this->preferredBudget($companyId, $fiscalYear?->id);
        $account = $this->preferredAccount($fiscalYear?->id);

        return [
            'fiscal_year_id' => $fiscalYear?->id,
            'budget_id' => $budget?->id,
            'account_id' => $account?->id,
            'customer_id' => $customer?->id,
            'start_date' => $periodFiscalYear?->start_date?->toDateString(),
            'end_date' => $periodFiscalYear?->end_date?->toDateString(),
            'labels' => [
                'fiscal_year_id' => $fiscalYear?->name,
                'budget_id' => $budget?->name,
                'account_id' => $account?->name,
                'customer_id' => $customer?->name,
            ],
        ];
    }

    /**
     * Tahun fiskal untuk rentang tanggal default laporan. Bila tahun fiskal pilihan tidak
     * memuat piutang terbuka (mis. rollover Januari: jurnal berjalan sudah di FY baru,
     * sedangkan invoice terbuka masih di FY sebelumnya), pakai tahun fiskal invoice terbuka
     * terbaru milik pelanggan default agar laporan pelanggan default tidak kosong.
     */
    private function periodFiscalYear(?FiscalYear $preferred, ?Customer $customer): ?FiscalYear
    {
        if ($preferred === null) {
            return null;
        }

        $openInvoicesForCustomer = fn () => CustomerInvoice::query()
            ->whereIn('status', ['sent', 'partially_paid', 'overdue'])
            ->where('amount_due', '>', 0)
            ->when($customer !== null, fn ($query) => $query->where('customer_id', $customer->id));

        $hasOpenInvoiceInPreferred = $openInvoicesForCustomer()
            ->whereBetween('invoice_date', [
                $preferred->start_date->toDateString(),
                $preferred->end_date->toDateString(),
            ])
            ->exists();

        if ($hasOpenInvoiceInPreferred) {
            return $preferred;
        }

        $latestOpenInvoiceDate = $openInvoicesForCustomer()
            ->orderByDesc('invoice_date')
            ->value('invoice_date');

        if ($latestOpenInvoiceDate === null) {
            return $preferred;
        }

        return FiscalYear::query()
            ->where('start_date', '<=', $latestOpenInvoiceDate)
            ->where('end_date', '>=', $latestOpenInvoiceDate)
            ->orderByDesc('start_date')
            ->first() ?? $preferred;
    }

    private function preferredBudget(int $companyId, ?int $fiscalYearId): ?Budget
    {
        $budgets = Budget::query()
            ->when($fiscalYearId !== null, fn ($query) => $query->where('fiscal_year_id', $fiscalYearId));
        CompanyQueryScope::apply($budgets, $companyId);

        $approved = (clone $budgets)
            ->where('status', 'approved')
            ->orderByDesc('approved_at')
            ->orderByDesc('created_at')
            ->first();

        if ($approved !== null) {
            return $approved;
        }

        return $budgets->orderByDesc('created_at')->first();
    }

    private function preferredAccount(?int $fiscalYearId): ?Account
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
            ->first();

        if ($withPostedEntries !== null) {
            return $withPostedEntries;
        }

        $firstCashAccount = (clone $cashAccounts)->orderBy('code')->first();

        if ($firstCashAccount !== null) {
            return $firstCashAccount;
        }

        return Account::query()
            ->where('is_active', true)
            ->where('type', 'asset')
            ->whereDoesntHave('children')
            ->whereHas('journalLines.journalEntry', fn ($query) => $query->where('status', 'posted'))
            ->orderBy('code')
            ->first();
    }

    private function preferredCustomer(): ?Customer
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
            return Customer::query()->find((int) $customerWithInvoices->customer_id);
        }

        return Customer::query()->orderBy('id')->first();
    }
}
