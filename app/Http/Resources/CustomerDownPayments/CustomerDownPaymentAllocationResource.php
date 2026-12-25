<?php

namespace App\Http\Resources\CustomerDownPayments;

use App\Models\CustomerDownPaymentAllocation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property CustomerDownPaymentAllocation $resource
 */
class CustomerDownPaymentAllocationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $allocation = $this->resource;

        return [
            'id' => $allocation->id,
            'ulid' => $allocation->ulid,
            'customer_invoice' => $allocation->customerInvoice->only(['id', 'ulid', 'invoice_number']),
            'application_date' => $allocation->application_date->toDateString(),
            'amount' => $allocation->amount,
            'net_amount' => $allocation->net_amount,
            'tax_amount' => $allocation->tax_amount,
            'net_base_amount' => $allocation->net_base_amount,
            'tax_base_amount' => $allocation->tax_base_amount,
            'ar_base_amount' => $allocation->ar_base_amount,
            'revenue_adjustment_base' => $allocation->revenue_adjustment_base,
            'status' => $allocation->status,
            'notes' => $allocation->notes,
            'journal_entry' => $allocation->journalEntry?->only(['id', 'ulid', 'entry_number']),
            'reversal_date' => $allocation->reversal_date?->toDateString(),
            'reversal_reason' => $allocation->reversal_reason,
            'reversal_journal_entry' => $allocation->reversalJournalEntry?->only(['id', 'ulid', 'entry_number']),
            'created_by' => $allocation->creator?->only(['id', 'name']),
            'created_at' => $allocation->created_at?->toIso8601String(),
            'reversed_by' => $allocation->reverser?->only(['id', 'name']),
            'reversed_at' => $allocation->reversed_at?->toIso8601String(),
        ];
    }
}
