<?php

namespace App\Http\Requests\SupportTickets;

use App\Http\Requests\AuthorizedFormRequest;
use App\Models\SupportTicket;

class UpdateSupportTicketRequest extends AuthorizedFormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'branch_id' => ['prohibited'],
            'status' => ['prohibited'],
            'ticket_number' => ['prohibited'],
            'customer_id' => ['sometimes', 'nullable', 'integer', 'exists:customers,id'],
            'customer_invoice_id' => ['sometimes', 'nullable', 'integer', 'exists:customer_invoices,id'],
            'sales_order_id' => ['sometimes', 'nullable', 'integer', 'exists:sales_orders,id'],
            'assigned_to_user_id' => ['sometimes', 'nullable', 'integer', 'exists:users,id'],
            'subject' => ['sometimes', 'required', 'string', 'max:200'],
            'description' => ['sometimes', 'required', 'string', 'max:5000'],
            'category' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::CATEGORIES)],
            'priority' => ['sometimes', 'required', 'string', 'in:' . implode(',', SupportTicket::PRIORITIES)],
        ];
    }
}
