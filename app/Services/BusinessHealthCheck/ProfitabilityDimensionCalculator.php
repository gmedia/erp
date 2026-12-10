<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D2 Profitabilitas (BHC-PR2, #1203; bobot dimensi 20%): PRO-01..05, BCMath murni tanpa float.
 */
final class ProfitabilityDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'profitability';

    public const DEFAULT_WEIGHT_PCT = '20.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->grossMargin($s),
            $this->netMargin($s),
            $this->returnOnAssets($s),
            $this->netIncomeTrend($s),
            $this->budgetAttainment($s),
        ]);
    }

    private function hasRevenue(BhcMetricSnapshot $s): bool
    {
        return bccomp($s->revenue, '0', 2) > 0;
    }

    private function grossMargin(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (! $this->hasRevenue($s)) {
            return $this->notApplicable('PRO-01', self::KEY, '25.00', 'percent', 'no_revenue');
        }
        $gpm = $this->ratio($s->grossProfit(), $s->revenue, '100') ?? '0.00';

        return $this->indicator('PRO-01', self::KEY, '25.00', $this->higherIsBetter($gpm, ['35', '25', '15', '5']), $gpm, 'percent', ['gross_profit' => $s->grossProfit()]);
    }

    private function netMargin(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (! $this->hasRevenue($s)) {
            return $this->notApplicable('PRO-02', self::KEY, '25.00', 'percent', 'no_revenue');
        }
        $npm = $this->ratio($s->netIncome, $s->revenue, '100') ?? '0.00';

        return $this->indicator('PRO-02', self::KEY, '25.00', $this->higherIsBetter($npm, ['20', '10', '5', '0']), $npm, 'percent', ['net_income' => $s->netIncome]);
    }

    private function returnOnAssets(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (bccomp($s->averageTotalAssets, '0', 2) <= 0) {
            return $this->notApplicable('PRO-03', self::KEY, '20.00', 'percent', 'no_assets');
        }
        $annualized = bcdiv(bcmul($s->netIncome, '365', 6), (string) $s->periodDays(), 6);
        $roa = $this->ratio($annualized, $s->averageTotalAssets, '100') ?? '0.00';

        return $this->indicator('PRO-03', self::KEY, '20.00', $this->higherIsBetter($roa, ['20', '12', '6', '0']), $roa, 'percent', ['period_days' => $s->periodDays()]);
    }

    private function netIncomeTrend(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (! $s->hasComparison) {
            return $this->notApplicable('PRO-04', self::KEY, '20.00', 'percent', 'no_comparison_period');
        }
        $previous = $s->comparisonNetIncome;
        if (bccomp($previous, '0', 2) === 0) {
            $status = match (bccomp($s->netIncome, '0', 2)) {
                1 => BhcIndicatorResult::STATUS_VERY_HEALTHY,
                -1 => BhcIndicatorResult::STATUS_CRITICAL,
                default => null,
            };

            return $status === null
                ? $this->notApplicable('PRO-04', self::KEY, '20.00', 'percent', 'no_net_income_in_both_periods')
                : $this->indicator('PRO-04', self::KEY, '20.00', $status, null, 'percent', ['previous_net_income' => $previous, 'previous_is_zero' => true]);
        }

        $trend = $this->ratio(bcsub($s->netIncome, $previous, 2), $this->abs($previous), '100') ?? '0.00';

        return $this->indicator('PRO-04', self::KEY, '20.00', $this->higherIsBetter($trend, ['15', '5', '-5', '-20']), $trend, 'percent', ['previous_net_income' => $previous]);
    }

    private function budgetAttainment(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if ($s->budgetRevenueTarget !== null && bccomp($s->budgetRevenueTarget, '0', 2) > 0) {
            $attainment = $this->ratio($s->revenue, $s->budgetRevenueTarget, '100') ?? '0.00';

            return $this->indicator('PRO-05', self::KEY, '10.00', $this->higherIsBetter($attainment, ['105', '95', '80', '60']), $attainment, 'percent', ['source' => 'budget', 'budget_revenue_target' => $s->budgetRevenueTarget]);
        }

        // Fallback tanpa Budget aktif: laba kotor harus menutup beban operasional (titik impas).
        if (bccomp($s->operatingExpense, '0', 2) <= 0) {
            return bccomp($s->grossProfit(), '0', 2) > 0
                ? $this->indicator('PRO-05', self::KEY, '10.00', BhcIndicatorResult::STATUS_VERY_HEALTHY, null, 'ratio', ['source' => 'break_even_fallback', 'no_operating_expense' => true])
                : $this->notApplicable('PRO-05', self::KEY, '10.00', 'ratio', 'no_budget_and_no_operating_activity', ['source' => 'break_even_fallback']);
        }
        $coverage = $this->ratio($s->grossProfit(), $s->operatingExpense) ?? '0.00';

        return $this->indicator('PRO-05', self::KEY, '10.00', $this->higherIsBetter($coverage, ['1.5', '1', '0.8', '0.5']), $coverage, 'ratio', ['source' => 'break_even_fallback']);
    }
}
