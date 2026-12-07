<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\ProjectTimesheet;
use Illuminate\Support\Facades\DB;

/**
 * Mencerminkan hasil approval ke timesheet proyek (T4C-PR2, #1083).
 *
 * Persetujuan final: `submitted` -> `approved` (approved_by/approved_at). Penolakan: `rejected`
 * (rejected_by/rejected_at/rejection_reason). Baris dikunci dan hanya diubah bila masih `submitted`.
 */
class MirrorProjectTimesheetApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== ProjectTimesheet::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            $timesheet = ProjectTimesheet::query()->lockForUpdate()->find($approval->approvable_id);

            if ($timesheet === null || $timesheet->status !== ProjectTimesheet::STATUS_SUBMITTED) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $timesheet->update([
                    'status' => ProjectTimesheet::STATUS_REJECTED,
                    'rejected_by' => $event->actorUserId,
                    'rejected_at' => now(),
                    'rejection_reason' => $event->reason,
                    'approved_by' => null,
                    'approved_at' => null,
                ]);

                return;
            }

            if (! $event->final) {
                return;
            }

            $timesheet->update([
                'status' => ProjectTimesheet::STATUS_APPROVED,
                'approved_by' => $event->actorUserId,
                'approved_at' => now(),
                'rejected_by' => null,
                'rejected_at' => null,
                'rejection_reason' => null,
            ]);
        });
    }
}
