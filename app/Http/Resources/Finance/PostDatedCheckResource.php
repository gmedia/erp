<?php

namespace App\Http\Resources\Finance;

use App\Models\PostDatedCheck;
use App\Models\PostDatedCheckAllocation;
use App\Models\PostDatedCheckJournal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Resource Giro Mundur / Post-Dated Check (T7B1-PR4, #1585).
 *
 * @property PostDatedCheck $resource
 *
 * @mixin PostDatedCheck
 */
class PostDatedCheckResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $check = $this->resource;

        $allocations = [];

        if ($check->relationLoaded('allocations')) {
            $allocations = $check->allocations
                ->map(function (PostDatedCheckAllocation $allocation): array {
                    $invoice = $allocation->customerInvoice;
                    $bill = $allocation->supplierBill;
                    $document = $invoice ?? $bill;

                    return [
                        'id' => $allocation->id,
                        'customer_invoice_id' => $allocation->customer_invoice_id,
                        'supplier_bill_id' => $allocation->supplier_bill_id,
                        'document_type' => $invoice !== null ? 'customer_invoice' : ($bill !== null ? 'supplier_bill' : null),
                        'document_ulid' => $document?->ulid,
                        'document_number' => $invoice !== null ? $invoice->invoice_number : $bill?->bill_number,
                        'allocated_amount' => (string) $allocation->allocated_amount,
                        'allocated_base_amount' => (string) $allocation->allocated_base_amount,
                    ];
                })
                ->values()
                ->all();
        }

        $journals = [];

        if ($check->relationLoaded('journals')) {
            $journals = $check->journals
                ->map(fn (PostDatedCheckJournal $journal): array => [
                    'id' => $journal->id,
                    'stage' => $journal->stage,
                    'book_code' => $journal->book_code,
                    'journal_entry_id' => $journal->journal_entry_id,
                    'entry_number' => $journal->journalEntry->entry_number,
                    'entry_date' => $journal->journalEntry->entry_date->toDateString(),
                    'entry_status' => $journal->journalEntry->status,
                ])
                ->values()
                ->all();
        }

        return [
            'id' => $check->id,
            'ulid' => $check->ulid,
            'document_number' => $check->document_number,
            'company_id' => $check->company_id,
            'branch_id' => $check->branch_id,
            'direction' => $check->direction,
            'check_number' => $check->check_number,
            'issuer_bank_name' => $check->issuer_bank_name,
            'bank_account_id' => $check->bank_account_id,
            'customer_id' => $check->customer_id,
            'supplier_id' => $check->supplier_id,
            'issue_date' => $check->issue_date->toDateString(),
            'maturity_date' => $check->maturity_date->toDateString(),
            'deposited_at' => $check->deposited_at?->toDateString(),
            'cleared_date' => $check->cleared_date?->toDateString(),
            'bounced_date' => $check->bounced_date?->toDateString(),
            'bounce_reason' => $check->bounce_reason,
            'currency_code' => $check->currency_code,
            'exchange_rate' => (string) $check->exchange_rate,
            'amount' => (string) $check->amount,
            'base_amount' => (string) $check->base_amount,
            'status' => $check->status,
            'notes' => $check->notes,
            'created_by' => $check->created_by,
            'company' => $check->relationLoaded('company') ? $check->company?->only(['id', 'name']) : null,
            'branch' => $check->relationLoaded('branch') ? $check->branch?->only(['id', 'name']) : null,
            'customer' => $check->relationLoaded('customer') ? $check->customer?->only(['id', 'name']) : null,
            'supplier' => $check->relationLoaded('supplier') ? $check->supplier?->only(['id', 'name']) : null,
            'bank_account' => $check->relationLoaded('bankAccount') && $check->bankAccount !== null
                ? [
                    'id' => $check->bankAccount->id,
                    'ulid' => $check->bankAccount->ulid,
                    'code' => $check->bankAccount->code,
                    'name' => $check->bankAccount->name,
                    'is_cash_flow' => (bool) $check->bankAccount->is_cash_flow,
                ]
                : null,
            'allocations' => $allocations,
            'journals' => $journals,
            'created_at' => $check->created_at?->toIso8601String(),
            'updated_at' => $check->updated_at?->toIso8601String(),
        ];
    }
}
