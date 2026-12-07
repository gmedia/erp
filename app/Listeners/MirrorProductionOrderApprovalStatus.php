<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\ProductionOrder;
use Illuminate\Support\Facades\DB;

/**
 * Menyinkronkan perintah produksi dengan hasil ApprovalRequest (T4B-PR3a, #1084).
 *
 * - Langkah non-final: tidak ada perubahan (order tetap `draft` terkunci).
 * - Persetujuan final: `draft` -> `released`, mengisi approved_by/released_by.
 * - Penolakan: order tetap `draft` namun pengajuan dilepas (submitted_* dikosongkan) agar bisa diperbaiki dan diajukan ulang.
 * - Order yang sudah tidak `draft` (mis. `cancelled`) tidak pernah ditimpa atau dibangkitkan.
 */
class MirrorProductionOrderApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== ProductionOrder::class) {
            return;
        }

        if ($event instanceof ApprovalRequestApproved && ! $event->final) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            $order = ProductionOrder::query()->lockForUpdate()->find($approval->approvable_id);

            if ($order === null || $order->status !== ProductionOrder::STATUS_DRAFT) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $order->update(['submitted_by' => null, 'submitted_at' => null]);

                return;
            }

            $order->update([
                'status' => ProductionOrder::STATUS_RELEASED,
                'approved_by' => $event->actorUserId,
                'approved_at' => now(),
                'released_by' => $event->actorUserId,
                'released_at' => now(),
            ]);
        });
    }
}
