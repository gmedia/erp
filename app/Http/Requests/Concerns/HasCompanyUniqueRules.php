<?php

namespace App\Http\Requests\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;

/**
 * Aturan unik untuk data master milik satu perusahaan (#1947).
 *
 * @mixin Request
 */
trait HasCompanyUniqueRules
{
    /**
     * Nilai hanya perlu unik di dalam perusahaan aktif. Baris lama tanpa `company_id` dihitung milik perusahaan default.
     *
     * @param  mixed  $ignore  record route yang sedang diubah
     */
    protected function uniqueWithinCompany(string $table, string $column, mixed $ignore = null): Unique
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return Rule::unique($table, $column)
            ->where(fn (Builder $query) => CompanyQueryScope::applyColumn($query, "{$table}.company_id", $companyId))
            ->ignore($ignore);
    }
}
