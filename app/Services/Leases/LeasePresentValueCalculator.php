<?php

namespace App\Services\Leases;

use App\Support\Accounting\BcMath;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Kalkulator nilai kini dan jadwal amortisasi sewa PSAK 73 / IFRS 16 (T9A-PR6, #1675).
 *
 * Murni BCMath tanpa cast float:
 * - Tarif bulanan = IBR tahunan / 1200; faktor diskonto dihitung berulang pada skala 12.
 * - Mode `arrears` mendiskon pembayaran bulanan dengan (1 + r)^t; mode `advance`
 *   (annuity due) mendiskon dengan (1 + r)^(t - 1). Jaminan residu selalu jatuh tempo
 *   di akhir periode N sehingga didiskon dengan (1 + r)^N pada kedua mode.
 * - IDC dan provisi restorasi menambah ROU tanpa menambah liabilitas (PSAK 73 para 24).
 * - ROU non-moneter dijabarkan sekali pada kurs commencement (PSAK 10) lalu disusutkan
 *   garis lurus hingga nol.
 */
class LeasePresentValueCalculator
{
    public const TIMING_ARREARS = 'arrears';

    public const TIMING_ADVANCE = 'advance';

    public const MAX_TERM_MONTHS = 600;

    public const MAX_ANNUAL_IBR_PERCENT = 1000;

    private const SCALE = 12;

    private const MONEY_SCALE = 2;

    /**
     * @param  array{
     *     term_months?: int|string|null,
     *     payment_timing?: string|null,
     *     monthly_payment_amount?: int|float|string|null,
     *     annual_ibr_percent?: int|float|string|null,
     *     initial_direct_cost?: int|float|string|null,
     *     restoration_provision?: int|float|string|null,
     *     residual_guarantee?: int|float|string|null,
     *     exchange_rate?: int|float|string|null,
     *     commencement_date?: DateTimeInterface|string|null,
     *     is_short_term_exempt?: bool,
     *     is_low_value_exempt?: bool
     * } $input
     * @return array{
     *     initial_liability_amount: string,
     *     initial_rou_amount: string,
     *     initial_liability_functional: string,
     *     initial_rou_functional: string,
     *     schedule: list<array{
     *         period_number: int,
     *         due_date: string,
     *         opening_liability: string,
     *         payment_amount: string,
     *         interest_amount: string,
     *         principal_reduction: string,
     *         closing_liability: string,
     *         rou_depreciation_amount: string,
     *         closing_rou_nbv: string,
     *         payment_functional: string,
     *         interest_functional: string,
     *         principal_functional: string,
     *         rou_depreciation_functional: string,
     *         closing_rou_nbv_functional: string
     *     }>
     * }
     */
    public function calculate(array $input): array
    {
        $termMonths = $this->normalizeTermMonths($input['term_months'] ?? 0);

        if ($termMonths < 1) {
            throw new InvalidArgumentException('term_months minimal 1.');
        }

        if ($termMonths > self::MAX_TERM_MONTHS) {
            throw new InvalidArgumentException('term_months maksimal 600.');
        }

        $paymentTiming = (string) ($input['payment_timing'] ?? self::TIMING_ARREARS);

        if (! in_array($paymentTiming, [self::TIMING_ARREARS, self::TIMING_ADVANCE], true)) {
            throw new InvalidArgumentException('payment_timing harus arrears atau advance.');
        }

        $annualIbrPercent = $this->normalizeDecimal($input['annual_ibr_percent'] ?? '0', '0');

        if (bccomp($annualIbrPercent, '0', self::SCALE) < 0) {
            throw new InvalidArgumentException('annual_ibr_percent tidak boleh negatif.');
        }

        if (bccomp($annualIbrPercent, (string) self::MAX_ANNUAL_IBR_PERCENT, self::SCALE) > 0) {
            throw new InvalidArgumentException('annual_ibr_percent maksimal 1000.');
        }

        $monthlyPayment = BcMath::round(
            $this->normalizeDecimal($input['monthly_payment_amount'] ?? '0', '0'),
            self::MONEY_SCALE,
        );
        $initialDirectCost = $this->normalizeDecimal($input['initial_direct_cost'] ?? '0.00', '0.00');
        $restorationProvision = $this->normalizeDecimal($input['restoration_provision'] ?? '0.00', '0.00');
        $residualGuarantee = BcMath::round(
            $this->normalizeDecimal($input['residual_guarantee'] ?? '0.00', '0.00'),
            self::MONEY_SCALE,
        );
        $exchangeRate = $this->normalizeDecimal($input['exchange_rate'] ?? '1.000000', '1.000000');

        $commencementDate = $input['commencement_date'] ?? null;

        if ($commencementDate === null || $commencementDate === '') {
            throw new InvalidArgumentException('commencement_date wajib diisi.');
        }

        $start = $commencementDate instanceof DateTimeInterface
            ? CarbonImmutable::instance($commencementDate)
            : CarbonImmutable::parse((string) $commencementDate);

        $isExempt = (bool) ($input['is_short_term_exempt'] ?? false)
            || (bool) ($input['is_low_value_exempt'] ?? false);

        if ($isExempt) {
            return $this->exemptResult(
                termMonths: $termMonths,
                paymentTiming: $paymentTiming,
                monthlyPayment: $monthlyPayment,
                residualGuarantee: $residualGuarantee,
                exchangeRate: $exchangeRate,
                start: $start,
            );
        }

        $monthlyRate = bcdiv($annualIbrPercent, '1200', self::SCALE);
        $onePlusRate = bcadd('1', $monthlyRate, self::SCALE);
        $discountFactors = $this->discountFactors($onePlusRate, $termMonths);

        $initialLiability = $this->presentValue(
            termMonths: $termMonths,
            paymentTiming: $paymentTiming,
            monthlyPayment: $monthlyPayment,
            residualGuarantee: $residualGuarantee,
            discountFactors: $discountFactors,
        );
        $initialRou = BcMath::round(
            bcadd(bcadd($initialLiability, $initialDirectCost, 4), $restorationProvision, 4),
            self::MONEY_SCALE,
        );
        $initialLiabilityFunctional = BcMath::round(
            bcmul($initialLiability, $exchangeRate, 8),
            self::MONEY_SCALE,
        );
        $initialRouFunctional = BcMath::round(
            bcmul($initialRou, $exchangeRate, 8),
            self::MONEY_SCALE,
        );

        return [
            'initial_liability_amount' => $initialLiability,
            'initial_rou_amount' => $initialRou,
            'initial_liability_functional' => $initialLiabilityFunctional,
            'initial_rou_functional' => $initialRouFunctional,
            'schedule' => $this->buildSchedule(
                termMonths: $termMonths,
                paymentTiming: $paymentTiming,
                monthlyPayment: $monthlyPayment,
                residualGuarantee: $residualGuarantee,
                monthlyRate: $monthlyRate,
                exchangeRate: $exchangeRate,
                start: $start,
                initialLiability: $initialLiability,
                initialRou: $initialRou,
                initialRouFunctional: $initialRouFunctional,
            ),
        ];
    }

    private function normalizeTermMonths(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value) && is_finite($value) && floor($value) === $value) {
            return (int) $value;
        }

        if (is_string($value) && preg_match('/\A\d+\z/', trim($value)) === 1) {
            return (int) trim($value);
        }

        throw new InvalidArgumentException('term_months harus bilangan bulat.');
    }

    private function normalizeDecimal(mixed $value, string $default): string
    {
        if ($value === null || $value === '') {
            return $default;
        }

        $normalized = BcMath::normalizeDecimalString($value);

        if ($normalized === null) {
            throw new InvalidArgumentException('Nilai desimal tidak valid.');
        }

        return $normalized;
    }

    /**
     * @return list<string> indeks 0..N dengan faktor[k] = (1 + r)^k pada skala 12
     */
    private function discountFactors(string $onePlusRate, int $termMonths): array
    {
        $factors = [bcadd('1', '0', self::SCALE)];

        for ($period = 1; $period <= $termMonths; $period++) {
            $factors[$period] = bcmul($factors[$period - 1], $onePlusRate, self::SCALE);
        }

        return $factors;
    }

    /**
     * @param  list<string>  $discountFactors
     */
    private function presentValue(
        int $termMonths,
        string $paymentTiming,
        string $monthlyPayment,
        string $residualGuarantee,
        array $discountFactors,
    ): string {
        $pv = bcadd('0', '0', self::SCALE);
        $hasResidualGuarantee = bccomp($residualGuarantee, '0', self::MONEY_SCALE) > 0;

        if ($paymentTiming === self::TIMING_ADVANCE) {
            for ($period = 1; $period <= $termMonths; $period++) {
                $discounted = bcdiv($monthlyPayment, $discountFactors[$period - 1], self::SCALE);
                $pv = bcadd($pv, $discounted, self::SCALE);
            }

            if ($hasResidualGuarantee) {
                $pv = bcadd(
                    $pv,
                    bcdiv($residualGuarantee, $discountFactors[$termMonths], self::SCALE),
                    self::SCALE,
                );
            }
        } else {
            for ($period = 1; $period <= $termMonths; $period++) {
                $payment = $period === $termMonths
                    ? bcadd($monthlyPayment, $residualGuarantee, self::MONEY_SCALE)
                    : $monthlyPayment;
                $discounted = bcdiv($payment, $discountFactors[$period], self::SCALE);
                $pv = bcadd($pv, $discounted, self::SCALE);
            }
        }

        return BcMath::round($pv, self::MONEY_SCALE);
    }

    /**
     * @return array{
     *     initial_liability_amount: string,
     *     initial_rou_amount: string,
     *     initial_liability_functional: string,
     *     initial_rou_functional: string,
     *     schedule: list<array{
     *         period_number: int,
     *         due_date: string,
     *         opening_liability: string,
     *         payment_amount: string,
     *         interest_amount: string,
     *         principal_reduction: string,
     *         closing_liability: string,
     *         rou_depreciation_amount: string,
     *         closing_rou_nbv: string,
     *         payment_functional: string,
     *         interest_functional: string,
     *         principal_functional: string,
     *         rou_depreciation_functional: string,
     *         closing_rou_nbv_functional: string
     *     }>
     * }
     */
    private function exemptResult(
        int $termMonths,
        string $paymentTiming,
        string $monthlyPayment,
        string $residualGuarantee,
        string $exchangeRate,
        CarbonImmutable $start,
    ): array {
        $schedule = [];

        for ($period = 1; $period <= $termMonths; $period++) {
            $payment = $period === $termMonths
                ? bcadd($monthlyPayment, $residualGuarantee, self::MONEY_SCALE)
                : $monthlyPayment;

            $schedule[] = [
                'period_number' => $period,
                'due_date' => $this->dueDate($start, $paymentTiming, $period),
                'opening_liability' => '0.00',
                'payment_amount' => $payment,
                'interest_amount' => '0.00',
                'principal_reduction' => '0.00',
                'closing_liability' => '0.00',
                'rou_depreciation_amount' => '0.00',
                'closing_rou_nbv' => '0.00',
                'payment_functional' => $this->toFunctional($payment, $exchangeRate),
                'interest_functional' => '0.00',
                'principal_functional' => '0.00',
                'rou_depreciation_functional' => '0.00',
                'closing_rou_nbv_functional' => '0.00',
            ];
        }

        return [
            'initial_liability_amount' => '0.00',
            'initial_rou_amount' => '0.00',
            'initial_liability_functional' => '0.00',
            'initial_rou_functional' => '0.00',
            'schedule' => $schedule,
        ];
    }

    /**
     * @return list<array{
     *     period_number: int,
     *     due_date: string,
     *     opening_liability: string,
     *     payment_amount: string,
     *     interest_amount: string,
     *     principal_reduction: string,
     *     closing_liability: string,
     *     rou_depreciation_amount: string,
     *     closing_rou_nbv: string,
     *     payment_functional: string,
     *     interest_functional: string,
     *     principal_functional: string,
     *     rou_depreciation_functional: string,
     *     closing_rou_nbv_functional: string
     * }>
     */
    private function buildSchedule(
        int $termMonths,
        string $paymentTiming,
        string $monthlyPayment,
        string $residualGuarantee,
        string $monthlyRate,
        string $exchangeRate,
        CarbonImmutable $start,
        string $initialLiability,
        string $initialRou,
        string $initialRouFunctional,
    ): array {
        $depreciation = BcMath::round(
            bcdiv($initialRou, (string) $termMonths, 8),
            self::MONEY_SCALE,
        );
        $depreciationFunctional = BcMath::round(
            bcdiv($initialRouFunctional, (string) $termMonths, 8),
            self::MONEY_SCALE,
        );

        $opening = $initialLiability;
        $remainingRou = $initialRou;
        $remainingRouFunctional = $initialRouFunctional;
        $hasResidualGuarantee = bccomp($residualGuarantee, '0', self::MONEY_SCALE) > 0;
        $schedule = [];

        for ($period = 1; $period <= $termMonths; $period++) {
            $isFinal = $period === $termMonths;
            $payment = $isFinal
                ? bcadd($monthlyPayment, $residualGuarantee, self::MONEY_SCALE)
                : $monthlyPayment;

            if ($paymentTiming === self::TIMING_ADVANCE) {
                [$interest, $principal, $closing] = $this->advancePeriodAmounts(
                    period: $period,
                    termMonths: $termMonths,
                    opening: $opening,
                    monthlyPayment: $monthlyPayment,
                    payment: $payment,
                    monthlyRate: $monthlyRate,
                    hasResidualGuarantee: $hasResidualGuarantee,
                );
            } else {
                [$interest, $principal, $closing] = $this->arrearsPeriodAmounts(
                    isFinal: $isFinal,
                    opening: $opening,
                    payment: $payment,
                    monthlyRate: $monthlyRate,
                );
            }

            $rouDepreciation = $isFinal ? $remainingRou : $depreciation;
            $rouDepreciationFunctional = $isFinal ? $remainingRouFunctional : $depreciationFunctional;
            $closingRou = bcsub($remainingRou, $rouDepreciation, self::MONEY_SCALE);
            $closingRouFunctional = bcsub($remainingRouFunctional, $rouDepreciationFunctional, self::MONEY_SCALE);

            $schedule[] = [
                'period_number' => $period,
                'due_date' => $this->dueDate($start, $paymentTiming, $period),
                'opening_liability' => $opening,
                'payment_amount' => $payment,
                'interest_amount' => $interest,
                'principal_reduction' => $principal,
                'closing_liability' => $closing,
                'rou_depreciation_amount' => $rouDepreciation,
                'closing_rou_nbv' => $closingRou,
                'payment_functional' => $this->toFunctional($payment, $exchangeRate),
                'interest_functional' => $this->toFunctional($interest, $exchangeRate),
                'principal_functional' => $this->toFunctional($principal, $exchangeRate),
                'rou_depreciation_functional' => $rouDepreciationFunctional,
                'closing_rou_nbv_functional' => $closingRouFunctional,
            ];

            $opening = $closing;
            $remainingRou = $closingRou;
            $remainingRouFunctional = $closingRouFunctional;
        }

        return $schedule;
    }

    /**
     * @return array{0: string, 1: string, 2: string} [bunga, pokok, saldo akhir]
     */
    private function arrearsPeriodAmounts(
        bool $isFinal,
        string $opening,
        string $payment,
        string $monthlyRate,
    ): array {
        if ($isFinal) {
            $principal = $opening;
            $interest = bcsub($payment, $opening, self::MONEY_SCALE);

            return [$interest, $principal, '0.00'];
        }

        $interest = BcMath::round(bcmul($opening, $monthlyRate, self::SCALE), self::MONEY_SCALE);
        $principal = bcsub($payment, $interest, self::MONEY_SCALE);
        $closing = bcsub($opening, $principal, self::MONEY_SCALE);

        return [$interest, $principal, $closing];
    }

    /**
     * @return array{0: string, 1: string, 2: string} [bunga, pokok, saldo akhir]
     */
    private function advancePeriodAmounts(
        int $period,
        int $termMonths,
        string $opening,
        string $monthlyPayment,
        string $payment,
        string $monthlyRate,
        bool $hasResidualGuarantee,
    ): array {
        if ($termMonths === 1) {
            if ($hasResidualGuarantee) {
                return $this->finalAdvanceResidualAmounts($opening, $payment);
            }

            return ['0.00', $opening, '0.00'];
        }

        if ($period === $termMonths) {
            if ($hasResidualGuarantee) {
                return $this->finalAdvanceResidualAmounts($opening, $payment);
            }

            return ['0.00', $monthlyPayment, '0.00'];
        }

        if (! $hasResidualGuarantee && $period === $termMonths - 1) {
            $interest = bcsub(
                bcadd($monthlyPayment, $monthlyPayment, self::MONEY_SCALE),
                $opening,
                self::MONEY_SCALE,
            );
            $principal = bcsub($monthlyPayment, $interest, self::MONEY_SCALE);
            $closing = bcsub($opening, $principal, self::MONEY_SCALE);

            return [$interest, $principal, $closing];
        }

        $afterPayment = bcsub($opening, $monthlyPayment, self::MONEY_SCALE);
        $interest = BcMath::round(bcmul($afterPayment, $monthlyRate, self::SCALE), self::MONEY_SCALE);
        $principal = bcsub($monthlyPayment, $interest, self::MONEY_SCALE);
        $closing = bcsub($opening, $principal, self::MONEY_SCALE);

        return [$interest, $principal, $closing];
    }

    /**
     * @return array{0: string, 1: string, 2: string} [bunga, pokok, saldo akhir]
     */
    private function finalAdvanceResidualAmounts(string $opening, string $payment): array
    {
        $interest = bcsub($payment, $opening, self::MONEY_SCALE);
        $principal = $opening;

        return [$interest, $principal, '0.00'];
    }

    private function dueDate(CarbonImmutable $start, string $paymentTiming, int $period): string
    {
        $offset = $paymentTiming === self::TIMING_ADVANCE ? $period - 1 : $period;

        return $start->addMonthsNoOverflow($offset)->toDateString();
    }

    private function toFunctional(string $amount, string $exchangeRate): string
    {
        return BcMath::round(bcmul($amount, $exchangeRate, 8), self::MONEY_SCALE);
    }
}
