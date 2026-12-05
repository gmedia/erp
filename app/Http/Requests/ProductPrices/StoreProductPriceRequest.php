<?php

namespace App\Http\Requests\ProductPrices;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;

class StoreProductPriceRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;

    /**
     * Kolom NOT NULL di database memakai `sometimes` tanpa `nullable`: bila dikirim,
     * nilainya wajib valid (null eksplisit ditolak 422). Bila absen, berlaku default kolom.
     */
    public function rules(): array
    {
        return [
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'price' => ['required', 'numeric', 'min:0'],
            'min_qty' => ['sometimes', 'numeric', 'min:0.01'],
            'currency' => ['sometimes', ...$this->supportedCurrencyRules()],
            'is_tax_inclusive' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['required', 'date'],
            'effective_until' => ['nullable', 'date', 'after_or_equal:effective_from'],
        ];
    }
}
