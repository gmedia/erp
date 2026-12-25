<?php

namespace App\Actions\Reports;

use App\Actions\Reports\Concerns\BuildsCustomerInvoiceReportQuery;
use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Actions\Reports\Concerns\SumsReportTotals;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;

class IndexArOutstandingReportAction
{
    use BuildsCustomerInvoiceReportQuery;
    use HandlesReportQuery;
    use SumsReportTotals;

    public function execute(FormRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $this->guardCustomerInvoiceCurrency($request, $companyId, 'AR Outstanding Report');

        $query = $this->buildQuery($companyId);

        $this->applyBaseCustomerInvoiceFilters($request, $query);
        $this->applyOutstandingSorting($request, $query);

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * Total + as-of untuk seluruh hasil filter (bukan satu halaman).
     *
     * @return array{as_of_date: string, totals: array<string, string>}
     */
    public function summarize(FormRequest $request, ?int $companyId = null): array
    {
        $query = $this->buildQuery($companyId);

        $this->applyBaseCustomerInvoiceFilters($request, $query);

        return $this->buildReportSummary($query, ['grand_total', 'amount_received', 'credit_note_amount', 'down_payment_applied', 'amount_due']);
    }

    protected function buildQuery(?int $companyId): Builder
    {
        // Outstanding = invoice yang masih punya saldo tagihan; invoice paid/
        // cancelled/void bukan piutang berjalan (W4-23, sejajar AP Outstanding).
        return $this->buildBaseCustomerInvoiceQuery($companyId)
            ->whereIn('ci.status', ['sent', 'partially_paid', 'overdue'])
            ->where('ci.amount_due', '>', 0)
            ->withCasts($this->getBaseCasts());
    }

    protected function defaultSortBy(): string
    {
        return 'days_overdue';
    }

    protected function sortAliases(): array
    {
        return $this->getBaseSortAliases();
    }

    protected function plainSortableColumns(): array
    {
        return $this->getBasePlainSortableColumns();
    }

    protected function aggregateSortableColumns(): array
    {
        return [];
    }

    protected function fallbackSortBy(): string
    {
        return 'due_date';
    }

    /**
     * Resolves days_overdue sort to due_date with inverted direction:
     * "most overdue first" (desc) == "oldest due first" (asc).
     * All other sort keys delegate to the standard request sorting.
     */
    private function applyOutstandingSorting(FormRequest $request, Builder $query): void
    {
        $sortBy = $request->string('sort_by', $this->defaultSortBy())->toString();

        if ($sortBy === 'days_overdue') {
            $sortDirection = $request->string('sort_direction', 'desc')->toString();
            $invertedDirection = strtolower($sortDirection) === 'asc' ? 'desc' : 'asc';
            $query->orderBy('due_date', $invertedDirection);

            return;
        }

        $this->applyRequestSorting(
            $request,
            $query,
            $this->defaultSortBy(),
            $this->sortAliases(),
            $this->plainSortableColumns(),
            $this->aggregateSortableColumns(),
            $this->fallbackSortBy(),
        );
    }
}
