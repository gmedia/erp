<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Validation\ValidationException;

/**
 * Reservasi stok O2C (blueprint §3.3 #2, §3.2 #4). Mencegah overselling.
 *
 * - Saldo fisik dibaca dari `stock_movements.balance_after` (baris terakhir per product+warehouse,
 *   urut `moved_at`, lalu `id`). Tabel `product_stocks` TIDAK pernah dipakai.
 * - ATP = saldo fisik - sum(reserved - fulfilled - released) untuk reservasi yang masih menahan.
 * - Kunci dikunci berurutan `(product_id ASC, warehouse_id ASC)` agar dua transaksi serentak tidak
 *   saling tunggu melingkar (deadlock AB-BA).
 * - `releaseForOrder` menandai reservasi `released` (sisa dilepas; bagian yang sudah terpenuhi tetap
 *   tercatat di `fulfilled_qty`). `fulfilled` hanya untuk reservasi yang terpenuhi seluruhnya.
 */
class StockReservationService
{
    private const SCALE = 2;

    /**
     * Available-to-Promise per (product, warehouse) dalam bcmath skala 2.
     */
    public function availableToPromise(int $productId, int $warehouseId): string
    {
        $balance = $this->physicalBalance($productId, $warehouseId);
        $held = $this->heldQuantity($productId, $warehouseId);

        return bcsub($balance, $held, self::SCALE);
    }

    /**
     * Membuat reservasi `active` untuk setiap baris stockable pada SO. Dipanggil dari konfirmasi SO.
     *
     * Item yang sudah punya reservasi aktif dilewati (idempoten). Item service/non_stock tidak
     * pernah membuat reservasi.
     *
     * @return Collection<int, StockReservation>
     *
     * @throws ValidationException 422 bila gudang tidak ada atau ATP tidak cukup
     */
    public function reserveForOrder(SalesOrder $order, ?int $userId = null): Collection
    {
        return TransactionRetrier::run(function () use ($order, $userId): Collection {
            $order->loadMissing('items.product');

            $pending = $order->items
                ->filter(fn (SalesOrderItem $item): bool => $item->isStockable())
                ->reject(fn (SalesOrderItem $item): bool => $this->hasActiveReservation($item))
                ->map(fn (SalesOrderItem $item): array => [
                    'item' => $item,
                    'product_id' => (int) $item->product_id,
                    'warehouse_id' => (int) ($item->warehouse_id ?? $order->default_warehouse_id),
                    'quantity' => (string) $item->quantity,
                ])
                ->values();

            if ($pending->isEmpty()) {
                return new Collection;
            }

            $missingWarehouse = $pending->first(fn (array $row): bool => $row['warehouse_id'] === 0);

            if ($missingWarehouse !== null) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.warehouse_required_for_stockable')],
                ]);
            }

            $demand = $this->lockInOrderAndSumDemand($pending);

            $this->assertDemandWithinAtp($demand);

            $reservations = new Collection;

            foreach ($pending as $row) {
                /** @var SalesOrderItem $item */
                $item = $row['item'];

                $reservations->push(StockReservation::query()->create([
                    'company_id' => $order->company_id,
                    'branch_id' => $order->branch_id,
                    'warehouse_id' => $row['warehouse_id'],
                    'product_id' => $row['product_id'],
                    'sales_order_id' => $order->id,
                    'sales_order_item_id' => $item->id,
                    'reserved_qty' => $row['quantity'],
                    'fulfilled_qty' => 0,
                    'released_qty' => 0,
                    'status' => StockReservation::STATUS_ACTIVE,
                    'created_by' => $userId,
                ]));
            }

