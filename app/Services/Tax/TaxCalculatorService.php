<?php

namespace App\Services\Tax;

use App\Models\TaxRule;
use RoundingMode;

/**
 * Kalkulator pajak 100% data-driven (blueprint T1A §2 & §3.2-C). Tidak ada konstanta tarif,
 * faktor DPP, atau kode pajak di sini: semuanya dibaca dari baris TaxRule.
 *
 * Basis perhitungan:
 * - Eksklusif: base = amount; dpp = base * multiplier; tax = dpp * rate.
 * - Inklusif:  base = amount / (1 + multiplier * rate); dpp = base * multiplier;
 *              tax = amount - base, sehingga base + tax === amount tanpa selisih pembulatan.
 *
 * Pembulatan: default half-up 2 desimal (konvensi RoundsLineAmounts). Mode lain dapat dipilih
 * lewat `calculation_formula.rounding` (`half_up` | `half_even` | `half_down`) pada aturan.
 */
class TaxCalculatorService
{
    /** @var array<string, RoundingMode> */
    private const ROUNDING_MODES = [
        'half_up' => RoundingMode::HalfAwayFromZero,
        'half_even' => RoundingMode::HalfEven,
        'half_down' => RoundingMode::HalfTowardsZero,
    ];

    /**
     * @return array{
     *     base_amount: float,
     *     dpp_multiplier_snapshot: float,
     *     dpp_amount: float,
     *     rate_percent_snapshot: float,
     *     tax_amount: float,
     *     tax_exchange_rate: float,
     *     dpp_idr: float,
     *     tax_amount_idr: float,
     * }
     */
    public function calculate(TaxRule $rule, float|int|string $amount, float|int|string $taxExchangeRate = 1): array
    {
        $multiplier = (float) $rule->dpp_multiplier;
        $ratePercent = (float) $rule->rate_percent;
        $rateRatio = $ratePercent / 100;
        $exchangeRate = (float) $taxExchangeRate;
        $mode = $this->roundingMode($rule);

        if ($rule->is_inclusive) {
            $base = $this->round(((float) $amount) / (1 + ($multiplier * $rateRatio)), $mode);
            $tax = $this->round(((float) $amount) - $base, $mode);
            $dpp = $this->round($base * $multiplier, $mode);
        } else {
            $base = $this->round((float) $amount, $mode);
            $dpp = $this->round($base * $multiplier, $mode);
            $tax = $this->round($dpp * $rateRatio, $mode);
        }

        return [
            'base_amount' => $base,
            'dpp_multiplier_snapshot' => $multiplier,
            'dpp_amount' => $dpp,
            'rate_percent_snapshot' => $ratePercent,
            'tax_amount' => $tax,
            'tax_exchange_rate' => $exchangeRate,
            'dpp_idr' => $this->round($dpp * $exchangeRate, $mode),
            'tax_amount_idr' => $this->round($tax * $exchangeRate, $mode),
        ];
    }

    private function round(float $value, RoundingMode $mode): float
    {
        return round($value, 2, $mode);
    }

    private function roundingMode(TaxRule $rule): RoundingMode
    {
        $formula = $rule->calculation_formula ?? [];
        $name = $formula['rounding'] ?? 'half_up';

        return self::ROUNDING_MODES[$name] ?? RoundingMode::HalfAwayFromZero;
    }
}
