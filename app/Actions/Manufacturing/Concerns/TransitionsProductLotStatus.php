<?php

namespace App\Actions\Manufacturing\Concerns;

use App\Exceptions\ApiErrorException;
use App\Models\ProductLot;
use App\Models\QcLotDisposition;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Transisi status lot untuk disposisi QC (T6B-PR4, #1335).
 *
 * Race-safe: baris lot dikunci `lockForUpdate()` lalu status dibaca ulang di dalam lock.
 * Setiap transisi menulis satu baris `qc_lot_dispositions` + activity log, dan status
 * terminal (`rejected`) tidak pernah dapat diubah lagi.
 */
trait TransitionsProductLotStatus
{
    /**
     * @return ProductLot lot yang sudah diperbarui
     */
    protected function transition(
        ProductLot $lot,
        string $fromStatus,
        string $toStatus,
        ?int $inspectionId,
        string $reason,
        ?int $userId,
    ): ProductLot {
        return DB::transaction(function () use ($lot, $fromStatus, $toStatus, $inspectionId, $reason, $userId): ProductLot {
            $locked = ProductLot::query()->whereKey($lot->id)->lockForUpdate()->first();

            if ($locked === null) {
                throw ApiErrorException::translated(422, 'qc.invalid_lot_transition', 'qc_api.invalid_lot_transition', [
                    'from' => (string) $lot->status,
                    'to' => $toStatus,
                ]);
            }

            $current = (string) $locked->status;

            if ($current !== $fromStatus || $current === ProductLot::STATUS_REJECTED) {
                throw ApiErrorException::translated(422, 'qc.invalid_lot_transition', 'qc_api.invalid_lot_transition', [
                    'from' => $current,
                    'to' => $toStatus,
                ]);
            }

            $locked->forceFill(['status' => $toStatus])->save();

            QcLotDisposition::query()->create([
                'company_id' => (int) $locked->company_id,
                'product_lot_id' => (int) $locked->id,
                'qc_inspection_id' => $inspectionId,
                'from_status' => $current,
                'to_status' => $toStatus,
                'reason' => $reason,
                'disposed_by_user_id' => $userId,
                'disposed_at' => now(),
            ]);

            $causer = $userId !== null ? User::query()->find($userId) : Auth::user();

            activity('qc')
                ->performedOn($locked)
                ->causedBy($causer)
                ->withProperties([
                    'event' => 'qc.lot_disposition',
                    'from_status' => $current,
                    'to_status' => $toStatus,
                    'qc_inspection_id' => $inspectionId,
                ])
                ->log('qc.lot_disposition');

            return $locked;
        });
    }
}
