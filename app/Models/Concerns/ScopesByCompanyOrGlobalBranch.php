<?php

namespace App\Models\Concerns;

use App\Models\Branch;
use Illuminate\Database\Eloquent\Builder;

/**
 * Scope baris master data yang boleh dipakai sebuah perusahaan: baris milik perusahaan itu, atau
 * baris global (`company_id` null) tanpa cabang / dengan cabang milik perusahaan tersebut. Baris
 * global yang terikat cabang perusahaan lain tidak pernah cocok (anti-IDOR lintas tenant).
 */
trait ScopesByCompanyOrGlobalBranch
{
    /**
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeVisibleToCompany(Builder $query, int $companyId): Builder
    {
        return $query->where(fn (Builder $scope) => $scope
            ->where('company_id', $companyId)
            ->orWhere(fn (Builder $global) => $global
                ->whereNull('company_id')
                ->where(fn (Builder $branch) => $branch
                    ->whereNull('branch_id')
                    ->orWhereIn('branch_id', Branch::query()->select('id')->where('company_id', $companyId)))));
    }
}
