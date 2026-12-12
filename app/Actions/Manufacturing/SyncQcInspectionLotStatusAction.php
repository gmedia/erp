<?php

namespace App\Actions\Manufacturing;

use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcLotDisposition;

/**
 * Sinkronisasi status lot dengan hasil inspeksi mutu (T6B-PR4, #1335).
 *
 * Dipanggil dari endpoint rekam hasil di dalam transaksi yang sama:
 * - `failed` (atau `conditional` dengan `failed_qty > 0`) -> karantina lot aktif.
 * - `passed` -> rilis lot yang dikarantina oleh inspeksi ini (bukan inspeksi lain).
 *
 * Bukan model observer, sehingga simpan model lain tidak memicu disposisi.
 */
class SyncQcInspectionLotStatusAction
{
    private const ZERO = '0.0000';

    public function execute(QcInspection $inspection, ?int $userId): void
    {
        $lotId = $inspection->getAttribute('product_lot_id');

        if ($lotId === null) {
            return;
        }

        $lot = ProductLot::query()->whereKey((int) $lotId)->first();

        if ($lot === null) {
            return;
        }

        $status = (string) $inspection->status;
        $failedQty = $this->normalizedQuantity($inspection->getAttribute('failed_qty'));

        if ($status === QcInspection::STATUS_FAILED
            || ($status === QcInspection::STATUS_CONDITIONAL && bccomp($failedQty, self::ZERO, 4) > 0)) {
            if ($lot->status === ProductLot::STATUS_ACTIVE) {
                app(QuarantineProductLotAction::class)->execute(
                    $lot,
                    (int) $inspection->id,
                    'Karantina otomatis: hasil inspeksi mutu gagal.',
                    $userId,
                );
            }

            return;
        }

        if ($status !== QcInspection::STATUS_PASSED || $lot->status !== ProductLot::STATUS_QUARANTINE) {
            return;
        }

        $last = QcLotDisposition::query()
            ->where('product_lot_id', $lot->id)
            ->orderByDesc('disposed_at')
            ->orderByDesc('id')
            ->first();

        $lastInspectionId = $last?->getAttribute('qc_inspection_id');
        $lastToStatus = $last?->getAttribute('to_status');

        if ($last === null
            || $lastInspectionId === null
            || (int) $lastInspectionId !== (int) $inspection->id
            || (string) $lastToStatus !== ProductLot::STATUS_QUARANTINE) {
            return;
        }

        app(ReleaseProductLotAction::class)->execute(
            $lot,
            (int) $inspection->id,
            'Rilis otomatis: lot lulus inspeksi mutu.',
            $userId,
        );
    }

    private function normalizedQuantity(mixed $raw): string
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }

        if (! is_string($raw)) {
            return self::ZERO;
        }

        $text = trim($raw);

        if (preg_match('/^\d{1,14}(\.\d{1,4})?$/', $text) !== 1) {
            return self::ZERO;
        }

        return bcadd($text, '0', 4);
    }
}
