<?php

namespace App\Http\Requests\Products;

use App\Domain\Products\ProductVariantMatrix;
use App\Http\Requests\AuthorizedFormRequest;
use App\Models\Product;
use Closure;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Dipakai pratinjau dan pembuatan varian; pratinjau tidak mengirim `variants`.
 */
class ProductVariantRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        $product = $this->route('product');
        $hasGroup = $product instanceof Product && $product->variant_group_id !== null;

        return [
            'base_name' => ['nullable', 'string', 'max:255'],
            'options' => ['required', 'array', 'list', 'max:' . ProductVariantMatrix::MAX_OPTIONS],
            'options.*' => ['array:name,values'],
            'options.*.name' => ['required', 'string', 'max:50'],
            'options.*.values' => ['required', 'array', 'list', 'max:' . ProductVariantMatrix::MAX_VALUES],
            'options.*.values.*' => ['required', 'string', 'max:50'],
            'source_values' => [Rule::requiredIf(! $hasGroup), 'array', 'list'],
            'source_values.*' => ['required', 'string'],
            'variants' => [$this->isPreview() ? 'sometimes' : 'present', 'array', 'list', 'max:' . ProductVariantMatrix::MAX_COMBINATIONS],
            'variants.*' => ['array:values,code'],
            'variants.*.values' => ['required', 'array', 'list'],
            'variants.*.values.*' => ['required', 'string'],
            'variants.*.code' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * @return list<Closure>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->checkOptions($validator);

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $this->checkCombinations($validator);
        }];
    }

    private function isPreview(): bool
    {
        return $this->is('*/variants/preview');
    }

    private function checkOptions(Validator $validator): void
    {
        /** @var list<array{name: string, values: list<string>}> $options */
        $options = $this->input('options');

        if ($this->hasRepeated(array_column($options, 'name'))) {
            $validator->errors()->add('options', __('products.variant_option_duplicate'));
        }

        foreach ($options as $index => $option) {
            if ($this->hasRepeated($option['values'])) {
                $validator->errors()->add("options.{$index}.values", __('products.variant_value_duplicate', ['option' => $option['name']]));
            }
        }

        if (array_product(array_map(static fn (array $option): int => count($option['values']), $options)) > ProductVariantMatrix::MAX_COMBINATIONS) {
            $validator->errors()->add('options', __('products.variant_too_many', ['max' => ProductVariantMatrix::MAX_COMBINATIONS]));
        }
    }

    private function checkCombinations(Validator $validator): void
    {
        $source = $this->input('source_values');

        if (is_array($source) && ! $this->fitsOptions($source)) {
            $validator->errors()->add('source_values', __('products.variant_combination_invalid'));
        }

        $seen = [];

        foreach ($this->input('variants', []) as $index => $variant) {
            if (! $this->fitsOptions($variant['values'])) {
                $validator->errors()->add("variants.{$index}.values", __('products.variant_combination_invalid'));

                continue;
            }

            $key = ProductVariantMatrix::key($variant['values']);

            if (isset($seen[$key])) {
                $validator->errors()->add("variants.{$index}.values", __('products.variant_combination_duplicate'));
            }

            $seen[$key] = true;
        }
    }

    /**
     * Tepat satu nilai terdaftar untuk setiap opsi.
     *
     * @param  list<string>  $values
     */
    private function fitsOptions(array $values): bool
    {
        $options = $this->input('options');

        if (count($values) !== count($options)) {
            return false;
        }

        foreach ($options as $index => $option) {
            if (! in_array(ProductVariantMatrix::fold($values[$index]), array_map(ProductVariantMatrix::fold(...), $option['values']), true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<string>  $texts
     */
    private function hasRepeated(array $texts): bool
    {
        $folded = array_map(ProductVariantMatrix::fold(...), $texts);

        return count($folded) !== count(array_unique($folded, SORT_STRING));
    }
}
