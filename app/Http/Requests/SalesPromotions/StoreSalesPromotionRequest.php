<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\SalesPromotions\Concerns\ValidatesSalesPromotionPayload;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionTarget;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

class StoreSalesPromotionRequest extends AuthorizedFormRequest
{
    use ValidatesSalesPromotionPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = $this->activeCompanyId();

        return [
            'branch_id' => ['sometimes', 'nullable', StrictPositiveInt::rule(), 'exists:branches,id'],
            'code' => [
                'required',
                'string',
                'max:60',
                Rule::unique('sales_promotions', 'code')->where(
                    static fn ($query) => $query->where('company_id', $companyId),
                ),
            ],
            'name' => ['required', 'string', 'max:180'],
            'description' => ['nullable', 'string', 'max:5000'],
            'discount_type' => ['required', Rule::in(SalesPromotion::DISCOUNT_TYPES)],
            'discount_value' => $this->decimalRules(),
            'max_discount_amount' => $this->decimalRules(['nullable']),
            'min_subtotal' => $this->decimalRules(['nullable'], positive: false),
            'applies_to' => ['sometimes', Rule::in(SalesPromotion::APPLIES_TO)],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'max_total_uses' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_customer' => ['nullable', 'integer', 'min:1'],
            'is_stackable' => ['sometimes', 'boolean'],
            'priority' => ['sometimes', 'integer', 'min:-1000000', 'max:1000000'],
            'is_active' => ['sometimes', 'boolean'],
            'requires_coupon' => ['sometimes', 'boolean'],
            'targets' => ['sometimes', 'array'],
            'targets.*.target_type' => ['required', Rule::in(SalesPromotionTarget::TYPES)],
            'targets.*.target_id' => ['required', StrictPositiveInt::rule()],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $this->validateDiscountAndWindow($validator);
        $this->validateTargets($validator, $this->activeCompanyId());
    }
}
