<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\OvertimeRequest;
use Illuminate\Support\Facades\DB;

/**
 * Menyinkronkan status `overtime_requests` dengan hasil ApprovalRequest (T3A-PR3b, #1044).
 *
 * - Step berikutnya: status tetap `pending_approval`.
 * - Final approved: status `approved`, `approved_by`, `approved_at`.
 * - Rejected: status `rejected` + `rejection_reason`.
 */
class MirrorOvertimeApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== OvertimeRequest::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            /** @var OvertimeRequest|null $overtime */
            $overtime = OvertimeRequest::query()->lockForUpdate()->find($approval->approvable_id);

            // Dokumen sudah tidak pending (mis. dibatalkan) atau terkunci payroll: jangan ditimpa.
            if (
                $overtime === null
                || $overtime->status !== OvertimeRequest::STATUS_PENDING_APPROVAL
                || $overtime->is_locked_by_payroll
            ) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $overtime->update([
                    'status' => OvertimeRequest::STATUS_REJECTED,
                    'rejection_reason' => $event->reason,
                ]);

                return;
            }

            if (! $event->final) {
                return;
            }

            /** @var int|null $finalApproverId */
            $finalApproverId = $approval->steps()
                ->where('status', 'approved')
                ->orderByDesc('step_order')
                ->value('acted_by');

            $overtime->update([
                'status' => OvertimeRequest::STATUS_APPROVED,
                'approved_at' => $approval->completed_at ?? now(),
                'approved_by' => $finalApproverId ?? $event->actorUserId,
                'rejection_reason' => null,
            ]);
        });
    }
}
