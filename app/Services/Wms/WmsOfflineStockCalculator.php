<?php

namespace App\Services\Wms;

use App\Models\ProductLot;
use App\Models\WmsPickReservation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Perhitungan stok fisik & ketersediaan bin/lot untuk pemindaian RF WMS offline
 * (Track 7C PR2, #1587).
 *
 * - Saldo fisik bin/lot dihitung dari ledger `stock_movements` + `stock_movement_lots`
 *   (sumber kebenaran stok level bin yang sama dengan BinAllocationService dan
 *   PlanWarehousePickTasksService).
 * - Kuantitas lot `product_lots.qty_on_hand` dipakai sebagai batas atas konsistensi
 *   (data uji/instalasi lama dapat memperbarui qty lot tanpa movement baru).
 * - Reservasi picking WMS aktif milik tugas lain mengurangi ketersediaan; reservasi milik
 *   pemindai sendiri tidak dikurangkan dari bin/lot yang dipindai.
 * - Kandidat alternatif diurutkan FEFO (`expiry_date ASC NULLS LAST`) lalu FIFO (`id ASC`).
 */
class WmsOfflineStockCalculator
{
    private const SCALE = 4;

    private const ZERO = '0.0000';

    /**
     * Saldo fisik bersih satu kombinasi (bin, produk, lot) dalam format desimal 4 angka.
     */
    public function physicalQuantity(int $warehouseId, int $productId, int $binId, ?int $lotId): string
    {
        if ($lotId !== null) {
            $rows = DB::table('stock_movements')
                ->join('stock_movement_lots', 'stock_movement_lots.stock_movement_id', '=', 'stock_movements.id')
                ->where('stock_movements.warehouse_id', $warehouseId)
                ->where('stock_movements.product_id', $productId)
                ->where('stock_movements.warehouse_bin_id', $binId)
                ->where('stock_movement_lots.product_lot_id', $lotId)
                ->select([
                    'stock_movements.quantity_in',
                    'stock_movements.quantity_out',
                    'stock_movement_lots.quantity as lot_qty',
                ])
                ->get();

            $net = self::ZERO;

            foreach ($rows as $row) {
                $lotQty = $this->decimal($row->lot_qty);

                if (bccomp($this->decimal($row->quantity_in), self::ZERO, self::SCALE) > 0) {
                    $net = bcadd($net, $lotQty, self::SCALE);
                }

                if (bccomp($this->decimal($row->quantity_out), self::ZERO, self::SCALE) > 0) {
                    $net = bcsub($net, $lotQty, self::SCALE);
                }
            }

            $lotOnHand = ProductLot::query()->whereKey($lotId)->value('qty_on_hand');

            if ($lotOnHand !== null) {
                $cap = $this->decimal($lotOnHand);

                if (bccomp($cap, $net, self::SCALE) < 0) {
                    $net = $cap;
                }
            }

            return $this->floorZero($net);
        }

        $rows = DB::table('stock_movements')
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->where('warehouse_bin_id', $binId)
            ->select(['quantity_in', 'quantity_out'])
            ->get();

        $net = self::ZERO;

        foreach ($rows as $row) {
            $net = bcadd($net, $this->decimal($row->quantity_in), self::SCALE);
            $net = bcsub($net, $this->decimal($row->quantity_out), self::SCALE);
        }

        return $this->floorZero($net);
    }

    /**
     * Reservasi picking WMS aktif per produk/gudang beserta sisa kuantitas yang masih ditahan.
     *
     * @return list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>
     */
    public function activeReservationRows(int $companyId, int $warehouseId, int $productId, bool $lock = false): array
    {
        $query = WmsPickReservation::query()
            ->where('company_id', $companyId)
            ->where('warehouse_id', $warehouseId)
            ->where('product_id', $productId)
            ->active()
            ->orderBy('id');

        if ($lock) {
            $query->lockForUpdate();
        }

        $rows = [];

        $reservations = $query->get(['id', 'warehouse_bin_id', 'product_lot_id', 'reserved_qty', 'fulfilled_qty']);

        foreach ($reservations as $reservation) {
            $remaining = $this->floorZero(bcsub(
                $this->decimal($reservation->getAttribute('reserved_qty')),
                $this->decimal($reservation->getAttribute('fulfilled_qty')),
                self::SCALE,
            ));

            if (bccomp($remaining, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $rows[] = [
                'id' => (int) $reservation->getAttribute('id'),
                'warehouse_bin_id' => (int) $reservation->getAttribute('warehouse_bin_id'),
                'product_lot_id' => $reservation->getAttribute('product_lot_id') === null
                    ? null
                    : (int) $reservation->getAttribute('product_lot_id'),
                'remaining' => $remaining,
            ];
        }

        return $rows;
    }

    /**
     * Ketersediaan bersih pada bin/lot yang dipindai setelah dikurangi reservasi tugas lain.
     *
     * @param  list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>  $reservations
     */
    public function availableQuantity(
        string $physical,
        array $reservations,
        int $binId,
        ?int $lotId,
        ?int $excludeReservationId = null,
    ): string {
        $reserved = self::ZERO;

        foreach ($reservations as $reservation) {
            if ($excludeReservationId !== null && $reservation['id'] === $excludeReservationId) {
                continue;
            }

            if ($reservation['warehouse_bin_id'] !== $binId || $reservation['product_lot_id'] !== $lotId) {
                continue;
            }

            $reserved = bcadd($reserved, $reservation['remaining'], self::SCALE);
        }

        return $this->floorZero(bcsub($physical, $reserved, self::SCALE));
    }

    /**
     * Kandidat bin/lot alternatif di gudang yang sama dengan stok bersih belum ter-reservasi > 0.
     *
     * @param  list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>  $reservations
     * @return list<array{
     *     warehouse_bin_id: int,
     *     bin_code: string,
     *     product_lot_id: int|null,
     *     lot_number: string|null,
     *     expiry_date: string|null,
     *     unreserved_available_qty: string
     * }>
     */
    public function alternateBinsLots(
        int $companyId,
        int $warehouseId,
        int $productId,
        int $excludeBinId,
        ?int $excludeLotId,
        array $reservations,
        bool $lotTracked,
    ): array {
        $candidates = $lotTracked
            ? $this->lotCandidates($companyId, $warehouseId, $productId, $excludeBinId, $excludeLotId, $reservations)
            : $this->unlotCandidates($companyId, $warehouseId, $productId, $excludeBinId, $reservations);

        usort($candidates, function (array $left, array $right): int {
            $leftExpiry = $left['expiry_date'];
            $rightExpiry = $right['expiry_date'];

            if ($leftExpiry !== $rightExpiry) {
                if ($leftExpiry === null || $rightExpiry === null) {
                    return $leftExpiry === null ? 1 : -1;
                }

                return strcmp($leftExpiry, $rightExpiry);
            }

            $leftLot = $left['product_lot_id'] ?? PHP_INT_MAX;
            $rightLot = $right['product_lot_id'] ?? PHP_INT_MAX;

            return $leftLot <=> $rightLot ?: $left['warehouse_bin_id'] <=> $right['warehouse_bin_id'];
        });

        return $candidates;
    }

    public function floorZero(string $value): string
    {
        return bccomp($value, self::ZERO, self::SCALE) > 0 ? bcadd($value, '0', self::SCALE) : self::ZERO;
    }

    /**
     * @param  list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>  $reservations
     * @return list<array{
     *     warehouse_bin_id: int,
     *     bin_code: string,
     *     product_lot_id: int|null,
     *     lot_number: string|null,
     *     expiry_date: string|null,
     *     unreserved_available_qty: string
     * }>
     */
    private function lotCandidates(
        int $companyId,
        int $warehouseId,
        int $productId,
        int $excludeBinId,
        ?int $excludeLotId,
        array $reservations,
    ): array {
        $rows = DB::table('stock_movements')
            ->join('stock_movement_lots', 'stock_movement_lots.stock_movement_id', '=', 'stock_movements.id')
            ->join('product_lots', 'product_lots.id', '=', 'stock_movement_lots.product_lot_id')
            ->join('warehouse_bins', 'warehouse_bins.id', '=', 'stock_movements.warehouse_bin_id')
            ->where('stock_movements.warehouse_id', $warehouseId)
            ->where('stock_movements.product_id', $productId)
            ->where('warehouse_bins.company_id', $companyId)
            ->where('warehouse_bins.warehouse_id', $warehouseId)
            ->where('warehouse_bins.is_active', true)
            ->where('warehouse_bins.is_pickable', true)
            ->where('product_lots.warehouse_id', $warehouseId)
            ->where('product_lots.product_id', $productId)
            ->where('product_lots.status', ProductLot::STATUS_ACTIVE)
            ->where(function ($query): void {
                $query->whereNull('product_lots.expiry_date')
                    ->orWhereDate('product_lots.expiry_date', '>=', now()->toDateString());
            })
            ->select([
                'stock_movements.warehouse_bin_id as bin_id',
                'stock_movement_lots.product_lot_id as lot_id',
                'warehouse_bins.code as bin_code',
                'product_lots.lot_number',
                'product_lots.expiry_date',
                'product_lots.qty_on_hand',
                'stock_movements.quantity_in',
                'stock_movements.quantity_out',
                'stock_movement_lots.quantity as lot_qty',
            ])
            ->get();

        /**
         * @var array<string, array{
         *     bin_id: int,
         *     lot_id: int,
         *     bin_code: string,
         *     lot_number: string,
         *     expiry_date: string|null,
         *     qty_on_hand: string,
         *     net: string
         * }> $state
         */
        $state = [];

        foreach ($rows as $row) {
            $binId = (int) $row->bin_id;
            $lotId = (int) $row->lot_id;
            $key = $binId . ':' . $lotId;

            if (! isset($state[$key])) {
                $state[$key] = [
                    'bin_id' => $binId,
                    'lot_id' => $lotId,
                    'bin_code' => (string) $row->bin_code,
                    'lot_number' => (string) $row->lot_number,
                    'expiry_date' => $row->expiry_date !== null
                        ? Carbon::parse((string) $row->expiry_date)->toDateString()
                        : null,
                    'qty_on_hand' => $this->decimal($row->qty_on_hand),
                    'net' => self::ZERO,
                ];
            }

            $lotQty = $this->decimal($row->lot_qty);

            if (bccomp($this->decimal($row->quantity_in), self::ZERO, self::SCALE) > 0) {
                $state[$key]['net'] = bcadd($state[$key]['net'], $lotQty, self::SCALE);
            }

            if (bccomp($this->decimal($row->quantity_out), self::ZERO, self::SCALE) > 0) {
                $state[$key]['net'] = bcsub($state[$key]['net'], $lotQty, self::SCALE);
            }
        }

        $candidates = [];

        foreach ($state as $item) {
            if ($item['bin_id'] === $excludeBinId && $item['lot_id'] === $excludeLotId) {
                continue;
            }

            $physical = $item['net'];

            if (bccomp($item['qty_on_hand'], $physical, self::SCALE) < 0) {
                $physical = $item['qty_on_hand'];
            }

            $physical = $this->floorZero($physical);
            $reserved = $this->reservedFor($reservations, $item['bin_id'], $item['lot_id']);
            $unreserved = $this->floorZero(bcsub($physical, $reserved, self::SCALE));

            if (bccomp($unreserved, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $candidates[] = [
                'warehouse_bin_id' => $item['bin_id'],
                'bin_code' => $item['bin_code'],
                'product_lot_id' => $item['lot_id'],
                'lot_number' => $item['lot_number'],
                'expiry_date' => $item['expiry_date'],
                'unreserved_available_qty' => $unreserved,
            ];
        }

        return $candidates;
    }

    /**
     * @param  list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>  $reservations
     * @return list<array{
     *     warehouse_bin_id: int,
     *     bin_code: string,
     *     product_lot_id: int|null,
     *     lot_number: string|null,
     *     expiry_date: string|null,
     *     unreserved_available_qty: string
     * }>
     */
    private function unlotCandidates(
        int $companyId,
        int $warehouseId,
        int $productId,
        int $excludeBinId,
        array $reservations,
    ): array {
        $rows = DB::table('stock_movements')
            ->join('warehouse_bins', 'warehouse_bins.id', '=', 'stock_movements.warehouse_bin_id')
            ->where('stock_movements.warehouse_id', $warehouseId)
            ->where('stock_movements.product_id', $productId)
            ->where('warehouse_bins.company_id', $companyId)
            ->where('warehouse_bins.warehouse_id', $warehouseId)
            ->where('warehouse_bins.is_active', true)
            ->where('warehouse_bins.is_pickable', true)
            ->select([
                'stock_movements.warehouse_bin_id as bin_id',
                'warehouse_bins.code as bin_code',
                'stock_movements.quantity_in',
                'stock_movements.quantity_out',
            ])
            ->get();

        /** @var array<int, array{bin_code: string, net: string}> $state */
        $state = [];

        foreach ($rows as $row) {
            $binId = (int) $row->bin_id;

            if (! isset($state[$binId])) {
                $state[$binId] = ['bin_code' => (string) $row->bin_code, 'net' => self::ZERO];
            }

            $state[$binId]['net'] = bcadd($state[$binId]['net'], $this->decimal($row->quantity_in), self::SCALE);
            $state[$binId]['net'] = bcsub($state[$binId]['net'], $this->decimal($row->quantity_out), self::SCALE);
        }

        $candidates = [];

        foreach ($state as $binId => $item) {
            if ($binId === $excludeBinId) {
                continue;
            }

            $physical = $this->floorZero($item['net']);
            $reserved = $this->reservedFor($reservations, $binId, null);
            $unreserved = $this->floorZero(bcsub($physical, $reserved, self::SCALE));

            if (bccomp($unreserved, self::ZERO, self::SCALE) <= 0) {
                continue;
            }

            $candidates[] = [
                'warehouse_bin_id' => $binId,
                'bin_code' => $item['bin_code'],
                'product_lot_id' => null,
                'lot_number' => null,
                'expiry_date' => null,
                'unreserved_available_qty' => $unreserved,
            ];
        }

        return $candidates;
    }

    /**
     * @param  list<array{id: int, warehouse_bin_id: int, product_lot_id: int|null, remaining: string}>  $reservations
     */
    private function reservedFor(array $reservations, int $binId, ?int $lotId): string
    {
        $reserved = self::ZERO;

        foreach ($reservations as $reservation) {
            if ($reservation['warehouse_bin_id'] !== $binId || $reservation['product_lot_id'] !== $lotId) {
                continue;
            }

            $reserved = bcadd($reserved, $reservation['remaining'], self::SCALE);
        }

        return $reserved;
    }

    private function decimal(mixed $raw): string
    {
        if (is_int($raw) || is_float($raw)) {
            return bcadd((string) $raw, '0', self::SCALE);
        }

        if (is_string($raw)) {
            $trimmed = trim($raw);

            if ($trimmed !== '' && is_numeric($trimmed) && ! str_contains(strtolower($trimmed), 'e')) {
                return bcadd($trimmed, '0', self::SCALE);
            }
        }

        return self::ZERO;
    }
}
