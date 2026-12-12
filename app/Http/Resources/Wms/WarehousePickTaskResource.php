<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehousePickTask;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource tugas picking (T5C1-PR4, #1317).
 *
 * @property WarehousePickTask $resource
 */
class WarehousePickTaskResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'warehouse_pick_wave_id' => $this->resource->warehouse_pick_wave_id,
            'delivery_order_id' => $this->resource->delivery_order_id,
            'delivery_order_item_id' => $this->resource->delivery_order_item_id,
            'product_id' => $this->resource->product_id,
            'product_lot_id' => $this->resource->product_lot_id,
            'source_bin_id' => $this->resource->source_bin_id,
            'target_staging_bin_id' => $this->resource->target_staging_bin_id,
            'pick_sequence' => $this->resource->pick_sequence,
            'requested_qty' => $this->resource->requested_qty,
            'picked_qty' => $this->resource->picked_qty,
            'status' => $this->resource->status,
            'picked_by_user_id' => $this->resource->picked_by_user_id,
            'picked_at' => $this->resource->picked_at,
            'delivery_order' => $this->whenLoaded('deliveryOrder', fn (): ?array => $this->resource->deliveryOrder === null ? null : [
                'id' => $this->resource->deliveryOrder->id,
                'ulid' => $this->resource->deliveryOrder->ulid,
                'delivery_number' => $this->resource->deliveryOrder->delivery_number,
            ]),
            'product' => $this->whenLoaded('product', fn (): array => [
                'id' => $this->resource->product->id,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
            ]),
            'lot' => $this->whenLoaded('lot', fn (): ?array => $this->resource->lot === null ? null : [
                'id' => $this->resource->lot->id,
                'lot_number' => $this->resource->lot->lot_number,
                'expiry_date' => $this->resource->lot->expiry_date,
            ]),
            'source_bin' => $this->whenLoaded('sourceBin', fn (): array => [
                'id' => $this->resource->sourceBin->id,
                'ulid' => $this->resource->sourceBin->ulid,
                'code' => $this->resource->sourceBin->code,
                'barcode' => $this->resource->sourceBin->barcode,
            ]),
            'target_staging_bin' => $this->whenLoaded('targetStagingBin', fn (): ?array => $this->resource->targetStagingBin === null ? null : [
                'id' => $this->resource->targetStagingBin->id,
                'ulid' => $this->resource->targetStagingBin->ulid,
                'code' => $this->resource->targetStagingBin->code,
            ]),
            'picked_by' => $this->whenLoaded('pickedBy', fn (): ?array => $this->resource->pickedBy === null ? null : [
                'id' => $this->resource->pickedBy->id,
                'name' => $this->resource->pickedBy->name,
            ]),
            'allocations' => WarehousePickTaskAllocationResource::collection($this->whenLoaded('allocations')),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
