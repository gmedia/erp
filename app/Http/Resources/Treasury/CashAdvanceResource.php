<?php

namespace App\Http\Resources\Treasury;

use App\Models\CashAdvance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Uang muka karyawan (T3B-PR2, #1049). Pemanggil WAJIB eager-load {@see CashAdvance::RESOURCE_RELATIONS}.
 *
 * @property CashAdvance $resource
 *
 * @mixin CashAdvance
 */
class CashAdvanceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $advance = $this->resource;

        return [
            'id' => $advance->id,
            'ulid' => $advance->ulid,
            'advance_number' => $advance->advance_number,
            'status' => $advance->status,
            'request_date' => $advance->request_date->toDateString(),
            'needed_date' => $advance->needed_date?->toDateString(),
            'currency' => $advance->currency,
            'exchange_rate' => $advance->exchange_rate,
            'amount' => $advance->amount,
            'base_amount' => $advance->base_amount,
            'settled_amount' => $advance->settled_amount,
            'returned_amount' => $advance->returned_amount,
            'purpose' => $advance->purpose,
            'disbursed_at' => $advance->disbursed_at?->toIso8601String(),
            'settled_at' => $advance->settled_at?->toIso8601String(),
            'rejection_reason' => $advance->rejection_reason,
            'employee' => $advance->employee?->only(['id', 'name']),
            'branch' => $advance->branch?->only(['id', 'name']),
            'department' => $advance->department?->only(['id', 'name']),
            'payment_account' => $advance->paymentAccount?->only(['id', 'code', 'name']),
            'disbursement_journal_entry_id' => $advance->disbursement_journal_entry_id,
            'settlement_journal_entry_id' => $advance->settlement_journal_entry_id,
            'reversal_journal_entry_id' => $advance->reversal_journal_entry_id,
            'creator' => $advance->creator?->only(['id', 'name']),
            'created_at' => $advance->created_at?->toIso8601String(),
            'updated_at' => $advance->updated_at?->toIso8601String(),
        ];
    }
}
