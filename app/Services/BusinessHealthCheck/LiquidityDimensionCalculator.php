<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D1 Likuiditas (BHC-PR2, #1203; bobot dimensi 20%): KES-01..04, BCMath murni tanpa float.
 */
final class LiquidityDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'liquidity';

    public const DEFAULT_WEIGHT_PCT = '20.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->cashRunway($s),
            $this->currentRatio($s),
            $this->receivables($s),
            $this->operatingCashFlow($s),
        ]);
    }

    private function cashRunway(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $daily = $s->averageDailyCashOutflow;
        if (bccomp($s->cash, '0', 2) <= 0) {
            return $this->indicator('KES-01', self::KEY, '30.00', BhcIndicatorResult::STATUS_CRITICAL, '0.00', 'days', ['cash' => $s->cash, 'average_daily_outflow' => $daily]);
        }
        if (bccomp($daily, '0', 2) <= 0) {
            return $this->indicator('KES-01', self::KEY, '30.00', BhcIndicatorResult::STATUS_VERY_HEALTHY, null, 'days', ['cash' => $s->cash, 'average_daily_outflow' => $daily, 'no_outflow' => true]);
        }

        $days = $this->ratio($s->cash, $daily) ?? '0.00';
        $status = $this->higherIsBetter($days, ['60', '30', '15', '7']);

        return $this->indicator('KES-01', self::KEY, '30.00', $status, $days, 'days', ['cash' => $s->cash, 'average_daily_outflow' => $daily]);
    }

    private function currentRatio(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (bccomp($s->currentLiabilities, '0', 2) <= 0) {
            return bccomp($s->currentAssets, '0', 2) > 0
                ? $this->indicator('KES-02', self::KEY, '25.00', BhcIndicatorResult::STATUS_VERY_HEALTHY, null, 'ratio', ['no_current_liabilities' => true])
                : $this->notApplicable('KES-02', self::KEY, '25.00', 'ratio', 'no_current_assets_or_liabilities');
        }

        $ratio = $this->ratio($s->currentAssets, $s->currentLiabilities) ?? '0.00';

        return $this->indicator('KES-02', self::KEY, '25.00', $this->higherIsBetter($ratio, ['2', '1.5', '1', '0.7']), $ratio, 'ratio');
    }

    private function receivables(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $hasAr = bccomp($s->receivablesTotal, '0', 2) > 0;
        $hasSales = bccomp($s->revenue, '0', 2) > 0;
        if (! $hasAr && ! $hasSales) {
            return $this->notApplicable('KES-03', self::KEY, '20.00', 'days', 'no_sales_or_receivables');
        }
        if (! $hasSales) {
            return $this->indicator('KES-03', self::KEY, '20.00', BhcIndicatorResult::STATUS_CRITICAL, null, 'days', ['receivables' => $s->receivablesTotal, 'no_sales' => true]);
        }

        $dso = $this->ratio(bcmul($s->receivablesTotal, (string) $s->periodDays(), 2), $s->revenue) ?? '0.00';
        $overduePct = $hasAr ? ($this->ratio($s->receivablesOverdue30, $s->receivablesTotal, '100') ?? '0.00') : '0.00';
        $status = $this->worseOf($this->lowerIsBetter($dso, ['15', '30', '45', '60']), $this->lowerIsBetter($overduePct, ['5', '15', '25', '40']));

        return $this->indicator('KES-03', self::KEY, '20.00', $status, $dso, 'days', ['overdue_30_pct' => $overduePct, 'receivables' => $s->receivablesTotal]);
    }

    private function operatingCashFlow(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $net = $s->netCashFlow();
        $previous = $s->comparisonNetCashFlow;
        $growth = null;
        if ($s->hasComparison && bccomp($previous, '0', 2) > 0) {
            $growth = $this->ratio(bcsub($net, $previous, 2), $previous, '100');
        }
        $meta = ['previous_net_cash_flow' => $s->hasComparison ? $previous : null, 'growth_pct' => $growth];

        $status = match (true) {
            bccomp($net, '0', 2) < 0 => $s->hasComparison && bccomp($net, $previous, 2) > 0 ? BhcIndicatorResult::STATUS_WATCH : BhcIndicatorResult::STATUS_CRITICAL,
            bccomp($net, '0', 2) === 0 => BhcIndicatorResult::STATUS_WATCH,
            ! $s->hasComparison => BhcIndicatorResult::STATUS_HEALTHY,
            $growth === null => BhcIndicatorResult::STATUS_VERY_HEALTHY,
            bccomp($growth, '0', 2) >= 0 => BhcIndicatorResult::STATUS_VERY_HEALTHY,
            bccomp($growth, '-20', 2) >= 0 => BhcIndicatorResult::STATUS_HEALTHY,
            default => BhcIndicatorResult::STATUS_NEEDS_ATTENTION,
        };

        return $this->indicator('KES-04', self::KEY, '25.00', $status, $net, 'currency', $meta);
    }
}
