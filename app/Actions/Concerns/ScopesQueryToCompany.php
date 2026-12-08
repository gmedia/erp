<?php

namespace App\Actions\Concerns;

use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;

/**
 * Membatasi query daftar ke perusahaan aktif (T4D-PR3b, #1121). `$companyId` null = tanpa batasan,
 * sehingga caller lama (mis. command/job) tetap berperilaku identik.
 */
trait ScopesQueryToCompany
{
    protected function scopeToCompany(Builder $query, ?int $companyId): void
    {
        CompanyQueryScope::apply($query, $companyId);
    }
}
