<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\SalesPromotions\Concerns\ValidatesSalesPromotionPayload;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;

class EvaluateSalesPromotionRequest extends AuthorizedFormRequest
{
    use ValidatesSalesPromotionPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', StrictPositiveInt::rule(), 'exists:branches,id'],
            'customer_id' => ['nullable', StrictPositiveInt::rule(), 'exists:customers,id'],
            'coupon_code' => ['nullable', 'string', 'max:60'],
            'evaluated_at' => ['nullable', 'date'],
            ...$this->itemRules(),
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateItems($validator);
    }
}
