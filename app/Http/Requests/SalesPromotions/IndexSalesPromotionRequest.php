<?php

namespace App\Http\Requests\SalesPromotions;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SalesPromotion;
use Illuminate\Validation\Rule;

class IndexSalesPromotionRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:255'],
            'is_active' => ['nullable', 'boolean'],
            'discount_type' => ['nullable', Rule::in(SalesPromotion::DISCOUNT_TYPES)],
            'applies_to' => ['nullable', Rule::in(SalesPromotion::APPLIES_TO)],
            'active_on' => ['nullable', 'date_format:Y-m-d'],
            'branch_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ];
    }
}
