<?php

namespace App\Services\Wms;

use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Models\WmsPickReservation;
use App\Support\Database\TransactionRetrier;
use Illuminate\Database\Eloquent\Collection;

/**
 * Siklus hidup pre-reservasi stok picking WMS (Track 7C PR1, #1578).
 *
 * - `reserveForWave`: menahan `requested_qty` tiap tugas pending per (bin, lot) saat wave
 *   dirilis; idempoten (satu reservasi per tugas lewat unique FK).
 * - `consumeForTask`: mengonsumsi `picked_qty` saat tugas dipicking; short pick melepas
 *   sisa kuantitas (status `released`) dan pick penuh menjadi `fulfilled`.
 * - `releaseForWave`: melepas seluruh reservasi aktif saat wave dibatalkan.
 *
 * Semua kuantitas dihitung dengan BCMath skala 4 dan setiap query dibatasi `company_id`.
 */
class WmsPickReservationService
{
    private const SCALE = 4;

    private const ZERO = '0.0000';

    /**
     * @return Collection<int, WmsPickReservation> reservasi yang baru dibuat
     */
    public function reserveForWave(WarehousePickWave $wave): Collection
    {
        return TransactionRetrier::run(function () use ($wave): Collection {
            $lockedWave = WarehousePickWave::query()
                ->whereKey($wave->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $tasks = WarehousePickTask::query()
                ->where('warehouse_pick_wave_id', $lockedWave->id)
                ->where('company_id', $lockedWave->company_id)
                ->where('status', WarehousePickTask::STATUS_PENDING)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($tasks->isEmpty()) {
                return new Collection;
            }

            $existing = WmsPickReservation::query()
                ->whereIn('warehouse_pick_task_id', $tasks->pluck('id'))
                ->pluck('warehouse_pick_task_id')
                ->map(fn ($id): int => (int) $id)
                ->all();
            $existingSet = array_flip($existing);

            $created = new Collection;

            foreach ($tasks as $task) {
                if (isset($existingSet[(int) $task->id])) {
                    continue;
                }

                $quantity = $this->decimal($task->requested_qty);

                if (bccomp($quantity, self::ZERO, self::SCALE) <= 0) {
                    continue;
                }

                $created->push(WmsPickReservation::query()->create([
                    'company_id' => $lockedWave->company_id,
                    'warehouse_id' => $lockedWave->warehouse_id,
                    'warehouse_bin_id' => $task->source_bin_id,
                    'product_id' => $task->product_id,
                    'product_lot_id' => $task->product_lot_id,
                    'warehouse_pick_wave_id' => $lockedWave->id,
                    'warehouse_pick_task_id' => $task->id,
                    'reserved_qty' => $quantity,
                    'fulfilled_qty' => self::ZERO,
                    'status' => WmsPickReservation::STATUS_ACTIVE,
                ]));
            }

            return $created;
        }, 'concurrency.conflict');
    }

    /**
     * Mengonsumsi kuantitas hasil picking untuk tugas terkait. Short pick melepas sisa
     * reservasi (status `released`); pick penuh menjadi `fulfilled`.
     */
    public function consumeForTask(WarehousePickTask $task, float|int|string $pickedQty): ?WmsPickReservation
    {
        return TransactionRetrier::run(function () use ($task, $pickedQty): ?WmsPickReservation {
            /** @var WmsPickReservation|null $reservation */
            $reservation = WmsPickReservation::query()
                ->where('warehouse_pick_task_id', $task->id)
                ->where('company_id', $task->company_id)
                ->lockForUpdate()
                ->first();

            if ($reservation === null) {
                return null;
            }

            return $this->applyConsume($reservation, $pickedQty);
        }, 'concurrency.conflict');
    }

    /**
     * Mengonsumsi reservasi yang sudah ditentukan (dipakai pemindaian RF offline, #1587).
     * Idempoten untuk reservasi yang sudah tidak aktif.
     */
    public function consumeReservation(WmsPickReservation $reservation, float|int|string $pickedQty): WmsPickReservation
    {
        return TransactionRetrier::run(function () use ($reservation, $pickedQty): WmsPickReservation {
            /** @var WmsPickReservation $locked */
            $locked = WmsPickReservation::query()
                ->whereKey($reservation->id)
                ->where('company_id', $reservation->company_id)
                ->lockForUpdate()
                ->firstOrFail();

            return $this->applyConsume($locked, $pickedQty);
        }, 'concurrency.conflict');
    }

    /**
     * Melepas reservasi aktif tanpa mengonsumsi kuantitas (mis. pick dialihkan ke bin lain).
     */
    public function releaseReservation(WmsPickReservation $reservation): WmsPickReservation
    {
        return TransactionRetrier::run(function () use ($reservation): WmsPickReservation {
            /** @var WmsPickReservation $locked */
            $locked = WmsPickReservation::query()
                ->whereKey($reservation->id)
                ->where('company_id', $reservation->company_id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->isActive()) {
                $locked->forceFill(['status' => WmsPickReservation::STATUS_RELEASED])->save();
            }

            return $locked->refresh();
        }, 'concurrency.conflict');
    }

    /**
     * Melepas seluruh reservasi aktif milik wave (mis. saat wave dibatalkan).
     *
     * @return int jumlah reservasi yang dilepas
     */
    public function releaseForWave(WarehousePickWave $wave): int
    {
        return TransactionRetrier::run(function () use ($wave): int {
            $reservations = WmsPickReservation::query()
                ->where('warehouse_pick_wave_id', $wave->id)
                ->where('company_id', $wave->company_id)
                ->active()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $released = 0;

            foreach ($reservations as $reservation) {
                /** @var WmsPickReservation $reservation */
                $reservation->forceFill(['status' => WmsPickReservation::STATUS_RELEASED])->save();
                $released++;
            }

            return $released;
        }, 'concurrency.conflict');
    }

    private function applyConsume(WmsPickReservation $reservation, float|int|string $pickedQty): WmsPickReservation
    {
        if (! $reservation->isActive()) {
            return $reservation;
        }

        $reserved = $this->decimal($reservation->reserved_qty);
        $fulfilled = $this->decimal($reservation->fulfilled_qty);
        $remaining = bcsub($reserved, $fulfilled, self::SCALE);

        if (bccomp($remaining, self::ZERO, self::SCALE) < 0) {
            $remaining = self::ZERO;
        }

        $picked = $this->decimal($pickedQty);

        if (bccomp($picked, self::ZERO, self::SCALE) < 0) {
            $picked = self::ZERO;
        }

        if (bccomp($picked, $remaining, self::SCALE) > 0) {
            $picked = $remaining;
        }

        $newFulfilled = bcadd($fulfilled, $picked, self::SCALE);
        $leftover = bcsub($reserved, $newFulfilled, self::SCALE);

        $reservation->forceFill([
            'fulfilled_qty' => $newFulfilled,
            'status' => bccomp($leftover, self::ZERO, self::SCALE) <= 0
                ? WmsPickReservation::STATUS_FULFILLED
                : WmsPickReservation::STATUS_RELEASED,
        ])->save();

        return $reservation->refresh();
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
