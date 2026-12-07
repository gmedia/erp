<?php

namespace App\Actions\Hr;

use App\Actions\Approvals\TriggerApprovalAction;
use App\Exceptions\ApiErrorException;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\OvertimeRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Transisi status pengajuan lembur (T3A-PR3b, #1044).
 *
 * draft -> submit -> pending_approval -> approve | reject
 * draft | pending_approval | approved -> cancel (ditolak bila terkunci payroll)
 *
 * SoD: approver tidak boleh pembuat dokumen maupun karyawan yang diajukan.
 * ApprovalFlow bersifat opsional: bila tidak ada flow aktif, approve/reject dilakukan langsung.
 */
class OvertimeRequestWorkflowAction
{
    public function __construct(
        private readonly TriggerApprovalAction $triggerApproval,
    ) {}

    public function submit(OvertimeRequest $overtime): OvertimeRequest
    {
        return DB::transaction(function () use ($overtime): OvertimeRequest {
            $overtime = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtime->getKey());

            $this->assertNotLockedByPayroll($overtime);

            if ($overtime->status !== OvertimeRequest::STATUS_DRAFT) {
                throw ApiErrorException::translated(
                    422,
                    'hr.overtime_invalid_status_transition',
                    'hr.overtime_invalid_status_transition',
                );
            }

            $overtime->update(['status' => OvertimeRequest::STATUS_PENDING_APPROVAL]);

            $this->triggerApproval->execute($overtime, []);

            return $overtime->refresh();
        });
    }

    public function approve(OvertimeRequest $overtime, User $approver, ?string $comments = null): OvertimeRequest
    {
        return DB::transaction(function () use ($overtime, $approver): OvertimeRequest {
            $overtime = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtime->getKey());

            $this->assertNotLockedByPayroll($overtime);
            $this->assertPending($overtime);
            $this->assertNotSelfDecision($overtime, $approver);
            $this->assertNoActiveFlow($overtime);

            $overtime->update([
                'status' => OvertimeRequest::STATUS_APPROVED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            return $overtime->refresh();
        });
    }

    public function reject(OvertimeRequest $overtime, User $approver, string $reason): OvertimeRequest
    {
        return DB::transaction(function () use ($overtime, $approver, $reason): OvertimeRequest {
            $overtime = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtime->getKey());

            $this->assertNotLockedByPayroll($overtime);
            $this->assertPending($overtime);
            $this->assertNotSelfDecision($overtime, $approver);
            $this->assertNoActiveFlow($overtime);

            $overtime->update([
                'status' => OvertimeRequest::STATUS_REJECTED,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                'rejection_reason' => $reason,
            ]);

            return $overtime->refresh();
        });
    }

    public function cancel(OvertimeRequest $overtime): OvertimeRequest
    {
        return DB::transaction(function () use ($overtime): OvertimeRequest {
            $overtime = OvertimeRequest::query()->lockForUpdate()->findOrFail($overtime->getKey());

            $this->assertNotLockedByPayroll($overtime);

            $terminalStatuses = [OvertimeRequest::STATUS_REJECTED, OvertimeRequest::STATUS_CANCELLED];

            if (in_array($overtime->status, $terminalStatuses, true)) {
                throw ApiErrorException::translated(
                    422,
                    'hr.overtime_invalid_status_transition',
                    'hr.overtime_invalid_status_transition',
                );
            }

            // Batalkan ApprovalRequest aktif agar listener tidak membangkitkan request yang sudah batal.
            $activeApprovals = ApprovalRequest::query()
                ->where('approvable_type', OvertimeRequest::class)
                ->where('approvable_id', $overtime->getKey())
                ->whereIn('status', ['pending', 'in_progress'])
                ->get();

            foreach ($activeApprovals as $approval) {
                ApprovalRequestStep::query()
                    ->where('approval_request_id', $approval->getKey())
                    ->where('status', 'pending')
                    ->update(['status' => 'skipped']);

                $approval->update(['status' => 'cancelled', 'completed_at' => now()]);
            }

            $overtime->update(['status' => OvertimeRequest::STATUS_CANCELLED]);

            return $overtime->refresh();
        });
    }

    /**
     * Dokumen yang sudah dikunci payroll tidak boleh berubah statusnya.
     */
    public function assertNotLockedByPayroll(OvertimeRequest $overtime): void
    {
        if ($overtime->is_locked_by_payroll) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_locked_by_payroll',
                'hr.overtime_locked_by_payroll',
            );
        }
    }

    /**
     * Bila ApprovalFlow aktif (pending/in_progress) sudah memegang dokumen, keputusan harus lewat
     * step approval (listener MirrorOvertimeApprovalStatus yang menyinkronkan status), bukan jalur langsung.
     */
    private function assertNoActiveFlow(OvertimeRequest $overtime): void
    {
        $hasActiveFlow = $overtime->approvalRequests()
            ->whereIn('status', ['pending', 'in_progress'])
            ->exists();

        if ($hasActiveFlow) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }
    }

    private function assertPending(OvertimeRequest $overtime): void
    {
        if ($overtime->status !== OvertimeRequest::STATUS_PENDING_APPROVAL) {
            throw ApiErrorException::translated(
                422,
                'hr.overtime_invalid_status_transition',
                'hr.overtime_invalid_status_transition',
            );
        }
    }

    /**
     * SoD: pembuat dokumen dan karyawan yang diajukan tidak boleh menyetujui/menolak.
     */
    private function assertNotSelfDecision(OvertimeRequest $overtime, User $approver): void
    {
        $beneficiaryUserId = $overtime->employee()->value('user_id');

        $isBeneficiary = $beneficiaryUserId !== null && $approver->id === $beneficiaryUserId;

        if ($approver->id === $overtime->created_by || $isBeneficiary) {
            throw ApiErrorException::translated(
                403,
                'hr.overtime_self_approval_forbidden',
                'hr.overtime_self_approval_forbidden',
            );
        }
    }
}
