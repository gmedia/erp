<?php

namespace App\Services\Assistant\Tools;

use App\Exceptions\ApiErrorException;
use App\Models\BusinessHealthCheck;
use App\Models\User;
use App\Services\Assistant\Tools\Concerns\ResolvesAssistantBranchScope;
use App\Services\BusinessHealthCheck\BhcDeterministicEngine;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Tool F1 Asisten: ringkasan Business Health Check (BHC-PR5, #1222; blueprint §4.3-B). Read-only dan agregat murni.
 *
 * Isolasi (fail-closed): selalu terkunci pada `(company_id, branch_id)` hasil `BranchScopeResolver::resolve(strict: true)`.
 * Laporan tingkat perusahaan (`branch_id` kosong) HANYA untuk user `view_all_branches`; user terikat satu cabang wajib
 * menyebut `branch_id` cabangnya sendiri, selain itu 403 sehingga skor konsolidasi perusahaan tidak pernah bocor.
 * `scopeMode()` bernilai 'none' karena keputusan cabang dibuat eksplisit di invoke() (pola ConsolidationSummaryTool).
 *
 * Snapshot terbaru dikembalikan bila ada; tanpa snapshot (atau bila rentang periode diminta) skor dihitung sinkron oleh
 * `BhcDeterministicEngine` (BCMath, tanpa LLM). `BusinessHealthCheck::$title` tidak pernah dikeluarkan.
 */
final class BusinessHealthSummaryTool extends AbstractAssistantTool
{
    use ResolvesAssistantBranchScope;

    public const PERMISSION = 'business_health_check.view';

    private const MAX_RECOMMENDATIONS = 5;

    public function name(): string
    {
        return 'business_health_summary';
    }

    public function description(): string
    {
        return 'Summarize the Business Health Check: overall score (0-100), health grade, change versus the previous '
            . 'check, data completeness, the six dimension scores (liquidity, profitability, efficiency, solvency, HR, '
            . 'compliance), and the top priority recommendations. Company-wide results require permission to view all '
            . 'branches; otherwise pass the user\'s own branch_id. Returns aggregates only, never personal data.';
    }

    /**
     * @return list<string>
     */
    public function permissionsAny(): array
    {
        return [self::PERMISSION];
    }

    public function scopeMode(): string
    {
        return 'none';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'properties' => [
                'branch_id' => array_merge($this->branchIdProperty(), [
                    'description' => 'Branch to report on. Omit for the company-wide report (only users who can view all branches). Branch-bound users must pass their own branch_id.',
                ]),
                'period_start' => [
                    'type' => 'string',
                    'description' => 'Optional period start (YYYY-MM-DD). When both period_start and period_end are given the score is computed on the fly instead of using the latest saved check.',
                ],
                'period_end' => [
                    'type' => 'string',
                    'description' => 'Optional period end (YYYY-MM-DD).',
                ],
            ],
        ];
    }

    public function invoke(User $user, array $args): ToolInvocationResult
    {
        $this->assertPositiveBranchId($args);
        [$start, $end] = $this->resolvePeriod($args);

        $requested = isset($args['branch_id']) ? (int) $args['branch_id'] : null;
        $branchId = $this->resolveReportBranch($user, $requested);
        $companyId = $this->assistantCompanyId($user);

        $data = $companyId === null
            ? ['source' => 'none', 'available' => false]
            : $this->buildReport($companyId, $branchId, $start, $end);

        return new ToolInvocationResult(
            data: ['branch_id' => $branchId] + $data,
            rowCount: count($data['dimensions'] ?? []),
            redactedArguments: ToolInvocationResult::redactArgumentsForLog($args),
        );
    }

    /**
     * @throws ApiErrorException 403 untuk konsolidasi perusahaan oleh user non-`view_all_branches`, cabang asing, atau lintas perusahaan
     */
    private function resolveReportBranch(User $user, ?int $requested): ?int
    {
        $canViewAll = app(BranchScopeResolver::class)->userCanViewAllBranches($user);

        if ($requested === null && ! $canViewAll) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }

        $branchId = $this->resolveStrictBranch($user, $requested);

        // Pertahanan berlapis: hasil null (konsolidasi) tidak pernah boleh sampai ke user terikat cabang.
        if ($branchId === null && ! $canViewAll) {
            throw ApiErrorException::translated(403, 'assistant.branch_forbidden', 'assistant.branch_forbidden');
        }

        return $branchId;
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array{0: string|null, 1: string|null}
     *
     * @throws ValidationException
     */
    private function resolvePeriod(array $args): array
    {
        // Argumen tool LLM tidak melewati middleware HTTP `ConvertEmptyStringsToNull`, jadi string kosong atau
        // berisi spasi harus dinormalisasi di sini agar tidak lolos ke kolom DATE MariaDB strict-mode.
        $args['period_start'] = $this->normalizePeriod($args['period_start'] ?? null);
        $args['period_end'] = $this->normalizePeriod($args['period_end'] ?? null);

        $validator = Validator::make($args, [
            'period_start' => ['bail', 'nullable', 'required_with:period_end', 'string', 'date_format:Y-m-d'],
            'period_end' => ['bail', 'nullable', 'required_with:period_start', 'string', 'date_format:Y-m-d', 'after_or_equal:period_start'],
        ]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        $start = $args['period_start'] ?? null;
        $end = $args['period_end'] ?? null;

        return [is_string($start) ? $start : null, is_string($end) ? $end : null];
    }

    /**
     * String kosong/spasi menjadi null; nilai non-string dibiarkan agar aturan `string` tetap menolaknya.
     */
    private function normalizePeriod(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(int $companyId, ?int $branchId, ?string $start, ?string $end): array
    {
        if ($start === null) {
            $snapshot = BusinessHealthCheck::query()
                ->where('company_id', $companyId)
                ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
                ->orderByDesc('period_end')
                ->orderByDesc('id')
                ->first();

            if ($snapshot !== null) {
                return $this->presentSnapshot($snapshot);
            }
        }

        $periodEnd = $end ?? now()->toDateString();
        $periodStart = $start ?? Carbon::parse($periodEnd)->startOfYear()->toDateString();

        $payload = app(BhcDeterministicEngine::class)->evaluate(
            $companyId,
            $branchId,
            $periodStart,
            $periodEnd,
            locale: str_starts_with(app()->getLocale(), 'en') ? 'en' : 'id',
        );

        return $this->present('on_the_fly', $periodStart, $periodEnd, $payload);
    }

    /**
     * @return array<string, mixed>
     */
    private function presentSnapshot(BusinessHealthCheck $snapshot): array
    {
        return $this->present('snapshot', $snapshot->period_start->toDateString(), $snapshot->period_end->toDateString(), [
            'overall_score' => $snapshot->overall_score,
            'health_grade' => $snapshot->health_grade,
            'vs_previous_score' => $snapshot->previous_overall_score === null
                ? null
                : bcsub((string) $snapshot->overall_score, (string) $snapshot->previous_overall_score, 2),
            'data_completeness_pct' => $snapshot->data_completeness_pct,
            'narrative_source' => $snapshot->narrative_source,
            'industry_benchmark_profile' => $snapshot->industry_benchmark_profile,
            'executive_summary' => $snapshot->executive_summary,
            'dimensions_payload' => $snapshot->dimensions_payload,
            'priority_recommendations' => $snapshot->priority_recommendations,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function present(string $source, string $periodStart, string $periodEnd, array $payload): array
    {
        $dimensions = [];
        foreach ((array) ($payload['dimensions_payload'] ?? []) as $dimension) {
            $dimensions[] = [
                'key' => $this->scalar($dimension['key'] ?? null),
                'score' => $this->scalar($dimension['score'] ?? null),
                'grade' => $this->scalar($dimension['grade'] ?? null),
                'effective_weight' => $this->scalar($dimension['effective_weight'] ?? null),
                'included_in_overall' => (bool) ($dimension['included_in_overall'] ?? false),
            ];
        }

        $recommendations = [];
        foreach (array_slice((array) ($payload['priority_recommendations'] ?? []), 0, self::MAX_RECOMMENDATIONS) as $recommendation) {
            $recommendations[] = [
                'priority_level' => $this->scalar($recommendation['priority_level'] ?? null),
                'dimension_key' => $this->scalar($recommendation['dimension_key'] ?? null),
                'indicator_code' => $this->scalar($recommendation['indicator_code'] ?? null),
                'current_value' => $this->scalar($recommendation['current_value'] ?? null),
                'score' => $this->scalar($recommendation['score'] ?? null),
                'title' => ToolInvocationResult::truncateUntrustedText($this->scalar($recommendation['title'] ?? null)),
                'target_benchmark' => $this->scalar($recommendation['target_benchmark'] ?? null),
            ];
        }

        $summary = (array) ($payload['executive_summary'] ?? []);

        return [
            'available' => true,
            'source' => $source,
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'overall_score' => $this->scalar($payload['overall_score'] ?? null),
            'health_grade' => $this->scalar($payload['health_grade'] ?? null),
            'vs_previous_score' => $this->scalar($payload['vs_previous_score'] ?? null),
            'data_completeness_pct' => $this->scalar($payload['data_completeness_pct'] ?? null),
            'narrative_source' => $this->scalar($payload['narrative_source'] ?? null),
            'industry_benchmark_profile' => $this->scalar($payload['industry_benchmark_profile'] ?? null),
            'summary' => ToolInvocationResult::truncateUntrustedText($this->scalar($summary['narrative'] ?? null), 600),
            'dimensions' => $dimensions,
            'priority_recommendations' => $recommendations,
        ];
    }

    private function scalar(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }
}
