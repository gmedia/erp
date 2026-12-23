<?php

namespace App\Http\Requests\PurchaseRequests;

class ExportPurchaseRequestRequest extends AbstractPurchaseRequestListingRequest
{
    public function rules(): array
    {
        return array_merge(
            $this->purchaseRequestListingRules(
                'branch_id',
                'department_id',
                'pr_number,request_date,required_date,priority,status,estimated_amount,created_at',
            ),
            [
                'estimated_amount_min' => ['nullable', 'numeric', 'min:0'],
                'estimated_amount_max' => ['nullable', 'numeric', 'min:0'],
            ],
        );
    }
}
