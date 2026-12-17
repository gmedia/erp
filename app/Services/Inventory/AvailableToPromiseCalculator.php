<?php

declare(strict_types=1);

namespace App\Services\Inventory;

use App\Models\DeliveryOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WmsPickReservation;
use Illuminate\Support\Carbon;

/**
 * Available-to-Promise per (perusahaan, gudang, produk) — Track 7C PR1, #1578.
 *
 * Rumus: `max(0, on_hand - sales_order_reserved - wms_pick_reserved - safety_buffer)`.
 *
 * - `on_hand` = `balance_after` movement terakhir per (company, warehouse, product) menurut
 *   `(moved_at DESC, id DESC)`, selaras `StockReservationService` dan `MarketplaceStockSyncService`.
 * - `sales_order_reserved` = sisa reservasi SO aktif yang belum kedaluwarsa.
 * - `wms_pick_reserved` = sisa reservasi picking WMS aktif.
 * - Dedupe: bila baris SO sudah ditahan reservasi SO DAN reservasi picking WMS aktif untuk
 *   baris SO yang sama (langsung atau lewat alokasi batch), porsi itu dihitung sekali
 *   (`max(so_hold, wms_hold)` per baris SO) sehingga tidak terjadi pengurangan ganda.
 *
 * Batch map membaca semua produk dalam jumlah query tetap (tanpa N+1).
 */
class AvailableToPromiseCalculator
{
    private const SCALE = 4;

    private const ZERO = '0.0000';

    /**
     * ATP satu produk, dibulatkan ke bawah ke 0 (float).
     */
    public function availableToPromise(
        int $companyId,
        int $warehouseId,
        int $productId,
        int|float|string $safetyBuffer = 0,
    ): float {
        $map = $this->availableToPromiseMap(
            $companyId,
            $warehouseId,
            [$productId],
            [$productId => $safetyBuffer],
        );

        return $map[$productId] ?? 0.0;
    }

    /**
     * ATP batch untuk banyak produk pada satu perusahaan & gudang.
     *
     * @param  list<int>  $productIds
     * @param  array<int, int|float|string>  $safetyBuffers  product_id => safety buffer
     * @return array<int, float> product_id => ATP
     */
    public function availableToPromiseMap(
        int $companyId,
        int $warehouseId,
        array $productIds,
        array $safetyBuffers = [],
    ): array {
        $decimalMap = $this->availableToPromiseDecimalMap($companyId, $warehouseId, $productIds, $safetyBuffers);

        $result = [];

        foreach ($decimalMap as $productId => $available) {
            $result[$productId] = (float) $available;
        }

        return $result;
    }

    /**
     * ATP batch dalam string desimal skala 4 (tanpa cast float), lantai nol.
     *
     * @param  list<int>  $productIds
     * @param  array<int, int|float|string>  $safetyBuffers  product_id => safety buffer
     * @return array<int, string> product_id => ATP ('0.0000' atau positif skala 4)
     */
    public function availableToPromiseDecimalMap(
        int $companyId,
        int $warehouseId,
        array $productIds,
        array $safetyBuffers = [],
    ): array {
        $normalizedIds = [];

        foreach ($productIds as $productId) {
            $id = (int) $productId;

            if ($id > 0) {
                $normalizedIds[$id] = $id;
            }
        }

        if ($normalizedIds === []) {
            return [];
        }

        $ids = array_values($normalizedIds);
        $onHand = $this->physicalBalances($companyId, $warehouseId, $ids);
        $salesHolds = $this->salesOrderHolds($companyId, $warehouseId, $ids);
        $wmsHolds = $this->wmsPickHolds($companyId, $warehouseId, $ids);

        $result = [];

        foreach ($ids as $productId) {
            $salesByItem = $salesHolds[$productId] ?? [];
            $wmsLinkedByItem = $wmsHolds['linked'][$productId] ?? [];
            $effectiveReserved = $wmsHolds['unlinked'][$productId] ?? self::ZERO;

            $itemIds = array_unique(array_merge(array_keys($salesByItem), array_keys($wmsLinkedByItem)));

            foreach ($itemIds as $itemId) {
                $soHeld = $salesByItem[$itemId] ?? self::ZERO;
                $wmsHeld = $wmsLinkedByItem[$itemId] ?? self::ZERO;
                $effectiveReserved = bcadd(
                    $effectiveReserved,
                    bccomp($soHeld, $wmsHeld, self::SCALE) >= 0 ? $soHeld : $wmsHeld,
                    self::SCALE,
                );
            }

            $buffer = $this->decimal($safetyBuffers[$productId] ?? 0);
            $available = bcsub(
                bcsub($onHand[$productId] ?? self::ZERO, $effectiveReserved, self::SCALE),
                $buffer,
                self::SCALE,
            );

            $result[$productId] = bccomp($available, self::ZERO, self::SCALE) > 0
                ? $available
                : self::ZERO;
        }

        return $result;
    }

