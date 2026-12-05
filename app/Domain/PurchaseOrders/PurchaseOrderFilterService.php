<?php

namespace App\Domain\PurchaseOrders;

use App\Domain\Concerns\BaseFilterService;
use Illuminate\Database\Eloquent\Builder;

class PurchaseOrderFilterService
{
    use BaseFilterService;

    public function applyAdvancedFilters(Builder $query, array $filters): void
    {
        $statuses = array_values(array_filter((array) ($filters['status'] ?? []), fn ($s) => $s !== ''));
        if ($statuses !== []) {
            $query->whereIn('status', $statuses);
        }

        $this->applyConfiguredFilters(
            $query,
            $filters,
            [
                'supplier_id' => 'supplier_id',
                'warehouse_id' => 'warehouse_id',
                'currency' => 'currency',
            ],
            [
                'order_date' => ['from' => 'order_date_from', 'to' => 'order_date_to'],
                'expected_delivery_date' => [
                    'from' => 'expected_delivery_date_from',
                    'to' => 'expected_delivery_date_to',
                ],
            ],
            [
                'grand_total' => ['min' => 'grand_total_min', 'max' => 'grand_total_max'],
            ],
        );
    }

    /**
     * Purchase Order tidak punya kolom branch_id; cabangnya berasal dari warehouse.
     * Null = tanpa batasan (view_all_branches / tanpa cabang).
     */
    public function scopeToBranch(Builder $query, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $query->whereHas('warehouse', fn (Builder $warehouse) => $warehouse->where('branch_id', $branchId));
    }
}
