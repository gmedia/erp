<?php

namespace App\Services\Tax;

use App\Models\TaxRule;
use InvalidArgumentException;

/**
 * Kalkulator pajak 100% data-driven (blueprint T1A §2 & §3.2-C). Tidak ada konstanta tarif,
 * faktor DPP, atau kode pajak di sini: semuanya dibaca dari baris TaxRule.
 *
 * Basis perhitungan:
 * - Eksklusif: base = amount; dpp = base * multiplier; tax = dpp * rate.
 * - Inklusif:  gross = amount (dibulatkan dulu); base = gross / (1 + multiplier * rate);
 *              dpp = base * multiplier; tax = gross - base, sehingga base + tax === gross.
 *
 * Pembulatan: default half-up 2 desimal (konvensi RoundsLineAmounts). Mode lain dapat dipilih
 * lewat `calculation_formula.rounding` (`half_up` | `half_even` | `half_down`) pada aturan.
 * Konstanta PHP_ROUND_* dipakai agar kompatibel dengan PHP 8.2 (composer.json: ^8.2).
 */
class TaxCalculatorService
{
    /** @var array<string, int> */
    private const ROUNDING_MODES = [
        'half_up' => PHP_ROUND_HALF_UP,
        'half_even' => PHP_ROUND_HALF_EVEN,
        'half_down' => PHP_ROUND_HALF_DOWN,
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
     *
     * @throws InvalidArgumentException bila multiplier/tarif negatif, kurs <= 0, atau pembagi inklusif <= 0
     */
    public function calculate(TaxRule $rule, float|int|string $amount, float|int|string $taxExchangeRate = 1): array
    {
        $multiplier = (float) $rule->dpp_multiplier;
        $ratePercent = (float) $rule->rate_percent;
        $exchangeRate = (float) $taxExchangeRate;

        $this->guardInputs($multiplier, $ratePercent, $exchangeRate);

        $rateRatio = $ratePercent / 100;
        $mode = $this->roundingMode($rule);

        if ($rule->is_inclusive) {
            $divisor = 1 + ($multiplier * $rateRatio);

            if ($divisor <= 0) {
                throw new InvalidArgumentException('Pembagi pajak inklusif harus lebih besar dari nol.');
            }

            $gross = $this->round((float) $amount, $mode);
            $base = $this->round($gross / $divisor, $mode);
            $tax = $this->round($gross - $base, $mode);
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

    private function guardInputs(float $multiplier, float $ratePercent, float $exchangeRate): void
    {
        if ($multiplier < 0) {
            throw new InvalidArgumentException('DPP multiplier tidak boleh negatif.');
        }

        if ($ratePercent < 0) {
            throw new InvalidArgumentException('Tarif pajak tidak boleh negatif.');
        }

        if ($exchangeRate <= 0) {
            throw new InvalidArgumentException('Kurs pajak harus lebih besar dari nol.');
        }
    }

    /**
     * @param  1|2|3  $mode  PHP_ROUND_HALF_UP (1), PHP_ROUND_HALF_DOWN (2), PHP_ROUND_HALF_EVEN (3)
     */
    private function round(float $value, int $mode): float
    {
        return round($value, 2, $mode);
    }

    /**
     * @return 1|2|3
     */
    private function roundingMode(TaxRule $rule): int
    {
        $formula = $rule->calculation_formula ?? [];
        $name = $formula['rounding'] ?? 'half_up';

        return self::ROUNDING_MODES[$name] ?? PHP_ROUND_HALF_UP;
    }
}
