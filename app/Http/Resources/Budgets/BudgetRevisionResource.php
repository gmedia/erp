<?php

namespace App\Http\Resources\Budgets;

use App\Models\BudgetRevision;
use App\Models\BudgetRevisionLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property BudgetRevision $resource
 */
class BudgetRevisionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $revision = $this->resource;
        $previousTotal = (string) $revision->previous_total_amount;
        $newTotal = (string) $revision->new_total_amount;

        return [
            'id' => $revision->id,
            'ulid' => $revision->ulid,
            'company_id' => $revision->company_id,
            'branch_id' => $revision->branch_id,
            'budget_id' => $revision->budget_id,
            'budget' => $revision->relationLoaded('budget') ? [
                'id' => $revision->budget->id,
                'ulid' => $revision->budget->ulid,
                'name' => $revision->budget->name,
                'status' => $revision->budget->status,
                'revision_number' => (int) ($revision->budget->revision_number ?? 0),
                'total_amount' => (string) $revision->budget->total_amount,
            ] : null,
            'revision_number' => $revision->revision_number,
            'reason' => $revision->reason,
            'status' => $revision->status,
            'requested_by' => $revision->relationLoaded('requester') && $revision->requester !== null
                ? ['id' => $revision->requester->id, 'name' => $revision->requester->name]
                : null,
            'reviewed_by' => $revision->relationLoaded('reviewer') && $revision->reviewer !== null
                ? ['id' => $revision->reviewer->id, 'name' => $revision->reviewer->name]
                : null,
            'reviewed_at' => $revision->reviewed_at?->toIso8601String(),
            'review_notes' => $revision->review_notes,
            'previous_total_amount' => $previousTotal,
            'new_total_amount' => $newTotal,
            'delta_amount' => bcsub($newTotal, $previousTotal, 2),
            'lines' => $this->whenLoaded(
                'lines',
                fn () => $revision->lines->map(static fn (BudgetRevisionLine $line): array => [
                    'id' => $line->id,
                    'budget_line_id' => $line->budget_line_id,
                    'account_id' => $line->account_id,
                    'account' => $line->relationLoaded('account') && $line->account !== null ? [
                        'id' => $line->account->id,
                        'code' => $line->account->code,
                        'name' => $line->account->name,
                    ] : null,
                    'previous_amount' => (string) $line->previous_amount,
                    'new_amount' => (string) $line->new_amount,
                    'delta_amount' => (string) $line->delta_amount,
                    'notes' => $line->notes,
                ])->values()->all(),
            ),
            'created_at' => $revision->created_at?->toIso8601String(),
            'updated_at' => $revision->updated_at?->toIso8601String(),
        ];
    }
}
