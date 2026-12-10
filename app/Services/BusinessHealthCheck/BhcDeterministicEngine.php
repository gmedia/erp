<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Models\BusinessHealthCheck;
use App\Support\Accounting\BcMath;

/**
 * Stage 1 BHC (BHC-PR4, #1217; blueprint §4.2): mesin deterministik BCMath murni, sinkron, tanpa LLM dan
 * tanpa kuota/upsell. Menghasilkan payload siap-simpan ke `business_health_checks` (§4.3-A).
 *
 * Redistribusi bobot (§4.2.1): dimensi yang bobot indikator berdatanya < 50% (`BhcDimensionResult::$score`
 * null) dikeluarkan dari pembagi rata-rata tertimbang; bobot dasarnya dibagi proporsional ke dimensi
 * yang tersisa sehingga total `effective_weight` selalu `100.00` (atau `0.00` bila tidak ada data sama sekali).
 *
 * `data_completeness_pct` = indikator terukur ÷ indikator yang secara struktural berlaku × 100. Pada laporan
 * cabang, SOL-01 (ekuitas tidak dicatat per cabang) tidak dihitung sebagai pembagi: cabang dengan 23/23
 * indikator terisi memperoleh 100.00.
 */
final class BhcDeterministicEngine
{
    private const HUNDRED = '100.00';

    private const MAX_HIGHLIGHTS = 5;

    private const STRUCTURAL_NA_REASON = 'branch_equity_not_recorded';

    /** Penanda metadata kalkulator untuk indikator berlaku tetapi tanpa nilai mentah (penyebut nol). */
    private const NULL_VALUE_FLAGS = [
        'no_outflow',
        'no_current_liabilities',
        'no_sales',
        'previous_is_zero',
        'no_operating_expense',
        'no_cogs',
        'no_obligations',
        'no_revenue',
    ];

    /** Urutan keparahan indikator untuk highlight/rekomendasi (kecil = lebih parah). */
    private const SEVERITY_RANK = [
        BhcIndicatorResult::STATUS_CRITICAL => 0,
        BhcIndicatorResult::STATUS_WATCH => 1,
        BhcIndicatorResult::STATUS_NEEDS_ATTENTION => 2,
    ];

    private const PRIORITY_BY_STATUS = [
        BhcIndicatorResult::STATUS_CRITICAL => 'high',
        BhcIndicatorResult::STATUS_WATCH => 'medium',
        BhcIndicatorResult::STATUS_NEEDS_ATTENTION => 'low',
    ];

    public function __construct(
        private readonly BhcMetricContext $context = new BhcMetricContext,
        private readonly BhcBenchmarkRegistry $benchmarks = new BhcBenchmarkRegistry,
        private readonly LiquidityDimensionCalculator $liquidity = new LiquidityDimensionCalculator,
        private readonly ProfitabilityDimensionCalculator $profitability = new ProfitabilityDimensionCalculator,
        private readonly EfficiencyDimensionCalculator $efficiency = new EfficiencyDimensionCalculator,
        private readonly SolvencyDimensionCalculator $solvency = new SolvencyDimensionCalculator,
        private readonly HrDimensionCalculator $hr = new HrDimensionCalculator,
        private readonly ComplianceDimensionCalculator $compliance = new ComplianceDimensionCalculator,
    ) {}

    private static function withoutLedgerData(BhcDimensionResult $result): BhcDimensionResult
    {
        $indicators = array_map(
            static fn (BhcIndicatorResult $i): BhcIndicatorResult => new BhcIndicatorResult(
                $i->code,
                $i->dimensionKey,
                $i->weightPct,
                BhcIndicatorResult::STATUS_NOT_APPLICABLE,
                null,
                null,
                $i->unit,
                ['reason' => 'no_ledger_data'],
            ),
            $result->indicators,
        );

        return new BhcDimensionResult($result->key, $result->defaultWeightPct, null, '0.00', $indicators);
    }

