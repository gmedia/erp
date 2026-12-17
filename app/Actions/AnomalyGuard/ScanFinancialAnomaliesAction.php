<?php

namespace App\Actions\AnomalyGuard;

use App\Models\Company;
use App\Models\FinancialAnomalyAlert;
use App\Services\AnomalyGuard\FinancialAnomalyRuleEvaluator;
use App\Support\Webhooks\WebhookEvents;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Koordinator pemindaian Proactive Financial Anomaly Guard (T8A-PR4, #1655).
 *
 * Satu jalur upsert idempoten untuk keempat aturan: alert yang sudah ada (termasuk
 * yang sudah resolved/dismissed) tidak pernah dibuat ulang atau dibuka kembali.
 * Event `financial_anomaly.detected` dipancarkan lewat `erp.domain_event` setelah commit
 * dengan kontrak array T8B-BPA1 `[eventName, companyId, branchId, payload, idempotencyKey]`.
 */
class ScanFinancialAnomaliesAction
{
    public const RULES_COUNT = 4;

    public const DEFAULT_LOOKBACK_DAYS = 30;

    public const MIN_LOOKBACK_DAYS = 1;

    public const MAX_LOOKBACK_DAYS = 90;

    public function __construct(private readonly FinancialAnomalyRuleEvaluator $evaluator) {}

    /**
     * @return array{scanned_rules: int, created_count: int, open_count: int}
     */
    public function execute(
        int $companyId,
        ?int $branchId = null,
        int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
        ?int $actorId = null,
    ): array {
        $lookbackDays = max(self::MIN_LOOKBACK_DAYS, min(self::MAX_LOOKBACK_DAYS, $lookbackDays));
        $candidates = $this->evaluator->evaluate($companyId, $branchId, $lookbackDays);
        $detectedAt = now();
        $createdCount = 0;

        foreach ($candidates as $candidate) {
            $alert = $this->upsertAlert($companyId, $candidate, $detectedAt);

            if ($alert === null) {
                continue;
            }

            $createdCount++;
            $this->dispatchAnomalyDetected($alert, $actorId);
        }

        $openQuery = FinancialAnomalyAlert::query()
            ->where('company_id', $companyId)
            ->where('status', FinancialAnomalyAlert::STATUS_OPEN);

        if ($branchId !== null) {
            $openQuery->where('branch_id', $branchId);
        }

        return [
            'scanned_rules' => self::RULES_COUNT,
            'created_count' => $createdCount,
            'open_count' => (int) $openQuery->count(),
        ];
    }

    /**
     * @return array{scanned_rules: int, created_count: int, open_count: int, companies: int}
     */
    public function executeForActiveCompanies(
        int $lookbackDays = self::DEFAULT_LOOKBACK_DAYS,
        ?int $actorId = null,
    ): array {
        $totals = [
            'scanned_rules' => self::RULES_COUNT,
            'created_count' => 0,
            'open_count' => 0,
            'companies' => 0,
        ];

        foreach (Company::query()->where('is_active', true)->orderBy('id')->pluck('id') as $companyId) {
            $result = $this->execute((int) $companyId, null, $lookbackDays, $actorId);
            $totals['created_count'] += $result['created_count'];
            $totals['open_count'] += $result['open_count'];
            $totals['companies']++;
        }

        return $totals;
    }

    /**
     * @param  array{rule_code: string, severity: string, subject_type: string, subject_id: int, subject_reference: string|null, branch_id: int|null, summary: string, evidence: array<string, scalar|null>}  $candidate
     */
    private function upsertAlert(int $companyId, array $candidate, CarbonInterface $detectedAt): ?FinancialAnomalyAlert
    {
        $alert = FinancialAnomalyAlert::query()->firstOrCreate(
            [
                'company_id' => $companyId,
                'rule_code' => $candidate['rule_code'],
                'subject_type' => $candidate['subject_type'],
                'subject_id' => $candidate['subject_id'],
            ],
            [
                'branch_id' => $candidate['branch_id'],
                'book_code' => FinancialAnomalyAlert::BOOK_STATUTORY,
                'severity' => $candidate['severity'],
                'status' => FinancialAnomalyAlert::STATUS_OPEN,
                'subject_reference' => $candidate['subject_reference'],
                'summary' => $candidate['summary'],
                'evidence_json' => $candidate['evidence'],
                'detected_at' => $detectedAt,
            ],
        );

        return $alert->wasRecentlyCreated ? $alert : null;
    }

    private function dispatchAnomalyDetected(FinancialAnomalyAlert $alert, ?int $actorId): void
    {
        DB::afterCommit(fn () => Event::dispatch('erp.domain_event', [
            WebhookEvents::FINANCIAL_ANOMALY_DETECTED,
            (int) $alert->company_id,
            $alert->branch_id !== null ? (int) $alert->branch_id : null,
            [
                'rule_code' => $alert->rule_code,
                'severity' => $alert->severity,
                'subject_type' => $alert->subject_type,
                'subject_reference' => $alert->subject_reference,
                'subject_id' => (int) $alert->subject_id,
                'subject_ulid' => $alert->ulid,
                'entity_type' => 'financial_anomaly_alert',
                'entity_id' => (int) $alert->id,
                'entity_ulid' => $alert->ulid,
                'actor_id' => $actorId,
                'company_id' => (int) $alert->company_id,
                'branch_id' => $alert->branch_id !== null ? (int) $alert->branch_id : null,
                'status' => $alert->status,
                'detected_at' => $alert->detected_at->toIso8601String(),
            ],
            'financial_anomaly:' . $alert->ulid,
        ]));
    }
}
