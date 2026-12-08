<?php

namespace App\Actions\Wms;

use App\Models\User;
use App\Models\WarehouseReorderPoint;
use App\Support\Access\BranchScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Daftar titik pemesanan ulang (T2B-PR5, #1000) dengan pencarian, filter, dan sort whitelist.
 */
class IndexWarehouseReorderPointsAction
{
    private const DEFAULT_PER_PAGE = 15;

    private const MAX_PER_PAGE = 100;

    /**
     * Kolom yang boleh dipakai untuk sort. Kunci = nilai query `sort`, nilai = kolom SQL.
     *
     * @var array<string, string>
     */
    private const SORTABLE = [
        'id' => 'warehouse_reorder_points.id',
        'min_qty' => 'warehouse_reorder_points.min_qty',
        'reorder_qty' => 'warehouse_reorder_points.reorder_qty',
        'lead_time_days' => 'warehouse_reorder_points.lead_time_days',
        'created_at' => 'warehouse_reorder_points.created_at',
    ];

    public function __construct(
        private readonly BranchScopeResolver $branchScope,
    ) {}

    /**
     * @return LengthAwarePaginator<int, WarehouseReorderPoint>
     */
    public function execute(Request $request, User $user, ?int $companyId = null): LengthAwarePaginator
    {
        $requestedBranchId = $request->filled('branch_id') ? $request->integer('branch_id') : null;
        $scopedBranchId = $this->branchScope->resolve($user, $requestedBranchId);

        $query = WarehouseReorderPoint::query()
            ->with(['branch', 'warehouse', 'product', 'preferredSupplier']);

        CompanyQueryScope::apply($query, $companyId);

        if ($scopedBranchId !== null) {
            $query->where('warehouse_reorder_points.branch_id', $scopedBranchId);
        }

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_reorder_points.warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('product_id')) {
            $query->where('warehouse_reorder_points.product_id', $request->integer('product_id'));
        }

        if ($request->filled('is_active')) {
            $query->where('warehouse_reorder_points.is_active', $request->boolean('is_active'));
        }

        $query->search($this->stringParam($request, 'search'));
        $this->applySort($query, $request);

        $perPage = min(max($request->integer('per_page', self::DEFAULT_PER_PAGE), 1), self::MAX_PER_PAGE);

        return $query->paginate($perPage)->withQueryString();
    }

    /**
     * @param  Builder<WarehouseReorderPoint>  $query
     */
    private function applySort(Builder $query, Request $request): void
    {
        $sortKey = $this->stringParam($request, 'sort', 'id');
        $column = self::SORTABLE[$sortKey] ?? self::SORTABLE['id'];
        $direction = strtolower($this->stringParam($request, 'direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $query->orderBy($column, $direction)->orderBy('warehouse_reorder_points.id', 'asc');
    }

    /**
     * Parameter query string harus string. Array (`?search[]=x`) dan tipe lain dianggap default.
     */
    private function stringParam(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : $default;
    }
}
