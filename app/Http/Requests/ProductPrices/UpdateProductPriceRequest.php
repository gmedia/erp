<?php

namespace App\Http\Requests\ProductPrices;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\Concerns\HasSupportedCurrencyRules;
use App\Models\ProductPrice;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Validator;

class UpdateProductPriceRequest extends AuthorizedFormRequest
{
    use HasSupportedCurrencyRules;

    /**
     * Kolom NOT NULL memakai `sometimes` tanpa `nullable` (null eksplisit ditolak 422).
     * `effective_until` boleh null secara eksplisit karena kolomnya memang nullable.
     */
    public function rules(): array
    {
        return [
            'product_id' => ['sometimes', 'required', 'integer', 'exists:products,id'],
            'customer_category_id' => ['sometimes', 'nullable', 'integer', 'exists:customer_categories,id'],
            'branch_id' => ['sometimes', 'nullable', 'integer', 'exists:branches,id'],
            'price' => ['sometimes', 'required', 'numeric', 'min:0'],
            'min_qty' => ['sometimes', 'numeric', 'min:0.01'],
            'currency' => ['sometimes', ...$this->supportedCurrencyRules()],
            'is_tax_inclusive' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:0'],
            'is_active' => ['sometimes', 'boolean'],
            'effective_from' => ['sometimes', 'required', 'date'],
            'effective_until' => ['sometimes', 'nullable', 'date'],
        ];
    }

    /**
     * Partial PUT: bandingkan tanggal gabungan (input bila dikirim, selain itu nilai model)
     * agar `effective_until < effective_from` selalu ditolak, walau hanya salah satu dikirim.
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                /** @var ProductPrice|null $existing */
                $existing = $this->route('product_price');

                if ($validator->errors()->hasAny(['effective_from', 'effective_until']) || $existing === null) {
                    return;
                }

                $from = $this->input('effective_from', $existing->effective_from);
                $until = $this->input('effective_until', $existing->effective_until);

                if ($from === null || $until === null || $until === '') {
                    return;
                }

                if (Carbon::parse($until)->lt(Carbon::parse($from))) {
                    $validator->errors()->add('effective_until', __('product_price.effective_range_invalid'));
                }
            },
        ];
    }
}
