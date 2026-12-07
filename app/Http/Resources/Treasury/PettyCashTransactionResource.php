<?php

namespace App\Http\Resources\Treasury;

use App\Models\PettyCashTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transaksi kas kecil (T3B-PR1, #1036). Pemanggil WAJIB eager-load {@see PettyCashTransaction::RESOURCE_RELATIONS}.
 *
 * @property PettyCashTransaction $resource
 *
 * @mixin PettyCashTransaction
 */
class PettyCashTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $transaction = $this->resource;

        return [
            'id' => $transaction->id,
            'ulid' => $transaction->ulid,
            'transaction_number' => $transaction->transaction_number,
            'type' => $transaction->type,
            'status' => $transaction->status,
            'transaction_date' => $transaction->transaction_date->toDateString(),
            'amount' => $transaction->amount,
            'description' => $transaction->description,
            'has_receipt' => $transaction->receipt_path !== null,
            'posted_at' => $transaction->posted_at?->toIso8601String(),
            'fund' => $transaction->fund?->only(['id', 'ulid', 'code', 'name']),
            'branch' => $transaction->branch?->only(['id', 'name']),
            'expense_category' => $transaction->expenseCategory?->only(['id', 'ulid', 'code', 'name']),
            'department' => $transaction->department?->only(['id', 'name']),
            'counterpart_account' => $transaction->counterpartAccount?->only(['id', 'code', 'name']),
            'journal_entry_id' => $transaction->journal_entry_id,
            'reversal_journal_entry_id' => $transaction->reversal_journal_entry_id,
            'creator' => $transaction->creator?->only(['id', 'name']),
            'created_at' => $transaction->created_at?->toIso8601String(),
            'updated_at' => $transaction->updated_at?->toIso8601String(),
        ];
    }
}
