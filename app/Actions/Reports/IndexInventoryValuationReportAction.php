<?php

namespace App\Actions\Reports;

use App\Actions\Concerns\InteractsWithInTransitBalance;
use App\Actions\Concerns\InteractsWithStockSnapshotQuery;
use App\Actions\Reports\Concerns\HandlesReportQuery;
use App\Http\Requests\Reports\IndexInventoryValuationReportRequest;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection;

class IndexInventoryValuationReportAction
{
    use HandlesReportQuery;
    use InteractsWithInTransitBalance;
    use InteractsWithStockSnapshotQuery;

    public function execute(IndexInventoryValuationReportRequest $request, ?int $companyId = null): LengthAwarePaginator|Collection
    {
        $stockValueExpr = $this->stockSnapshotValueExpression();
        $query = $this->buildStockSnapshotQuery(includeProductUnit: true);

        CompanyQueryScope::applyColumn($query, 'stock_movements.company_id', $companyId);
        $this->applyStockSnapshotFilters($request, $query);
        $this->applyStockSnapshotSorting($request, $query, $stockValueExpr, 'stock_value');

        return $this->exportOrPaginate($request, $query);
    }

    /**
     * Saldo persediaan dalam perjalanan untuk ditampilkan bersama laporan valuasi (W9-05).
     *
     * @return array{total_items: int, total_quantity: string, total_value: string, rows: array<int, array<string, string|int>>}
     */
    public function inTransitSummary(IndexInventoryValuationReportRequest $request, ?int $companyId = null): array
    {
        return $this->buildInTransitSummary($request, $companyId);
    }
}
