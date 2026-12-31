<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Exceptions\ApiErrorException;
use App\Models\SalesOrderItem;
use App\Models\StockReservation;
use App\Services\StockReservationService;

/**
 * Pesanan yang stoknya kurang tidak boleh mengirim barang yang sudah dipesan untuk pesanan lain (#2261).
 *
 * Untuk produk yang kurang, jumlah di atas reservasi baris itu sendiri harus muat di stok yang belum dipesan siapa pun.
 * Produk tanpa kekurangan tidak diperiksa dan tidak dikunci.
 */
class SalesBackorderDeliveryGuard
{
    private const SCALE = 2;

    public function __construct(
        private readonly SalesOrderShortageReader $shortages,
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
        $items = SalesOrderItem::query()
            ->whereIn('id', array_keys($quantities))
            ->with(['salesOrder', 'product.unit', 'stockReservations'])
            ->orderBy('id')
            ->get();

        $shortProductIds = $items
            ->filter(fn (SalesOrderItem $item): bool => bccomp(
                $this->shortages->forItem($item->salesOrder->status, $item, $item->stockReservations),
                '0',
                self::SCALE,
            ) > 0)
            ->pluck('product_id')
            ->unique()
            ->sort();

        foreach ($shortProductIds as $productId) {
            $available = $this->reservations->lockAvailability((int) $productId, $warehouseId);
            $available = bccomp($available, '0', self::SCALE) > 0 ? $available : '0.00';
            $deliverable = $available;
            $beyondOwn = '0.00';

            foreach ($items->where('product_id', $productId) as $item) {
                $own = $this->ownRemaining($item, $warehouseId);
                $quantity = $quantities[$item->id];
                $deliverable = bcadd($deliverable, $own, self::SCALE);

                if (bccomp($quantity, $own, self::SCALE) > 0) {
                    $beyondOwn = bcadd($beyondOwn, bcsub($quantity, $own, self::SCALE), self::SCALE);
                }
            }

            if (bccomp($beyondOwn, $available, self::SCALE) > 0) {
                $product = $items->firstWhere('product_id', $productId)?->product;

                throw ApiErrorException::translated(422, 'sales_backorder.delivery_exceeds_available', 'sales_backorder.delivery_exceeds_available', [
                    'product' => $product?->name,
                    'available' => trim(rtrim(rtrim($deliverable, '0'), '.') . ' ' . $product?->unit?->name),
                ]);
            }
        }
    }

    private function ownRemaining(SalesOrderItem $item, int $warehouseId): string
    {
        return StockReservation::query()
            ->where('sales_order_item_id', $item->id)
            ->where('warehouse_id', $warehouseId)
            ->active()
            ->unexpired()
            ->lockForUpdate()
            ->get()
            ->reduce(fn (string $sum, StockReservation $row): string => bcadd($sum, $row->remainingQty(), self::SCALE), '0.00');
    }
}
