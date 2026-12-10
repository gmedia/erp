<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehousePickTaskAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource alokasi sortasi batch picking (T5C1-PR5, #1318).
 *
 * @property WarehousePickTaskAllocation $resource
 */
class WarehousePickTaskAllocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'warehouse_pick_task_id' => $this->resource->warehouse_pick_task_id,
            'delivery_order_id' => $this->resource->delivery_order_id,
            'delivery_order_item_id' => $this->resource->delivery_order_item_id,
            'target_staging_bin_id' => $this->resource->target_staging_bin_id,
            'allocated_qty' => $this->resource->allocated_qty,
            'sorted_qty' => $this->resource->sorted_qty,
            'status' => $this->resource->status,
            'sorted_by_user_id' => $this->resource->sorted_by_user_id,
            'sorted_at' => $this->resource->sorted_at,
            'delivery_order' => $this->whenLoaded('deliveryOrder', fn (): ?array => $this->resource->deliveryOrder === null ? null : [
                'id' => $this->resource->deliveryOrder->id,
                'ulid' => $this->resource->deliveryOrder->ulid,
                'delivery_number' => $this->resource->deliveryOrder->delivery_number,
            ]),
            'target_staging_bin' => $this->whenLoaded('targetStagingBin', fn (): ?array => $this->resource->targetStagingBin === null ? null : [
                'id' => $this->resource->targetStagingBin->id,
                'ulid' => $this->resource->targetStagingBin->ulid,
                'code' => $this->resource->targetStagingBin->code,
                'barcode' => $this->resource->targetStagingBin->barcode,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
