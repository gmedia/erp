<?php

namespace App\Actions\Currency\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\FiscalYear;

/**
 * Konteks bersama preview & create revaluasi: perusahaan dari cabang dan tahun fiskal dari tanggal.
 */
trait ResolvesFxRevaluationCompany
{
    protected function companyIdForRevaluation(?int $branchId): ?int
    {
        // Revaluasi global memakai perusahaan aktif request (bukan semua perusahaan) agar tidak lintas tenant (#1181).
        if ($branchId === null) {
            return app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();
        }

        return Branch::query()->whereKey($branchId)->value('company_id')
            ?? app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();
    }

    protected function fiscalYearIdForDate(string $date): ?int
    {
        return FiscalYear::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->value('id');
    }
}
