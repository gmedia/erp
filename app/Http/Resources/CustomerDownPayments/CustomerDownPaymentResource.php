<?php

namespace App\Http\Resources\CustomerDownPayments;

use App\Http\Resources\Concerns\BuildsAuditStampResourceData;
use App\Models\CustomerDownPayment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nilai uang, kurs, dan tarif dikirim sebagai string desimal.
 *
 * @property CustomerDownPayment $resource
 */
class CustomerDownPaymentResource extends JsonResource
{
    use BuildsAuditStampResourceData;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $downPayment = $this->resource;

        return [
            'id' => $downPayment->id,
            'ulid' => $downPayment->ulid,
            'dp_number' => $downPayment->dp_number,
            'customer' => $downPayment->customer?->only(['id', 'ulid', 'name']),
            'branch' => $downPayment->branch?->only(['id', 'name']),
            'fiscal_year' => $downPayment->fiscalYear?->only(['id', 'name']),
            'dp_date' => $downPayment->dp_date->toDateString(),
            'payment_method' => $downPayment->payment_method,
            'bank_account' => $downPayment->bankAccount?->only(['id', 'ulid', 'code', 'name']),
            'currency' => $downPayment->currency,
            'exchange_rate' => $downPayment->exchange_rate,
            'amount' => $downPayment->amount,
            'tax_group' => $downPayment->taxGroup?->only(['id', 'code', 'name']),
            'tax_rule_id' => $downPayment->tax_rule_id,
            'rate_percent_snapshot' => $downPayment->rate_percent_snapshot,
            'dpp_multiplier_snapshot' => $downPayment->dpp_multiplier_snapshot,
            'dpp_amount' => $downPayment->dpp_amount,
            'tax_amount' => $downPayment->tax_amount,
            'tax_exchange_rate' => $downPayment->tax_exchange_rate,
            'tax_amount_idr' => $downPayment->tax_amount_idr,
            'total_amount' => $downPayment->total_amount,
            'base_amount' => $downPayment->base_amount,
            'applied_amount' => $downPayment->applied_amount,
            'remaining_amount' => $downPayment->remainingAmount(),
            'status' => $downPayment->status,
            'reference' => $downPayment->reference,
            'notes' => $downPayment->notes,
            'journal_entry' => $downPayment->journalEntry?->only(['id', 'ulid', 'entry_number']),
            ...$this->auditStampFields($downPayment),
            'voided_by' => $downPayment->voider?->only(['id', 'name']),
            'voided_at' => $downPayment->voided_at?->toIso8601String(),
            'void_reason' => $downPayment->void_reason,
            'allocations' => CustomerDownPaymentAllocationResource::collection($this->whenLoaded('allocations')),
        ];
    }
}
