<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicket;

class TransitionSupportTicketRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', 'string', 'in:' . implode(',', SupportTicket::STATUSES)],
        ];
    }
}
