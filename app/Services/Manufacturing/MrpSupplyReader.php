<?php

namespace App\Services\Manufacturing;

use App\Models\StockReservation;
use App\Models\WarehouseReorderPoint;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca pasokan MRP per (gudang, produk) (T4B-PR4, #1096). BCMath skala 4, tanpa cast float.
 *
 * - `on_hand`: `balance_after` baris stock_movements terbaru (`moved_at DESC, id DESC`).
 * - `reserved`: sisa reservasi aktif (belum kedaluwarsa).
 * - `inbound_po`: sisa PO berstatus confirmed / partially_received dengan tanggal estimasi <= horizon (atau kosong).
 * - `inbound_mo`: sisa output Perintah Produksi terbuka ke gudang target dengan `COALESCE(planned_end_date,
 *   planned_start_date) <= horizon` (atau keduanya kosong).
 * - `min`: `WarehouseReorderPoint.min_qty` aktif.
 */
class MrpSupplyReader
{
    /** Status PO yang masih akan datang. `approved` tidak ada pada PO. */
    public const INBOUND_PURCHASE_STATUSES = ['confirmed', 'partially_received'];

    private const SCALE = MrpDemandReader::SCALE;

    public static function key(int $warehouseId, int $productId): string
    {
        return $warehouseId . ':' . $productId;
    }

    /**
     * Titik pemesanan ulang aktif dengan `min_qty` > 0 pada gudang dalam cakupan.
     *
     * @param  list<int>  $warehouseIds
     * @return list<array{warehouse_id: int, product_id: int}>
     */
    public function reorderPairs(array $warehouseIds): array
    {
        if ($warehouseIds === []) {
            return [];
        }

        return WarehouseReorderPoint::query()
            ->toBase()
            ->where('is_active', true)
            ->where('min_qty', '>', 0)
            ->whereIn('warehouse_id', $warehouseIds)
            ->get(['warehouse_id', 'product_id'])
            ->map(fn ($row): array => ['warehouse_id' => (int) $row->warehouse_id, 'product_id' => (int) $row->product_id])
            ->all();
    }

    /**
     * @param  list<array{warehouse_id: int, product_id: int}>  $pairs
     * @return array<string, array{on_hand: string, reserved: string, inbound_po: string, inbound_mo: string, min: string}>
     */
    public function snapshot(array $pairs, string $horizonDate): array
    {
        $snapshot = [];

        foreach ($pairs as $pair) {
            $snapshot[self::key($pair['warehouse_id'], $pair['product_id'])] = ['on_hand' => '0', 'reserved' => '0', 'inbound_po' => '0', 'inbound_mo' => '0', 'min' => '0'];
        }

        if ($snapshot === []) {
            return $snapshot;
        }

        $productIds = array_values(array_unique(array_column($pairs, 'product_id')));
        $warehouseIds = array_values(array_unique(array_column($pairs, 'warehouse_id')));

        $sources = [
            'on_hand' => $this->onHand($productIds, $warehouseIds),
            'reserved' => $this->reserved($productIds, $warehouseIds),
            'inbound_po' => $this->inboundPurchase($productIds, $warehouseIds, $horizonDate),
            'inbound_mo' => $this->inboundProduction($productIds, $warehouseIds, $horizonDate),
            'min' => $this->minimums($productIds, $warehouseIds),
        ];

        foreach ($sources as $field => $values) {
            foreach ($values as $key => $value) {
                if (isset($snapshot[$key])) {
                    $snapshot[$key][$field] = $value;
                }
            }
        }

        return $snapshot;
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @return array<string, string>
     */
    private function onHand(array $productIds, array $warehouseIds): array
    {
        $rows = DB::table('stock_movements as sm')
            ->whereIn('sm.product_id', $productIds)
            ->whereIn('sm.warehouse_id', $warehouseIds)
            ->whereRaw('sm.id = (SELECT latest.id FROM stock_movements latest WHERE latest.product_id = sm.product_id AND latest.warehouse_id = sm.warehouse_id ORDER BY latest.moved_at DESC, latest.id DESC LIMIT 1)')
            ->get(['sm.warehouse_id', 'sm.product_id', 'sm.balance_after']);

        return $this->indexRows($rows, 'balance_after');
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @return array<string, string>
     */
    private function reserved(array $productIds, array $warehouseIds): array
    {
        $rows = StockReservation::query()
            ->toBase()
            ->whereIn('status', StockReservation::HOLDING_STATUSES)
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })
            ->whereIn('product_id', $productIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->groupBy('warehouse_id', 'product_id')
            ->selectRaw('warehouse_id, product_id, SUM(GREATEST(reserved_qty - fulfilled_qty - released_qty, 0)) AS total')
            ->get();

        return $this->indexRows($rows, 'total');
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @return array<string, string>
     */
    private function inboundPurchase(array $productIds, array $warehouseIds, string $horizonDate): array
    {
        $rows = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_orders.status', self::INBOUND_PURCHASE_STATUSES)
            ->where(function ($query) use ($horizonDate): void {
                $query->whereNull('purchase_orders.expected_delivery_date')
                    ->orWhere('purchase_orders.expected_delivery_date', '<=', $horizonDate);
            })
            ->whereIn('purchase_order_items.product_id', $productIds)
            ->whereIn('purchase_orders.warehouse_id', $warehouseIds)
            ->groupBy('purchase_orders.warehouse_id', 'purchase_order_items.product_id')
            ->selectRaw('purchase_orders.warehouse_id AS warehouse_id, purchase_order_items.product_id AS product_id, SUM(GREATEST(purchase_order_items.quantity - purchase_order_items.quantity_received, 0) * purchase_order_items.conversion_factor) AS total')
            ->get();

        return $this->indexRows($rows, 'total');
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @return array<string, string>
     */
    private function inboundProduction(array $productIds, array $warehouseIds, string $horizonDate): array
    {
        $rows = DB::table('production_orders')
            ->whereIn('status', MrpDemandReader::OPEN_PRODUCTION_STATUSES)
            ->whereRaw('(COALESCE(planned_end_date, planned_start_date) IS NULL OR COALESCE(planned_end_date, planned_start_date) <= ?)', [$horizonDate])
            ->whereIn('product_id', $productIds)
            ->whereIn('target_warehouse_id', $warehouseIds)
            ->groupBy('target_warehouse_id', 'product_id')
            ->selectRaw('target_warehouse_id AS warehouse_id, product_id, SUM(GREATEST(quantity - quantity_completed - quantity_scrapped, 0)) AS total')
            ->get();

        return $this->indexRows($rows, 'total');
    }

    /**
     * @param  list<int>  $productIds
     * @param  list<int>  $warehouseIds
     * @return array<string, string>
     */
    private function minimums(array $productIds, array $warehouseIds): array
    {
        $rows = WarehouseReorderPoint::query()
            ->toBase()
            ->where('is_active', true)
            ->whereIn('product_id', $productIds)
            ->whereIn('warehouse_id', $warehouseIds)
            ->get(['warehouse_id', 'product_id', 'min_qty']);

        return $this->indexRows($rows, 'min_qty');
    }

    /**
     * @param  iterable<object>  $rows
     * @return array<string, string>
     */
    private function indexRows(iterable $rows, string $column): array
    {
        $indexed = [];

        foreach ($rows as $row) {
            $indexed[self::key((int) $row->warehouse_id, (int) $row->product_id)] = bcadd((string) $row->{$column}, '0', self::SCALE);
        }

        return $indexed;
    }
}
