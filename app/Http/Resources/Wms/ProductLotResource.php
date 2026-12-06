<?php

namespace App\Http\Resources\Wms;

use App\Models\ProductLot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProductLot $resource
 */
class ProductLotResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'company_id' => $this->resource->company_id,
            'branch_id' => $this->resource->branch_id,
            'product_id' => $this->resource->product_id,
            'warehouse_id' => $this->resource->warehouse_id,
            'lot_number' => $this->resource->lot_number,
            'manufacture_date' => $this->resource->manufacture_date?->toDateString(),
            'expiry_date' => $this->resource->expiry_date?->toDateString(),
            'qty_on_hand' => $this->resource->qty_on_hand,
            'qty_reserved' => $this->resource->qty_reserved,
            'available_quantity' => $this->resource->availableQuantity(),
            'unit_cost' => $this->resource->unit_cost,
            'status' => $this->resource->status,
            'notes' => $this->resource->notes,
            'serials_count' => $this->whenCounted('serials'),
            'branch' => $this->whenLoaded('branch', fn (): array => [
                'id' => $this->resource->branch->id,
                'name' => $this->resource->branch->name,
            ]),
            'product' => $this->whenLoaded('product', fn (): array => [
                'id' => $this->resource->product->id,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
                'tracking_mode' => $this->resource->product->tracking_mode,
                'picking_strategy' => $this->resource->product->picking_strategy,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn (): array => [
                'id' => $this->resource->warehouse->id,
                'code' => $this->resource->warehouse->code,
                'name' => $this->resource->warehouse->name,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
