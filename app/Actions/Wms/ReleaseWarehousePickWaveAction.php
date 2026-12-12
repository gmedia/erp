<?php

namespace App\Actions\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use App\Models\WarehousePickWave;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;

/**
 * Merilis gelombang picking draft ke lantai gudang (T5C1-PR4, #1317).
 */
class ReleaseWarehousePickWaveAction
{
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

            return $locked->refresh()->load(['warehouse', 'stagingBin', 'creator', 'releaser', 'tasks.product', 'tasks.lot', 'tasks.sourceBin']);
        }, 'concurrency.conflict');
    }
}
