<?php

namespace App\Services\Budget;

use App\Models\Budget;
use App\Models\BudgetThresholdAlert;
use App\Models\User;
use App\Notifiables\BudgetThresholdAlertEvent;
use App\Services\NotificationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * Evaluasi ambang anggaran 80% / 90% / 100% (#2357).
 *
 * Utilisasi dihitung lewat {@see BudgetCommitmentChecker::evaluateBudget()} agar SQL realisasi
 * dan komitmen tidak diduplikasi. Peringatan bersifat immutable dan idempoten lewat
 * `idempotency_key` unik sehingga penjadwalan berulang tidak membuat duplikat.
 */
/**
 * @phpstan-type AlertCandidate array{
 *     budget: Budget,
 *     budget_line_id: int|null,
 *     threshold: int,
 *     period_key: string,
 *     idempotency_key: string,
 *     budget_amount: string,
 *     actual_amount: string,
 *     committed_amount: string,
 *     utilization_percent: string,
 *     scope_label: string,
 * }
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

        Budget::query()
            ->with('fiscalYear')
            ->whereIn('status', ['approved', 'locked'])
            ->when($companyId !== null, static fn ($query) => $query->where('company_id', $companyId))
            ->chunkById(100, function (Collection $budgets) use (&$stats, $dryRun): void {
                $this->checkChunk($budgets, $dryRun, $stats);
            });

        return $stats;
    }

    /**
     * @param  Collection<int, Budget>  $budgets
     * @param  array{budgets: int, created: int, existing: int, would_create: int}  $stats
     */
    private function checkChunk(Collection $budgets, bool $dryRun, array &$stats): void
    {
        /** @var list<AlertCandidate> $candidates */
        $candidates = [];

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

                    $candidates[] = $this->buildCandidate(
                        budget: $budget,
                        budgetLineId: $line['budget_line_id'],
                        threshold: $threshold,
                        periodKey: $periodKey,
                        budgetAmount: $line['budget_amount'],
                        actualAmount: $line['actual_amount'],
                        committedAmount: $line['committed_amount'],
                        utilizationPercent: $line['utilization_percent'],
                        scopeLabel: '#' . $line['budget_line_id'],
                    );
                }
            }

            foreach (BudgetThresholdAlert::THRESHOLDS as $threshold) {
                if (bccomp($evaluation['total']['utilization_percent'], (string) $threshold, 2) < 0) {
                    continue;
                }

                $candidates[] = $this->buildCandidate(
                    budget: $budget,
                    budgetLineId: null,
                    threshold: $threshold,
                    periodKey: $periodYear,
                    budgetAmount: $evaluation['total']['budget_amount'],
                    actualAmount: $evaluation['total']['actual_amount'],
                    committedAmount: $evaluation['total']['committed_amount'],
                    utilizationPercent: $evaluation['total']['utilization_percent'],
                    scopeLabel: __('budgets.alert.scope_total'),
                );
            }
        }

        if ($candidates === []) {
            return;
        }

        $existingKeys = $this->existingAlertKeys($candidates);

        foreach ($candidates as $candidate) {
            $this->recordAlert($candidate, $existingKeys, $dryRun, $stats);
        }
    }

    /**
     * @return AlertCandidate
     */
    private function buildCandidate(
        Budget $budget,
        ?int $budgetLineId,
        int $threshold,
        string $periodKey,
        string $budgetAmount,
        string $actualAmount,
        string $committedAmount,
        string $utilizationPercent,
        string $scopeLabel,
    ): array {
        $companyId = (int) $budget->company_id;

        return [
            'budget' => $budget,
            'budget_line_id' => $budgetLineId,
            'threshold' => $threshold,
            'period_key' => $periodKey,
            'idempotency_key' => sprintf(
                '%d:%d:%s:%d:%s',
                $companyId,
                $budget->id,
                $budgetLineId !== null ? (string) $budgetLineId : 'total',
                $threshold,
                $periodKey,
            ),
            'budget_amount' => $budgetAmount,
            'actual_amount' => $actualAmount,
            'committed_amount' => $committedAmount,
            'utilization_percent' => $utilizationPercent,
            'scope_label' => $scopeLabel,
        ];
    }

    /**
     * @param  list<AlertCandidate>  $candidates
     * @return array<string, true>
     */
    private function existingAlertKeys(array $candidates): array
    {
        $keys = [];

        foreach ($candidates as $candidate) {
            $keys[] = $candidate['idempotency_key'];
        }

        $existing = [];

        foreach (array_chunk(array_values(array_unique($keys)), 1000) as $keyChunk) {
            $found = BudgetThresholdAlert::query()
                ->whereIn('idempotency_key', $keyChunk)
                ->pluck('idempotency_key');

            foreach ($found as $key) {
                $existing[(string) $key] = true;
            }
        }

        return $existing;
    }

    /**
     * @param  AlertCandidate  $candidate
     * @param  array<string, true>  $existingKeys
     * @param  array{budgets: int, created: int, existing: int, would_create: int}  $stats
     */
    private function recordAlert(
        array $candidate,
        array &$existingKeys,
        bool $dryRun,
        array &$stats,
    ): void {
        $idempotencyKey = $candidate['idempotency_key'];

        if (isset($existingKeys[$idempotencyKey])) {
            $stats['existing']++;

            return;
        }

        if ($dryRun) {
            $stats['would_create']++;

            return;
        }

        $budget = $candidate['budget'];
        $companyId = (int) $budget->company_id;

        $alert = BudgetThresholdAlert::query()->createOrFirst(
            ['idempotency_key' => $idempotencyKey],
            [
                'company_id' => $companyId,
                'branch_id' => $budget->getAttribute('branch_id'),
                'budget_id' => $budget->id,
                'budget_line_id' => $candidate['budget_line_id'],
                'threshold_percent' => $candidate['threshold'],
                'period_key' => $candidate['period_key'],
                'budget_amount' => $candidate['budget_amount'],
                'actual_amount' => $candidate['actual_amount'],
                'committed_amount' => $candidate['committed_amount'],
                'utilization_percent' => $candidate['utilization_percent'],
                'status' => BudgetThresholdAlert::STATUS_OPEN,
                'triggered_at' => now(),
            ],
        );

        if (! $alert->wasRecentlyCreated) {
            $existingKeys[$idempotencyKey] = true;
            $stats['existing']++;

            return;
        }

        $existingKeys[$idempotencyKey] = true;
        $stats['created']++;
        $this->notify(
            $budget,
            $alert,
            $candidate['threshold'],
            $candidate['scope_label'],
            $candidate['utilization_percent'],
            $candidate['budget_amount'],
            $candidate['actual_amount'],
            $candidate['committed_amount'],
        );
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
