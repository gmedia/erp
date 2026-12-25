<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\AuthorizedFormRequest;

class ReverseCustomerDownPaymentAllocationRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:500'],
        ];
    }
}
