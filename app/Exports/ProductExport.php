<?php

namespace App\Exports;

use App\Exports\Concerns\BaseExport;
use App\Exports\Concerns\ExportsNumberFormats;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;

class ProductExport extends BaseExport implements WithColumnFormatting
{
    use ExportsNumberFormats;

    public function query(): Builder
    {
        $query = Product::query()->with(['category', 'unit', 'branch', 'variantGroup']);

        $this->applyConfiguredFilters($query, $this->filters, ['name', 'code', 'description'], [
            'product_category_id' => 'product_category_id',
            'unit_id' => 'unit_id',
            'branch_id' => 'branch_id',
            'type' => 'type',
            'status' => 'status',
            'billing_model' => 'billing_model',
        ], [], ['code', 'name', 'type', 'cost', 'selling_price', 'status', 'created_at']);

        return $query;
    }

    /**
     * @return array<string, callable(mixed): mixed>
     */
    protected function columns(): array
    {
        return [
            'ID' => fn (Product $product): mixed => $product->id,
            'Code' => fn (Product $product): mixed => $product->code,
            'Name' => fn (Product $product): mixed => $product->name,
            'Type' => fn (Product $product): mixed => $product->type,
            'Category' => fn (Product $product): mixed => $this->relatedAttribute($product, 'category', 'name'),
            'Unit' => fn (Product $product): mixed => $this->relatedAttribute($product, 'unit', 'name'),
            'Cost' => fn (Product $product): mixed => $this->numericValue($product->cost),
            'Selling Price' => fn (Product $product): mixed => $this->numericValue($product->selling_price),
            'Status' => fn (Product $product): mixed => $product->status,
            'Created At' => fn (Product $product): mixed => $this->formatIso8601($product->created_at),
            'Variant Group' => fn (Product $product): mixed => $product->variantGroup?->name,
            'Variant Group Code' => fn (Product $product): mixed => $product->variantGroup?->code_prefix,
            'Variant Attributes' => fn (Product $product): mixed => $this->formatVariantAttributes($product),
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function currencyColumnHeadings(): array
    {
        return ['Cost', 'Selling Price'];
    }

    private function formatVariantAttributes(Product $product): ?string
    {
        $group = $product->variantGroup;
        $values = $product->variant_values;

        if ($group === null || ! is_array($values) || $values === []) {
            return null;
        }

        $pairs = [];
        $needsJson = false;

        foreach ($group->options as $index => $option) {
            if (! array_key_exists($index, $values)) {
                return null;
            }

            $name = $option['name'];
            $value = (string) $values[$index];
            $pairs[$name] = $value;

            if (preg_match('/[:|;]/', $name . $value) === 1 || trim($name) !== $name || trim($value) !== $value) {
                $needsJson = true;
            }
        }

        if ($pairs === []) {
            return null;
        }

        if ($needsJson) {
            return json_encode($pairs, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        $segments = [];

        foreach ($pairs as $name => $value) {
            $segments[] = "{$name}: {$value}";
        }

        return implode(' | ', $segments);
    }
}
