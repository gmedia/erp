<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicket;

class StoreSupportTicketRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'customer_id' => ['nullable', 'integer', 'exists:customers,id'],
            'customer_invoice_id' => ['nullable', 'integer', 'exists:customer_invoices,id'],
            'sales_order_id' => ['nullable', 'integer', 'exists:sales_orders,id'],
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'subject' => ['required', 'string', 'max:200'],
            'description' => ['required', 'string', 'max:5000'],
            'category' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::CATEGORIES)],
            'priority' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::PRIORITIES)],
        ];
    }
}
