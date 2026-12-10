<?php

declare(strict_types=1);

namespace App\Actions\BusinessHealthCheck;

use App\Exceptions\ApiErrorException;
use App\Models\BusinessHealthCheck;
use App\Models\FiscalYear;
use App\Models\User;
use App\Services\BusinessHealthCheck\BhcAiNarrativeEnricher;
use App\Services\BusinessHealthCheck\BhcBenchmarkRegistry;
use App\Services\BusinessHealthCheck\BhcDeterministicEngine;
use Illuminate\Support\Carbon;

/**
 * Menghasilkan dan menyimpan snapshot Business Health Check (BHC-PR6, #1225; blueprint §4.1.1/§4.3).
 *
 * Otorisasi perusahaan/cabang SUDAH diputuskan pemanggil (controller): `$companyId` dan `$branchId` di sini
 * dianggap hasil resolusi ketat. `branch_id` null = laporan konsolidasi perusahaan.
 *
 * `BusinessHealthCheck::$title` adalah teks bebas pengguna dan sengaja TIDAK pernah diteruskan ke enricher AI
 * (anti prompt-injection); enricher hanya menerima vektor agregat dari engine.
 */
final class GenerateBusinessHealthCheckAction
{
    public function __construct(
        private readonly BhcDeterministicEngine $engine,
        private readonly BhcAiNarrativeEnricher $enricher,
        private readonly BhcBenchmarkRegistry $benchmarks,
    ) {}

    /**
     * @param  array{
     *     title: string,
     *     period_start: string,
     *     period_end: string,
     *     comparison_start?: string|null,
     *     comparison_end?: string|null,
     *     industry_benchmark_profile?: string|null,
     *     enrich_with_ai?: bool|null,
     *     locale?: string|null
     * }  $input
     *
     * @throws ApiErrorException 422 bila perusahaan belum punya tahun fiskal yang melingkupi periode
     */
    public function execute(int $companyId, ?int $branchId, User $user, array $input): BusinessHealthCheck
    {
        $periodStart = (string) $input['period_start'];
        $periodEnd = (string) $input['period_end'];
        $fiscalYear = $this->resolveFiscalYear($periodStart, $periodEnd);

        [$comparisonStart, $comparisonEnd] = $this->resolveComparison(
            $periodStart,
            $periodEnd,
            $input['comparison_start'] ?? null,
            $input['comparison_end'] ?? null,
        );

        $profile = $this->benchmarks->normalize($input['industry_benchmark_profile'] ?? null);
        $locale = ($input['locale'] ?? null) === 'en' ? 'en' : 'id';

        $payload = $this->engine->evaluate(
            $companyId,
            $branchId,
            $periodStart,
            $periodEnd,
            $comparisonStart,
            $comparisonEnd,
            $profile,
            $this->previousOverallScore($companyId, $branchId, $periodEnd),
            $locale,
        );

        if (($input['enrich_with_ai'] ?? false) === true) {
            $payload = $this->enricher->enrich($payload, $locale, $periodStart, $periodEnd, $comparisonStart, $comparisonEnd);
        }

        $check = new BusinessHealthCheck([
            'branch_id' => $branchId,
            'fiscal_year_id' => $fiscalYear->id,
            'title' => (string) $input['title'],
            'period_start' => $periodStart,
            'period_end' => $periodEnd,
            'comparison_start' => $comparisonStart,
            'comparison_end' => $comparisonEnd,
            'overall_score' => $payload['overall_score'],
            'previous_overall_score' => $payload['previous_overall_score'],
            'health_grade' => $payload['health_grade'],
            'data_completeness_pct' => $payload['data_completeness_pct'],
            'narrative_source' => $payload['narrative_source'],
            'llm_model_used' => $payload['llm_model_used'] ?? null,
            'executive_summary' => $payload['executive_summary'],
            'dimensions_payload' => $payload['dimensions_payload'],
            'priority_recommendations' => $payload['priority_recommendations'],
            'industry_benchmark_profile' => $payload['industry_benchmark_profile'],
            'generated_by' => $user->id,
            'generated_at' => now(),
        ]);
        // `company_id` tidak mass-assignable: harus perusahaan aktif hasil otorisasi, bukan turunan cabang/default.
        $check->company_id = $companyId;
        $check->save();

        return $check;
    }

    /**
     * Tahun fiskal yang melingkupi akhir periode; fallback ke yang melingkupi awal periode.
     *
     * @throws ApiErrorException
     */
    private function resolveFiscalYear(string $periodStart, string $periodEnd): FiscalYear
    {
        foreach ([$periodEnd, $periodStart] as $date) {
            $fiscalYear = FiscalYear::query()
                ->where('start_date', '<=', $date)
                ->where('end_date', '>=', $date)
                ->orderByDesc('start_date')
                ->first();

            if ($fiscalYear !== null) {
                return $fiscalYear;
            }
        }

        throw ApiErrorException::translated(422, 'business_health_check.fiscal_year_missing', 'business_health_check_api.fiscal_year_missing');
    }

    /**
     * Pembanding eksplisit dipakai apa adanya; bila kosong, periode setara (durasi hari sama) tepat sebelum awal periode.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function resolveComparison(string $periodStart, string $periodEnd, ?string $comparisonStart, ?string $comparisonEnd): array
    {
        if ($comparisonStart !== null && $comparisonEnd !== null) {
            return [$comparisonStart, $comparisonEnd];
        }

        $start = Carbon::parse($periodStart)->startOfDay();
        $days = (int) $start->diffInDays(Carbon::parse($periodEnd)->startOfDay()) + 1;
        $end = $start->copy()->subDay();

        return [$end->copy()->subDays($days - 1)->toDateString(), $end->toDateString()];
    }

    /**
     * Skor snapshot sebelumnya untuk pasangan (company_id, branch_id) yang sama; konsolidasi dibandingkan konsolidasi.
     */
    private function previousOverallScore(int $companyId, ?int $branchId, string $periodEnd): ?string
    {
        $previous = BusinessHealthCheck::query()
            ->where('company_id', $companyId)
            ->when($branchId === null, fn ($q) => $q->whereNull('branch_id'), fn ($q) => $q->where('branch_id', $branchId))
            ->where('period_end', '<', $periodEnd)
            ->orderByDesc('period_end')
            ->orderByDesc('id')
            ->first();

        return $previous === null ? null : (string) $previous->overall_score;
    }
}
