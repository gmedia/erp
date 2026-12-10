<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D4 Solvabilitas & Modal (BHC-PR2, #1203; bobot dimensi 15%): SOL-01..04, BCMath murni tanpa float.
 */
final class SolvencyDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'solvency';

    public const DEFAULT_WEIGHT_PCT = '15.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->debtToEquity($s),
            $this->payablesStructure($s),
            $this->fixedAssetHealth($s),
            $this->obligationCoverage($s),
        ]);
    }

    private function debtToEquity(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $equity = $s->equity ?? '0.00';
        // [M-02] Cabang tidak mencatat ekuitas sendiri: DATA_TIDAK_TERSEDIA, bukan KRITIS palsu.
        if ($s->branchId !== null && bccomp($equity, '0', 2) === 0) {
            return $this->notApplicable('SOL-01', self::KEY, '30.00', 'ratio', 'branch_equity_not_recorded');
        }
        $hasLiabilities = bccomp($s->totalLiabilities, '0', 2) > 0;
        if (bccomp($equity, '0', 2) < 0 || (bccomp($equity, '0', 2) === 0 && $hasLiabilities)) {
            return $this->indicator('SOL-01', self::KEY, '30.00', BhcIndicatorResult::STATUS_CRITICAL, null, 'ratio', ['equity' => $equity, 'total_liabilities' => $s->totalLiabilities]);
        }
        if (bccomp($equity, '0', 2) === 0) {
            return $this->notApplicable('SOL-01', self::KEY, '30.00', 'ratio', 'no_equity_and_no_liabilities');
        }

        $der = $this->ratio($s->totalLiabilities, $equity) ?? '0.00';

        return $this->indicator('SOL-01', self::KEY, '30.00', $this->lowerIsBetter($der, ['0.5', '1', '2', '3']), $der, 'ratio', ['equity' => $equity]);
    }

    private function payablesStructure(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $hasPayables = bccomp($s->payablesTotal, '0', 2) > 0;
        $hasLiabilities = bccomp($s->totalLiabilities, '0', 2) > 0;
        if (! $hasPayables && ! $hasLiabilities) {
            return $this->notApplicable('SOL-02', self::KEY, '25.00', 'percent', 'no_liabilities');
        }

        $overduePct = $hasPayables ? ($this->ratio($s->payablesOverdue30, $s->payablesTotal, '100') ?? '0.00') : '0.00';
        $status = $this->lowerIsBetter($overduePct, ['2', '10', '20', '35']);
        $currentSharePct = null;
        if ($hasLiabilities) {
            $currentSharePct = $this->ratio($s->currentLiabilities, $s->totalLiabilities, '100') ?? '0.00';
            $status = $this->worseOf($status, $this->lowerIsBetter($currentSharePct, ['80', '100', '100', '100']));
        }

        return $this->indicator('SOL-02', self::KEY, '25.00', $status, $overduePct, 'percent', ['current_liability_share_pct' => $currentSharePct, 'payables_total' => $s->payablesTotal]);
    }

    private function fixedAssetHealth(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (bccomp($s->fixedAssetsGrossCost, '0', 2) <= 0) {
            return $this->notApplicable('SOL-03', self::KEY, '20.00', 'percent', 'no_fixed_assets');
        }
        $pct = $this->ratio($s->fixedAssetsNetBookValue, $s->fixedAssetsGrossCost, '100') ?? '0.00';

        return $this->indicator('SOL-03', self::KEY, '20.00', $this->higherIsBetter($pct, ['60', '40', '25', '10']), $pct, 'percent', ['gross_cost' => $s->fixedAssetsGrossCost, 'net_book_value' => $s->fixedAssetsNetBookValue]);
    }

    /**
     * DSCR proxy: (laba operasional + penyusutan 53000) periode ÷ kewajiban lancar jatuh tempo.
     */
    private function obligationCoverage(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $earnings = bcadd($s->operatingIncome(), $s->depreciationExpense, 2);
        if (bccomp($s->currentLiabilities, '0', 2) <= 0) {
            return bccomp($earnings, '0', 2) > 0
                ? $this->indicator('SOL-04', self::KEY, '25.00', BhcIndicatorResult::STATUS_VERY_HEALTHY, null, 'ratio', ['no_obligations' => true, 'operating_cash_earnings' => $earnings])
                : $this->notApplicable('SOL-04', self::KEY, '25.00', 'ratio', 'no_obligations');
        }
        $dscr = $this->ratio($earnings, $s->currentLiabilities) ?? '0.00';

        return $this->indicator('SOL-04', self::KEY, '25.00', $this->higherIsBetter($dscr, ['2', '1.5', '1', '0.5']), $dscr, 'ratio', ['operating_cash_earnings' => $earnings]);
    }
}
