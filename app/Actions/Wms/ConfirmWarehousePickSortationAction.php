<?php

namespace App\Actions\Wms;

use App\Exceptions\ApiErrorException;
use App\Models\User;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Support\Database\TransactionRetrier;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Konfirmasi sortasi hasil batch picking (T5C1-PR5, #1318).
 *
 * Setiap alokasi per pesanan disortir ke staging bin-nya. `sorted_qty` boleh kurang dari
 * `allocated_qty` (short sort); wave selesai setelah semua tugas picking selesai DAN semua
 * alokasi sortasi dikonfirmasi.
 */
class ConfirmWarehousePickSortationAction
{
    private const SCALE = 4;

    /**
     * @param  array{allocations: list<array{ulid: string, sorted_qty?: string|null}>}  $data
     */
    public function execute(WarehousePickWave $wave, array $data, User $user): WarehousePickWave
    {
        return TransactionRetrier::run(function () use ($wave, $data, $user): WarehousePickWave {
            $lockedWave = WarehousePickWave::query()->whereKey($wave->id)->lockForUpdate()->firstOrFail();

            if (! in_array($lockedWave->status, [WarehousePickWave::STATUS_RELEASED, WarehousePickWave::STATUS_IN_PROGRESS], true)) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_wave_not_released',
                    'wms_api.pick_wave_not_released',
                );
            }

            $rows = $data['allocations'];
            $ulids = array_map(fn (array $row): string => (string) $row['ulid'], $rows);

            $allocations = WarehousePickTaskAllocation::query()
                ->whereIn('ulid', $ulids)
                ->whereHas('task', fn ($query) => $query->where('warehouse_pick_wave_id', $lockedWave->id))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('ulid');

            if ($allocations->count() !== count($ulids)) {
                throw new NotFoundHttpException;
            }

            // Kunci task induk dalam urutan id (cegah deadlock) sebelum validasi status & batas qty.
            $taskIds = $allocations
                ->pluck('warehouse_pick_task_id')
                ->unique()
                ->sort()
                ->values()
                ->all();

            $tasks = WarehousePickTask::query()
                ->whereIn('id', $taskIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            // Total sorted_qty yang sudah tercatat untuk seluruh alokasi task (bukan hanya yang
            // dikirim di request ini), agar batas kumulatif picked_qty tidak bisa dilewati bertahap.
            $sortedByTask = [];

            foreach (WarehousePickTaskAllocation::query()
                ->whereIn('warehouse_pick_task_id', $taskIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['warehouse_pick_task_id', 'sorted_qty']) as $allocation) {
                $taskId = (int) $allocation->warehouse_pick_task_id;
                $sortedByTask[$taskId] = bcadd(
                    (string) ($sortedByTask[$taskId] ?? '0'),
                    (string) $allocation->sorted_qty,
                    self::SCALE,
                );
            }

            foreach ($rows as $row) {
                $allocation = $allocations->get((string) $row['ulid']);

                if (! $allocation instanceof WarehousePickTaskAllocation || ! $allocation->isPending()) {
                    throw ApiErrorException::translated(
                        422,
                        'wms.sortation_already_confirmed',
                        'wms_api.sortation_already_confirmed',
                    );
                }

                $task = $tasks->get((int) $allocation->warehouse_pick_task_id);

                if (! $task instanceof WarehousePickTask
                    || ! in_array($task->status, WarehousePickTask::DONE_STATUSES, true)) {
                    throw ApiErrorException::translated(
                        422,
                        'wms.sortation_task_not_picked',
                        'wms_api.sortation_task_not_picked',
                    );
                }

                $sortedQty = $this->sortedQuantity($row['sorted_qty'] ?? null, (string) $allocation->allocated_qty);

                if (bccomp($sortedQty, (string) $allocation->allocated_qty, self::SCALE) > 0) {
                    throw ApiErrorException::translated(
                        422,
                        'wms.sortation_qty_exceeds_allocated',
                        'wms_api.sortation_qty_exceeds_allocated',
                    );
                }

                $taskId = (int) $task->id;
                $cumulative = bcadd($sortedByTask[$taskId] ?? '0', $sortedQty, self::SCALE);

                if (bccomp($cumulative, (string) $task->picked_qty, self::SCALE) > 0) {
                    throw ApiErrorException::translated(
                        422,
                        'wms.sortation_qty_exceeds_picked',
                        'wms_api.sortation_qty_exceeds_picked',
                    );
                }

                $sortedByTask[$taskId] = $cumulative;

                $allocation->forceFill([
                    'sorted_qty' => $sortedQty,
                    'status' => bccomp($sortedQty, (string) $allocation->allocated_qty, self::SCALE) === 0
                        ? WarehousePickTaskAllocation::STATUS_SORTED
                        : WarehousePickTaskAllocation::STATUS_SHORT,
                    'sorted_by_user_id' => (int) $user->id,
                    'sorted_at' => Carbon::now(),
                ])->save();
            }

            if ($lockedWave->status === WarehousePickWave::STATUS_RELEASED) {
                $lockedWave->status = WarehousePickWave::STATUS_IN_PROGRESS;
            }

            $hasOpenTasks = WarehousePickTask::query()
                ->where('warehouse_pick_wave_id', $lockedWave->id)
                ->where('status', WarehousePickTask::STATUS_PENDING)
                ->exists();

            $hasPendingSortation = WarehousePickTaskAllocation::query()
                ->whereHas('task', fn ($query) => $query->where('warehouse_pick_wave_id', $lockedWave->id))
                ->where('status', WarehousePickTaskAllocation::STATUS_PENDING)
                ->exists();

            if (! $hasOpenTasks && ! $hasPendingSortation) {
                $lockedWave->status = WarehousePickWave::STATUS_COMPLETED;
                $lockedWave->completed_at = Carbon::now();
            }

            $lockedWave->save();

            return $lockedWave->refresh()->load([
                'warehouse',
                'stagingBin',
                'creator',
                'releaser',
                'tasks.product',
                'tasks.lot',
                'tasks.sourceBin',
                'tasks.allocations.deliveryOrder',
                'tasks.allocations.targetStagingBin',
            ]);
        }, 'concurrency.conflict');
    }

    /**
     * `sorted_qty` kosong (PHP 8.4: BCMath menolak string kosong) dianggap 0 (short sort);
     * bila kunci tidak dikirim sama sekali, default ke kuantitas alokasi penuh.
     */
    private function sortedQuantity(mixed $raw, string $allocatedQty): string
    {
        if ($raw === null) {
            return bcadd($allocatedQty, '0', self::SCALE);
        }

        if (is_string($raw) && trim($raw) === '') {
            return bcadd('0', '0', self::SCALE);
        }

        return bcadd((string) $raw, '0', self::SCALE);
    }
}
