<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Http\Requests\SalesPromotions\Concerns\ValidatesSalesPromotionPayload;
use Illuminate\Validation\Rule;

class StoreSalesPromotionCouponRequest extends AuthorizedFormRequest
{
    use ValidatesSalesPromotionPayload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $companyId = $this->activeCompanyId();

        return [
            'code' => [
                'required',
                'string',
                'max:60',
                Rule::unique('sales_promotion_coupons', 'code')->where(
                    static fn ($query) => $query->where('company_id', $companyId),
                ),
            ],
            'max_uses' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
