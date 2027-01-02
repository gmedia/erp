<?php

namespace App\Actions\Budgets;

use App\Exceptions\ApiErrorException;
use App\Models\Budget;
use App\Models\BudgetLine;
use App\Models\BudgetRevision;
use App\Support\Accounting\BcMath;
use Illuminate\Support\Facades\DB;

/**
 * Membuat draf revisi anggaran (#2357). Nominal `previous_amount` selalu dihitung server-side
 * dari `budget_lines` yang dikunci di dalam transaksi ��� nilai dari klien tidak pernah dipercaya.
 */
class CreateBudgetRevisionAction
{
    /**
     * @param  array{
     *     reason: string,
     *     lines: list<array{budget_line_id: int|string, new_amount: string|int|float, notes?: string|null}>,
     *     branch_id?: int|null,
     * }  $data
     */
    public function execute(Budget $budget, array $data, int $companyId, int $requestedBy): BudgetRevision
    {
        if ((int) $budget->company_id !== $companyId) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        return DB::transaction(function () use ($budget, $data, $companyId, $requestedBy): BudgetRevision {
            $lockedBudget = Budget::query()->whereKey($budget->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedBudget->status, ['approved', 'locked'], true)) {
                throw ApiErrorException::translated(
                    422,
                    'budget.revision_requires_active_budget',
                    'budget_api.revision_requires_active_budget',
                );
            }

            $budgetLines = BudgetLine::query()
                ->where('budget_id', $lockedBudget->id)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $previousTotal = '0.00';

            foreach ($budgetLines as $budgetLine) {
                $previousTotal = bcadd(
                    $previousTotal,
                    $this->normalizeAmount($budgetLine->allocated_amount),
                    2,
                );
            }

            $seenLineIds = [];
            $linesToCreate = [];
            $deltaSum = '0.00';

            foreach ($data['lines'] as $lineData) {
                $lineId = (int) $lineData['budget_line_id'];
                $budgetLine = $budgetLines->get($lineId);

                if ($budgetLine === null || isset($seenLineIds[$lineId])) {
                    throw ApiErrorException::translated(
                        422,
                        'budget.revision_line_invalid',
                        'budget_api.revision_line_invalid',
                    );
                }

                $seenLineIds[$lineId] = true;

                $previous = $this->normalizeAmount($budgetLine->allocated_amount);
                $new = $this->normalizeAmount($lineData['new_amount']);
                $delta = bcsub($new, $previous, 2);
                $deltaSum = bcadd($deltaSum, $delta, 2);

                $linesToCreate[] = [
                    'budget_line_id' => $budgetLine->id,
                    'account_id' => $budgetLine->account_id,
                    'previous_amount' => $previous,
                    'new_amount' => $new,
                    'delta_amount' => $delta,
                    'notes' => isset($lineData['notes']) && $lineData['notes'] !== ''
                        ? (string) $lineData['notes']
                        : null,
                ];
            }

            $revisionNumber = ((int) BudgetRevision::query()
                ->where('budget_id', $lockedBudget->id)
                ->max('revision_number')) + 1;

            $revision = BudgetRevision::query()->create([
                'company_id' => $companyId,
                'branch_id' => $data['branch_id'] ?? $lockedBudget->getAttribute('branch_id'),
                'budget_id' => $lockedBudget->id,
                'revision_number' => $revisionNumber,
                'reason' => $data['reason'],
                'status' => BudgetRevision::STATUS_DRAFT,
                'requested_by' => $requestedBy,
                'previous_total_amount' => $previousTotal,
                'new_total_amount' => bcadd($previousTotal, $deltaSum, 2),
            ]);

            $revision->lines()->createMany($linesToCreate);

            return $revision->load(['budget', 'requester', 'reviewer', 'lines.account']);
        });
    }

    private function normalizeAmount(mixed $value): string
    {
        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null) {
            return '0.00';
        }

        return BcMath::round($normalized, 2);
    }
}
