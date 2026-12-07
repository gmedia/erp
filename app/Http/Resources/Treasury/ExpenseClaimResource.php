<?php

namespace App\Http\Resources\Treasury;

use App\Models\ExpenseClaim;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Klaim beban (T3B-PR2, #1049). Pemanggil WAJIB eager-load {@see ExpenseClaim::RESOURCE_RELATIONS}.
 * Bukti kwitansi tidak diekspos mentah; hanya penanda `has_receipt` per baris.
 *
 * @property ExpenseClaim $resource
 *
 * @mixin ExpenseClaim
 */
class ExpenseClaimResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $claim = $this->resource;

        return [
            'id' => $claim->id,
            'ulid' => $claim->ulid,
            'claim_number' => $claim->claim_number,
            'status' => $claim->status,
            'claim_date' => $claim->claim_date->toDateString(),
            'currency' => $claim->currency,
            'exchange_rate' => $claim->exchange_rate,
            'total_amount' => $claim->total_amount,
            'base_total_amount' => $claim->base_total_amount,
            'excess_return_amount' => $claim->excess_return_amount,
            'excess_reimburse_amount' => $claim->excess_reimburse_amount,
            'notes' => $claim->notes,
            'rejection_reason' => $claim->rejection_reason,
            'posted_at' => $claim->posted_at?->toIso8601String(),
            'paid_at' => $claim->paid_at?->toIso8601String(),
            'employee' => $claim->employee?->only(['id', 'name']),
            'cash_advance' => $claim->cashAdvance?->only(['id', 'ulid', 'advance_number']),
            'branch' => $claim->branch?->only(['id', 'name']),
            'department' => $claim->department?->only(['id', 'name']),
            'lines' => $claim->lines->map(fn ($line): array => [
                'id' => $line->id,
                'expense_category' => $line->expenseCategory?->only(['id', 'ulid', 'code', 'name']),
                'department_id' => $line->department_id,
                'project_id' => $line->project_id,
                'project_task_id' => $line->project_task_id,
                'expense_date' => $line->expense_date->toDateString(),
                'description' => $line->description,
                'amount' => $line->amount,
                'base_amount' => $line->base_amount,
                'has_receipt' => $line->receipt_path !== null,
            ])->values()->all(),
            'journal_entry_id' => $claim->journal_entry_id,
            'payment_journal_entry_id' => $claim->payment_journal_entry_id,
            'reversal_journal_entry_id' => $claim->reversal_journal_entry_id,
            'creator' => $claim->creator?->only(['id', 'name']),
            'created_at' => $claim->created_at?->toIso8601String(),
            'updated_at' => $claim->updated_at?->toIso8601String(),
        ];
    }
}