    /**
     * Membangun snapshot metrik (`BhcMetricContext::build`) lalu mengevaluasinya.
     *
     * @return array<string, mixed>
     */
    public function evaluate(
        int $companyId,
        ?int $branchId,
        string $periodStart,
        string $periodEnd,
        ?string $comparisonStart = null,
        ?string $comparisonEnd = null,
        string $industryProfile = BhcBenchmarkRegistry::DEFAULT_PROFILE,
        ?string $previousOverallScore = null,
        ?string $locale = null,
    ): array {
        $snapshot = $this->context->build(
            $companyId,
            $branchId,
            $periodStart,
            $periodEnd,
            $comparisonStart,
            $comparisonEnd,
        );

        return $this->evaluateSnapshot($snapshot, $industryProfile, $previousOverallScore, $locale);
    }

    /**
     * @return array{
     *     overall_score: string,
     *     previous_overall_score: string|null,
     *     vs_previous_score: string|null,
     *     health_grade: string,
     *     data_completeness_pct: string,
     *     narrative_source: string,
     *     industry_benchmark_profile: string,
     *     executive_summary: array{
     *         narrative: string,
     *         positive_highlights: list<string>,
     *         warning_highlights: list<string>
     *     },
     *     dimensions_payload: list<array<string, mixed>>,
     *     priority_recommendations: list<array<string, mixed>>
     * }
     */
    public function evaluateSnapshot(
        BhcMetricSnapshot $snapshot,
        string $industryProfile = BhcBenchmarkRegistry::DEFAULT_PROFILE,
        ?string $previousOverallScore = null,
        ?string $locale = null,
    ): array {
        $profile = $this->benchmarks->normalize($industryProfile);
        $locale = $this->benchmarks->locale($locale);

        $results = [
            $this->liquidity->calculate($snapshot),
            $this->profitability->calculate($snapshot),
            $this->efficiency->calculate($snapshot),
            $this->solvency->calculate($snapshot),
            $this->hr->calculate($snapshot),
            $this->compliance->calculate($snapshot),
        ];

        // Perusahaan tanpa satu pun jurnal posted: tidak ada dasar penilaian, jangan memberi skor/alarm palsu.
        // Seluruh indikator dinormalisasi menjadi `not_applicable` agar tidak ada badge critical/watch palsu.
        $noData = ! $snapshot->hasLedgerData;
        $results = $noData
            ? array_map(static fn (BhcDimensionResult $r): BhcDimensionResult => self::withoutLedgerData($r), $results)
            : array_map(
                fn (BhcDimensionResult $r): BhcDimensionResult => $this->benchmarks->applyProfile($r, $profile),
                $results,
            );

        $weights = $this->effectiveWeights($results);
        $overall = $this->overallScore($results);
        $grade = $this->gradeFor($overall);
        $delta = $previousOverallScore === null ? null : bcsub($overall, $previousOverallScore, 2);
        $completeness = $noData ? '0.00' : $this->completeness($results);

        $dimensions = [];
        $indicators = [];
        foreach ($results as $result) {
            $payload = $this->dimensionPayload($result, $weights[$result->key], $profile, $locale);
            $dimensions[] = $payload;
            foreach ($payload['indicators'] as $indicator) {
                $indicators[] = $indicator + ['dimension_key' => $result->key];
            }
        }

        return [
            'overall_score' => $overall,
            'previous_overall_score' => $previousOverallScore,
            'vs_previous_score' => $delta,
            'health_grade' => $grade,
            'data_completeness_pct' => $completeness,
            'narrative_source' => BusinessHealthCheck::NARRATIVE_DETERMINISTIC,
            'industry_benchmark_profile' => $profile,
            'executive_summary' => $this->executiveSummary(
                $overall,
                $grade,
                $completeness,
                $delta,
                $dimensions,
                $noData ? [] : $indicators,
                $locale,
            ),
            'dimensions_payload' => $dimensions,
            'priority_recommendations' => $noData ? [] : $this->recommendations($indicators, $locale),
        ];
    }

    /**
     * Pemetaan skor ke grade (§4.2.1): >=80 very_healthy, >=70 healthy, >=60 fair, >=40 watch, selainnya critical.
     */
    public function gradeFor(string $score): string
    {
        return match (true) {
            bccomp($score, '80.00', 2) >= 0 => BusinessHealthCheck::GRADE_VERY_HEALTHY,
            bccomp($score, '70.00', 2) >= 0 => BusinessHealthCheck::GRADE_HEALTHY,
            bccomp($score, '60.00', 2) >= 0 => BusinessHealthCheck::GRADE_FAIR,
            bccomp($score, '40.00', 2) >= 0 => BusinessHealthCheck::GRADE_WATCH,
            default => BusinessHealthCheck::GRADE_CRITICAL,
        };
    }

