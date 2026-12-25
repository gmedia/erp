<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\BaseListingRequest;

class IndexEligibleInvoiceRequest extends BaseListingRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return $this->paginationRules();
    }
}
