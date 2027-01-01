<?php

namespace App\Http\Requests\BlanketAgreements;

use App\Http\Requests\BaseListingRequest;
use App\Models\BlanketPurchaseAgreement;
use App\Support\Validation\StrictPositiveInt;
use Illuminate\Validation\Rule;

class IndexBlanketAgreementRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            ...$this->searchRules(),
            'status' => ['nullable', 'string', Rule::in(BlanketPurchaseAgreement::STATUSES)],
            'supplier_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'branch_id' => ['bail', 'nullable', StrictPositiveInt::rule()],
            'active_on' => ['bail', 'nullable', 'date_format:Y-m-d'],
            ...$this->paginationRules(),
        ];
    }
}
