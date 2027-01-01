<?php

namespace App\Http\Requests\Portal;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicket;

class StoreCustomerPortalTicketRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'subject' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'category' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::CATEGORIES)],
            'priority' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::PRIORITIES)],
            'customer_invoice_ulid' => ['nullable', 'string', 'size:26'],
            'sales_order_ulid' => ['nullable', 'string', 'size:26'],
        ];
    }
}
