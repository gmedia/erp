<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\BuildsCustomerInvoiceReportQuery;
use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

class IndexCustomerStatementReportAction
{
    use BuildsCustomerInvoiceReportQuery;
    use HandlesReportQuery;

    public function execute(FormRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $query = $this->buildQuery($request, $companyId);

        $this->applyCustomerStatementReportFilters($request, $query);
        $this->applyRequestSorting(
            $request,
            $query,
            $this->defaultSortBy(),
            $this->sortAliases(),
            $this->plainSortableColumns(),
            $this->aggregateSortableColumns(),
            $this->fallbackSortBy(),
        );

        return $this->exportOrPaginate($request, $query);
    }

    protected function buildQuery(FormRequest $request, ?int $companyId): Builder
    {
        $opening = $this->openingBalanceQuery($request, $companyId);

        return $this->buildBaseCustomerInvoiceQuery(
            $companyId,
            [$this->runningBalanceSelectSql($opening)],
            $opening?->getBindings() ?? [],
        )
            // Running balance hanya transaksi piutang berjalan (W5-14).
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue'])
            ->where('ci.amount_due', '>', 0)
            ->withCasts(array_merge($this->getBaseCasts(), [
                'running_balance' => 'decimal:2',
            ]));
    }

    protected function applyCustomerStatementReportFilters(FormRequest $request, Builder $query): void
    {
        if ($request->filled('customer_id')) {
            $query->where('ci.customer_id', $request->integer('customer_id'));
        }

        if ($request->integer('branch_id') > 0) {
            $query->where('ci.branch_id', $request->integer('branch_id'));
        }

        $this->applyDateRangeFilter($request, $query, 'ci.invoice_date');
        $this->applySearchFilter($request, $query, ['ci.invoice_number']);
    }

    protected function defaultSortBy(): string
    {
        return 'invoice_date';
    }

    protected function sortAliases(): array
    {
        return [
            'customer_invoice_invoice_number' => 'invoice_number',
            'customer_invoice_invoice_date' => 'invoice_date',
            'customer_invoice_due_date' => 'due_date',
            'customer_invoice_status' => 'status',
            'customer_name' => 'customer_name',
            'branch_name' => 'branch_name',
        ];
    }

    protected function plainSortableColumns(): array
    {
        return [
            'invoice_number',
            'invoice_date',
            'due_date',
            'status',
            'customer_name',
            'branch_name',
            'grand_total',
            'amount_received',
            'credit_note_amount',
            'down_payment_applied',
            'amount_due',
        ];
    }

    protected function aggregateSortableColumns(): array
    {
        return [
            'running_balance',
        ];
    }

    protected function fallbackSortBy(): string
    {
        return $this->defaultSortBy();
    }

    /**
     * Saldo awal per customer: piutang berjalan sebelum start_date, dalam batas perusahaan
     * dan cabang yang sama dengan baris laporan. Null bila start_date tidak diisi.
     */
    private function openingBalanceQuery(FormRequest $request, ?int $companyId): ?QueryBuilder
    {
        if (! $request->filled('start_date')) {
            return null;
        }

        $query = DB::table('customer_invoices as prior')
            ->selectRaw('SUM(prior.amount_due)')
            ->whereColumn('prior.customer_id', 'ci.customer_id')
            ->whereIn('prior.status', ['sent', 'partially_paid', 'overdue'])
            ->where('prior.amount_due', '>', 0)
            ->where('prior.invoice_date', '<', $request->string('start_date')->toString());

        CompanyQueryScope::applyColumn($query, 'prior.company_id', $companyId);

        if (($branchId = $request->integer('branch_id')) > 0) {
            $query->where('prior.branch_id', $branchId);
        }

        return $query;
    }

    /**
     * Saldo berjalan per customer, dengan saldo awal (bila ada) sebagai titik awal.
     */
    private function runningBalanceSelectSql(?QueryBuilder $opening): string
    {
        $window = 'SUM(ci.amount_due) OVER (
            PARTITION BY ci.customer_id
            ORDER BY ci.invoice_date, ci.id
            ROWS BETWEEN UNBOUNDED PRECEDING AND CURRENT ROW
        )';

        if ($opening === null) {
            return $window . ' as running_balance';
        }

        return 'COALESCE((' . $opening->toSql() . '), 0) + ' . $window . ' as running_balance';
    }
}
