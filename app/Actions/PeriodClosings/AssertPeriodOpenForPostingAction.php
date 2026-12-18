<?php

namespace App\Actions\PeriodClosings;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\PeriodClosing;
use App\Support\Accounting\BookQueryScope;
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
    public function execute(int $fiscalYearId, string $entryDate, ?int $companyId = null, ?int $branchId = null, string $bookCode = 'STATUTORY'): void
    {
        $date = Carbon::parse($entryDate);

        if ($this->isLocked($fiscalYearId, $date, $companyId, $branchId, $bookCode)) {
            throw ValidationException::withMessages([
                'entry_date' => __('period_closings.posting_locked', ['date' => $date->toDateString()]),
            ]);
        }
    }

    /**
     * Apakah tanggal $date terkunci penutupan (monthly bulan itu, atau annual seluruh FY) untuk satu
     * perusahaan: penutupan Company A tidak mengunci posting Company B (T4D-PR3a, #1082).
     * Dipakai juga oleh seeder demo agar dokumen di periode tertutup dilewati, bukan gagal (#571).
     *
     * Posting ke buku leading (STATUTORY atau leading lain) juga terkunci bila buku extension
     * yang melapisinya sudah ditutup untuk periode itu, karena mutasi leading ikut mengubah
     * laporan extension. Sebaliknya, penutupan buku leading tidak mengunci penyesuaian langsung
     * ke buku extension selama periode extension itu sendiri masih terbuka.
     */
    public function isLocked(int $fiscalYearId, Carbon $date, ?int $companyId = null, ?int $branchId = null, string $bookCode = 'STATUTORY'): bool
    {
        $companyId ??= $this->companyIdFromBranch($branchId)
            ?? app(CompanyScopeResolver::class)->activeOrDefaultCompanyId();

        $bookCode = BookQueryScope::normalizeBookCode($bookCode);
        $lockedBookCodes = $this->lockedBookCodesFor($companyId, $bookCode);

        return PeriodClosing::query()
            ->when(
                $companyId !== null,
                fn ($query) => $query->where(function ($scope) use ($companyId): void {
                    $scope->where('company_id', $companyId)->orWhereNull('company_id');
                }),
            )
            ->whereIn('book_code', $lockedBookCodes)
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

    /**
     * Daftar book_code PeriodClosing yang mengunci posting ke $bookCode.
     *
     * @return list<string>
     */
    private function lockedBookCodesFor(?int $companyId, string $bookCode): array
    {
        $codes = [$bookCode];

        if ($companyId === null) {
            return $codes;
        }

        $book = AccountingBook::query()
            ->where('company_id', $companyId)
            ->where('code', $bookCode)
            ->first();

        $isLeading = $bookCode === AccountingBook::CODE_STATUTORY
            || ($book instanceof AccountingBook && $book->ledger_mode === AccountingBook::MODE_LEADING);

        if (! $isLeading) {
            return $codes;
        }

        $extensionCodes = AccountingBook::query()
            ->where('company_id', $companyId)
            ->where('ledger_mode', AccountingBook::MODE_EXTENSION)
            ->where('is_active', true)
            ->get(['code', 'base_book_code'])
            ->filter(function (AccountingBook $extension) use ($bookCode): bool {
                $rawBase = trim((string) ($extension->base_book_code ?? ''));
                $base = $rawBase === ''
                    ? AccountingBook::CODE_STATUTORY
                    : BookQueryScope::normalizeBookCode($rawBase);

                return $base === $bookCode;
            })
            ->map(fn (AccountingBook $extension): string => BookQueryScope::normalizeBookCode($extension->code))
            ->values()
            ->all();

        return array_values(array_unique([...$codes, ...$extensionCodes]));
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
