<?php

namespace App\Services\SupportTickets;

use App\Models\Employee;
use App\Models\User;
use App\Support\Company\EmployeeCompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Company/branch membership checks for support ticket routing users (#2361).
 */
final class SupportTicketUserEligibility
{
    /** @var array<string, bool> */
    private array $cache = [];

    public function userExists(int $userId): bool
    {
        return User::query()->whereKey($userId)->exists();
    }

    public function isEligible(int $userId, int $companyId, ?int $branchId = null): bool
    {
        $key = sprintf('%d:%d:%s', $userId, $companyId, $branchId ?? 'null');

        if (! array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $this->resolveEligibility($userId, $companyId, $branchId);
        }

        return $this->cache[$key];
    }

    private function resolveEligibility(int $userId, int $companyId, ?int $branchId): bool
    {
        $employee = Employee::query()
            ->where('user_id', $userId)
            ->with('currentEmployment:id,employee_id,company_id,branch_id')
            ->first();

        if ($employee === null) {
            return false;
        }

        $inCompany = Employee::query()
            ->whereKey($employee->id)
            ->tap(fn (Builder $query) => EmployeeCompanyQueryScope::apply($query, $companyId))
            ->exists();

        if (! $inCompany) {
            return false;
        }

        if ($branchId === null) {
            return true;
        }

        $employmentBranchId = $employee->currentEmployment?->branch_id;

        return $employmentBranchId !== null && (int) $employmentBranchId === $branchId;
    }
}
