<?php

namespace App\Http\Requests\PurchaseRfqs;

use App\Http\Requests\BaseListingRequest;
use App\Models\PurchaseRfq;
use Illuminate\Validation\Rule;

class IndexPurchaseRfqRequest extends BaseListingRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return array_merge(
            $this->searchRules(),
            [
                'status' => ['nullable', 'string', Rule::in(PurchaseRfq::STATUSES)],
                'purchase_request_id' => ['nullable', 'integer', 'min:1'],
                'branch_id' => ['nullable', 'integer', 'min:1'],
            ],
            $this->paginationRules(),
        );
    }
}
