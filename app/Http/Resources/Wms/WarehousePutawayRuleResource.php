<?php

namespace App\Http\Resources\Wms;

use App\Models\WarehousePutawayRule;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource aturan directed putaway (T5C1-PR2, #1310).
 *
 * `id` numerik tetap tersedia untuk payload FK; `ulid` dipakai di URL.
 *
 * @property WarehousePutawayRule $resource
 */
class WarehousePutawayRuleResource extends JsonResource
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
            'warehouse_id' => $this->resource->warehouse_id,
            'name' => $this->resource->name,
            'priority' => $this->resource->priority,
            'product_category_id' => $this->resource->product_category_id,
            'product_id' => $this->resource->product_id,
            'required_temperature_class' => $this->resource->required_temperature_class,
            'target_zone_id' => $this->resource->target_zone_id,
            'target_bin_type' => $this->resource->target_bin_type,
            'prefer_same_product_bin' => $this->resource->prefer_same_product_bin,
            'prefer_same_lot_bin' => $this->resource->prefer_same_lot_bin,
            'is_active' => $this->resource->is_active,
            'warehouse' => $this->whenLoaded('warehouse', fn (): array => [
                'id' => $this->resource->warehouse->id,
                'ulid' => $this->resource->warehouse->ulid,
                'code' => $this->resource->warehouse->code,
                'name' => $this->resource->warehouse->name,
            ]),
            'product_category' => $this->whenLoaded('productCategory', fn (): ?array => $this->resource->productCategory === null ? null : [
                'id' => $this->resource->productCategory->id,
                'name' => $this->resource->productCategory->name,
            ]),
            'product' => $this->whenLoaded('product', fn (): ?array => $this->resource->product === null ? null : [
                'id' => $this->resource->product->id,
                'ulid' => $this->resource->product->ulid,
                'code' => $this->resource->product->code,
                'name' => $this->resource->product->name,
            ]),
            'target_zone' => $this->whenLoaded('targetZone', fn (): ?array => $this->resource->targetZone === null ? null : [
                'id' => $this->resource->targetZone->id,
                'ulid' => $this->resource->targetZone->ulid,
                'code' => $this->resource->targetZone->code,
                'name' => $this->resource->targetZone->name,
            ]),
            'created_at' => $this->resource->created_at,
            'updated_at' => $this->resource->updated_at,
        ];
    }
}
