<?php

namespace App\Http\Resources\CustomerInvoices;

use App\Models\CustomerInvoiceReminder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CustomerInvoiceReminder
 */
class CustomerInvoiceReminderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'stage' => $this->stage,
            'due_date' => $this->due_date->toDateString(),
            'days_overdue' => $this->days_overdue,
            'amount_due' => $this->amount_due,
            'recipient_email' => $this->recipient_email,
            'status' => $this->status,
            'sent_at' => $this->sent_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
