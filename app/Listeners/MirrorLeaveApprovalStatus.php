<?php

namespace App\Listeners;

use App\Events\ApprovalRequestApproved;
use App\Events\ApprovalRequestRejected;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Menyalin hasil ApprovalFlow ke LeaveRequest dan memindahkan saldo secara atomik (T3A-PR3a, #1046).
 *
 * - Guard: hanya memproses pengajuan `pending_approval` yang belum dikunci payroll.
 * - Setiap perubahan dilakukan di transaksi dengan lockForUpdate pada LeaveRequest dan saldo.
 */
class MirrorLeaveApprovalStatus
{
    public function handle(ApprovalRequestApproved|ApprovalRequestRejected $event): void
    {
        $approval = $event->approvalRequest;

        if ($approval->approvable_type !== LeaveRequest::class) {
            return;
        }

        DB::transaction(function () use ($event, $approval): void {
            /** @var LeaveRequest|null $leave */
            $leave = LeaveRequest::query()->whereKey($approval->approvable_id)->lockForUpdate()->first();

            if ($leave === null || $leave->is_locked_by_payroll || $leave->status !== LeaveRequest::STATUS_PENDING_APPROVAL) {
                return;
            }

            if ($event instanceof ApprovalRequestRejected) {
                $this->release($leave);

                $leave->update([
                    'status' => LeaveRequest::STATUS_REJECTED,
                    'rejection_reason' => $event->reason,
                ]);

                return;
            }

            if (! $event->final) {
                return;
            }

            $this->consume($leave);

            $leave->update([
                'status' => LeaveRequest::STATUS_APPROVED,
                'approved_by' => $event->actorUserId,
                'approved_at' => $approval->completed_at ?? now(),
                'rejection_reason' => null,
            ]);
        });
    }

    /**
     * Pending → used saat disetujui final.
     */
    private function consume(LeaveRequest $leave): void
    {
        $balance = $this->lockedBalance($leave);

        if ($balance === null) {
            return;
        }

        $days = (string) $leave->total_days;

        $balance->update([
            'pending_days' => bcsub((string) $balance->pending_days, $days, 2),
            'used_days' => bcadd((string) $balance->used_days, $days, 2),
        ]);
    }

    /**
     * Pending dikembalikan saat ditolak.
     */
    private function release(LeaveRequest $leave): void
    {
        $balance = $this->lockedBalance($leave);

        if ($balance === null) {
            return;
        }

        $balance->update([
            'pending_days' => bcsub((string) $balance->pending_days, (string) $leave->total_days, 2),
        ]);
    }

    private function lockedBalance(LeaveRequest $leave): ?EmployeeLeaveBalance
    {
        return EmployeeLeaveBalance::query()
            ->where('employee_id', $leave->employee_id)
            ->where('leave_type_id', $leave->leave_type_id)
            ->where('year', Carbon::parse($leave->start_date)->year)
            ->lockForUpdate()
            ->first();
    }
}
