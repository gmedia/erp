<?php

namespace App\Http\Resources;

use App\Models\ProductPrice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProductPrice $resource
 *
 * @mixin ProductPrice
 */
class ProductPriceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'product' => [
                'id' => $this->resource->product_id,
                'name' => $this->resource->product->name,
                'code' => $this->resource->product->code,
            ],
            'customer_category' => $this->resource->customer_category_id ? [
                'id' => $this->resource->customer_category_id,
                'name' => $this->resource->customerCategory?->name,
            ] : null,
            'branch' => $this->resource->branch_id ? [
                'id' => $this->resource->branch_id,
                'name' => $this->resource->branch?->name,
            ] : null,
            'company_id' => $this->resource->company_id,
            'price' => (string) $this->resource->price,
            'min_qty' => (string) $this->resource->min_qty,
            'currency' => $this->resource->currency,
            'is_tax_inclusive' => (bool) $this->resource->is_tax_inclusive,
            'priority' => (int) $this->resource->priority,
            'is_active' => (bool) $this->resource->is_active,
            'effective_from' => $this->resource->effective_from->toDateString(),
            'effective_until' => $this->resource->effective_until?->toDateString(),
            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];
    }
}
