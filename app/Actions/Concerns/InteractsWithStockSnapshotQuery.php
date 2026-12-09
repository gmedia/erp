<?php

namespace App\Actions\Concerns;

use App\Models\StockMovement;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

trait InteractsWithStockSnapshotQuery
{
    /**
     * Allowlist kolom urut snapshot stok (selaras FormRequest `product_name,...,moved_at`).
     *
     * @var list<string>
     */
    private const STOCK_SNAPSHOT_SORTABLE = [
        'product_name',
        'warehouse_name',
        'branch_name',
        'category_name',
        'quantity_on_hand',
        'average_cost',
        'stock_value',
        'moved_at',
    ];

    protected function stockSnapshotValueExpression(): string
    {
        return 'stock_movements.balance_after * COALESCE(stock_movements.average_cost_after, products.cost)';
    }

    /**
     * @return Builder<StockMovement>
     */
    protected function buildStockSnapshotQuery(bool $includeProductUnit = false): Builder
    {
        $stockValueExpr = $this->stockSnapshotValueExpression();

        return $this->stockMovementModelClass()::query()
            ->whereIn('stock_movements.id', $this->latestStockMovementIdsQuery())
            ->with($this->stockSnapshotRelations($includeProductUnit))
            ->join('products', 'stock_movements.product_id', '=', 'products.id')
            ->join('warehouses', 'stock_movements.warehouse_id', '=', 'warehouses.id')
            ->leftJoin('branches', 'warehouses.branch_id', '=', 'branches.id')
            ->leftJoin('product_categories', 'products.product_category_id', '=', 'product_categories.id')
            ->select([
                'stock_movements.*',
                DB::raw('stock_movements.balance_after as quantity_on_hand'),
                DB::raw('COALESCE(stock_movements.average_cost_after, products.cost) as average_cost'),
                DB::raw('(' . $this->stockSnapshotValueExpression() . ') as stock_value'),
                DB::raw('products.name as product_name'),
                DB::raw('warehouses.name as warehouse_name'),
                DB::raw('branches.name as branch_name'),
                DB::raw('product_categories.name as category_name'),
            ])
            ->withCasts([
                'quantity_on_hand' => 'decimal:2',
                'average_cost' => 'decimal:2',
                'stock_value' => 'decimal:2',
            ]);
    }

    /**
     * @return Builder<StockMovement>
     */
    /**
     * Latest movement per (product, warehouse) by (moved_at, id) — the same
     * ordering the movement ledger and balance chain use. Using MAX(id) alone
     * picks the wrong row when documents are posted out of chronological
     * order (W7-04).
     */
    protected function latestStockMovementIdsQuery(): Builder
    {
        return $this->stockMovementModelClass()::query()
            ->from('stock_movements as sm_latest')
            ->select('sm_latest.id')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.product_id', 'sm_latest.product_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm_latest.warehouse_id')
                    ->where(function ($inner): void {
                        $inner->whereColumn('sm_newer.moved_at', '>', 'sm_latest.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm_latest.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm_latest.id');
                            });
                    });
            });
    }

    protected function applyStockSnapshotFilters(Request $request, Builder $query): void
    {
        if ($request->filled('product_id')) {
            $query->where('stock_movements.product_id', $request->integer('product_id'));
        }

        if ($request->filled('warehouse_id')) {
            $query->where('stock_movements.warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('branch_id')) {
            $query->where('warehouses.branch_id', $request->integer('branch_id'));
        }

        if ($request->filled('category_id')) {
            $query->where('products.product_category_id', $request->integer('category_id'));
        }

        if (! $request->filled('search')) {
            return;
        }

        $search = $request->string('search')->toString();
        $query->where(function (Builder $builder) use ($search) {
            $builder->where('products.name', 'like', '%' . $search . '%')
                ->orWhere('products.code', 'like', '%' . $search . '%')
                ->orWhere('warehouses.name', 'like', '%' . $search . '%')
                ->orWhere('warehouses.code', 'like', '%' . $search . '%')
                ->orWhere('branches.name', 'like', '%' . $search . '%')
                ->orWhere('product_categories.name', 'like', '%' . $search . '%');
        });
    }

    protected function applyStockSnapshotSorting(
        Request $request,
        Builder $query,
        string $stockValueExpr,
        string $defaultSortBy
    ): void {
        // Defense-in-depth (#1181): kolom urut selalu dicocokkan ke allowlist eksplisit di sini, tidak hanya
        // bergantung pada FormRequest pemanggil; arah dinormalisasi ketat.
        $sortBy = $request->string('sort_by', $defaultSortBy)->toString();
        $sortDirection = strtolower($request->string('sort_direction', 'desc')->toString()) === 'desc' ? 'desc' : 'asc';

        if ($sortBy === 'product_category_name') {
            $sortBy = 'category_name';
        }

        if (! in_array($sortBy, self::STOCK_SNAPSHOT_SORTABLE, true)) {
            $sortBy = $defaultSortBy;
        }

        if ($sortBy === 'product_name') {
            $query->orderBy('products.name', $sortDirection);

            return;
        }

        if ($sortBy === 'warehouse_name') {
            $query->orderBy('warehouses.name', $sortDirection);

            return;
        }

        if ($sortBy === 'branch_name') {
            $query->orderBy('branches.name', $sortDirection);

            return;
        }

        if ($sortBy === 'category_name') {
            $query->orderBy('product_categories.name', $sortDirection);

            return;
        }

        if ($sortBy === 'stock_value') {
            $query->orderByRaw($stockValueExpr . ' ' . $sortDirection);

            return;
        }

        if ($sortBy === 'quantity_on_hand') {
            $query->orderBy('stock_movements.balance_after', $sortDirection);

            return;
        }

        if ($sortBy === 'average_cost') {
            $query->orderByRaw('COALESCE(stock_movements.average_cost_after, products.cost) ' . $sortDirection);

            return;
        }

        $query->orderBy('stock_movements.moved_at', $sortDirection);
    }

    /**
     * @return class-string<StockMovement>
     */
    protected function stockMovementModelClass(): string
    {
        return StockMovement::class;
    }

    /**
     * @return array<int, string>
     */
    private function stockSnapshotRelations(bool $includeProductUnit): array
    {
        $relations = [
            'product.category',
            'warehouse.branch',
        ];

        if ($includeProductUnit) {
            $relations[] = 'product.unit';
        }

        return $relations;
    }
}
