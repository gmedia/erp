<?php

namespace App\Http\Resources\Products;

use App\Http\Resources\Concerns\ExposesCustomFields;
use App\Models\Product;
use App\Models\ProductVariantGroup;
use Illuminate\Http\Resources\Json\JsonResource;

/** @property Product $resource */
/**
 * @mixin Product
 */
class ProductResource extends JsonResource
{
    use ExposesCustomFields;

    /** Relasi untuk halaman detail; hanya di sini produk lain di grup varian ikut dimuat. */
    public const DETAIL_RELATIONS = ['category', 'unit', 'branch', 'unitConversions.unit', 'variantGroup.products'];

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
            'variant_group' => $this->whenLoaded('variantGroup', fn (ProductVariantGroup $group): array => [
                'ulid' => $group->ulid,
                'name' => $group->name,
                'options' => $group->options,
            ]),
            'variant_combination' => $this->whenLoaded('variantGroup', fn (ProductVariantGroup $group): array => $this->combination($group, $this->resource)),
            'variants' => $this->when($this->hasLoadedSiblings(), fn (): array => $this->siblings()),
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

    private function hasLoadedSiblings(): bool
    {
        return $this->resource->relationLoaded('variantGroup')
            && ($this->resource->variantGroup === null || $this->resource->variantGroup->relationLoaded('products'));
    }

    /**
     * Varian lain di grup yang sama; kosong bila produk ini tidak punya varian.
     *
     * @return list<array<string, mixed>>
     */
    private function siblings(): array
    {
        $group = $this->resource->variantGroup;

        return $group === null ? [] : $group->products
            ->where('id', '!=', $this->resource->id)
            ->map(fn (Product $product): array => [
                'ulid' => $product->ulid,
                'code' => $product->code,
                'name' => $product->name,
                'combination' => $this->combination($group, $product),
                'status' => $product->status,
            ])->values()->all();
    }

    /**
     * @return list<array{option: string, value: string}>
     */
    private function combination(ProductVariantGroup $group, Product $product): array
    {
        return array_map(
            static fn (array $option, string $value): array => ['option' => $option['name'], 'value' => $value],
            $group->options,
            $product->variant_values ?? [],
        );
    }
}
