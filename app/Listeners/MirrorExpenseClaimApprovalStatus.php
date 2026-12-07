<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\ExpenseClaim;
use Illuminate\Support\Facades\DB;

/**
 * Mencerminkan hasil approval ke klaim beban (T3B-PR2, #1049).
 *
 * Persetujuan final: status `pending_approval` -> `approved` dan mengisi `approved_by`.
 * Penolakan: status `rejected` dengan `rejection_reason`. Baris dikunci dan hanya diubah
 * bila masih `pending_approval`. Posting dan pembayaran hanya dilakukan aksi terpisah.
 */
class MirrorExpenseClaimApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== ExpenseClaim::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            $claim = ExpenseClaim::query()->lockForUpdate()->find($approval->approvable_id);

            if ($claim === null || $claim->status !== ExpenseClaim::STATUS_PENDING_APPROVAL) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $claim->update([
                    'status' => ExpenseClaim::STATUS_REJECTED,
                    'rejection_reason' => $event->reason,
                ]);

                return;
            }

            if (! $event->final) {
                return;
            }

            $claim->update([
                'status' => ExpenseClaim::STATUS_APPROVED,
                'approved_by' => $event->actorUserId,
                'rejection_reason' => null,
            ]);
        });
    }
}
