<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\PettyCashTransaction;

/**
 * Mencerminkan hasil approval ke transaksi kas kecil (T3B-PR1, #1036).
 *
 * Persetujuan final mengisi `approved_by`; penolakan tidak mengubah status dan tetap `draft`,
 * sehingga transaksi bisa diperbaiki lalu diposting ulang. Status posting hanya diubah oleh
 * PostPettyCashTransactionAction, bukan oleh listener ini.
 */
class MirrorPettyCashApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== PettyCashTransaction::class) {
            return;
        }

        if ($event instanceof ApprovalRequestRejected || ! $event->final) {
            return;
        }

        PettyCashTransaction::query()
            ->whereKey($approval->approvable_id)
            ->where('status', PettyCashTransaction::STATUS_DRAFT)
            ->update([
                'approved_by' => $event->actorUserId,
            ]);
    }
}
