<?php

namespace App\Http\Requests\CustomerDownPayments;

use App\Http\Requests\AuthorizedFormRequest;

class VoidCustomerDownPaymentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'void_reason' => ['required', 'string', 'max:500'],
        ];
    }
}
