<?php

namespace App\Support\Company;

use App\Domain\Company\CompanyScopeResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;

/**
 * Perusahaan seorang user untuk query: penempatan aktif, lalu cabang penempatan itu, lalu perusahaan default
 * (selaras CompanyScopeResolver::userCompanyId).
 */
final class UserCompanyQueryScope
{
    /**
     * Subquery id user yang perusahaannya = $companyId.
     */
    public static function userIds(int $companyId): Builder
    {
        return DB::table('users')
            ->select('users.id')
            ->leftJoin('employees', 'employees.user_id', '=', 'users.id')
            ->leftJoin('employments', function (JoinClause $join): void {
                $join->on('employments.employee_id', '=', 'employees.id')
                    ->where('employments.is_current', true);
            })
            ->leftJoin('branches', 'branches.id', '=', 'employments.branch_id')
            ->whereRaw(
                'COALESCE(employments.company_id, branches.company_id, ?) = ?',
                [app(CompanyScopeResolver::class)->defaultCompanyId(), $companyId],
            );
    }
}
