<?php

namespace App\Actions\PeriodClosings;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\Branch;
use App\Models\PeriodClosing;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Guard bersama penguncian periode (#423).
 *
 * Jurnal bertanggal di periode yang berstatus closed ditolak 422. Monthly mengunci
 * bulannya; annual mengunci seluruh tahun fiskal (fiscal_year_id), bukan tahun kalender.
 * Status reopened/draft tidak mengunci.
 */
class AssertPeriodOpenForPostingAction
{
    /**
     * @param  int|null  $companyId  Perusahaan pemilik jurnal; null = diturunkan dari $branchId, lalu perusahaan aktif request (X-Company-Id), lalu default.
     * @param  int|null  $branchId  Dipakai hanya untuk menurunkan $companyId bila null.
     */
    public function execute(int $fiscalYearId, string $entryDate, ?int $companyId = null, ?int $branchId = null): void
    {
        $date = Carbon::parse($entryDate);

        if ($this->isLocked($fiscalYearId, $date, $companyId, $branchId)) {
            throw ValidationException::withMessages([
                'entry_date' => __('period_closings.posting_locked', ['date' => $date->toDateString()]),
            ]);
        }
    }

    /**
     * Apakah tanggal $date terkunci penutupan (monthly bulan itu, atau annual seluruh FY) untuk satu
     * perusahaan: penutupan Company A tidak mengunci posting Company B (T4D-PR3a, #1082).
     * Dipakai juga oleh seeder demo agar dokumen di periode tertutup dilewati, bukan gagal (#571).
     */
    public function isLocked(int $fiscalYearId, Carbon $date, ?int $companyId = null, ?int $branchId = null): bool
    {
        $companyId ??= $this->companyIdFromBranch($branchId)
            ?? app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        return PeriodClosing::query()
            ->when(
                $companyId !== null,
                fn ($query) => $query->where(function ($scope) use ($companyId): void {
                    $scope->where('company_id', $companyId)->orWhereNull('company_id');
                }),
            )
            ->where('fiscal_year_id', $fiscalYearId)
            ->where('status', 'closed')
            ->where(function ($query) use ($date): void {
                $query->where(function ($monthly) use ($date): void {
                    $monthly->where('closing_type', 'monthly')
                        ->where('period_year', $date->year)
                        ->where('period_month', $date->month);
                })->orWhere('closing_type', 'annual');
            })
            ->exists();
    }

    private function companyIdFromBranch(?int $branchId): ?int
    {
        if ($branchId === null) {
            return null;
        }

        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        return $companyId !== null ? (int) $companyId : null;
    }
}
