<?php

namespace App\Domain\ApprovalDelegations;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\ApprovalDelegation;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan akses delegasi persetujuan: scope perusahaan aktif + kepemilikan (anti-impersonasi approver).
 *
 * - User biasa hanya mengelola delegasi miliknya (delegator = dirinya) dan hanya melihat delegasi
 *   di mana ia delegator atau delegate.
 * - Hanya `view_all_companies` / `approval_delegation.manage_all` yang boleh mengatur delegasi orang lain,
 *   tetap di dalam perusahaan aktif.
 */
class ApprovalDelegationAccess
{
    public const MANAGE_ALL_PERMISSION = 'approval_delegation.manage_all';

    public function __construct(private readonly CompanyScopeResolver $companies) {}

    public function canManageAll(?User $user): bool
    {
        $employee = $user?->employee;

        if ($employee === null) {
            return false;
        }

        return $employee->hasPermission(self::MANAGE_ALL_PERMISSION)
            || $employee->hasPermission('view_all_companies');
    }

    public function activeCompanyId(Request $request): ?int
    {
        return $this->companies->resolve($request);
    }

    /**
     * Subquery id user yang perusahaannya = $companyId (selaras CompanyScopeResolver::userCompanyId).
     */
    public function userIdsInCompany(int $companyId): Builder
    {
        $defaultCompanyId = $this->companies->defaultCompanyId();

        return DB::table('users')
            ->select('users.id')
            ->leftJoin('employees', 'employees.user_id', '=', 'users.id')
            ->leftJoin('employments', function ($join): void {
                $join->on('employments.employee_id', '=', 'employees.id')
                    ->where('employments.is_current', true);
            })
            ->leftJoin('branches', 'branches.id', '=', 'employments.branch_id')
            ->whereRaw('COALESCE(employments.company_id, branches.company_id, ?) = ?', [$defaultCompanyId, $companyId]);
    }

    public function companyIdForUser(int $userId): ?int
    {
        $user = User::query()->with('employee.currentEmployment.branch')->find($userId);

        return $this->companies->userCompanyId($user) ?? $this->companies->defaultCompanyId();
    }

    /**
     * Filter server-side untuk daftar/ekspor (menimpa input request).
     *
     * @return array<string, int>
     */
    public function scopeFilters(Request $request): array
    {
        $user = $request->user();
        $filters = [];
        $companyId = $this->activeCompanyId($request);

        if ($companyId !== null) {
            $filters['scope_company_id'] = $companyId;
        }

        if (! $this->canManageAll($user)) {
            $filters['scope_participant_user_id'] = (int) $user?->getKey();
        }

        return $filters;
    }

    /**
     * 404 seragam bila delegasi di luar perusahaan aktif atau bukan milik/peserta user.
     */
    public function assertAccessible(Request $request, ApprovalDelegation $delegation, bool $forMutation): void
    {
        $user = $request->user();
        $companyId = $this->activeCompanyId($request);

        // Tanpa perusahaan sama sekali (instalasi lama) kedua sisi null -> dianggap satu lingkup.
        $inCompany = $this->companyIdForUser((int) $delegation->delegator_user_id) === $companyId;

        $userId = (int) $user?->getKey();
        $isOwner = (int) $delegation->delegator_user_id === $userId;
        $isParticipant = $isOwner || (int) $delegation->delegate_user_id === $userId;

        $allowed = $this->canManageAll($user) || ($forMutation ? $isOwner : $isParticipant);

        if (! $inCompany || ! $allowed) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Delegasi hanya berlaku bila delegator & delegate satu perusahaan (dan sama dengan perusahaan dokumen bila diketahui).
     */
    public function isEffective(ApprovalDelegation $delegation, ?int $approvableCompanyId): bool
    {
        $delegatorCompany = $this->companyIdForUser((int) $delegation->delegator_user_id);
        $delegateCompany = $this->companyIdForUser((int) $delegation->delegate_user_id);

        if ($delegatorCompany !== $delegateCompany) {
            return false;
        }

        return $approvableCompanyId === null || $approvableCompanyId === $delegatorCompany;
    }
}
