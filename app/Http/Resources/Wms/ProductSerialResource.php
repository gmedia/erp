<?php

namespace App\Http\Resources\Wms;

use App\Models\ProductSerial;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProductSerial $resource
 */
class ProductSerialResource extends JsonResource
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
            'product_lot_id' => $this->resource->product_lot_id,
            'serial_number' => $this->resource->serial_number,
            'status' => $this->resource->status,
            'goods_receipt_item_id' => $this->resource->goods_receipt_item_id,
            'delivery_order_item_id' => $this->resource->delivery_order_item_id,
            'warranty_end_date' => $this->resource->warranty_end_date?->toDateString(),
            'notes' => $this->resource->notes,
            'branch' => $this->whenLoaded('branch', fn (): array => [
                'id' => $this->resource->branch->id,
                'name' => $this->resource->branch->name,
            ]),
            'product' => $this->whenLoaded('product', fn (): array => [
                'id' => $this->resource->product->id,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
                'tracking_mode' => $this->resource->product->tracking_mode,
            ]),
            'warehouse' => $this->whenLoaded('warehouse', fn (): ?array => $this->resource->warehouse === null ? null : [
                'id' => $this->resource->warehouse->id,
                'code' => $this->resource->warehouse->code,
                'name' => $this->resource->warehouse->name,
            ]),
            'lot' => $this->whenLoaded('lot', fn (): ?array => $this->resource->lot === null ? null : [
                'id' => $this->resource->lot->id,
                'ulid' => $this->resource->lot->ulid,
                'lot_number' => $this->resource->lot->lot_number,
                'expiry_date' => $this->resource->lot->expiry_date?->toDateString(),
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
