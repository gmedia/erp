<?php

namespace App\Http\Resources\Currency;

use App\Models\FxRevaluation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Revaluasi kurs periode-akhir (T2A-PR5, #1031). `ulid` adalah kunci URL publik; `id` untuk FK (Rule 10).
 *
 * @property FxRevaluation $resource
 *
 * @mixin FxRevaluation
 */
class FxRevaluationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $revaluation = $this->resource;

        return [
            'id' => $revaluation->id,
            'ulid' => $revaluation->ulid,
            'revaluation_number' => $revaluation->revaluation_number,
            'company_id' => $revaluation->company_id,
            'branch_id' => $revaluation->branch_id,
            'branch' => $revaluation->branch?->only(['id', 'name']),
            'revaluation_date' => $revaluation->revaluation_date->toDateString(),
            'reverse_date' => $revaluation->reverse_date?->toDateString(),
            'auto_reverse' => (bool) $revaluation->auto_reverse,
            'status' => $revaluation->status,
            'total_unrealized_gain' => $revaluation->total_unrealized_gain,
            'total_unrealized_loss' => $revaluation->total_unrealized_loss,
            'net_unrealized_fx' => $revaluation->net_unrealized_fx,
            'journal_entry_id' => $revaluation->journal_entry_id,
            'reversal_journal_entry_id' => $revaluation->reversal_journal_entry_id,
            'notes' => $revaluation->notes,
            'posted_at' => $revaluation->posted_at?->toIso8601String(),
            'reversed_at' => $revaluation->reversed_at?->toIso8601String(),
            'lines' => $this->whenLoaded('lines', fn () => $revaluation->lines->map(fn ($line): array => [
                'id' => $line->id,
                'branch_id' => $line->branch_id,
                'source_type' => $line->source_type,
                'source_id' => $line->source_id,
                'document_number' => $line->document_number,
                'partner_name' => $line->partner_name,
                'currency' => $line->currency,
                'open_foreign_amount' => $line->open_foreign_amount,
                'historical_rate' => $line->historical_rate,
                'closing_rate' => $line->closing_rate,
                'historical_base_amount' => $line->historical_base_amount,
                'revalued_base_amount' => $line->revalued_base_amount,
                'unrealized_fx_gain_loss' => $line->unrealized_fx_gain_loss,
            ])->all()),
        ];
    }
}
