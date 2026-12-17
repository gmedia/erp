<?php

namespace App\Actions\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use App\Models\WarehousePickWave;
use App\Services\Wms\WmsPickReservationService;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Merilis gelombang picking draft ke lantai gudang (T5C1-PR4, #1317).
 *
 * Saat dirilis, pre-reservasi stok picking dibuat per tugas (bin, lot) agar ATP dan RF
 * offline memakai anggaran stok yang sama (Track 7C PR1, #1578).
 */
class ReleaseWarehousePickWaveAction
{
    public function __construct(
        private readonly WmsPickReservationService $reservations,
    ) {}

    public function execute(WarehousePickWave $wave, User $user): WarehousePickWave
    {
        return TransactionRetrier::run(function () use ($wave, $user): WarehousePickWave {
            $locked = WarehousePickWave::query()->whereKey($wave->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== WarehousePickWave::STATUS_DRAFT) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_wave_not_draft',
                    'wms_api.pick_wave_not_draft',
                );
            }

            $locked->forceFill([
                'status' => WarehousePickWave::STATUS_RELEASED,
                'released_by_user_id' => (int) $user->id,
                'released_at' => Carbon::now(),
            ])->save();

            $this->reservations->reserveForWave($locked);

            return $locked->refresh()->load(['warehouse', 'stagingBin', 'creator', 'releaser', 'tasks.product', 'tasks.lot', 'tasks.sourceBin']);
        }, 'concurrency.conflict');
    }
}
