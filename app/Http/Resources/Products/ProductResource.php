<?php

namespace App\Http\Resources\Products;

use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Models\Product;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Product $resource */
/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    use ExposesCustomFields;

    public function toArray($request): array
    {
        $data = [
            'id' => $this->resource->id,
            'ulid' => $this->resource->ulid,
            'code' => $this->resource->code,
            'name' => $this->resource->name,
            'description' => $this->resource->description,
            'type' => $this->resource->type,

            'category' => [
                'id' => $this->resource->product_category_id,
                'name' => $this->resource->category?->name,
            ],
            'unit' => [
                'id' => $this->resource->unit_id,
                'name' => $this->resource->unit?->name,
                'symbol' => $this->resource->unit?->symbol,
            ],
            'unit_conversions' => $this->whenLoaded('unitConversions', fn () => $this->resource->unitConversions->map(fn ($row): array => [
                'unit_id' => $row->unit_id,
                'unit_name' => $row->unit->name,
                'factor' => (string) $row->factor,
            ])->values()->all()),
            'branch' => $this->resource->branch_id ? [
                'id' => $this->resource->branch_id,
                'name' => $this->resource->branch?->name,
            ] : null,

            'cost' => (string) $this->resource->cost,
            'selling_price' => (string) $this->resource->selling_price,

            'billing_model' => $this->resource->billing_model,

            'status' => $this->resource->status,
            'notes' => $this->resource->notes,

            'created_at' => $this->resource->created_at?->toIso8601String(),
            'updated_at' => $this->resource->updated_at?->toIso8601String(),
        ];

        $customFields = $this->customFieldsPayload($request);

        if ($customFields !== null) {
            $data['custom_fields'] = $customFields;
        }

        return $data;
    }

    protected function customFieldEntity(): string
    {
        return 'products';
    }
}
