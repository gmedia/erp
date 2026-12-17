<?php

declare(strict_types=1);

namespace App\Jobs\Bpa;

use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Services\Bpa\BpaActionExecutor;
use App\Services\Bpa\BpaConditionEvaluator;
use App\Services\Bpa\BpaExecutionContext;
use App\Support\DomainEvents\ErpDomainEvent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Evaluasi aturan Visual BPA secara asinkron (T8B-BPA2, #1641).
 *
 * - Hard guard `hopDepth >= 1`: catat `skipped_hop_guard` tanpa menjalankan aksi
 *   (mencegah loop tak berujung bila aksi BPA memicu event domain baru).
 * - Maksimal 25 aturan aktif per `(company_id, event_name)`, urut `priority ASC, id ASC`.
 * - Verifikasi ulang keberadaan subject model yang sudah commit di perusahaan event.
 * - Idempoten per `(bpa_rule_id, event_idempotency_key)` pada `bpa_rule_executions`.
 * - Aksi dijalankan dalam {@see BpaExecutionContext::runAtDepth()} agar event turunan
 *   mewarisi `hopDepth = parent + 1`.
 */
class EvaluateBpaRulesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const MAX_ACTIVE_RULES = 25;

    public function __construct(public readonly ErpDomainEvent $event) {}

    public function handle(?BpaConditionEvaluator $evaluator = null, ?BpaActionExecutor $executor = null): void
    {
        $evaluator ??= app(BpaConditionEvaluator::class);
        $executor ??= app(BpaActionExecutor::class);

        $rules = BpaRule::query()
            ->where('company_id', $this->event->companyId)
            ->where('event_name', $this->event->eventName)
            ->where('is_active', true)
            ->orderBy('priority')
            ->orderBy('id')
            ->limit(self::MAX_ACTIVE_RULES)
            ->get();

        if ($rules->isEmpty()) {
            return;
        }

        if ($this->event->hopDepth >= 1) {
            $this->recordHopGuardSkips($rules);

            return;
        }

        if (! $this->subjectExists()) {
            return;
        }

        foreach ($rules as $rule) {
            if (! $this->ruleMatchesBranch($rule)) {
                continue;
            }

            $execution = BpaRuleExecution::query()->createOrFirst(
                [
                    'bpa_rule_id' => $rule->id,
                    'event_idempotency_key' => $this->event->idempotencyKey,
                ],
                [
                    'company_id' => $this->event->companyId,
                    'event_name' => $this->event->eventName,
                    'subject_type' => $this->event->subjectType,
                    'subject_ulid' => $this->event->subjectUlid,
                    'status' => BpaRuleExecution::STATUS_QUEUED,
                ],
            );

            if (! $execution->wasRecentlyCreated) {
                continue;
            }

            try {
                $matched = $evaluator->evaluate($rule->conditions_json ?? [], $this->event->payload);
            } catch (Throwable $exception) {
                $this->markFailed($execution, $exception);

                continue;
            }

            if (! $matched) {
                $execution->update([
                    'status' => BpaRuleExecution::STATUS_SKIPPED_CONDITIONS,
                    'executed_at' => now(),
                ]);

                continue;
            }

            try {
                $summary = app(BpaExecutionContext::class)->runAtDepth(
                    $this->event->hopDepth + 1,
                    fn (): array => $executor->execute($rule, $this->event, $execution),
                );

                $execution->update([
                    'status' => BpaRuleExecution::STATUS_EXECUTED,
                    'actions_summary_json' => $summary,
                    'error_message' => null,
                    'executed_at' => now(),
                ]);
            } catch (Throwable $exception) {
                $this->markFailed($execution, $exception);
            }
        }
    }

    /**
     * @param  Collection<int, BpaRule>  $rules
     */
    private function recordHopGuardSkips(Collection $rules): void
    {
        foreach ($rules as $rule) {
            if (! $this->ruleMatchesBranch($rule)) {
                continue;
            }

            BpaRuleExecution::query()->firstOrCreate(
                [
                    'bpa_rule_id' => $rule->id,
                    'event_idempotency_key' => $this->event->idempotencyKey,
                ],
                [
                    'company_id' => $this->event->companyId,
                    'event_name' => $this->event->eventName,
                    'subject_type' => $this->event->subjectType,
                    'subject_ulid' => $this->event->subjectUlid,
                    'status' => BpaRuleExecution::STATUS_SKIPPED_HOP_GUARD,
                    'actions_summary_json' => ['hop_depth' => $this->event->hopDepth],
                    'executed_at' => now(),
                ],
            );
        }
    }

    private function ruleMatchesBranch(BpaRule $rule): bool
    {
        return $rule->branch_id === null || $rule->branch_id === $this->event->branchId;
    }

    private function subjectExists(): bool
    {
        $type = $this->event->subjectType;

        if (! is_string($type) || $type === '' || ! class_exists($type) || ! is_subclass_of($type, Model::class)) {
            return true;
        }

        /** @var class-string<Model> $type */
        $model = new $type;
        $query = $type::query();

        if (Schema::hasColumn($model->getTable(), 'company_id')) {
            $query->where('company_id', $this->event->companyId);
        }

        if ($this->event->subjectId !== null) {
            return $query->whereKey($this->event->subjectId)->exists();
        }

        if ($this->event->subjectUlid !== null) {
            return $query->where('ulid', $this->event->subjectUlid)->exists();
        }

        return false;
    }

    private function markFailed(BpaRuleExecution $execution, Throwable $exception): void
    {
        $execution->update([
            'status' => BpaRuleExecution::STATUS_FAILED,
            'error_message' => Str::limit($exception->getMessage(), 500),
            'executed_at' => now(),
        ]);
    }
}