    /**
     * Bobot efektif per dimensi: dimensi berskor mendapat `base × 100 ÷ Σbase`; sisa pembulatan dibebankan ke
     * dimensi terakhir yang aktif agar total tepat `100.00`. Dimensi terkecualikan bernilai `0.00`.
     *
     * @param  list<BhcDimensionResult>  $results
     * @return array<string, string>
     */
    private function effectiveWeights(array $results): array
    {
        $eligible = array_values(array_filter($results, static fn (BhcDimensionResult $r): bool => $r->score !== null));
        $weights = array_fill_keys(array_map(static fn (BhcDimensionResult $r): string => $r->key, $results), '0.00');
        $baseSum = '0.00';
        foreach ($eligible as $result) {
            $baseSum = bcadd($baseSum, $result->defaultWeightPct, 2);
        }
        if ($eligible === [] || bccomp($baseSum, '0', 2) <= 0) {
            return $weights;
        }

        $allocated = '0.00';
        $lastIndex = count($eligible) - 1;
        foreach ($eligible as $i => $result) {
            $weights[$result->key] = $i === $lastIndex
                ? bcsub(self::HUNDRED, $allocated, 2)
                : BcMath::round(bcdiv(bcmul($result->defaultWeightPct, '100', 6), $baseSum, 6), 2);
            $allocated = bcadd($allocated, $weights[$result->key], 2);
        }

        return $weights;
    }

    /**
     * @param  list<BhcDimensionResult>  $results
     */
    private function overallScore(array $results): string
    {
        $weighted = '0.0000';
        $baseSum = '0.00';
        foreach ($results as $result) {
            if ($result->score === null) {
                continue;
            }
            $baseSum = bcadd($baseSum, $result->defaultWeightPct, 2);
            $weighted = bcadd($weighted, bcmul($result->score, $result->defaultWeightPct, 4), 4);
        }
        if (bccomp($baseSum, '0', 2) <= 0) {
            return '0.00';
        }

        return BcMath::round(bcdiv($weighted, $baseSum, 6), 2);
    }

    /**
     * @param  list<BhcDimensionResult>  $results
     */
    private function completeness(array $results): string
    {
        $applicable = 0;
        $measurable = 0;
        foreach ($results as $result) {
            foreach ($result->indicators as $indicator) {
                if (($indicator->metadata['reason'] ?? null) === self::STRUCTURAL_NA_REASON) {
                    continue;
                }
                $applicable++;
                if ($indicator->isApplicable()) {
                    $measurable++;
                }
            }
        }
        if ($applicable === 0) {
            return '0.00';
        }

        return BcMath::round(bcdiv(bcmul((string) $measurable, '100', 6), (string) $applicable, 6), 2);
    }

