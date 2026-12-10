<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck\Concerns;

use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\Support\Accounting\BcMath;

/**
 * Helper BCMath murni bersama kalkulator dimensi BHC (BHC-PR2, #1203): pembagian aman terhadap nol,
 * pemetaan ambang ke tier status, dan pembentuk `BhcIndicatorResult`.
 */
trait BuildsBhcIndicators
{
    /**
     * `numerator / denominator * multiplier` dibulatkan 2 desimal; pembagi <= 0 menghasilkan null.
     */
    private function ratio(string $numerator, string $denominator, string $multiplier = '1'): ?string
    {
        if (bccomp($denominator, '0', 2) <= 0) {
            return null;
        }

        return BcMath::round(bcdiv(bcmul($numerator, $multiplier, 6), $denominator, 6), 2);
    }

    private function abs(string $value): string
    {
        return ltrim($value, '-');
    }

    /**
     * Tier untuk metrik "makin besar makin baik". Ambang berurutan: [sangat sehat, sehat, perlu perhatian, waspada].
     *
     * @param  array{0: string, 1: string, 2: string, 3: string}  $thresholds
     */
    private function higherIsBetter(string $value, array $thresholds): string
    {
        $statuses = [
            BhcIndicatorResult::STATUS_VERY_HEALTHY,
            BhcIndicatorResult::STATUS_HEALTHY,
            BhcIndicatorResult::STATUS_NEEDS_ATTENTION,
            BhcIndicatorResult::STATUS_WATCH,
        ];
        foreach ($statuses as $i => $status) {
            if (bccomp($value, $thresholds[$i], 2) >= 0) {
                return $status;
            }
        }

        return BhcIndicatorResult::STATUS_CRITICAL;
    }

    /**
     * Tier untuk metrik "makin kecil makin baik" (batas atas inklusif).
     *
     * @param  array{0: string, 1: string, 2: string, 3: string}  $thresholds
     */
    private function lowerIsBetter(string $value, array $thresholds): string
    {
        $statuses = [
            BhcIndicatorResult::STATUS_VERY_HEALTHY,
            BhcIndicatorResult::STATUS_HEALTHY,
            BhcIndicatorResult::STATUS_NEEDS_ATTENTION,
            BhcIndicatorResult::STATUS_WATCH,
        ];
        foreach ($statuses as $i => $status) {
            if (bccomp($value, $thresholds[$i], 2) <= 0) {
                return $status;
            }
        }

        return BhcIndicatorResult::STATUS_CRITICAL;
    }

    private function worseOf(string $a, string $b): string
    {
        $rank = [
            BhcIndicatorResult::STATUS_VERY_HEALTHY => 0,
            BhcIndicatorResult::STATUS_HEALTHY => 1,
            BhcIndicatorResult::STATUS_NEEDS_ATTENTION => 2,
            BhcIndicatorResult::STATUS_WATCH => 3,
            BhcIndicatorResult::STATUS_CRITICAL => 4,
        ];

        return $rank[$a] >= $rank[$b] ? $a : $b;
    }

    /**
     * @param  array<string, string|int|bool|null>  $metadata
     */
    private function indicator(string $code, string $dimension, string $weight, string $status, ?string $raw, string $unit, array $metadata = []): BhcIndicatorResult
    {
        return new BhcIndicatorResult($code, $dimension, $weight, $status, BhcIndicatorResult::SCORES[$status] ?? null, $raw, $unit, $metadata);
    }

    /**
     * @param  array<string, string|int|bool|null>  $metadata
     */
    private function notApplicable(string $code, string $dimension, string $weight, string $unit, string $reason, array $metadata = []): BhcIndicatorResult
    {
        return new BhcIndicatorResult($code, $dimension, $weight, BhcIndicatorResult::STATUS_NOT_APPLICABLE, null, null, $unit, ['reason' => $reason] + $metadata);
    }
}
