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
 * Konfirmasi picking satu tugas (T5C1-PR4, #1317).
 *
 * Mendukung short pick (kuantitas terambil < diminta) dan verifikasi pindai opsional:
 * kode bin (barcode/code), kode produk (SKU), dan nomor lot. Wave otomatis berpindah
 * released -> in_progress saat tugas pertama dikonfirmasi, dan selesai saat semua tugas
 * berstatus picked/short_picked.
 */
class ConfirmWarehousePickTaskAction
{
    private const SCALE = 4;

    /**
     * @param  array{picked_qty: string, bin_code?: string|null, product_code?: string|null, lot_number?: string|null}  $data
     * @return array{wave: WarehousePickWave, task: WarehousePickTask}
     */
    public function execute(WarehousePickWave $wave, WarehousePickTask $task, array $data, User $user): array
    {
        return TransactionRetrier::run(function () use ($wave, $task, $data, $user): array {
            $lockedWave = WarehousePickWave::query()->whereKey($wave->id)->lockForUpdate()->firstOrFail();
            $lockedTask = WarehousePickTask::query()
                ->whereKey($task->id)
                ->with(['product', 'lot', 'sourceBin'])
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedTask->warehouse_pick_wave_id !== (int) $lockedWave->id) {
                throw new NotFoundHttpException;
            }

            if (! in_array($lockedWave->status, [WarehousePickWave::STATUS_RELEASED, WarehousePickWave::STATUS_IN_PROGRESS], true)) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_wave_not_released',
                    'wms_api.pick_wave_not_released',
                );
            }

            if (! $lockedTask->isOpen()) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_task_not_pending',
                    'wms_api.pick_task_not_pending',
                );
            }

            $pickedQty = bcadd((string) $data['picked_qty'], '0', self::SCALE);

            if (bccomp($pickedQty, (string) $lockedTask->requested_qty, self::SCALE) > 0) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_qty_exceeds_requested',
                    'wms_api.pick_qty_exceeds_requested',
                );
            }

            $this->assertScans($lockedTask, $data);

            $lockedTask->forceFill([
                'picked_qty' => $pickedQty,
                'status' => bccomp($pickedQty, (string) $lockedTask->requested_qty, self::SCALE) === 0
                    ? WarehousePickTask::STATUS_PICKED
                    : WarehousePickTask::STATUS_SHORT_PICKED,
                'picked_by_user_id' => (int) $user->id,
                'picked_at' => Carbon::now(),
            ])->save();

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

            return [
                'wave' => $lockedWave->refresh()->load(['warehouse', 'stagingBin', 'creator', 'releaser', 'tasks.product', 'tasks.lot', 'tasks.sourceBin', 'tasks.allocations']),
                'task' => $lockedTask->refresh()->load(['product', 'lot', 'sourceBin', 'targetStagingBin', 'pickedBy', 'allocations']),
            ];
        }, 'concurrency.conflict');
    }

    /**
     * @param  array{bin_code?: string|null, product_code?: string|null, lot_number?: string|null}  $data
     */
    private function assertScans(WarehousePickTask $task, array $data): void
    {
        $binCode = $this->normalize($data['bin_code'] ?? null);

        if ($binCode !== null) {
            $matches = in_array($binCode, array_filter([
                $this->normalize($task->sourceBin->barcode),
                $this->normalize($task->sourceBin->code),
            ]), true);

            if (! $matches) {
                throw ApiErrorException::translated(
                    422,
                    'wms.pick_scan_bin_mismatch',
                    'wms_api.pick_scan_bin_mismatch',
                );
            }
        }

        $productCode = $this->normalize($data['product_code'] ?? null);

        if ($productCode !== null && $productCode !== $this->normalize($task->product->code)) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_scan_product_mismatch',
                'wms_api.pick_scan_product_mismatch',
            );
        }

        $lotNumber = $this->normalize($data['lot_number'] ?? null);

        if ($lotNumber !== null && $lotNumber !== $this->normalize($task->lot?->lot_number)) {
            throw ApiErrorException::translated(
                422,
                'wms.pick_scan_product_mismatch',
                'wms_api.pick_scan_product_mismatch',
            );
        }
    }

    private function normalize(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : mb_strtoupper($trimmed);
    }
}
