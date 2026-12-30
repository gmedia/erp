<?php

namespace App\Services\Manufacturing;

use App\Models\ProductionOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use Illuminate\Support\Facades\DB;

/**
 * Pembaca kebutuhan kotor MRP (T4B-PR4, #1096). Semua hitungan BCMath skala 4, tanpa cast float.
 *
 * - Kebutuhan SO terbuka dinetkan terhadap reservasi aktif per baris SO: reservasi sudah dikurangkan dari
 *   persediaan fisik (`reserved_qty`), sehingga porsi yang sudah direservasi TIDAK dihitung lagi sebagai
 *   kebutuhan (tidak ada double count).
 * - Kebutuhan komponen Perintah Produksi terbuka = sisa `quantity_planned - quantity_used` per baris.
 */
class MrpDemandReader
{
    public const SCALE = 4;

    /** Status SO yang masih punya sisa pengiriman. */
    public const OPEN_SALES_ORDER_STATUSES = [
        SalesOrder::STATUS_CONFIRMED,
        SalesOrder::STATUS_PARTIALLY_DELIVERED,
        SalesOrder::STATUS_PARTIALLY_BILLED,
    ];

    /** Status Perintah Produksi yang masih terbuka. */
    public const OPEN_PRODUCTION_STATUSES = [
        ProductionOrder::STATUS_DRAFT,
        ProductionOrder::STATUS_RELEASED,
        ProductionOrder::STATUS_IN_PROGRESS,
    ];

    /**
     * Kebutuhan SO yang belum direservasi per (gudang, produk).
     *
     * @param  list<int>  $warehouseIds  cakupan gudang (kosong = tidak ada kebutuhan)
     * @return list<array{warehouse_id: int, product_id: int, quantity: string}>
     */
    public function unreservedSalesOrderDemand(string $horizonDate, array $warehouseIds): array
    {
        if ($warehouseIds === []) {
            return [];
        }

        $items = SalesOrderItem::query()
            ->toBase()
            ->join('sales_orders', 'sales_orders.id', '=', 'sales_order_items.sales_order_id')
            ->whereIn('sales_orders.status', self::OPEN_SALES_ORDER_STATUSES)
            ->where(function ($query) use ($horizonDate): void {
                $query->whereNull('sales_orders.expected_delivery_date')
                    ->orWhere('sales_orders.expected_delivery_date', '<=', $horizonDate);
            })
            ->where('sales_order_items.item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)
            ->whereNotNull('sales_order_items.product_id')
            ->whereIn(DB::raw('COALESCE(sales_order_items.warehouse_id, sales_orders.default_warehouse_id)'), $warehouseIds)
            ->selectRaw('sales_order_items.id AS item_id, sales_order_items.product_id, sales_order_items.quantity, sales_order_items.delivered_quantity, sales_order_items.conversion_factor, COALESCE(sales_order_items.warehouse_id, sales_orders.default_warehouse_id) AS demand_warehouse_id')
            ->get();

        $reserved = $this->reservedBySalesOrderItem($items->pluck('item_id')->all());
        $demand = [];

        foreach ($items as $item) {
            $warehouseId = (int) $item->demand_warehouse_id;

            // Reservasi dicatat dalam satuan stok, jadi sisa pesanan dikonversi dengan pembulatan yang sama.
            $line = new SalesOrderItem(['conversion_factor' => $item->conversion_factor]);
            $remaining = bcsub(
                $line->toStockQuantity((string) $item->quantity),
                $line->toStockQuantity((string) $item->delivered_quantity),
                self::SCALE,
            );
            $unreserved = bcsub($remaining, $reserved[(int) $item->item_id] ?? '0', self::SCALE);

            if (bccomp($unreserved, '0', self::SCALE) <= 0) {
                continue;
            }

            $key = $warehouseId . ':' . $item->product_id;
            $demand[$key] ??= ['warehouse_id' => $warehouseId, 'product_id' => (int) $item->product_id, 'quantity' => '0'];
            $demand[$key]['quantity'] = bcadd($demand[$key]['quantity'], $unreserved, self::SCALE);
        }

        return array_values($demand);
    }

    /**
     * Sisa kebutuhan komponen Perintah Produksi terbuka per (gudang, produk).
     *
     * Perintah Produksi dengan `planned_start_date` setelah horizon belum menjadi kebutuhan (kosong = ikut).
     *
     * @param  list<int>  $warehouseIds  cakupan gudang (kosong = tidak ada kebutuhan)
     * @return list<array{warehouse_id: int, product_id: int, quantity: string}>
     */
    public function openProductionComponentDemand(string $horizonDate, array $warehouseIds): array
    {
        if ($warehouseIds === []) {
            return [];
        }

        $rows = DB::table('production_order_items')
            ->join('production_orders', 'production_orders.id', '=', 'production_order_items.production_order_id')
            ->whereIn('production_orders.status', self::OPEN_PRODUCTION_STATUSES)
            ->where(function ($query) use ($horizonDate): void {
                $query->whereNull('production_orders.planned_start_date')
                    ->orWhere('production_orders.planned_start_date', '<=', $horizonDate);
            })
            ->whereIn(DB::raw('COALESCE(production_order_items.warehouse_id, production_orders.source_warehouse_id)'), $warehouseIds)
            ->selectRaw('COALESCE(production_order_items.warehouse_id, production_orders.source_warehouse_id) AS demand_warehouse_id, production_order_items.product_id, SUM(GREATEST(production_order_items.quantity_planned - production_order_items.quantity_used, 0)) AS remaining')
            ->groupByRaw('COALESCE(production_order_items.warehouse_id, production_orders.source_warehouse_id), production_order_items.product_id')
            ->get();

        $demand = [];

        foreach ($rows as $row) {
            $warehouseId = (int) $row->demand_warehouse_id;
            $remaining = bcadd((string) $row->remaining, '0', self::SCALE);

            if (bccomp($remaining, '0', self::SCALE) <= 0) {
                continue;
            }

            $demand[] = ['warehouse_id' => $warehouseId, 'product_id' => (int) $row->product_id, 'quantity' => $remaining];
        }

        return $demand;
    }

    /**
     * Sisa reservasi aktif (reserved - fulfilled - released) per baris SO.
     *
     * @param  list<int|string>  $itemIds
     * @return array<int, string>
     */
    private function reservedBySalesOrderItem(array $itemIds): array
    {
        $reserved = [];

        foreach (array_chunk($itemIds, 1000) as $chunk) {
            $rows = StockReservation::query()
                ->toBase()
                ->whereIn('status', StockReservation::HOLDING_STATUSES)
                ->where(function ($query): void {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', now());
                })
                ->whereIn('sales_order_item_id', $chunk)
                ->groupBy('sales_order_item_id')
                ->selectRaw('sales_order_item_id, SUM(GREATEST(reserved_qty - fulfilled_qty - released_qty, 0)) AS held_qty')
                ->get();

            foreach ($rows as $row) {
                $reserved[(int) $row->sales_order_item_id] = bcadd((string) $row->held_qty, '0', self::SCALE);
            }
        }

        return $reserved;
    }
}