    /**
     * @return array<string, mixed>
     */
    private function dimensionPayload(
        BhcDimensionResult $result,
        string $effectiveWeight,
        string $profile,
        string $locale,
    ): array {
        $key = $result->key;
        $label = $this->benchmarks->text("dimensions.{$key}.name", [], $locale);
        $total = count($result->indicators);
        $measurable = count(array_filter(
            $result->indicators,
            static fn (BhcIndicatorResult $i): bool => $i->isApplicable(),
        ));
        $included = $result->score !== null;
        $grade = $included ? $this->gradeFor((string) $result->score) : null;

        $narrativeKey = match (true) {
            $included => 'scored',
            $measurable === 0 => 'no_data',
            default => 'excluded',
        };
        $narrative = $this->benchmarks->text("dimension_narrative.{$narrativeKey}", [
            'label' => $label,
            'score' => $this->benchmarks->formatNumber((string) $result->score, $locale),
            'grade' => $grade === null ? '' : $this->benchmarks->text("grades.{$grade}", [], $locale),
            'measurable' => (string) $measurable,
            'total' => (string) $total,
        ], $locale);

        return [
            'key' => $key,
            'label' => $label,
            'summary' => $this->benchmarks->text("dimensions.{$key}.summary", [], $locale),
            'profile_note' => $this->benchmarks->profileNote($key, $profile, $locale),
            'base_weight' => $result->defaultWeightPct,
            'effective_weight' => $effectiveWeight,
            'included_in_overall' => $included,
            'score' => $result->score,
            'grade' => $grade,
            'active_weight_coverage_pct' => $result->activeWeightCoveragePct,
            'measurable_indicators' => $measurable,
            'total_indicators' => $total,
            'narrative' => $narrative,
            'indicators' => array_map(
                fn (BhcIndicatorResult $i): array => $this->indicatorPayload($i, $profile, $locale),
                $result->indicators,
            ),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function indicatorPayload(BhcIndicatorResult $indicator, string $profile, string $locale): array
    {
        return [
            'code' => $indicator->code,
            'label' => $this->benchmarks->text("indicators.{$indicator->code}.label", [], $locale),
            'weight_pct' => $indicator->weightPct,
            'status' => $indicator->status,
            'status_label' => $this->benchmarks->text("statuses.{$indicator->status}", [], $locale),
            'score' => $indicator->score,
            'raw_value' => $indicator->rawValue,
            'unit' => $indicator->unit,
            'value_label' => $this->valueLabel($indicator, $locale),
            'target_benchmark' => $this->benchmarks->targetBenchmark($indicator->code, $profile, $locale),
            'metadata' => $indicator->metadata,
        ];
    }

    private function valueLabel(BhcIndicatorResult $indicator, string $locale): string
    {
        if (! $indicator->isApplicable()) {
            return $this->benchmarks->text("statuses.{$indicator->status}", [], $locale);
        }
        if ($indicator->rawValue === null) {
            return $this->nullValueLabel($indicator, $locale);
        }
        $units = ['percent', 'days', 'ratio', 'currency', 'count'];
        $unit = in_array($indicator->unit, $units, true) ? $indicator->unit : 'count';

        return $this->benchmarks->text(
            "units.{$unit}",
            ['value' => $this->benchmarks->formatNumber($indicator->rawValue, $locale)],
            $locale,
        );
    }

    /** Kondisi faktual terlokalisasi untuk indikator berlaku tanpa nilai mentah, bukan label status mentah. */
    private function nullValueLabel(BhcIndicatorResult $indicator, string $locale): string
    {
        $reason = null;
        foreach (self::NULL_VALUE_FLAGS as $flag) {
            if (($indicator->metadata[$flag] ?? false) === true) {
                $reason = $flag;
                break;
            }
        }
        $reason ??= $indicator->code === 'SOL-01' ? 'non_positive_equity' : null;
        $label = $reason === null ? '' : $this->benchmarks->text("null_values.{$reason}", [], $locale);

        return $label !== '' ? $label : $this->benchmarks->text("statuses.{$indicator->status}", [], $locale);
    }

    /**
     * @param  list<array<string, mixed>>  $dimensions
     * @param  list<array<string, mixed>>  $indicators
     * @return array{narrative: string, positive_highlights: list<string>, warning_highlights: list<string>}
     */
    private function executiveSummary(
        string $overall,
        string $grade,
        string $completeness,
        ?string $delta,
        array $dimensions,
        array $indicators,
        string $locale,
    ): array {
        $included = array_filter($dimensions, static fn (array $d): bool => $d['included_in_overall'] === true);
        $parts = [];
        if ($included === []) {
            $parts[] = $this->benchmarks->text('summary.no_data', [], $locale);
        } else {
            $parts[] = $this->benchmarks->text(
                "summary.grade.{$grade}",
                ['score' => $this->benchmarks->formatNumber($overall, $locale)],
                $locale,
            );
            $parts[] = $this->trendText($delta, $locale);
        }
        $parts[] = $this->benchmarks->text(
            'summary.completeness',
            ['pct' => $this->benchmarks->formatNumber($completeness, $locale)],
            $locale,
        );

        $excluded = array_values(array_map(
            static fn (array $d): string => (string) $d['label'],
            array_filter(
                $dimensions,
                static fn (array $d): bool => $d['included_in_overall'] === false && $d['measurable_indicators'] > 0,
            ),
        ));
        if ($excluded !== [] && $included !== []) {
            $parts[] = $this->benchmarks->text('summary.excluded', ['dimensions' => implode(', ', $excluded)], $locale);
        }

        return [
            'narrative' => implode(' ', array_filter($parts, static fn (string $p): bool => $p !== '')),
            'positive_highlights' => $this->highlights(
                $indicators,
                [BhcIndicatorResult::STATUS_VERY_HEALTHY, BhcIndicatorResult::STATUS_HEALTHY],
                'positive',
                $locale,
            ),
            'warning_highlights' => $this->highlights(
                $indicators,
                [BhcIndicatorResult::STATUS_CRITICAL, BhcIndicatorResult::STATUS_WATCH],
                'warning',
                $locale,
            ),
        ];
    }

    private function trendText(?string $delta, string $locale): string
    {
        if ($delta === null) {
            return $this->benchmarks->text('summary.trend.none', [], $locale);
        }
        $comparison = bccomp($delta, '0', 2);
        $key = match ($comparison) {
            1 => 'up',
            -1 => 'down',
            default => 'stable',
        };

        return $this->benchmarks->text(
            "summary.trend.{$key}",
            ['delta' => $this->benchmarks->formatNumber(ltrim($delta, '-'), $locale)],
            $locale,
        );
    }

    /**
     * @param  list<array<string, mixed>>  $indicators
     * @param  list<string>  $statuses
     * @return list<string>
     */
    private function highlights(array $indicators, array $statuses, string $kind, string $locale): array
    {
        $selected = array_values(array_filter(
            $indicators,
            static fn (array $i): bool => in_array($i['status'], $statuses, true),
        ));
        usort($selected, function (array $a, array $b) use ($kind): int {
            if ($kind === 'positive') {
                return bccomp((string) $b['score'], (string) $a['score'], 2)
                    ?: bccomp((string) $b['weight_pct'], (string) $a['weight_pct'], 2)
                    ?: strcmp((string) $a['code'], (string) $b['code']);
            }

            return $this->compareBySeverity($a, $b);
        });

        $texts = [];
        foreach (array_slice($selected, 0, self::MAX_HIGHLIGHTS) as $i) {
            $params = ['value' => $i['value_label'], 'benchmark' => $i['target_benchmark']];
            // Tanpa nilai mentah, templat indikator ("rasio :value ...") tidak gramatikal: pakai format label-kondisi.
            $text = $i['raw_value'] === null
                ? $this->benchmarks->text("null_highlight.{$kind}", $params + ['label' => $i['label']], $locale)
                : $this->benchmarks->text("indicators.{$i['code']}.{$kind}", $params, $locale);
            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * @param  list<array<string, mixed>>  $indicators
     * @return list<array<string, mixed>>
     */
    private function recommendations(array $indicators, string $locale): array
    {
        $selected = array_values(array_filter(
            $indicators,
            static fn (array $i): bool => isset(self::PRIORITY_BY_STATUS[$i['status']]),
        ));
        usort($selected, fn (array $a, array $b): int => $this->compareBySeverity($a, $b));

        return array_map(fn (array $i): array => [
            'priority_level' => self::PRIORITY_BY_STATUS[$i['status']],
            'dimension_key' => $i['dimension_key'],
            'indicator_code' => $i['code'],
            'current_value' => $i['value_label'],
            'score' => $i['score'],
            'title' => $this->benchmarks->text("indicators.{$i['code']}.action_title", [], $locale),
            'action_detail' => $this->benchmarks->text("indicators.{$i['code']}.action_detail", [], $locale),
            'target_benchmark' => $i['target_benchmark'],
        ], $selected);
    }

    /**
     * Lebih parah dahulu; seri diurutkan bobot indikator (dampak) menurun lalu kode.
     *
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function compareBySeverity(array $a, array $b): int
    {
        return (self::SEVERITY_RANK[$a['status']] ?? 9) <=> (self::SEVERITY_RANK[$b['status']] ?? 9)
            ?: bccomp((string) $b['weight_pct'], (string) $a['weight_pct'], 2)
            ?: strcmp((string) $a['code'], (string) $b['code']);
    }
}
