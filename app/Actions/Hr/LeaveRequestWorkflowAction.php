<?php

namespace App\Actions\Hr;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalAuditLog;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\LeaveRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

/**
 * Transisi pengajuan cuti: submit, approve, reject, cancel (T3A-PR3a, #1046).
 *
 * Semua transisi berjalan di dalam DB::transaction dengan lockForUpdate pada LeaveRequest
 * dan EmployeeLeaveBalance. Perubahan saldo dilakukan atomik (pending_days / used_days).
 */
class LeaveRequestWorkflowAction
{
    private const ACTIVE_APPROVAL_STATUSES = ['pending', 'in_progress'];

    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function submit(LeaveRequest $leaveRequest): LeaveRequest
    {
        return DB::transaction(function () use ($leaveRequest): LeaveRequest {
            // Urutan kunci tetap: Employee -> LeaveRequest -> EmployeeLeaveBalance (anti-deadlock).
            Employee::query()->whereKey($leaveRequest->employee_id)->lockForUpdate()->firstOrFail();

            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->with('leaveType')->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);

            if ($locked->status !== LeaveRequest::STATUS_DRAFT) {
                throw ApiErrorException::translated(422, 'hr.leave_not_draft', 'hr.leave_not_draft');
            }

            if ($locked->leaveType->requires_attachment && blank($locked->attachment_path)) {
                throw ApiErrorException::translated(422, 'hr.leave_attachment_required', 'hr.leave_attachment_required');
            }

            $this->ensureNoDateOverlap($locked);

            $balance = $this->lockBalance($locked);
            $required = (string) $locked->total_days;

            if (bccomp($this->availableDays($balance), $required, 2) < 0) {
                throw ApiErrorException::translated(422, 'hr.leave_insufficient_balance', 'hr.leave_insufficient_balance');
            }

            $balance->update(['pending_days' => bcadd((string) $balance->pending_days, $required, 2)]);

            $locked->update(['status' => LeaveRequest::STATUS_PENDING_APPROVAL]);

            $this->triggerApproval->execute($locked, ['flow_code' => null]);

            return $locked->refresh();
        });
    }

    /**
     * Persetujuan langsung hanya bila tidak ada flow aktif. Bila flow berjalan, keputusan
     * dilakukan lewat ApprovalRequest (blokir direct approve).
     */
    public function approve(LeaveRequest $leaveRequest, int $approverId): LeaveRequest
    {
        return DB::transaction(function () use ($leaveRequest, $approverId): LeaveRequest {
            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);

            if ($locked->status !== LeaveRequest::STATUS_PENDING_APPROVAL) {
                throw ApiErrorException::translated(422, 'hr.leave_not_pending', 'hr.leave_not_pending');
            }

            $this->ensureNoActiveFlow($locked);
            $this->ensureNotSelfApproval($locked, $approverId);

            $balance = $this->lockBalance($locked);
            $days = (string) $locked->total_days;

            $balance->update([
                'pending_days' => bcsub((string) $balance->pending_days, $days, 2),
                'used_days' => bcadd((string) $balance->used_days, $days, 2),
            ]);

            $locked->update([
                'status' => LeaveRequest::STATUS_APPROVED,
                'approved_by' => $approverId,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            return $locked->refresh();
        });
    }

    public function reject(LeaveRequest $leaveRequest, int $approverId, string $reason): LeaveRequest
    {
        return DB::transaction(function () use ($leaveRequest, $approverId, $reason): LeaveRequest {
            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);

            if ($locked->status !== LeaveRequest::STATUS_PENDING_APPROVAL) {
                throw ApiErrorException::translated(422, 'hr.leave_not_pending', 'hr.leave_not_pending');
            }

            $this->ensureNoActiveFlow($locked);
            $this->ensureNotSelfApproval($locked, $approverId);

            $balance = $this->lockBalance($locked);
            $balance->update([
                'pending_days' => bcsub((string) $balance->pending_days, (string) $locked->total_days, 2),
            ]);

            $locked->update([
                'status' => LeaveRequest::STATUS_REJECTED,
                'approved_by' => $approverId,
                'approved_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $locked->refresh();
        });
    }

    /**
     * Pembatalan: membatalkan flow aktif (dan step pending menjadi skipped agar tidak bangkit
     * kembali), lalu mengembalikan pending_days atau used_days sesuai status asal.
     */
    public function cancel(LeaveRequest $leaveRequest): LeaveRequest
    {
        return DB::transaction(function () use ($leaveRequest): LeaveRequest {
            /** @var LeaveRequest $locked */
            $locked = LeaveRequest::query()->whereKey($leaveRequest->id)->lockForUpdate()->firstOrFail();

            $this->ensureNotLocked($locked);

            if (! in_array($locked->status, [LeaveRequest::STATUS_DRAFT, LeaveRequest::STATUS_PENDING_APPROVAL, LeaveRequest::STATUS_APPROVED], true)) {
                throw ApiErrorException::translated(422, 'hr.leave_not_cancellable', 'hr.leave_not_cancellable');
            }

            $previousStatus = $locked->status;

            if ($previousStatus !== LeaveRequest::STATUS_DRAFT) {
                $balance = $this->lockBalance($locked);
                $days = (string) $locked->total_days;

                if ($previousStatus === LeaveRequest::STATUS_PENDING_APPROVAL) {
                    $balance->update(['pending_days' => bcsub((string) $balance->pending_days, $days, 2)]);
                    $this->cancelActiveFlow($locked);
                } else {
                    $balance->update(['used_days' => bcsub((string) $balance->used_days, $days, 2)]);
                }
            }

            $locked->update(['status' => LeaveRequest::STATUS_CANCELLED]);

            return $locked->refresh();
        });
    }

    private function ensureNotLocked(LeaveRequest $leaveRequest): void
    {
        if ($leaveRequest->is_locked_by_payroll) {
            throw ApiErrorException::translated(422, 'hr.leave_locked_by_payroll', 'hr.leave_locked_by_payroll');
        }
    }

    /**
     * Pengajuan lain milik karyawan yang sama (pending/approved) tidak boleh tumpang tindih.
     */
    private function ensureNoDateOverlap(LeaveRequest $leaveRequest): void
    {
        $overlap = LeaveRequest::query()
            ->where('employee_id', $leaveRequest->employee_id)
            ->whereKeyNot($leaveRequest->id)
            ->whereIn('status', [LeaveRequest::STATUS_PENDING_APPROVAL, LeaveRequest::STATUS_APPROVED])
            ->where('start_date', '<=', $leaveRequest->end_date)
            ->where('end_date', '>=', $leaveRequest->start_date)
            ->exists();

        if ($overlap) {
            throw ApiErrorException::translated(422, 'hr.leave_date_overlap', 'hr.leave_date_overlap');
        }
    }

    /**
     * Saldo tahun pengajuan dikunci. Saldo tidak ada = saldo tersedia nol (422 saldo kurang).
     */
    private function lockBalance(LeaveRequest $leaveRequest): EmployeeLeaveBalance
    {
        $year = Carbon::parse($leaveRequest->start_date)->year;

        $balance = EmployeeLeaveBalance::query()
            ->where('employee_id', $leaveRequest->employee_id)
            ->where('leave_type_id', $leaveRequest->leave_type_id)
            ->where('year', $year)
            ->lockForUpdate()
            ->first();

        if ($balance === null) {
            throw ApiErrorException::translated(422, 'hr.leave_insufficient_balance', 'hr.leave_insufficient_balance');
        }

        return $balance;
    }

    private function availableDays(EmployeeLeaveBalance $balance): string
    {
        $total = bcadd((string) $balance->entitled_days, (string) $balance->carried_over_days, 2);
        $consumed = bcadd((string) $balance->used_days, (string) $balance->pending_days, 2);

        return bcsub($total, $consumed, 2);
    }

    /**
     * Approve/reject langsung tidak boleh dipakai selama ApprovalRequest masih berjalan.
     */
    private function ensureNoActiveFlow(LeaveRequest $leaveRequest): void
    {
        $active = ApprovalRequest::query()
            ->where('approvable_type', LeaveRequest::class)
            ->where('approvable_id', $leaveRequest->id)
            ->whereIn('status', self::ACTIVE_APPROVAL_STATUSES)
            ->exists();

        if ($active) {
            throw ApiErrorException::translated(422, 'hr.leave_approval_flow_active', 'hr.leave_approval_flow_active');
        }
    }

    /**
     * Separation of Duties: pembuat pengajuan dan karyawan pemohon tidak boleh menyetujui sendiri.
     */
    private function ensureNotSelfApproval(LeaveRequest $leaveRequest, int $approverId): void
    {
        $employeeUserId = $leaveRequest->employee()->value('user_id');

        $isCreator = $leaveRequest->created_by !== null && $approverId === (int) $leaveRequest->created_by;
        $isBeneficiary = $employeeUserId !== null && $approverId === (int) $employeeUserId;

        if ($isCreator || $isBeneficiary) {
            throw ApiErrorException::translated(403, 'hr.leave_self_approval_forbidden', 'hr.leave_self_approval_forbidden');
        }
    }

    /**
     * Membatalkan ApprovalRequest aktif. Step `pending` diubah menjadi `skipped` agar tidak
     * dapat diaktifkan kembali oleh pemroses lain.
     */
    private function cancelActiveFlow(LeaveRequest $leaveRequest): void
    {
        $requests = ApprovalRequest::query()
            ->where('approvable_type', LeaveRequest::class)
            ->where('approvable_id', $leaveRequest->id)
            ->whereIn('status', self::ACTIVE_APPROVAL_STATUSES)
            ->lockForUpdate()
            ->get();

        foreach ($requests as $request) {
            ApprovalRequestStep::query()
                ->where('approval_request_id', $request->id)
                ->where('status', 'pending')
                ->update(['status' => 'skipped']);

            $request->update(['status' => 'cancelled', 'completed_at' => now()]);

            ApprovalAuditLog::create([
                'approval_request_id' => $request->id,
                'approvable_type' => $request->approvable_type,
                'approvable_id' => $request->approvable_id,
                'event' => 'cancelled',
                'actor_user_id' => Auth::id() ?? $leaveRequest->created_by,
                'metadata' => json_encode([]),
            ]);
        }
    }
}
