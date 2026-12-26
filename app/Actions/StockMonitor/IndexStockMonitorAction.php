<?php

namespace App\Actions\StockMonitor;

use App\Actions\Concerns\InteractsWithExportableQuery;
use App\Actions\Concerns\InteractsWithInTransitBalance;
use App\Actions\Concerns\InteractsWithStockSnapshotQuery;
use App\Http\Requests\StockMonitor\IndexStockMonitorRequest;
use App\Models\StockMovement;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;

class IndexStockMonitorAction
{
    use InteractsWithExportableQuery;
    use InteractsWithInTransitBalance;
    use InteractsWithStockSnapshotQuery;

    public function execute(IndexStockMonitorRequest $request, ?int $companyId = null): array
    {
        $stockValueExpr = $this->stockSnapshotValueExpression();
        $query = $this->buildStockSnapshotQuery();

        CompanyQueryScope::applyColumn($query, 'stock_movements.company_id', $companyId);
        $this->applyStockSnapshotFilters($request, $query);

        if ($request->filled('low_stock_threshold')) {
            $query->where('stock_movements.balance_after', '<=', $request->float('low_stock_threshold'));
        }

        // Ringkasan dihitung sekali via GROUP BY leaf (warehouse, category, branch) di SQL;
        // hasil leaf (<= jumlah pasangan produk-gudang) dilipat di PHP ke breakdown dan total,
        // sehingga subquery latest snapshot tidak dijalankan ulang untuk tiap blok ringkasan.
        $summary = $this->buildSummaryAggregates($request, $query, $stockValueExpr);
        $summary['in_transit'] = $this->buildInTransitSummary($request, $companyId);

        $this->applyStockSnapshotSorting($request, $query, $stockValueExpr, 'quantity_on_hand');

        // total_items pada summary memakai filter yang persis sama dengan paginator,
        // jadi dipakai ulang untuk paginator (menghindari query COUNT snapshot kedua).
        $perPage = max(1, (int) $request->get('per_page', 15));
        $page = max(1, Paginator::resolveCurrentPage('page'));
        $items = (clone $query)->forPage($page, $perPage)->get();

        $stocks = (new LengthAwarePaginator($items, $summary['total_items'], $perPage, $page, [
            'path' => Paginator::resolveCurrentPath(),
            'pageName' => 'page',
        ]))->withQueryString();

        return [
            'stocks' => $stocks,
            'summary' => $summary,
        ];
    }

    /**
     * @param  Builder<StockMovement>  $query
     * @return array<string, mixed>
     */
    private function buildSummaryAggregates(IndexStockMonitorRequest $request, Builder $query, string $stockValueExpr): array
    {
        $threshold = $request->float('low_stock_threshold', 10);

        $rows = (clone $query)
            ->setEagerLoads([])
            ->reorder()
            ->select([])
            ->selectRaw('warehouses.name as warehouse_name, product_categories.name as category_name, branches.name as branch_name')
            ->selectRaw('COUNT(*) as group_items')
            ->selectRaw('COALESCE(SUM(stock_movements.balance_after), 0) as group_quantity')
            ->selectRaw('COALESCE(SUM(' . $stockValueExpr . '), 0) as group_value')
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN stock_movements.balance_after <= ? THEN 1 ELSE 0 END), 0) as group_low_items',
                [$threshold],
            )
            ->groupByRaw('warehouses.id, warehouses.name, product_categories.id, product_categories.name, branches.id, branches.name')
            ->get();

        $byWarehouse = [];
        $byCategory = [];
        $byBranch = [];
        $totalItems = 0;
        $lowStockItems = 0;
        $totalQuantity = '0';
        $totalValue = '0';

        foreach ($rows as $row) {
            $items = (int) $row->getAttribute('group_items');
            $quantity = (string) $row->getAttribute('group_quantity');
            $value = (string) $row->getAttribute('group_value');

            $totalItems += $items;
            $lowStockItems += (int) $row->getAttribute('group_low_items');
            $totalQuantity = bcadd($totalQuantity, $quantity, 2);
            $totalValue = bcadd($totalValue, $value, 2);

            $this->accumulateGroup($byWarehouse, (string) ($row->getAttribute('warehouse_name') ?? ''), $quantity, $value);
            $this->accumulateGroup($byCategory, (string) ($row->getAttribute('category_name') ?? ''), $quantity, $value);
            $this->accumulateGroup($byBranch, (string) ($row->getAttribute('branch_name') ?? ''), $quantity, $value);
        }

        return [
            'total_items' => $totalItems,
            'total_quantity' => $this->formatAggregateNumber($totalQuantity),
            'total_stock_value' => $this->formatAggregateNumber($totalValue),
            'low_stock_items' => $lowStockItems,
            'by_warehouse' => $this->normalizeGroups($byWarehouse),
            'by_category' => $this->normalizeGroups($byCategory),
            'by_branch' => $this->normalizeGroups($byBranch),
        ];
    }

    /**
     * @param  array<string, array{name: string, quantity: string, value: string}>  $groups
     */
    private function accumulateGroup(array &$groups, string $rawName, string $quantity, string $value): void
    {
        $name = $rawName !== '' ? $rawName : '-';

        if (! isset($groups[$name])) {
            $groups[$name] = ['name' => $name, 'quantity' => '0', 'value' => '0'];
        }

        $groups[$name]['quantity'] = bcadd($groups[$name]['quantity'], $quantity, 2);
        $groups[$name]['value'] = bcadd($groups[$name]['value'], $value, 2);
    }

    /**
     * @param  array<string, array{name: string, quantity: string, value: string}>  $groups
     * @return list<array{name: string, quantity: string, value: string}>
     */
    private function normalizeGroups(array $groups): array
    {
        $result = [];

        foreach ($groups as $group) {
            $result[] = [
                'name' => $group['name'],
                'quantity' => $this->formatAggregateNumber($group['quantity']),
                'value' => $this->formatAggregateNumber($group['value']),
            ];
        }

        return $result;
    }

    /**
     * Samakan format lama `(string) $collection->sum(...)`: string numerik jadi int/float PHP
     * (mis. '10.00' -> '10', '10.50' -> '10.5', kosong -> '0').
     */
    private function formatAggregateNumber(string $value): string
    {
        return (string) (float) $value;
    }
}
