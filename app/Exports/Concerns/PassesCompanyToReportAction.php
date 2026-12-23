<?php

namespace App\Exports\Concerns;

/**
 * Meneruskan perusahaan aktif ke Action laporan saat ekspor.
 *
 * Controller mengirim perusahaan aktif lewat `$scopeFilters` (`company_id`). Request yang dipakai ekspor dibuat
 * manual tanpa user dan header, jadi perusahaan tidak boleh di-resolve dari request itu: hasilnya selalu
 * perusahaan default, bukan perusahaan aktif.
 *
 * @property array<string, mixed> $filters
 */
trait PassesCompanyToReportAction
{
    protected function runAction(object $action, object $request): mixed
    {
        return $action->execute($request, $this->scopedCompanyId());
    }

    /**
     * Null = tanpa batasan (command/job lama), selaras CompanyQueryScope.
     */
    protected function scopedCompanyId(): ?int
    {
        $companyId = $this->filters['company_id'] ?? null;

        return is_numeric($companyId) ? (int) $companyId : null;
    }
}
