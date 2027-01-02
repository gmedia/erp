<?php

namespace App\Http\Resources\RecurringDocuments;

use App\Models\CustomerInvoice;
use App\Models\RecurringDocumentRun;
use App\Models\SupplierBill;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property RecurringDocumentRun $resource
 */
class RecurringDocumentRunResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $run = $this->resource;
        $invoice = $run->relationLoaded('customerInvoice') ? $run->customerInvoice : null;
        $bill = $run->relationLoaded('supplierBill') ? $run->supplierBill : null;
        $executor = $run->relationLoaded('executor') ? $run->executor : null;

        return [
            'id' => $run->id,
            'ulid' => $run->ulid,
            'recurring_document_id' => $run->recurring_document_id,
            'company_id' => $run->company_id,
            'scheduled_date' => $run->scheduled_date->toDateString(),
            'status' => $run->status,
            'customer_invoice_id' => $run->customer_invoice_id,
            'customer_invoice' => $invoice instanceof CustomerInvoice ? [
                'id' => $invoice->id,
                'ulid' => $invoice->ulid,
                'invoice_number' => $invoice->invoice_number,
                'status' => $invoice->status,
            ] : null,
            'supplier_bill_id' => $run->supplier_bill_id,
            'supplier_bill' => $bill instanceof SupplierBill ? [
                'id' => $bill->id,
                'ulid' => $bill->ulid,
                'bill_number' => $bill->bill_number,
                'status' => $bill->status,
            ] : null,
            'idempotency_key' => $run->idempotency_key,
            'error_message' => $run->error_message,
            'executed_by' => $run->executed_by !== null ? [
                'id' => $run->executed_by,
                'name' => $executor instanceof User ? $executor->name : null,
            ] : null,
            'executed_at' => $run->executed_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }
}
