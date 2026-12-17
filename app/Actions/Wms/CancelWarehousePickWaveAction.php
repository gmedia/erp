<?php

namespace App\Actions\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Services\Wms\WmsPickReservationService;
use App\Support\Database\TransactionRetrier;

/**
 * Membatalkan gelombang picking yang belum selesai (T5C1-PR4, #1317).
 *
 * Tugas yang masih pending ikut dibatalkan agar baris DeliveryOrder dapat
 * dimasukkan ke wave baru. Pre-reservasi stok picking aktif ikut dilepas (#1578).
 */
class CancelWarehousePickWaveAction
{
    public function __construct(
        private readonly WmsPickReservationService $reservations,
    ) {}

    public function execute(WarehousePickWave $wave): WarehousePickWave
    {
        return TransactionRetrier::run(function () use ($wave): WarehousePickWave {
            $locked = WarehousePickWave::query()->whereKey($wave->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isActive()) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_wave_not_cancellable',
                    'wms_api.pick_wave_not_cancellable',
                );
            }

            $locked->forceFill(['status' => WarehousePickWave::STATUS_CANCELLED])->save();

            WarehousePickTask::query()
                ->where('warehouse_pick_wave_id', $locked->id)
                ->where('status', WarehousePickTask::STATUS_PENDING)
                ->update(['status' => WarehousePickTask::STATUS_CANCELLED]);

            WarehousePickTaskAllocation::query()
                ->whereHas('task', fn ($query) => $query->where('warehouse_pick_wave_id', $locked->id))
                ->where('status', WarehousePickTaskAllocation::STATUS_PENDING)
                ->update(['status' => WarehousePickTaskAllocation::STATUS_CANCELLED]);

            $this->reservations->releaseForWave($locked);

            return $locked->refresh()->load(['warehouse', 'stagingBin', 'creator', 'releaser', 'tasks.product', 'tasks.lot', 'tasks.sourceBin']);
        }, 'concurrency.conflict');
    }
}
