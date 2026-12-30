<?php

namespace App\Services\Inventory;

use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\SalesReturn;
use App\Models\SalesReturnItem;
use App\Models\StockMovement;
use Illuminate\Database\Query\JoinClause;

/**
 * Jumlah stok (satuan stok, skala 2) untuk baris surat jalan dan retur yang memakai satuan tambahan (#2251).
 *
 * Yang dibulatkan adalah jumlah kumulatif baris asal, bukan tiap dokumen. Dengan isi pecahan (mis. 2,5), jumlah semua
 * pengiriman parsial jadi selalu sama dengan reservasinya, dan retur penuh selalu sama dengan yang pernah keluar.
 * Baris dengan faktor 1 mengembalikan jumlah dokumen apa adanya tanpa query.
 */
class SalesLineStockQuantity
{
    private const SCALE = 2;

    /**
     * Jumlah yang keluar dari stok bila baris surat jalan ini dikirim sekarang.
     */
    public function toDispatch(DeliveryOrderItem $item): string
    {
        if ($item->usesStockUnit()) {
            return (string) $item->quantity_delivered;
        }

        $earlier = DeliveryOrderItem::query()
            ->join('delivery_orders', 'delivery_orders.id', '=', 'delivery_order_items.delivery_order_id')
            ->leftJoin('stock_movements', function (JoinClause $join): void {
                $join->on('stock_movements.source_line_id', '=', 'delivery_order_items.id')
                    ->on('stock_movements.reference_id', '=', 'delivery_order_items.delivery_order_id')
                    ->where('stock_movements.reference_type', DeliveryOrder::class)
                    ->where('stock_movements.movement_type', 'sales');
            })
            ->where('delivery_order_items.sales_order_item_id', $item->sales_order_item_id)
            ->where('delivery_order_items.id', '!=', (int) $item->id)
            ->whereIn('delivery_orders.status', [DeliveryOrder::STATUS_DISPATCHED, DeliveryOrder::STATUS_DELIVERED])
            ->toBase()
            ->selectRaw('COALESCE(SUM(delivery_order_items.quantity_delivered), 0) AS lines_total, COALESCE(SUM(stock_movements.quantity_out), 0) AS stock_total')
            ->first();

        $delivered = bcadd((string) ($earlier->lines_total ?? '0'), (string) $item->quantity_delivered, self::SCALE);

        return $this->remainder($item->toStockQuantity($delivered), (string) ($earlier->stock_total ?? '0'));
    }

    /**
     * Jumlah yang benar-benar keluar dari stok untuk baris surat jalan yang sudah dikirim.
     */
    public function dispatched(DeliveryOrderItem $item): string
    {
        if ($item->usesStockUnit()) {
            return (string) $item->quantity_delivered;
        }

        return bcadd((string) StockMovement::query()
            ->where('reference_type', DeliveryOrder::class)
            ->where('reference_id', $item->delivery_order_id)
            ->where('movement_type', 'sales')
            ->where('source_line_id', $item->id)
            ->sum('quantity_out'), '0', self::SCALE);
    }

    /**
     * Jumlah yang masuk kembali ke stok bila baris retur ini dikonfirmasi sekarang.
     */
    public function toReturn(SalesReturnItem $item): string
    {
        if ($item->usesStockUnit() || $item->deliveryOrderItem === null) {
            return $item->toStockQuantity((string) $item->quantity);
        }

        $deliveryLine = $item->deliveryOrderItem;
        $dispatched = $this->dispatched($deliveryLine);

        $earlier = SalesReturnItem::query()
            ->join('sales_returns', 'sales_returns.id', '=', 'sales_return_items.sales_return_id')
            ->leftJoin('stock_movements', function (JoinClause $join): void {
                $join->on('stock_movements.source_line_id', '=', 'sales_return_items.id')
                    ->on('stock_movements.reference_id', '=', 'sales_return_items.sales_return_id')
                    ->where('stock_movements.reference_type', SalesReturn::class)
                    ->where('stock_movements.movement_type', 'sales_return');
            })
            ->where('sales_return_items.delivery_order_item_id', $deliveryLine->id)
            ->where('sales_return_items.id', '!=', $item->id)
            ->where('sales_returns.status', SalesReturn::STATUS_CONFIRMED)
            ->toBase()
            ->selectRaw('COALESCE(SUM(sales_return_items.quantity), 0) AS lines_total, COALESCE(SUM(stock_movements.quantity_in), 0) AS stock_total')
            ->first();

        $returned = bcadd((string) ($earlier->lines_total ?? '0'), (string) $item->quantity, self::SCALE);
        $target = $item->toStockQuantity($returned);

        if (bccomp($returned, (string) $deliveryLine->quantity_delivered, self::SCALE) >= 0 || bccomp($target, $dispatched, self::SCALE) > 0) {
            $target = $dispatched;
        }

        return $this->remainder($target, (string) ($earlier->stock_total ?? '0'));
    }

    private function remainder(string $target, string $moved): string
    {
        $remainder = bcsub($target, $moved, self::SCALE);

        return bccomp($remainder, '0', self::SCALE) > 0 ? $remainder : '0.00';
    }
}
