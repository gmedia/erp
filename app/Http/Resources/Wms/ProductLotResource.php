<?php

namespace App\Http\Resources\Wms;

use App\Http\Resources\Wms\Concerns\FormatsWmsRelations;
use App\Models\ProductLot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProductLot $resource
 */
class ProductLotResource extends JsonResource
{
    use FormatsWmsRelations;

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
            'branch' => $this->whenLoaded('branch', fn (): ?array => $this->formatBranch($this->resource->branch)),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->formatProduct($this->resource->product)),
            'warehouse' => $this->whenLoaded('warehouse', fn (): ?array => $this->formatWarehouse($this->resource->warehouse)),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
