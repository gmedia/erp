<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\AuthorizedFormRequest;

class StoreCustomerPortalTicketCommentRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000'],
        ];
    }
}
