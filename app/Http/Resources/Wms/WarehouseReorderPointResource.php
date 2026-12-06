<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehouseReorderPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property WarehouseReorderPoint $resource
 */
class WarehouseReorderPointResource extends JsonResource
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
            'warehouse_id' => $this->resource->warehouse_id,
            'product_id' => $this->resource->product_id,
            'preferred_supplier_id' => $this->resource->preferred_supplier_id,
            'min_qty' => $this->resource->min_qty,
            'max_qty' => $this->resource->max_qty,
            'reorder_qty' => $this->resource->reorder_qty,
            'lead_time_days' => $this->resource->lead_time_days,
            'is_active' => $this->resource->is_active,
            'notes' => $this->resource->notes,
            'branch' => $this->whenLoaded('branch', fn (): ?array => $this->resource->branch === null ? null : [
                'id' => $this->resource->branch->id,
                'name' => $this->resource->branch->name,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn (): ?array => $this->resource->warehouse === null ? null : [
                'id' => $this->resource->warehouse->id,
                'name' => $this->resource->warehouse->name,
                'code' => $this->resource->warehouse->code,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->resource->product === null ? null : [
                'id' => $this->resource->product->id,
                'name' => $this->resource->product->name,
                'code' => $this->resource->product->code,
                'unit_id' => $this->resource->product->unit_id,
            ]),
            'preferred_supplier' => $this->whenLoaded('preferredSupplier', fn (): ?array => $this->resource->preferredSupplier === null ? null : [
                'id' => $this->resource->preferredSupplier->id,
                'name' => $this->resource->preferredSupplier->name,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
