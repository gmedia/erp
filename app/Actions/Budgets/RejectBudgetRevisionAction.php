<?php

namespace App\Actions\Budgets;

use App\Exceptions\ApiErrorException;
use App\Models\BudgetRevision;
use Illuminate\Support\Facades\DB;

/**
 * Menolak draf revisi anggaran tanpa menyentuh `budget_lines` maupun total anggaran (#2357).
 */
class RejectBudgetRevisionAction
{
    public function execute(BudgetRevision $revision, int $reviewerId, ?string $notes = null): BudgetRevision
    {
        return DB::transaction(function () use ($revision, $reviewerId, $notes): BudgetRevision {
            $lockedRevision = BudgetRevision::query()->whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if ($lockedRevision->status !== BudgetRevision::STATUS_DRAFT) {
                throw ApiErrorException::translated(
                    422,
                    'budget.revision_not_draft',
                    'budget_api.revision_not_draft',
                );
            }

            $lockedRevision->update([
                'status' => BudgetRevision::STATUS_REJECTED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);

            return $lockedRevision->refresh()->load(['budget', 'requester', 'reviewer', 'lines.account']);
        });
    }
}
