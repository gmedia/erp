<?php

namespace App\Http\Requests\BlanketAgreements;

use App\Http\Requests\AuthorizedFormRequest;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Validator;

class ReleaseBlanketAgreementRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['bail', 'required', StrictPositiveInt::rule(), 'exists:warehouses,id'],
            'release_date' => ['bail', 'required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.blanket_purchase_agreement_item_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'items.*.product_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:products,id'],
            'items.*.unit_id' => ['bail', 'nullable', StrictPositiveInt::rule(), 'exists:units,id'],
            'items.*.quantity' => ['bail', 'required', 'numeric', 'decimal:0,4', 'gt:0'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $items = $this->input('items');

                if (! is_array($items)) {
                    return;
                }

                foreach ($items as $index => $item) {
                    if (! is_array($item)) {
                        continue;
                    }

                    $itemId = $item['blanket_purchase_agreement_item_id'] ?? null;
                    $productId = $item['product_id'] ?? null;

                    if ($itemId === null && $productId === null) {
                        $validator->errors()->add(
                            "items.{$index}.blanket_purchase_agreement_item_id",
                            __('blanket_agreement.item_reference_required'),
                        );
                    }
                }
            },
        ];
    }

    protected function prepareForValidation(): void
    {
        $merged = [];

        if (! $this->has('release_date') && $this->has('date')) {
            $merged['release_date'] = $this->input('date');
        }

        $items = $this->input('items');

        if (is_array($items)) {
            $merged['items'] = array_map(static function (mixed $item): mixed {
                if (! is_array($item)) {
                    return $item;
                }

                if (! array_key_exists('quantity', $item) && array_key_exists('qty', $item)) {
                    $item['quantity'] = $item['qty'];
                }

                if (! array_key_exists('blanket_purchase_agreement_item_id', $item)) {
                    if (array_key_exists('item_id', $item)) {
                        $item['blanket_purchase_agreement_item_id'] = $item['item_id'];
                    } elseif (array_key_exists('id', $item)) {
                        $item['blanket_purchase_agreement_item_id'] = $item['id'];
                    }
                }

                return $item;
            }, $items);
        }

        if ($merged !== []) {
            $this->merge($merged);
        }
    }
}
