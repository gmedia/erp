<?php

namespace App\Actions\Currency\Concerns;

use App\Models\Branch;
use App\Models\FiscalYear;

/**
 * Konteks bersama preview & create revaluasi: perusahaan dari cabang dan tahun fiskal dari tanggal.
 */
trait ResolvesFxRevaluationCompany
{
    protected function companyIdForRevaluation(?int $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        return Branch::query()->whereKey($branchId)->value('company_id');
    }

    protected function fiscalYearIdForDate(string $date): ?int
    {
        return FiscalYear::query()
            ->where('start_date', '<=', $date)
            ->where('end_date', '>=', $date)
            ->value('id');
    }
}
