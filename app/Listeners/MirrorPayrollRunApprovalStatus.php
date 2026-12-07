<?php

namespace App\Listeners;

use App\Actions\Hr\ApprovePayrollRunAction;
use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\PayrollRun;
use Illuminate\Support\Facades\DB;

/**
 * Menyinkronkan status `payroll_runs` dengan hasil ApprovalRequest (T3A-PR5a, #1055).
 *
 * - Langkah non-final (`in_progress`): status tetap `pending_approval`.
 * - Final approved: status `approved` lewat ApprovePayrollRunAction.
 * - Rejected: status `rejected` (item tetap, run dapat dihitung ulang atau dibatalkan).
 * - Run yang sudah tidak `pending_approval` (mis. `cancelled`) tidak pernah ditimpa/dibangkitkan.
 */
class MirrorPayrollRunApprovalStatus
{
    public function __construct(private readonly ApprovePayrollRunAction $approve) {}

    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== PayrollRun::class) {
            return;
        }

        if ($event instanceof ApprovalRequestApproved && ! $event->final) {
            return;
        }

        if ($event instanceof ApprovalRequestRejected) {
            DB::transaction(function () use ($approval): void {
                $run = PayrollRun::query()->lockForUpdate()->find($approval->approvable_id);

                if ($run === null || $run->status !== PayrollRun::STATUS_PENDING_APPROVAL) {
                    return;
                }

                $run->update(['status' => PayrollRun::STATUS_REJECTED]);
            });

            return;
        }

        /** @var int|null $finalApproverId */
        $finalApproverId = $approval->steps()
            ->where('status', 'approved')
            ->orderByDesc('step_order')
            ->value('acted_by');

        $this->approve->execute(
            (int) $approval->approvable_id,
            $finalApproverId ?? $event->actorUserId,
            $approval->completed_at,
        );
    }
}
