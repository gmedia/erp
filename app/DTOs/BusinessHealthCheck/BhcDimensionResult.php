<?php

declare(strict_types=1);

namespace App\DTOs\BusinessHealthCheck;

use App\Support\Accounting\BcMath;

/**
 * Hasil satu dimensi BHC (BHC-PR2, #1203): rata-rata tertimbang BCMath atas indikator aktif dengan
 * redistribusi bobot proporsional; `score` null bila bobot indikator berdata < 50% (blueprint §4.2).
 */
final readonly class BhcDimensionResult
{
    private const MIN_COVERAGE_PCT = '50.00';

    /**
     * @param  list<BhcIndicatorResult>  $indicators
     */
    public function __construct(
        public string $key,
        public string $defaultWeightPct,
        public ?string $score,
        public string $activeWeightCoveragePct,
        public array $indicators,
    ) {}

    /**
     * @param  list<BhcIndicatorResult>  $indicators
     */
    public static function fromIndicators(string $key, string $defaultWeightPct, array $indicators): self
    {
        $total = '0.00';
        $active = '0.00';
        $weighted = '0.00';
        foreach ($indicators as $indicator) {
            $total = bcadd($total, $indicator->weightPct, 2);
            if ($indicator->isApplicable() && $indicator->score !== null) {
                $active = bcadd($active, $indicator->weightPct, 2);
                $weighted = bcadd($weighted, bcmul($indicator->score, $indicator->weightPct, 4), 4);
            }
        }

        $coverage = bccomp($total, '0', 2) > 0 ? BcMath::round(bcdiv(bcmul($active, '100', 6), $total, 6), 2) : '0.00';
        $score = bccomp($coverage, self::MIN_COVERAGE_PCT, 2) >= 0 && bccomp($active, '0', 2) > 0
            ? BcMath::round(bcdiv($weighted, $active, 6), 2)
            : null;

        return new self($key, $defaultWeightPct, $score, $coverage, $indicators);
    }

    /**
     * @return array{key: string, default_weight_pct: string, score: string|null, active_weight_coverage_pct: string, indicators: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'default_weight_pct' => $this->defaultWeightPct,
            'score' => $this->score,
            'active_weight_coverage_pct' => $this->activeWeightCoveragePct,
            'indicators' => array_map(static fn (BhcIndicatorResult $i): array => $i->toArray(), $this->indicators),
        ];
    }
}
