<?php

namespace App\Http\Requests\PurchaseRfqs;

use App\Http\Requests\AuthorizedFormRequest;

class CancelPurchaseRfqRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', 'max:2000'],
        ];
    }
}