    /**
     * Saldo fisik terakhir per produk dalam satu query.
     *
     * @param  list<int>  $productIds
     * @return array<int, string>
     */
    private function physicalBalances(int $companyId, int $warehouseId, array $productIds): array
    {
        $rows = StockMovement::query()
            ->from('stock_movements as sm_latest')
            ->where('sm_latest.company_id', $companyId)
            ->where('sm_latest.warehouse_id', $warehouseId)
            ->whereIn('sm_latest.product_id', $productIds)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.company_id', 'sm_latest.company_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm_latest.warehouse_id')
                    ->whereColumn('sm_newer.product_id', 'sm_latest.product_id')
                    ->where(function ($inner): void {
                        $inner->whereColumn('sm_newer.moved_at', '>', 'sm_latest.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm_latest.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm_latest.id');
                            });
                    });
            })
            ->get(['sm_latest.product_id', 'sm_latest.balance_after']);

        $balances = [];

        foreach ($rows as $row) {
            $balances[(int) $row->getAttribute('product_id')] = $this->decimal($row->getAttribute('balance_after'));
        }

        return $balances;
    }

    /**
     * Sisa reservasi SO aktif per baris SO, dibaca dalam satu query.
     *
     * @param  list<int>  $productIds
     * @return array<int, array<int, string>> product_id => sales_order_item_id => held qty
     */
    private function salesOrderHolds(int $companyId, int $warehouseId, array $productIds): array
    {
        $now = Carbon::now();

        $rows = StockReservation::query()
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->whereIn('status', StockReservation::HOLDING_STATUSES)
            ->where(function ($query) use ($now): void {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->get(['product_id', 'sales_order_item_id', 'reserved_qty', 'fulfilled_qty', 'released_qty']);

        $holds = [];

        foreach ($rows as $row) {
            $remaining = bcsub(
                bcsub(
                    $this->decimal($row->getAttribute('reserved_qty')),
                    $this->decimal($row->getAttribute('fulfilled_qty')),
                    self::SCALE,
                ),
                $this->decimal($row->getAttribute('released_qty')),
                self::SCALE,
            );

            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $productId = (int) $row->getAttribute('product_id');
            $itemId = (int) $row->getAttribute('sales_order_item_id');
            $holds[$productId][$itemId] = bcadd($holds[$productId][$itemId] ?? self::ZERO, $remaining, self::SCALE);
        }

        return $holds;
    }

    /**
     * Sisa reservasi picking WMS aktif, dipetakan ke baris SO bila tertaut.
     *
     * @param  list<int>  $productIds
     * @return array{
     *     linked: array<int, array<int, string>>,
     *     unlinked: array<int, string>
     * }
     */
    private function wmsPickHolds(int $companyId, int $warehouseId, array $productIds): array
    {
        $reservations = WmsPickReservation::query()
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->active()
            ->orderBy('id')
            ->get(['id', 'product_id', 'warehouse_pick_task_id', 'reserved_qty', 'fulfilled_qty']);

        $linked = [];
        $unlinked = [];

        if ($reservations->isEmpty()) {
            return ['linked' => $linked, 'unlinked' => $unlinked];
        }

        $taskIds = [];

        foreach ($reservations as $reservation) {
            $taskIds[] = (int) $reservation->getAttribute('warehouse_pick_task_id');
        }

        $taskIds = array_values(array_unique($taskIds));

        $tasks = WarehousePickTask::query()
            ->whereIn('id', $taskIds)
            ->get(['id', 'delivery_order_item_id'])
            ->keyBy('id');

        $deliveryItemIds = [];
        $batchTaskIds = [];

        foreach ($tasks as $task) {
            /** @var WarehousePickTask $task */
            if ($task->delivery_order_item_id === null) {
                $batchTaskIds[] = (int) $task->id;
            } else {
                $deliveryItemIds[] = (int) $task->delivery_order_item_id;
            }
        }

        $allocationsByTask = [];

        if ($batchTaskIds !== []) {
            $allocations = WarehousePickTaskAllocation::query()
                ->whereIn('warehouse_pick_task_id', $batchTaskIds)
                ->where('status', '!=', WarehousePickTaskAllocation::STATUS_CANCELLED)
                ->orderBy('id')
                ->get(['warehouse_pick_task_id', 'delivery_order_item_id', 'allocated_qty']);

            foreach ($allocations as $allocation) {
                $taskId = (int) $allocation->getAttribute('warehouse_pick_task_id');
                $itemId = (int) $allocation->getAttribute('delivery_order_item_id');
                $allocationsByTask[$taskId][] = [
                    'delivery_order_item_id' => $itemId,
                    'allocated_qty' => $this->decimal($allocation->getAttribute('allocated_qty')),
                ];
                $deliveryItemIds[] = $itemId;
            }
        }

        $deliveryItemIds = array_values(array_unique($deliveryItemIds));
        $salesItemByDeliveryItem = [];

        if ($deliveryItemIds !== []) {
            $deliveryItems = DeliveryOrderItem::query()
                ->whereIn('id', $deliveryItemIds)
                ->get(['id', 'sales_order_item_id']);

            foreach ($deliveryItems as $deliveryItem) {
                $salesItemId = $deliveryItem->getAttribute('sales_order_item_id');
                $salesItemByDeliveryItem[(int) $deliveryItem->getAttribute('id')] = $salesItemId === null
                    ? null
                    : (int) $salesItemId;
            }
        }

        foreach ($reservations as $reservation) {
            $productId = (int) $reservation->getAttribute('product_id');
            $remaining = bcsub(
                $this->decimal($reservation->getAttribute('reserved_qty')),
                $this->decimal($reservation->getAttribute('fulfilled_qty')),
                self::SCALE,
            );

            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $taskId = (int) $reservation->getAttribute('warehouse_pick_task_id');
            $task = $tasks->get($taskId);
            $remainingLeft = $remaining;

            if ($task instanceof WarehousePickTask && $task->delivery_order_item_id !== null) {
                $salesItemId = $salesItemByDeliveryItem[(int) $task->delivery_order_item_id] ?? null;

                if ($salesItemId !== null) {
                    $linked[$productId][$salesItemId] = bcadd(
                        $linked[$productId][$salesItemId] ?? self::ZERO,
                        $remainingLeft,
                        self::SCALE,
                    );

                    continue;
                }
            }

            if (isset($allocationsByTask[$taskId])) {
                foreach ($allocationsByTask[$taskId] as $allocation) {
                    if (bccomp($remainingLeft, self::ZERO, self::SCALE) <= 0) {
                        break;
                    }

                    $take = bccomp($allocation['allocated_qty'], $remainingLeft, self::SCALE) < 0
                        ? $allocation['allocated_qty']
                        : $remainingLeft;
                    $salesItemId = $salesItemByDeliveryItem[$allocation['delivery_order_item_id']] ?? null;

                    if ($salesItemId !== null) {
                        $linked[$productId][$salesItemId] = bcadd(
                            $linked[$productId][$salesItemId] ?? self::ZERO,
                            $take,
                            self::SCALE,
                        );
                    } else {
                        $unlinked[$productId] = bcadd($unlinked[$productId] ?? self::ZERO, $take, self::SCALE);
                    }

                    $remainingLeft = bcsub($remainingLeft, $take, self::SCALE);
                }
            }

            if (bccomp($remainingLeft, self::ZERO, self::SCALE) > 0) {
                $unlinked[$productId] = bcadd($unlinked[$productId] ?? self::ZERO, $remainingLeft, self::SCALE);
            }
        }

        return ['linked' => $linked, 'unlinked' => $unlinked];
    }

    private function decimal(mixed $raw): string
    {
        if (is_int($raw) || is_float($raw)) {
            return bcadd((string) $raw, '0', self::SCALE);
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed !== '' && is_numeric($trimmed)) {
                return bcadd($trimmed, '0', self::SCALE);
            }
        }

        return self::ZERO;
    }
}
