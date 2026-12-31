<?php

namespace App\Services;

use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Services\Inventory\SalesBackorderFillQueue;
use App\Services\Inventory\SalesOrderShortageReader;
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
 * - Pembacaan di dalam jalur reservasi memakai `forUpdate` (current read InnoDB). Tanpa itu,
 *   REPEATABLE READ akan membaca snapshot yang basi setelah menunggu lock.
 * - `releaseForOrder` menandai reservasi `released` (sisa dilepas; bagian yang sudah terpenuhi tetap
 *   tercatat di `fulfilled_qty`). `fulfilled` hanya untuk reservasi yang terpenuhi seluruhnya.
 */
class StockReservationService
{
    private const SCALE = 2;

    public function __construct(
        private readonly SalesOrderShortageReader $shortages,
        private readonly SalesBackorderFillQueue $backorderFills,
    ) {}

    /**
     * Available-to-Promise per (product, warehouse) dalam bcmath skala 2.
     */
    public function availableToPromise(int $productId, int $warehouseId, bool $forUpdate = false): string
    {
        $balance = $this->physicalBalance($productId, $warehouseId, $forUpdate);
        $held = $this->heldQuantity($productId, $warehouseId, $forUpdate);

        return bcsub($balance, $held, self::SCALE);
    }

    /**
     * Membuat reservasi `active` untuk setiap baris stockable pada SO. Dipanggil dari konfirmasi SO.
     *
     * Order dikunci lebih dulu, lalu idempotensi dicek SETELAH lock diperoleh. Dengan begitu dua
     * panggilan serentak tidak pernah membuat reservasi ganda.
     *
     * @param  bool  $allowShortage  true = pesan yang tersedia saja dan sisakan kekurangannya (#2261)
     * @return Collection<int, StockReservation>
     *
     * @throws ValidationException 422 bila gudang/produk/kuantitas tidak valid atau ATP tidak cukup
     */
    public function reserveForOrder(SalesOrder $order, ?int $userId = null, bool $allowShortage = false): Collection
    {
        return TransactionRetrier::run(function () use ($order, $userId, $allowShortage): Collection {
            /** @var SalesOrder $lockedOrder */
            $lockedOrder = SalesOrder::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            $lockedOrder->loadMissing('items.product');

            $pending = $lockedOrder->items
                ->filter(fn (SalesOrderItem $item): bool => $item->isStockable())
                ->reject(fn (SalesOrderItem $item): bool => $this->hasActiveReservation($item))
                ->map(fn (SalesOrderItem $item): array => [
                    'item' => $item,
                    'product_id' => (int) $item->product_id,
                    'warehouse_id' => (int) ($item->warehouse_id ?? $lockedOrder->default_warehouse_id),
                    'quantity' => $item->toStockQuantity((string) $item->quantity),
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

            $missingProduct = $pending->first(fn (array $row): bool => $row['product_id'] <= 0);

            if ($missingProduct !== null) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.product_required_for_stockable')],
                ]);
            }

            $nonPositive = $pending->first(fn (array $row): bool => bccomp($row['quantity'], '0', self::SCALE) <= 0);

            if ($nonPositive !== null) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.quantity_must_be_positive')],
                ]);
            }

            $demand = $this->lockInOrderAndSumDemand($pending);

            if ($allowShortage) {
                $pending = $this->limitToAvailable($pending, $demand);
            } else {
                $this->assertDemandWithinAtp($demand);
            }

            $reservations = new Collection;

            foreach ($pending as $row) {
                /** @var SalesOrderItem $item */
                $item = $row['item'];

                $reservations->push(StockReservation::query()->create([
                    'company_id' => $lockedOrder->company_id,
                    'branch_id' => $lockedOrder->branch_id,
                    'warehouse_id' => $row['warehouse_id'],
                    'product_id' => $row['product_id'],
                    'sales_order_id' => $lockedOrder->id,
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
     * Menambah reservasi baris yang kurang pada satu pesanan, sebatas ATP produk dan gudang ini (#2261).
     *
     * Aman diulang: status pesanan dan kekurangannya dihitung ulang setelah pesanan, produk, dan reservasi terkunci.
     *
     * @return string jumlah yang ditambahkan, dalam satuan stok
     */
    public function fillShortage(int $salesOrderId, int $productId, int $warehouseId): string
    {
        return TransactionRetrier::run(function () use ($salesOrderId, $productId, $warehouseId): string {
            /** @var SalesOrder|null $order */
            $order = SalesOrder::query()->whereKey($salesOrderId)->lockForUpdate()->first();

            if ($order === null) {
                return '0.00';
            }

            $items = SalesOrderItem::query()
                ->where('sales_order_id', $order->id)
                ->where('product_id', $productId)
                ->with('product')
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->filter(fn (SalesOrderItem $item): bool => (int) ($item->warehouse_id ?? $order->default_warehouse_id) === $warehouseId);

            $available = $this->lockAvailability($productId, $warehouseId);
            $filled = '0.00';

            foreach ($items as $item) {
                $reservations = StockReservation::query()->where('sales_order_item_id', $item->id)->orderBy('id')->lockForUpdate()->get();
                $quantity = $this->smaller(
                    $this->shortages->forItem($order->status, $item, $reservations, $order->default_warehouse_id),
                    bcsub($available, $filled, self::SCALE),
                );

                if (bccomp($quantity, '0', self::SCALE) <= 0
                    || $reservations->contains(fn (StockReservation $reservation): bool => $reservation->hasLapsed())) {
                    continue;
                }

                $this->addToReservation($order, $item, $warehouseId, $reservations, $quantity);
                $filled = bcadd($filled, $quantity, self::SCALE);
            }

            return $filled;
        }, 'concurrency.conflict');
    }

    /**
     * Mengunci produk lalu reservasinya di satu gudang, dan mengembalikan ATP terkini. Dipanggil di dalam transaksi.
     */
    public function lockAvailability(int $productId, int $warehouseId): string
    {
        $this->lockPair($productId, $warehouseId);

        return $this->availableToPromise($productId, $warehouseId, forUpdate: true);
    }

    /**
     * Mencatat pemenuhan sebagian/seluruh reservasi (dipakai oleh dispatch DeliveryOrder, T1B-PR7).
     *
     * @throws ValidationException 422 bila reservasi tidak aktif/kedaluwarsa atau kuantitas tidak valid
     */
    public function fulfill(StockReservation $reservation, float|int|string $quantity): StockReservation
    {
        return TransactionRetrier::run(function () use ($reservation, $quantity): StockReservation {
            /** @var StockReservation $locked */
            $locked = StockReservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, StockReservation::HOLDING_STATUSES, true)) {
                throw ValidationException::withMessages([
                    'reservation' => [__('sales_orders.reservation_not_active')],
                ]);
            }

            if ($locked->expires_at !== null && $locked->expires_at->lessThanOrEqualTo(Carbon::now())) {
                throw ValidationException::withMessages([
                    'reservation' => [__('sales_orders.reservation_expired')],
                ]);
            }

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
     * Membatalkan sebagian pemenuhan reservasi (dipakai saat DO `dispatched` dibatalkan) sehingga
     * jumlah yang kembali ditahan dihitung ulang oleh ATP. Status kembali ke `active` atau
     * `partially_fulfilled` sesuai sisa pemenuhan.
     *
     * @throws ValidationException 422 bila kuantitas tidak valid atau melebihi `fulfilled_qty`
     */
    public function restoreFulfillment(StockReservation $reservation, float|int|string $quantity): StockReservation
    {
        return TransactionRetrier::run(function () use ($reservation, $quantity): StockReservation {
            /** @var StockReservation $locked */
            $locked = StockReservation::query()->whereKey($reservation->getKey())->lockForUpdate()->firstOrFail();

            $qty = (string) $quantity;

            if (bccomp($qty, '0', self::SCALE) <= 0 || bccomp($qty, (string) $locked->fulfilled_qty, self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'quantity' => [__('sales_orders.reservation_quantity_invalid')],
                ]);
            }

            $fulfilled = bcsub((string) $locked->fulfilled_qty, $qty, self::SCALE);

            $locked->forceFill([
                'fulfilled_qty' => $fulfilled,
                'status' => bccomp($fulfilled, '0', self::SCALE) === 0
                    ? StockReservation::STATUS_ACTIVE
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
            $freed = [];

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

                $freed[] = [$reservation->product_id, $reservation->warehouse_id];
                $released++;
            }

            $this->backorderFills->afterCommit($freed);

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
            $freed = [];

            foreach ($reservations as $reservation) {
                /** @var StockReservation $reservation */
                if (bccomp($reservation->remainingQty(), '0', self::SCALE) <= 0) {
                    continue;
                }

                $reservation->forceFill(['status' => StockReservation::STATUS_EXPIRED])->save();
                $freed[] = [$reservation->product_id, $reservation->warehouse_id];
                $expired++;
            }

            $this->backorderFills->afterCommit($freed);

            return $expired;
        }, 'concurrency.conflict');
    }

    /**
     * Saldo fisik terakhir: `balance_after` baris movement terakhir (moved_at DESC, id DESC).
     */
    private function physicalBalance(int $productId, int $warehouseId, bool $forUpdate = false): string
    {
        $query = StockMovement::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->orderByDesc('moved_at')
            ->orderByDesc('id');

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $balance = $query->value('balance_after');

        return $balance === null ? '0.00' : bcadd((string) $balance, '0', self::SCALE);
    }

    /**
     * Jumlah yang masih ditahan oleh reservasi aktif yang belum kedaluwarsa.
     */
    private function heldQuantity(int $productId, int $warehouseId, bool $forUpdate = false): string
    {
        $query = StockReservation::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->active()
            ->where(function ($query): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            });

        if ($forUpdate) {
            $query->lockForUpdate();
        }

        $rows = $query->get(['reserved_qty', 'fulfilled_qty', 'released_qty']);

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
            $this->lockPair($pair['product_id'], $pair['warehouse_id']);
        }

        $demand = [];

        foreach ($pending as $row) {
            $key = $row['product_id'] . ':' . $row['warehouse_id'];
            $demand[$key] ??= ['product_id' => $row['product_id'], 'warehouse_id' => $row['warehouse_id'], 'quantity' => '0.00'];
            $demand[$key]['quantity'] = bcadd($demand[$key]['quantity'], $row['quantity'], self::SCALE);
        }

        return $demand;
    }

    private function lockPair(int $productId, int $warehouseId): void
    {
        Product::query()->whereKey($productId)->lockForUpdate()->first();

        StockReservation::query()
            ->where('product_id', $productId)
            ->where('warehouse_id', $warehouseId)
            ->active()
            ->lockForUpdate()
            ->get(['id']);
    }

    /**
     * Membagi ATP ke baris menurut id. Baris yang tidak kebagian tidak mendapat reservasi, jadi seluruhnya kurang.
     *
     * Stok yang masih ditunggu pesanan lain disisihkan dulu. Tanpa itu, pesanan yang dikonfirmasi sesaat setelah barang
     * masuk mendahului pesanan yang sudah lama menunggu.
     *
     * @param  SupportCollection<int, array{item: SalesOrderItem, product_id: int, warehouse_id: int, quantity: string}>  $pending
     * @param  array<string, array{product_id: int, warehouse_id: int, quantity: string}>  $demand
     * @return SupportCollection<int, array{item: SalesOrderItem, product_id: int, warehouse_id: int, quantity: string}>
     */
    private function limitToAvailable(SupportCollection $pending, array $demand): SupportCollection
    {
        $available = [];

        foreach ($demand as $key => $line) {
            $available[$key] = $this->availableToPromise($line['product_id'], $line['warehouse_id'], forUpdate: true);
        }

        $pairs = array_values(array_map(static fn (array $line): array => [$line['product_id'], $line['warehouse_id']], $demand));

        foreach ($this->shortages->openLines($pairs) as $waiting) {
            $key = $waiting['product_id'] . ':' . $waiting['warehouse_id'];
            $available[$key] = bcsub($available[$key], $waiting['shortage'], self::SCALE);
        }

        $limited = new SupportCollection;
        $short = [];

        foreach ($pending->sortBy(fn (array $row): int => $row['item']->id) as $row) {
            $key = $row['product_id'] . ':' . $row['warehouse_id'];
            $quantity = $this->smaller($row['quantity'], $available[$key]);

            if (bccomp($quantity, $row['quantity'], self::SCALE) < 0) {
                $short[] = [$row['product_id'], $row['warehouse_id']];
            }

            if (bccomp($quantity, '0', self::SCALE) > 0) {
                $available[$key] = bcsub($available[$key], $quantity, self::SCALE);
                $limited->push([...$row, 'quantity' => $quantity]);
            }
        }

        // Barang yang masuk selagi konfirmasi ini berjalan belum melihat kekurangannya.
        $this->backorderFills->afterCommit($short);

        return $limited;
    }

    /**
     * Satu reservasi per baris dan gudang: yang sudah ada ditambah, termasuk yang sudah terpenuhi seluruhnya.
     *
     * @param  Collection<int, StockReservation>  $reservations
     */
    private function addToReservation(SalesOrder $order, SalesOrderItem $item, int $warehouseId, Collection $reservations, string $quantity): void
    {
        $existing = $reservations->first(fn (StockReservation $reservation): bool => $reservation->warehouse_id === $warehouseId
            && $reservation->status !== StockReservation::STATUS_RELEASED);

        if ($existing === null) {
            StockReservation::query()->create([
                'company_id' => $order->company_id,
                'branch_id' => $order->branch_id,
                'warehouse_id' => $warehouseId,
                'product_id' => $item->product_id,
                'sales_order_id' => $order->id,
                'sales_order_item_id' => $item->id,
                'reserved_qty' => $quantity,
                'fulfilled_qty' => 0,
                'released_qty' => 0,
                'status' => StockReservation::STATUS_ACTIVE,
            ]);

            return;
        }

        $existing->forceFill([
            'reserved_qty' => bcadd((string) $existing->reserved_qty, $quantity, self::SCALE),
            'status' => bccomp((string) $existing->fulfilled_qty, '0', self::SCALE) > 0
                ? StockReservation::STATUS_PARTIALLY_FULFILLED
                : StockReservation::STATUS_ACTIVE,
        ])->save();
    }

    private function smaller(string $left, string $right): string
    {
        return bccomp($left, $right, self::SCALE) <= 0 ? $left : $right;
    }

    /**
     * @param  array<string, array{product_id: int, warehouse_id: int, quantity: string}>  $demand
     *
     * @throws ValidationException
     */
    private function assertDemandWithinAtp(array $demand): void
    {
        foreach ($demand as $line) {
            $atp = $this->availableToPromise($line['product_id'], $line['warehouse_id'], forUpdate: true);

            if (bccomp($line['quantity'], $atp, self::SCALE) > 0) {
                throw ValidationException::withMessages([
                    'items' => [__('sales_orders.insufficient_stock')],
                ]);
            }
        }
    }
}
