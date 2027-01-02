<?php

namespace App\Actions\Budgets;

use App\Exceptions\ApiErrorException;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetRevision;
use App\Models\BudgetRevisionLine;
use Illuminate\Support\Facades\DB;

/**
 * Menyetujui revisi anggaran secara atomik (#2357): memverifikasi snapshot `previous_amount`
 * masih cocok dengan `budget_lines` terkini (fail closed 409 bila usang), menerapkan `new_amount`,
 * menghitung ulang total anggaran, lalu menandai revisi disetujui dan menaikkan `revision_number`
 * secara monoton. Service variance/commitment membaca `budget_lines` langsung sehingga tetap akurat.
 */
class ApproveBudgetRevisionAction
{
    public function execute(BudgetRevision $revision, int $reviewerId, ?string $notes = null): BudgetRevision
    {
        return DB::transaction(function () use ($revision, $reviewerId, $notes): BudgetRevision {
            $budget = Budget::query()->whereKey($revision->budget_id)->lockForUpdate()->firstOrFail();
            $lockedRevision = BudgetRevision::query()->whereKey($revision->id)->lockForUpdate()->firstOrFail();

            if ($lockedRevision->status !== BudgetRevision::STATUS_DRAFT) {
                throw ApiErrorException::translated(
                    422,
                    'budget.revision_not_draft',
                    'budget_api.revision_not_draft',
                );
            }

            if (! in_array($budget->status, ['approved', 'locked'], true)) {
                throw ApiErrorException::translated(
                    422,
                    'budget.revision_requires_active_budget',
                    'budget_api.revision_requires_active_budget',
                );
            }

            $budgetLines = BudgetLine::query()
                ->where('budget_id', $budget->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $revisionLines = BudgetRevisionLine::query()
                ->where('budget_revision_id', $lockedRevision->id)
                ->get();

            $currentTotal = '0.00';

            foreach ($budgetLines as $budgetLine) {
                $currentTotal = bcadd($currentTotal, (string) $budgetLine->allocated_amount, 2);
            }

            $isStale = bccomp($currentTotal, (string) $lockedRevision->previous_total_amount, 2) !== 0;

            /** @var list<array{0: BudgetLine, 1: BudgetRevisionLine}> $lineUpdates */
            $lineUpdates = [];

            foreach ($revisionLines as $revisionLine) {
                $budgetLine = $revisionLine->budget_line_id !== null
                    ? $budgetLines->get((int) $revisionLine->budget_line_id)
                    : null;

                if ($budgetLine === null) {
                    throw ApiErrorException::translated(
                        422,
                        'budget.revision_line_invalid',
                        'budget_api.revision_line_invalid',
                    );
                }

                if (bccomp((string) $budgetLine->allocated_amount, (string) $revisionLine->previous_amount, 2) !== 0) {
                    $isStale = true;
                }

                $lineUpdates[] = [$budgetLine, $revisionLine];
            }

            if ($isStale) {
                throw ApiErrorException::translated(
                    409,
                    'budget.revision_stale',
                    'budget_api.revision_stale',
                );
            }

            foreach ($lineUpdates as [$budgetLine, $revisionLine]) {
                $budgetLine->allocated_amount = (string) $revisionLine->new_amount;
                $budgetLine->save();
            }

            $total = '0.00';

            foreach ($budgetLines as $budgetLine) {
                $total = bcadd($total, (string) $budgetLine->allocated_amount, 2);
            }

            $budget->update([
                'total_amount' => $total,
                'revision_number' => max((int) $budget->revision_number + 1, (int) $lockedRevision->revision_number),
            ]);

            $lockedRevision->update([
                'status' => BudgetRevision::STATUS_APPROVED,
                'reviewed_by' => $reviewerId,
                'reviewed_at' => now(),
                'review_notes' => $notes,
            ]);

            return $lockedRevision->refresh()->load(['budget', 'requester', 'reviewer', 'lines.account']);
        });
    }
}
