<?php

namespace App\Http\Resources\Intercompany;

use App\Models\IntercompanyTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Transaksi antar perusahaan (T4D-PR4, #1093). Pemanggil WAJIB eager-load
 * {@see IntercompanyTransaction::RESOURCE_RELATIONS}.
 *
 * @property IntercompanyTransaction $resource
 *
 * @mixin IntercompanyTransaction
 */
class IntercompanyTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $tx = $this->resource;

        return [
            'id' => $tx->id,
            'ulid' => $tx->ulid,
            'transaction_number' => $tx->transaction_number,
            'status' => $tx->status,
            'transaction_type' => $tx->transaction_type,
            'transaction_date' => $tx->transaction_date->toDateString(),
            'amount' => $tx->amount,
            'exchange_rate' => $tx->exchange_rate,
            'currency_id' => $tx->currency_id,
            'currency' => $tx->currency->only(['id', 'code', 'name']),
            'source_company_id' => $tx->source_company_id,
            'target_company_id' => $tx->target_company_id,
            'source_company' => $tx->sourceCompany->only(['id', 'ulid', 'code', 'name']),
            'target_company' => $tx->targetCompany->only(['id', 'ulid', 'code', 'name']),
            'source_branch_id' => $tx->source_branch_id,
            'target_branch_id' => $tx->target_branch_id,
            'source_branch' => $tx->sourceBranch?->only(['id', 'name']),
            'target_branch' => $tx->targetBranch?->only(['id', 'name']),
            'source_counterpart_account_id' => $tx->source_counterpart_account_id,
            'target_counterpart_account_id' => $tx->target_counterpart_account_id,
            'source_counterpart_account' => $tx->sourceCounterpartAccount?->only(['id', 'code', 'name']),
            'target_counterpart_account' => $tx->targetCounterpartAccount?->only(['id', 'code', 'name']),
            'description' => $tx->description,
            'reference' => $tx->reference,
            'source_journal_entry_id' => $tx->source_journal_entry_id,
            'target_journal_entry_id' => $tx->target_journal_entry_id,
            'source_reversal_journal_entry_id' => $tx->source_reversal_journal_entry_id,
            'target_reversal_journal_entry_id' => $tx->target_reversal_journal_entry_id,
            'source_journal_entry' => $tx->sourceJournalEntry?->only(['id', 'entry_number']),
            'target_journal_entry' => $tx->targetJournalEntry?->only(['id', 'entry_number']),
            'source_reversal_journal_entry' => $tx->sourceReversalJournalEntry?->only(['id', 'entry_number']),
            'target_reversal_journal_entry' => $tx->targetReversalJournalEntry?->only(['id', 'entry_number']),
            'submitted_by' => $tx->submitted_by,
            'submitted_at' => $tx->submitted_at?->toIso8601String(),
            'approved_by' => $tx->approved_by,
            'approved_at' => $tx->approved_at?->toIso8601String(),
            'posted_by' => $tx->posted_by,
            'posted_at' => $tx->posted_at?->toIso8601String(),
            'reversed_by' => $tx->reversed_by,
            'reversed_at' => $tx->reversed_at?->toIso8601String(),
            'reversal_reason' => $tx->reversal_reason,
            'created_by' => $tx->created_by,
            'created_at' => $tx->created_at?->toIso8601String(),
            'updated_at' => $tx->updated_at?->toIso8601String(),
        ];
    }
}
