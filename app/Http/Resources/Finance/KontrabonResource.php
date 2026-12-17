<?php

namespace App\Http\Resources\Finance;

use App\Models\Kontrabon;
use App\Models\KontrabonItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource Kontrabon (T7B1-PR3, #1582).
 *
 * @property Kontrabon $resource
 *
 * @mixin Kontrabon
 */
class KontrabonResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $kontrabon = $this->resource;

        $items = [];

        if ($kontrabon->relationLoaded('items')) {
            $items = $kontrabon->items
                ->map(function (KontrabonItem $item): array {
                    $invoice = $item->customerInvoice;
                    $bill = $item->supplierBill;
                    $document = $invoice ?? $bill;

                    return [
                        'id' => $item->id,
                        'customer_invoice_id' => $item->customer_invoice_id,
                        'supplier_bill_id' => $item->supplier_bill_id,
                        'document_type' => $invoice !== null ? 'customer_invoice' : ($bill !== null ? 'supplier_bill' : null),
                        'document_ulid' => $document?->ulid,
                        'document_number' => $invoice !== null ? $invoice->invoice_number : $bill?->bill_number,
                        'due_date' => $document?->due_date?->toDateString(),
                        'original_due_date' => $document?->original_due_date?->toDateString(),
                        'status' => $document?->status,
                        'amount_due' => $document !== null ? (string) $document->amount_due : null,
                        'grand_total' => $document !== null ? (string) $document->grand_total : null,
                        'currency' => $document?->currency,
                        'exchange_rate' => $document !== null ? (string) $document->exchange_rate : null,
                    ];
                })
                ->values()
                ->all();
        }

        return [
            'id' => $kontrabon->id,
            'ulid' => $kontrabon->ulid,
            'kontrabon_number' => $kontrabon->kontrabon_number,
            'company_id' => $kontrabon->company_id,
            'branch_id' => $kontrabon->branch_id,
            'type' => $kontrabon->type,
            'status' => $kontrabon->status,
            'customer_id' => $kontrabon->customer_id,
            'supplier_id' => $kontrabon->supplier_id,
            'receipt_date' => $kontrabon->receipt_date?->toDateString(),
            'agreed_due_date' => $kontrabon->agreed_due_date?->toDateString(),
            'recipient_name' => $kontrabon->recipient_name,
            'reference_number' => $kontrabon->reference_number,
            'notes' => $kontrabon->notes,
            'created_by' => $kontrabon->created_by,
            'acknowledged_by' => $kontrabon->acknowledged_by,
            'cancelled_by' => $kontrabon->cancelled_by,
            'submitted_at' => $kontrabon->submitted_at?->toIso8601String(),
            'acknowledged_at' => $kontrabon->acknowledged_at?->toIso8601String(),
            'completed_at' => $kontrabon->completed_at?->toIso8601String(),
            'cancelled_at' => $kontrabon->cancelled_at?->toIso8601String(),
            'company' => $kontrabon->relationLoaded('company') ? $kontrabon->company?->only(['id', 'name']) : null,
            'branch' => $kontrabon->relationLoaded('branch') ? $kontrabon->branch?->only(['id', 'name']) : null,
            'customer' => $kontrabon->relationLoaded('customer') ? $kontrabon->customer?->only(['id', 'name']) : null,
            'supplier' => $kontrabon->relationLoaded('supplier') ? $kontrabon->supplier?->only(['id', 'name']) : null,
            'items' => $items,
            'items_count' => $this->whenCounted('items'),
            'created_at' => $kontrabon->created_at?->toIso8601String(),
            'updated_at' => $kontrabon->updated_at?->toIso8601String(),
        ];
    }
}
