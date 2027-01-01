<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\SalesPromotions\Concerns\ValidatesSalesPromotionPayload;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;

class RedeemSalesPromotionRequest extends AuthorizedFormRequest
{
    use ValidatesSalesPromotionPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'coupon_code' => ['nullable', 'string', 'max:60'],
            'customer_id' => ['nullable', StrictPositiveInt::rule(), 'exists:customers,id'],
            'reference_type' => ['nullable', 'string', 'max:64'],
            'reference_code' => ['nullable', 'string', 'max:64'],
            'reference_id' => ['nullable', StrictPositiveInt::rule()],
            'redeemed_at' => ['nullable', 'date'],
            ...$this->itemRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateItems($validator);
    }
}
