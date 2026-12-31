<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Exceptions\ApiErrorException;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Services\StockReservationService;
use Illuminate\Support\Facades\DB;

/**
 * Pesanan tidak boleh mengirim barang yang sedang ditahan untuk pesanan lain di gudang tujuan (#2261).
 *
 * Untuk setiap produk stockable, jumlah di atas sisa reservasi aktif baris itu di gudang ini harus muat di ATP
 * gudang ini. Sisa reservasi dihitung sekali lewat satu SUM berkelompok, tanpa eager-load seluruh reservasi.
 */
class SalesBackorderDeliveryGuard
{
    private const SCALE = 2;

    public function __construct(
        private readonly StockReservationService $reservations,
    ) {}

    /**
     * Dipanggil di dalam transaksi, setelah pesanannya dikunci bila stok langsung dikeluarkan.
     *
     * @param  array<int, string>  $quantities  sales_order_item_id => jumlah keluar dalam satuan stok
     *
     * @throws ApiErrorException 422
     */
    public function assertDeliverable(array $quantities, int $warehouseId): void
    {
        if ($quantities === []) {
            return;
        }

        $items = SalesOrderItem::query()
            ->whereIn('id', array_keys($quantities))
            ->with('product.unit')
            ->orderBy('id')
            ->get()
            ->filter(fn (SalesOrderItem $item): bool => $item->product_id !== null && $item->isStockable());

        if ($items->isEmpty()) {
            return;
        }

        $ownRemaining = StockReservation::query()
            ->whereIn('sales_order_item_id', $items->modelKeys())
            ->where('warehouse_id', $warehouseId)
            ->active()
            ->unexpired()
            ->groupBy('sales_order_item_id', 'warehouse_id')
            ->get([
                'sales_order_item_id',
                'warehouse_id',
                DB::raw('SUM(reserved_qty - released_qty - fulfilled_qty) AS remaining_total'),
            ])
            ->mapWithKeys(fn (StockReservation $row): array => [
                (int) $row->sales_order_item_id => bcadd((string) $row->getAttribute('remaining_total'), '0', self::SCALE),
            ]);

        $byProduct = $items->groupBy('product_id')->sortKeys();

        foreach ($byProduct as $productId => $productItems) {
            $ownSum = '0.00';
            $beyondOwn = '0.00';

            foreach ($productItems as $item) {
                $own = $ownRemaining[$item->id] ?? '0.00';
                $quantity = (string) ($quantities[$item->id] ?? '0');
                $ownSum = bcadd($ownSum, $own, self::SCALE);

                if (bccomp($quantity, $own, self::SCALE) > 0) {
                    $beyondOwn = bcadd($beyondOwn, bcsub($quantity, $own, self::SCALE), self::SCALE);
                }
            }

            if (bccomp($beyondOwn, '0', self::SCALE) <= 0) {
                continue;
            }

            $available = $this->reservations->lockAvailability((int) $productId, $warehouseId);
            $available = bccomp($available, '0', self::SCALE) > 0 ? $available : '0.00';

            if (bccomp($beyondOwn, $available, self::SCALE) > 0) {
                $product = $productItems->first()?->product;
                $deliverable = bcadd($available, $ownSum, self::SCALE);

                throw ApiErrorException::translated(422, 'sales_backorder.delivery_exceeds_available', 'sales_backorder.delivery_exceeds_available', [
                    'product' => $product?->name,
                    'available' => trim(rtrim(rtrim($deliverable, '0'), '.') . ' ' . $product?->unit?->name),
                ]);
            }
        }
    }
}
