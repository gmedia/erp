<?php

namespace App\Http\Resources\Marketplace;

use App\Models\MarketplaceProductMapping;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pemetaan produk marketplace (T6C-MKT-PR3, #1462). `ulid` adalah kunci URL publik.
 *
 * @property MarketplaceProductMapping $resource
 *
 * @mixin MarketplaceProductMapping
 */
class MarketplaceProductMappingResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $mapping = $this->resource;

        return [
            'id' => $mapping->id,
            'ulid' => $mapping->ulid,
            'marketplace_connection_id' => $mapping->marketplace_connection_id,
            'product_id' => $mapping->product_id,
            'external_product_id' => $mapping->external_product_id,
            'external_sku' => $mapping->external_sku,
            'safety_buffer_qty' => $mapping->safety_buffer_qty !== null ? (string) $mapping->safety_buffer_qty : null,
            'is_active' => (bool) $mapping->is_active,
            'product' => $mapping->product->only(['id', 'ulid', 'name', 'code']),
            'created_at' => $mapping->created_at?->toIso8601String(),
            'updated_at' => $mapping->updated_at?->toIso8601String(),
        ];
    }
}
