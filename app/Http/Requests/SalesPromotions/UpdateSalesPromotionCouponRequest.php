<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;

class UpdateSalesPromotionCouponRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'max_uses' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
