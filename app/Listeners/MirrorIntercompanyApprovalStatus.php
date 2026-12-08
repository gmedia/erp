<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\IntercompanyTransaction;
use Illuminate\Support\Facades\DB;

/**
 * Mencerminkan hasil approval ke transaksi antar perusahaan (T4D-PR4, #1093).
 *
 * Persetujuan final: `pending_approval` -> `approved` (mengisi `approved_by`/`approved_at`).
 * Penolakan: kembali ke `draft` agar dapat diperbaiki dan diajukan ulang. Baris dikunci dan hanya
 * diubah bila masih `pending_approval` (dokumen cancelled tidak dibangkitkan). Posting jurnal
 * hanya dilakukan aksi terpisah.
 */
class MirrorIntercompanyApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== IntercompanyTransaction::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            $transaction = IntercompanyTransaction::query()->lockForUpdate()->find($approval->approvable_id);

            if ($transaction === null || $transaction->status !== IntercompanyTransaction::STATUS_PENDING_APPROVAL) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $transaction->update(['status' => IntercompanyTransaction::STATUS_DRAFT]);

                return;
            }

            if (! $event->final) {
                return;
            }

            $transaction->update([
                'status' => IntercompanyTransaction::STATUS_APPROVED,
                'approved_by' => $event->actorUserId,
                'approved_at' => now(),
            ]);
        });
    }
}
