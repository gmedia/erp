<?php

namespace App\Policies;

use App\Models\ApprovalDelegation;
use App\Models\Employee;
use App\Models\User;
use App\Models\VehicleLoan;
use Illuminate\Database\Eloquent\Builder;

/**
 * Pusat aturan akses record vehicle loan (#866).
 *
 * - view: requester, approver/delegasi pada step persetujuan loan tersebut,
 *   pengguna `view_all_branches`, atau peninjau cabang yang sama
 *   (`vehicle_loan.security|report|master`) pada cabang loan.
 * - update/delete: hanya requester. Pembatasan status (draft/rejected) tetap
 *   dijaga di controller/Action.
 */
class VehicleLoanPolicy
{
    /**
     * Izin peninjau yang boleh melihat loan dari cabang yang sama.
     *
     * @var list<string>
     */
    private const BRANCH_REVIEWER_PERMISSIONS = [
        'vehicle_loan.security',
        'vehicle_loan.report',
        'vehicle_loan.master',
    ];

    public function view(User $user, VehicleLoan $loan): bool
    {
        if ($loan->requester_id === $user->id) {
            return true;
        }

        $employee = $user->employee;

        if ($employee === null) {
            return false;
        }

        if ($employee->hasPermission('view_all_branches')) {
            return true;
        }

        if ($this->isRelevantApprover($user, $loan)) {
            return true;
        }

        return $this->isSameBranchReviewer($employee, $loan);
    }

    public function update(User $user, VehicleLoan $loan): bool
    {
        return $loan->requester_id === $user->id;
    }

    public function delete(User $user, VehicleLoan $loan): bool
    {
        return $loan->requester_id === $user->id;
    }

    /**
     * Approver langsung atau delegasi aktif pada step persetujuan loan ini.
     * Selaras dengan ResolveApprovalStepActorAction (tanpa batasan step pending,
     * agar approver yang sudah memutuskan tetap bisa melihat riwayatnya).
     */
    public function isRelevantApprover(User $user, VehicleLoan $loan): bool
    {
        $delegatorIds = ApprovalDelegation::query()
            ->activeForDelegate($user->id)
            ->coveringApprovable(VehicleLoan::class)
            ->pluck('delegator_user_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return $loan->approvalRequests()
            ->whereHas('steps.flowStep', fn (Builder $flowStep) => $flowStep
                ->where('approver_type', 'user')
                ->where(fn (Builder $approver) => $approver
                    ->where('approver_user_id', $user->id)
                    ->orWhereIn('approver_user_id', $delegatorIds)))
            ->exists();
    }

    /**
     * Peninjau yang memiliki izin cabang dan cabangnya sama dengan cabang loan.
     */
    private function isSameBranchReviewer(Employee $employee, VehicleLoan $loan): bool
    {
        $branchId = $employee->currentEmployment?->branch_id;

        if ($branchId === null || $loan->branch_id !== $branchId) {
            return false;
        }

        foreach (self::BRANCH_REVIEWER_PERMISSIONS as $permission) {
            if ($employee->hasPermission($permission)) {
                return true;
            }
        }

        return false;
    }
}
