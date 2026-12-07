<?php

namespace App\Http\Requests\StockMovements;

use App\Http\Requests\BaseListingRequest;
use App\Models\StockMovement;

abstract class AbstractStockMovementListingRequest extends BaseListingRequest
{
    /**
     * @param  array<string, array<int, string>>  $extraRules
     * @return array<string, array<int, string>>
     */
    protected function stockMovementListingRules(array $extraRules = []): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'product_id' => ['nullable', 'integer', 'exists:products,id'],
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'movement_type' => [
                'nullable',
                'string',
                'in:' . implode(',', StockMovement::MOVEMENT_TYPES),
            ],
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            ...$this->listingSortRules(
                'moved_at,movement_type,quantity_in,quantity_out,balance_after,unit_cost,average_cost_after,'
                    . 'reference_number,product_name,warehouse_name,created_by'
            ),
            ...$extraRules,
        ];
    }
}
