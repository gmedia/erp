<?php

namespace App\Http\Requests\ProductPrices;

use App\Http\Requests\AuthorizedFormRequest;

class StoreProductPriceRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'min_qty' => ['nullable', 'numeric', 'min:0.01'],
            'currency' => ['nullable', 'string', 'size:3'],
            'is_tax_inclusive' => ['nullable', 'boolean'],
            'priority' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['nullable', 'boolean'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
