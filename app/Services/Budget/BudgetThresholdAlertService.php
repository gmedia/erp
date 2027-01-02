<?php

namespace App\Services\Budget;

use App\Models\Budget;
use App\Models\BudgetThresholdAlert;
use App\Models\User;
use App\Notifiables\BudgetThresholdAlertEvent;
use App\Services\NotificationService;
use Illuminate\Support\Carbon;

/**
 * Evaluasi ambang anggaran 80% / 90% / 100% (#2357).
 *
 * Utilisasi dihitung lewat {@see BudgetCommitmentChecker::evaluateBudget()} agar SQL realisasi
 * dan komitmen tidak diduplikasi. Peringatan bersifat immutable dan idempoten lewat
 * `idempotency_key` unik sehingga penjadwalan berulang tidak membuat duplikat.
 */
class BudgetThresholdAlertService
{
    public function __construct(
        private readonly BudgetCommitmentChecker $commitmentChecker,
        private readonly NotificationService $notificationService,
    ) {}

    /**
     * @return array{budgets: int, created: int, existing: int, would_create: int}
     */
    public function checkAll(?int $companyId = null, bool $dryRun = false): array
    {
        $stats = [
            'budgets' => 0,
            'created' => 0,
            'existing' => 0,
            'would_create' => 0,
        ];

        $budgets = Budget::query()
            ->with('fiscalYear')
            ->whereIn('status', ['approved', 'locked'])
            ->when($companyId !== null, static fn ($query) => $query->where('company_id', $companyId))
            ->orderBy('id')
            ->get();

        foreach ($budgets as $budget) {
            $evaluation = $this->commitmentChecker->evaluateBudget($budget);

            if ($evaluation['lines'] === []) {
                continue;
            }

            $stats['budgets']++;
            $periodYear = $this->budgetPeriodKey($budget);

            foreach ($evaluation['lines'] as $line) {
                $periodKey = Carbon::parse($line['period_start'])->format('Y-m');

                foreach (BudgetThresholdAlert::THRESHOLDS as $threshold) {
                    if (bccomp($line['utilization_percent'], (string) $threshold, 2) < 0) {
                        continue;
                    }

                    $this->recordAlert(
                        budget: $budget,
                        budgetLineId: $line['budget_line_id'],
                        threshold: $threshold,
                        periodKey: $periodKey,
                        budgetAmount: $line['budget_amount'],
                        actualAmount: $line['actual_amount'],
                        committedAmount: $line['committed_amount'],
                        utilizationPercent: $line['utilization_percent'],
                        scopeLabel: '#' . $line['budget_line_id'],
                        dryRun: $dryRun,
                        stats: $stats,
                    );
                }
            }

            foreach (BudgetThresholdAlert::THRESHOLDS as $threshold) {
                if (bccomp($evaluation['total']['utilization_percent'], (string) $threshold, 2) < 0) {
                    continue;
                }

                $this->recordAlert(
                    budget: $budget,
                    budgetLineId: null,
                    threshold: $threshold,
                    periodKey: $periodYear,
                    budgetAmount: $evaluation['total']['budget_amount'],
                    actualAmount: $evaluation['total']['actual_amount'],
                    committedAmount: $evaluation['total']['committed_amount'],
                    utilizationPercent: $evaluation['total']['utilization_percent'],
                    scopeLabel: __('budgets.alert.scope_total'),
                    dryRun: $dryRun,
                    stats: $stats,
                );
            }
        }

        return $stats;
    }

    /**
     * @param  array{budgets: int, created: int, existing: int, would_create: int}  $stats
     */
    private function recordAlert(
        Budget $budget,
        ?int $budgetLineId,
        int $threshold,
        string $periodKey,
        string $budgetAmount,
        string $actualAmount,
        string $committedAmount,
        string $utilizationPercent,
        string $scopeLabel,
        bool $dryRun,
        array &$stats,
    ): void {
        $companyId = (int) $budget->company_id;
        $idempotencyKey = sprintf(
            '%d:%d:%s:%d:%s',
            $companyId,
            $budget->id,
            $budgetLineId !== null ? (string) $budgetLineId : 'total',
            $threshold,
            $periodKey,
        );

        $exists = BudgetThresholdAlert::query()->where('idempotency_key', $idempotencyKey)->exists();

        if ($exists) {
            $stats['existing']++;

            return;
        }

        if ($dryRun) {
            $stats['would_create']++;

            return;
        }

        $alert = BudgetThresholdAlert::query()->createOrFirst(
            ['idempotency_key' => $idempotencyKey],
            [
                'company_id' => $companyId,
                'branch_id' => $budget->getAttribute('branch_id'),
                'budget_id' => $budget->id,
                'budget_line_id' => $budgetLineId,
                'threshold_percent' => $threshold,
                'period_key' => $periodKey,
                'budget_amount' => $budgetAmount,
                'actual_amount' => $actualAmount,
                'committed_amount' => $committedAmount,
                'utilization_percent' => $utilizationPercent,
                'status' => BudgetThresholdAlert::STATUS_OPEN,
                'triggered_at' => now(),
            ],
        );

        if (! $alert->wasRecentlyCreated) {
            $stats['existing']++;

            return;
        }

        $stats['created']++;
        $this->notify($budget, $alert, $threshold, $scopeLabel, $utilizationPercent, $budgetAmount, $actualAmount, $committedAmount);
    }

    private function notify(
        Budget $budget,
        BudgetThresholdAlert $alert,
        int $threshold,
        string $scopeLabel,
        string $utilizationPercent,
        string $budgetAmount,
        string $actualAmount,
        string $committedAmount,
    ): void {
        $recipientIds = array_values(array_unique(array_filter([
            (int) $budget->created_by,
            $budget->approved_by !== null ? (int) $budget->approved_by : null,
        ])));

        if ($recipientIds === []) {
            return;
        }

        $audience = User::query()->whereIn('id', $recipientIds)->get();

        if ($audience->isEmpty()) {
            return;
        }

        $this->notificationService->send(new BudgetThresholdAlertEvent(
            alert: $alert,
            audience: $audience,
            payload: [
                'title' => __('budget_api.threshold_alert_title', [
                    'budget' => $budget->name,
                    'threshold' => (string) $threshold,
                ]),
                'body' => __('budget_api.threshold_alert_body', [
                    'scope' => $scopeLabel,
                    'utilization' => $utilizationPercent,
                    'budget_amount' => $budgetAmount,
                    'actual_amount' => $actualAmount,
                    'committed_amount' => $committedAmount,
                ]),
            ],
        ));
    }

    private function budgetPeriodKey(Budget $budget): string
    {
        return Carbon::parse($budget->fiscalYear->start_date)->format('Y');
    }
}
