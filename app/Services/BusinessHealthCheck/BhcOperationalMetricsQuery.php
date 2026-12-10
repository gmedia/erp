<?php

declare(strict_types=1);

namespace App\Services\BusinessHealthCheck;

use App\DTOs\BusinessHealthCheck\BhcOperationalMetrics;
use App\Services\BusinessHealthCheck\Concerns\ScopesBhcQueries;
use App\Support\Accounting\BcMath;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Query subledger D3 Efisiensi Operasional (BHC-PR3, #1211): persediaan (StockMovement/ProductLot), ketepatan
 * PO->GR, produksi, serta selisih opname/penyesuaian. Seluruh agregasi dibaca sebagai string DECIMAL (BCMath,
 * tanpa float) dan terisolasi per perusahaan/cabang lewat gudang -> cabang.
 */
final class BhcOperationalMetricsQuery
{
    use ScopesBhcQueries;

    /** Nilai buku persediaan per (produk, gudang) = saldo positif x biaya rata-rata (paritas laporan valuasi). */
    private const VALUE_SQL = 'GREATEST(sm.balance_after, 0) * COALESCE(sm.average_cost_after, p.cost)';

    private const PO_ACTIVE_STATUSES = ['confirmed', 'partially_received', 'fully_received', 'closed'];

    /**
     * @param  string  $productionVariance  mutasi akun 51200 pada periode (dari buku besar)
     */
    public function build(int $companyId, ?int $branchId, string $start, string $end, string $productionVariance): BhcOperationalMetrics
    {
        $opening = $this->inventoryValue($companyId, $branchId, CarbonImmutable::parse($start)->subDay()->toDateString());
        $closing = $this->inventoryValue($companyId, $branchId, $end);
        [$poDue, $poOnTime] = $this->purchaseOrderTimeliness($companyId, $branchId, $start, $end);
        [$prodCount, $prodCost] = $this->production($companyId, $branchId, $start, $end);
        [$stocktakeValue, $stocktakeCount] = $this->stocktakeVariance($companyId, $branchId, $start, $end);
        [$adjustmentValue, $adjustmentCount] = $this->stockAdjustments($companyId, $branchId, $start, $end);

        return new BhcOperationalMetrics(
            inventoryValue: $closing,
            openingInventoryValue: $opening,
            averageInventoryValue: BcMath::round(bcdiv(bcadd($opening, $closing, 2), '2', 4), 2),
            atRiskInventoryValue: $this->atRiskValue($companyId, $branchId, $end),
            stocktakeVarianceValue: $stocktakeValue,
            stockAdjustmentValue: $adjustmentValue,
            stocktakeCount: $stocktakeCount,
            adjustmentCount: $adjustmentCount,
            purchaseOrdersDue: $poDue,
            purchaseOrdersOnTime: $poOnTime,
            productionOrderCount: $prodCount,
            productionCost: $prodCost,
            productionVariance: $productionVariance,
        );
    }

    /**
     * Snapshot terakhir per (produk, gudang) bertanggal <= `$asOf`, terisolasi perusahaan/cabang.
     */
    private function positions(int $companyId, ?int $branchId, string $asOf): Builder
    {
        $cutoff = $asOf . ' 23:59:59';

        $query = DB::table('stock_movements as sm')
            ->join('products as p', 'p.id', '=', 'sm.product_id')
            ->join('warehouses as w', 'w.id', '=', 'sm.warehouse_id')
            ->where('sm.moved_at', '<=', $cutoff)
            ->whereNotExists(function (Builder $q) use ($cutoff): void {
                $q->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.product_id', 'sm.product_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm.warehouse_id')
                    ->where('sm_newer.moved_at', '<=', $cutoff)
                    ->where(function (Builder $inner): void {
                        $inner->whereColumn('sm_newer.moved_at', '>', 'sm.moved_at')
                            ->orWhere(function (Builder $tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm.id');
                            });
                    });
            });
        $this->scopeWarehouse($query, 'w', $companyId, $branchId);
        $query->whereRaw('COALESCE(sm.company_id, w.company_id, b.company_id) = ?', [$companyId]);

        return $query;
    }

    private function inventoryValue(int $companyId, ?int $branchId, string $asOf): string
    {
        $row = $this->positions($companyId, $branchId, $asOf)
            ->selectRaw('COALESCE(SUM(' . self::VALUE_SQL . '), 0) AS total')
            ->first();

        return BcMath::round((string) $row?->total, 2);
    }

    /**
     * Nilai posisi stok yang slow-moving (>= 90 hari tanpa outbound, sudah berumur >= 90 hari) ditambah lot
     * `qty_on_hand > 0` ber-`expiry_date <= end + 30 hari`. Dihitung unik per (produk, gudang) dan dibatasi nilai
     * posisinya, sehingga barang yang slow-moving sekaligus kedaluwarsa tidak terhitung ganda (<= total).
     */
    private function atRiskValue(int $companyId, ?int $branchId, string $end): string
    {
        $endDay = CarbonImmutable::parse($end);
        $slowCutoff = $endDay->subDays(90)->toDateString() . ' 23:59:59';
        $endTime = $end . ' 23:59:59';
        $expiryLimit = $endDay->addDays(30)->toDateString();

        $slow = 'EXISTS (SELECT 1 FROM stock_movements sm_old WHERE sm_old.product_id = sm.product_id
                AND sm_old.warehouse_id = sm.warehouse_id AND sm_old.moved_at <= ?)
            AND NOT EXISTS (SELECT 1 FROM stock_movements sm_out WHERE sm_out.product_id = sm.product_id
                AND sm_out.warehouse_id = sm.warehouse_id AND sm_out.quantity_out > 0
                AND sm_out.moved_at > ? AND sm_out.moved_at <= ?)';
        $expiring = 'COALESCE((SELECT SUM(pl.qty_on_hand * pl.unit_cost) FROM product_lots pl
            WHERE pl.product_id = sm.product_id AND pl.warehouse_id = sm.warehouse_id
            AND pl.qty_on_hand > 0 AND pl.expiry_date IS NOT NULL AND pl.expiry_date <= ?), 0)';
        $value = self::VALUE_SQL;

        $row = $this->positions($companyId, $branchId, $end)
            ->selectRaw(
                "COALESCE(SUM(LEAST({$value}, CASE WHEN {$slow} THEN {$value} ELSE {$expiring} END)), 0) AS total",
                [$slowCutoff, $slowCutoff, $endTime, $expiryLimit],
            )
            ->first();

        return BcMath::round((string) $row?->total, 2);
    }

    /**
     * PO aktif ber-`expected_delivery_date` pada periode: tepat waktu bila sudah diterima penuh (fully_received/closed)
     * dan penerimaan terkonfirmasi terakhir <= tanggal janji. Cabang diturunkan dari gudang PO.
     *
     * @return array{0: int, 1: int}
     */
    private function purchaseOrderTimeliness(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $query = DB::table('purchase_orders as po')
            ->join('warehouses as w', 'w.id', '=', 'po.warehouse_id')
            ->where('po.company_id', $companyId)
            ->whereIn('po.status', self::PO_ACTIVE_STATUSES)
            ->whereBetween('po.expected_delivery_date', [$start, $end]);
        $this->scopeWarehouse($query, 'w', $companyId, $branchId);
        $query->whereRaw('COALESCE(po.company_id, w.company_id, b.company_id) = ?', [$companyId]);

        $row = $query->selectRaw(
            "COUNT(*) AS due,
            COALESCE(SUM(CASE WHEN po.status IN ('fully_received', 'closed') AND (
                SELECT MAX(gr.receipt_date) FROM goods_receipts gr
                WHERE gr.purchase_order_id = po.id AND gr.status = 'confirmed'
            ) <= po.expected_delivery_date THEN 1 ELSE 0 END), 0) AS on_time",
        )->first();

        return [(int) $row?->due, (int) $row?->on_time];
    }

    /**
     * Perintah produksi selesai pada periode (perusahaan + cabang bila ada).
     *
     * @return array{0: int, 1: string}
     */
    private function production(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $row = DB::table('production_orders as po')
            ->leftJoin('branches as b', 'b.id', '=', 'po.branch_id')
            ->whereRaw('(b.id IS NULL OR b.company_id = ?)', [$companyId])
            ->whereRaw('COALESCE(po.company_id, b.company_id) = ?', [$companyId])
            ->when($branchId !== null, fn (Builder $q) => $q->where('po.branch_id', $branchId))
            ->where('po.status', 'completed')
            ->whereBetween('po.actual_end_date', [$start, $end])
            ->selectRaw('COUNT(*) AS cnt, COALESCE(SUM(po.total_cost), 0) AS cost')
            ->first();

        return [(int) $row?->cnt, BcMath::round((string) $row?->cost, 2)];
    }

    /**
     * Nilai absolut selisih opname selesai pada periode (paritas IndexInventoryStocktakeVarianceReportAction),
     * dinilai pada biaya rata-rata terakhir gudang s.d. tanggal opname (fallback biaya produk).
     *
     * @return array{0: string, 1: int}
     */
    private function stocktakeVariance(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $query = DB::table('inventory_stocktakes as st')
            ->join('warehouses as w', 'w.id', '=', 'st.warehouse_id')
            ->where('st.status', 'completed')
            ->whereBetween('st.stocktake_date', [$start, $end]);
        $this->scopeWarehouse($query, 'w', $companyId, $branchId);

        $count = (int) (clone $query)->count('st.id');

        $unitCost = "COALESCE((SELECT sm.average_cost_after FROM stock_movements sm
            WHERE sm.product_id = isi.product_id AND sm.warehouse_id = st.warehouse_id
            AND sm.moved_at <= CONCAT(st.stocktake_date, ' 23:59:59')
            ORDER BY sm.moved_at DESC, sm.id DESC LIMIT 1), p.cost)";
        $row = $query
            ->join('inventory_stocktake_items as isi', 'isi.inventory_stocktake_id', '=', 'st.id')
            ->join('products as p', 'p.id', '=', 'isi.product_id')
            ->whereNotNull('isi.variance')
            ->selectRaw("COALESCE(SUM(ABS(isi.variance) * {$unitCost}), 0) AS total")
            ->first();

        return [BcMath::round((string) $row?->total, 2), $count];
    }

    /**
     * Penyesuaian stok disetujui pada periode, tidak termasuk yang berasal dari opname (sudah dihitung di selisih opname).
     *
     * @return array{0: string, 1: int}
     */
    private function stockAdjustments(int $companyId, ?int $branchId, string $start, string $end): array
    {
        $query = DB::table('stock_adjustments as sa')
            ->join('warehouses as w', 'w.id', '=', 'sa.warehouse_id')
            ->where('sa.status', 'approved')
            ->whereNull('sa.inventory_stocktake_id')
            ->whereBetween('sa.adjustment_date', [$start, $end]);
        $this->scopeWarehouse($query, 'w', $companyId, $branchId);
        $query->whereRaw('COALESCE(sa.company_id, w.company_id, b.company_id) = ?', [$companyId]);

        $count = (int) (clone $query)->count('sa.id');
        $row = $query
            ->join('stock_adjustment_items as sai', 'sai.stock_adjustment_id', '=', 'sa.id')
            ->selectRaw('COALESCE(SUM(ABS(sai.total_cost)), 0) AS total')
            ->first();

        return [BcMath::round((string) $row?->total, 2), $count];
    }
}