            return $reservations;
        }, 'concurrency.conflict');
    }

    /**
     * Mencatat pemenuhan sebagian/seluruh reservasi (dipakai oleh dispatch DeliveryOrder, T1B-PR7).
     */
    public function fulfill(StockReservation $reservation, float|int|string $quantity): StockReservation
    {
        return TransactionRetrier::run(function () use ($reservation, $quantity): StockReservation {
            /** @var StockReservation $locked */
            $locked = StockReservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            $qty = (string) $quantity;

            if (bccomp($qty, '0', self::SCALE) <= 0) {
                throw ValidationException::withMessages([
                    'quantity' => [__('sales_orders.reservation_quantity_invalid')],
                ]);
            }

            if (bccomp($qty, $locked->remainingQty(), self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'quantity' => [__('sales_orders.reservation_over_fulfillment')],
                ]);
            }

            $fulfilled = bcadd((string) $locked->fulfilled_qty, $qty, self::SCALE);
            $remaining = bcsub(bcsub((string) $locked->reserved_qty, $fulfilled, self::SCALE), (string) $locked->released_qty, self::SCALE);

            $locked->forceFill([
                'fulfilled_qty' => $fulfilled,
                'status' => bccomp($remaining, '0', self::SCALE) === 0
                    ? StockReservation::STATUS_FULFILLED
                    : StockReservation::STATUS_PARTIALLY_FULFILLED,
            ])->save();

            return $locked;
        }, 'concurrency.conflict');
    }

    /**
     * Melepas seluruh sisa reservasi aktif milik SO (mis. saat SO dibatalkan).
     *
     * @return int jumlah reservasi yang dilepas
     */
    public function releaseForOrder(SalesOrder $order): int
    {
        return TransactionRetrier::run(function () use ($order): int {
            $reservations = StockReservation::query()
                ->where('sales_order_id', $order->id)
                ->active()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $released = 0;

            foreach ($reservations as $reservation) {
                /** @var StockReservation $reservation */
                $remaining = $reservation->remainingQty();

                if (bccomp($remaining, '0', self::SCALE) <= 0) {
                    continue;
                }

                $releasedQty = bcadd((string) $reservation->released_qty, $remaining, self::SCALE);
                $reservation->forceFill([
                    'released_qty' => $releasedQty,
                    'status' => StockReservation::STATUS_RELEASED,
                ])->save();

                $released++;
            }

            return $released;
        }, 'concurrency.conflict');
    }

    /**
     * Menandai reservasi yang sudah lewat `expires_at` sebagai `expired` (hanya yang masih menahan sisa).
     *
     * @return int jumlah reservasi yang kedaluwarsa
     */
    public function expireStale(): int
    {
        return TransactionRetrier::run(function (): int {
            $now = Carbon::now();

            $reservations = StockReservation::query()
                ->active()
                ->whereNotNull('expires_at')
                ->where('expires_at', '<=', $now)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $expired = 0;

            foreach ($reservations as $reservation) {
                /** @var StockReservation $reservation */
                if (bccomp($reservation->remainingQty(), '0', self::SCALE) <= 0) {
                    continue;
                }

                $reservation->forceFill(['status' => StockReservation::STATUS_EXPIRED])->save();
                $expired++;
            }

            return $expired;
        }, 'concurrency.conflict');
    }

    /**
     * Saldo fisik terakhir: `balance_after` baris movement terakhir (moved_at DESC, id DESC).
     */
    private function physicalBalance(int $productId, int $warehouseId): string
    {
        $balance = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderByDesc('moved_at')
            ->orderByDesc('id')
            ->value('balance_after');

        return $balance === null ? '0.00' : bcadd((string) $balance, '0', self::SCALE);
    }

    /**
     * Jumlah yang masih ditahan oleh reservasi aktif yang belum kedaluwarsa.
     */
    private function heldQuantity(int $productId, int $warehouseId): string
    {
        $rows = StockReservation::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->active()
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->get(['reserved_qty', 'fulfilled_qty', 'released_qty']);

        $held = '0.00';

        foreach ($rows as $row) {
            $remaining = bcsub(bcsub((string) $row->reserved_qty, (string) $row->fulfilled_qty, self::SCALE), (string) $row->released_qty, self::SCALE);
            $held = bcadd($held, $remaining, self::SCALE);
        }

        return $held;
    }

    private function hasActiveReservation(SalesOrderItem $item): bool
    {
        return StockReservation::query()
            ->where('sales_order_item_id', $item->id)
            ->active()
            ->exists();
    }

    /**
     * Mengunci produk & reservasi aktif per pasangan (product, warehouse) berurutan, lalu menjumlahkan
     * permintaan per pasangan (termasuk beberapa baris item untuk produk & gudang yang sama).
     *
     * @param  SupportCollection<int, array{item: SalesOrderItem, product_id: int, warehouse_id: int, quantity: string}>  $pending
     * @return array<string, array{product_id: int, warehouse_id: int, quantity: string}>
     */
    private function lockInOrderAndSumDemand(SupportCollection $pending): array
    {
        $pairs = $pending
            ->map(fn (array $row): array => ['product_id' => $row['product_id'], 'warehouse_id' => $row['warehouse_id']])
            ->unique(fn (array $pair): string => $pair['product_id'] . ':' . $pair['warehouse_id'])
            ->sortBy([['product_id', 'asc'], ['warehouse_id', 'asc']])
            ->values();

        foreach ($pairs as $pair) {
            Product::query()->whereKey($pair['product_id'])->lockForUpdate()->first();

            StockReservation::query()
                ->where('product_id', $pair['product_id'])
                ->where('warehouse_id', $pair['warehouse_id'])
                ->active()
                ->lockForUpdate()
                ->get(['id']);
        }

        $demand = [];

        foreach ($pending as $row) {
            $key = $row['product_id'] . ':' . $row['warehouse_id'];
            $demand[$key] ??= ['product_id' => $row['product_id'], 'warehouse_id' => $row['warehouse_id'], 'quantity' => '0.00'];
            $demand[$key]['quantity'] = bcadd($demand[$key]['quantity'], $row['quantity'], self::SCALE);
        }

        return $demand;
    }

    /**
     * @param  array<string, array{product_id: int, warehouse_id: int, quantity: string}>  $demand
     *
     * @throws ValidationException
     */
    private function assertDemandWithinAtp(array $demand): void
    {
        foreach ($demand as $line) {
            $atp = $this->availableToPromise($line['product_id'], $line['warehouse_id']);

            if (bccomp($line['quantity'], $atp, self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.insufficient_stock')],
                ]);
            }
        }
    }
}
