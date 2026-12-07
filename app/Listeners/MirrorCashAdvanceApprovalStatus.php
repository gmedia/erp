<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\CashAdvance;
use Illuminate\Support\Facades\DB;

/**
 * Mencerminkan hasil approval ke uang muka karyawan (T3B-PR2, #1049).
 *
 * Persetujuan final: status `pending_approval` -> `approved` dan mengisi `approved_by`.
 * Penolakan: kembali ke `draft` dengan `rejection_reason`, sehingga bisa diperbaiki lalu diajukan ulang.
 * Baris dikunci (lockForUpdate) dan hanya diubah bila masih `pending_approval`, agar tidak menimpa
 * dokumen yang sudah dibatalkan atau diubah aksi lain.
 */
class MirrorCashAdvanceApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== CashAdvance::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            $advance = CashAdvance::query()->lockForUpdate()->find($approval->approvable_id);

            if ($advance === null || $advance->status !== CashAdvance::STATUS_PENDING_APPROVAL) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $advance->update([
                    'status' => CashAdvance::STATUS_DRAFT,
                    'rejection_reason' => $event->reason,
                ]);

                return;
            }

            if (! $event->final) {
                return;
            }

            $advance->update([
                'status' => CashAdvance::STATUS_APPROVED,
                'approved_by' => $event->actorUserId,
                'rejection_reason' => null,
            ]);
        });
    }
}
