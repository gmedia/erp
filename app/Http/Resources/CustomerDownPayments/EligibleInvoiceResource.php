<?php

namespace App\Http\Resources\CustomerDownPayments;

use App\Models\CustomerInvoice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Faktur yang bisa menerima uang muka. `amount_due` adalah batas nilai yang bisa dipakai.
 *
 * @property CustomerInvoice $resource
 */
class EligibleInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $invoice = $this->resource;

        return [
            'id' => $invoice->id,
            'ulid' => $invoice->ulid,
            'invoice_number' => $invoice->invoice_number,
            'branch' => $invoice->branch->only(['id', 'name']),
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'status' => $invoice->status,
            'currency' => $invoice->currency,
            'grand_total' => (string) $invoice->grand_total,
            'tax_amount' => (string) $invoice->tax_amount,
            'amount_due' => $invoice->outstandingAmountDue(),
        ];
    }
}
