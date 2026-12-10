<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcDimensionResult;
use App\DTOs\BusinessHealthCheck\BhcIndicatorResult;
use App\DTOs\BusinessHealthCheck\BhcMetricSnapshot;
use App\Services\BusinessHealthCheck\Concerns\BuildsBhcIndicators;

/**
 * D3 Efisiensi Operasional (BHC-PR3, #1211; bobot dimensi 15%): EFI-01..05, BCMath murni tanpa float.
 * Perusahaan jasa non-stok memperoleh `not_applicable` (bukan skor palsu) pada indikator persediaan.
 */
final class EfficiencyDimensionCalculator
{
    use BuildsBhcIndicators;

    public const KEY = 'efficiency';

    public const DEFAULT_WEIGHT_PCT = '15.00';

    public function calculate(BhcMetricSnapshot $s): BhcDimensionResult
    {
        return BhcDimensionResult::fromIndicators(self::KEY, self::DEFAULT_WEIGHT_PCT, [
            $this->inventoryTurnover($s),
            $this->cogsRatio($s),
            $this->procurement($s),
            $this->slowMoving($s),
            $this->inventoryAccuracy($s),
        ]);
    }

    private function inventoryTurnover(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $avg = $s->operations->averageInventoryValue;
        if (bccomp($avg, '0', 2) <= 0) {
            return $this->notApplicable('EFI-01', self::KEY, '25.00', 'days', 'no_inventory');
        }
        if (bccomp($s->cogs, '0', 2) <= 0) {
            return $this->indicator('EFI-01', self::KEY, '25.00', BhcIndicatorResult::STATUS_CRITICAL, null, 'days', ['average_inventory' => $avg, 'no_cogs' => true]);
        }

        $dio = $this->ratio(bcmul($avg, (string) $s->periodDays(), 2), $s->cogs) ?? '0.00';

        return $this->indicator('EFI-01', self::KEY, '25.00', $this->lowerIsBetter($dio, ['30', '45', '75', '120']), $dio, 'days', ['average_inventory' => $avg, 'cogs' => $s->cogs]);
    }

    private function cogsRatio(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        if (bccomp($s->revenue, '0', 2) <= 0) {
            return $this->notApplicable('EFI-02', self::KEY, '25.00', 'percent', 'no_revenue');
        }
        if (bccomp($s->cogs, '0', 2) <= 0 && bccomp($s->operations->averageInventoryValue, '0', 2) <= 0) {
            return $this->notApplicable('EFI-02', self::KEY, '25.00', 'percent', 'no_cogs_or_inventory');
        }

        $pct = $this->ratio($s->cogs, $s->revenue, '100') ?? '0.00';

        return $this->indicator('EFI-02', self::KEY, '25.00', $this->lowerIsBetter($pct, ['60', '75', '85', '95']), $pct, 'percent', ['cogs' => $s->cogs]);
    }

    private function procurement(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $o = $s->operations;
        $hasPo = $o->purchaseOrdersDue > 0;
        $hasProduction = $o->productionOrderCount > 0 && bccomp($o->productionCost, '0', 2) > 0;
        if (! $hasPo && ! $hasProduction) {
            return $this->notApplicable('EFI-03', self::KEY, '20.00', 'percent', 'no_purchase_orders_or_production');
        }

        $status = null;
        $raw = null;
        $meta = ['purchase_orders_due' => $o->purchaseOrdersDue, 'purchase_orders_on_time' => $o->purchaseOrdersOnTime];
        if ($hasPo) {
            $onTimePct = $this->ratio((string) $o->purchaseOrdersOnTime, (string) $o->purchaseOrdersDue, '100') ?? '0.00';
            $status = $this->higherIsBetter($onTimePct, ['98', '90', '75', '60']);
            $raw = $onTimePct;
        }
        // Varians produksi (51200) hanya memengaruhi indikator bila ada selisih, atau bila tidak ada PO sebagai dasar.
        if ($hasProduction && (bccomp($o->productionVariance, '0', 2) !== 0 || ! $hasPo)) {
            $variancePct = $this->ratio($this->abs($o->productionVariance), $o->productionCost, '100') ?? '0.00';
            $varianceStatus = $this->lowerIsBetter($variancePct, ['2', '5', '10', '20']);
            $status = $status === null ? $varianceStatus : $this->worseOf($status, $varianceStatus);
            $raw ??= $variancePct;
            $meta['production_variance_pct'] = $variancePct;
        }

        return $this->indicator('EFI-03', self::KEY, '20.00', (string) $status, $raw, 'percent', $meta);
    }

    private function slowMoving(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $total = $s->operations->inventoryValue;
        if (bccomp($total, '0', 2) <= 0) {
            return $this->notApplicable('EFI-04', self::KEY, '15.00', 'percent', 'no_inventory');
        }

        $pct = $this->ratio($s->operations->atRiskInventoryValue, $total, '100') ?? '0.00';
        if (bccomp($pct, '100', 2) > 0) {
            $pct = '100.00';
        }

        return $this->indicator('EFI-04', self::KEY, '15.00', $this->lowerIsBetter($pct, ['2', '5', '10', '20']), $pct, 'percent', ['at_risk_value' => $s->operations->atRiskInventoryValue, 'inventory_value' => $total]);
    }

    private function inventoryAccuracy(BhcMetricSnapshot $s): BhcIndicatorResult
    {
        $o = $s->operations;
        if (bccomp($o->averageInventoryValue, '0', 2) <= 0) {
            return $this->notApplicable('EFI-05', self::KEY, '15.00', 'percent', 'no_inventory');
        }

        $variance = bcadd($o->stocktakeVarianceValue, $o->stockAdjustmentValue, 2);
        $pct = $this->ratio($variance, $o->averageInventoryValue, '100') ?? '0.00';
        $meta = ['stocktake_variance' => $o->stocktakeVarianceValue, 'adjustment_value' => $o->stockAdjustmentValue];
        if ($o->stocktakeCount === 0 && $o->adjustmentCount === 0) {
            // Tanpa opname/penyesuaian pada periode akurasi tidak terbukti: jangan beri skor sempurna.
            return $this->indicator('EFI-05', self::KEY, '15.00', BhcIndicatorResult::STATUS_HEALTHY, $pct, 'percent', $meta + ['no_stocktake_in_period' => true]);
        }

        return $this->indicator('EFI-05', self::KEY, '15.00', $this->lowerIsBetter($pct, ['0.5', '1', '3', '5']), $pct, 'percent', $meta);
    }
}
