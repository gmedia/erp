<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehouseReorderPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Baris peringatan ATP rendah. Resource menerima array hasil CheckReorderPointsAction.
 *
 * @property array<string, mixed> $resource
 */
class LowStockAlertResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WarehouseReorderPoint $point */
        $point = $this->resource['reorder_point'];

        return [
            'id' => $point->id,
            'ulid' => $point->ulid,
            'company_id' => $point->company_id,
            'branch_id' => $point->branch_id,
            'warehouse_id' => $point->warehouse_id,
            'product_id' => $point->product_id,
            'preferred_supplier_id' => $point->preferred_supplier_id,
            'min_qty' => $point->min_qty,
            'max_qty' => $point->max_qty,
            'reorder_qty' => $point->reorder_qty,
            'lead_time_days' => $point->lead_time_days,
            'on_hand_qty' => $this->resource['on_hand_qty'],
            'reserved_qty' => $this->resource['reserved_qty'],
            'available_to_promise' => $this->resource['available_to_promise'],
            'shortfall_qty' => $this->resource['shortfall_qty'],
            'suggested_reorder_qty' => $this->resource['suggested_reorder_qty'],
            'branch' => $point->branch === null ? null : [
                'id' => $point->branch->id,
                'name' => $point->branch->name,
            ],
            'warehouse' => $point->warehouse === null ? null : [
                'id' => $point->warehouse->id,
                'name' => $point->warehouse->name,
                'code' => $point->warehouse->code,
            ],
            'product' => $point->product === null ? null : [
                'id' => $point->product->id,
                'name' => $point->product->name,
                'code' => $point->product->code,
                'unit_id' => $point->product->unit_id,
            ],
            'preferred_supplier' => $point->preferredSupplier === null ? null : [
                'id' => $point->preferredSupplier->id,
                'name' => $point->preferredSupplier->name,
            ],
        ];
    }
}
