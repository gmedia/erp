<?php

namespace App\Actions\Wms\Concerns;

use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use Illuminate\Support\Carbon;

/**
 * Progres wave bersama untuk konfirmasi picking & sortasi (T5C1-PR5, #1318).
 */
trait ConfirmsWarehousePickTasks
{
    /**
     * Wave released -> in_progress saat progres pertama, lalu selesai saat tidak ada tugas
     * picking pending maupun alokasi sortasi pending.
     */
    private function advanceWaveProgress(WarehousePickWave $wave): void
    {
        if ($wave->status === WarehousePickWave::STATUS_RELEASED) {
            $wave->status = WarehousePickWave::STATUS_IN_PROGRESS;
        }

        $hasOpenTasks = WarehousePickTask::query()
            ->where('warehouse_pick_wave_id', $wave->id)
            ->where('status', WarehousePickTask::STATUS_PENDING)
            ->exists();

        $hasPendingSortation = WarehousePickTaskAllocation::query()
            ->whereHas('task', fn ($query) => $query->where('warehouse_pick_wave_id', $wave->id))
            ->where('status', WarehousePickTaskAllocation::STATUS_PENDING)
            ->exists();

        if (! $hasOpenTasks && ! $hasPendingSortation) {
            $wave->status = WarehousePickWave::STATUS_COMPLETED;
            $wave->completed_at = Carbon::now();
        }

        $wave->save();
    }
}
