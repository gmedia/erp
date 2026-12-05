<?php

namespace App\Http\Requests\ProductPrices;

use App\Http\Requests\AuthorizedFormRequest;

class UpdateProductPriceRequest extends AuthorizedFormRequest
{
    public function rules(): array
    {
        return [
            'product_id' => ['sometimes', 'required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['sometimes', 'nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'min_qty' => ['sometimes', 'required', 'numeric', 'min:0.01'],
            'currency' => ['sometimes', 'required', 'string', 'size:3'],
            'is_tax_inclusive' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'required', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
