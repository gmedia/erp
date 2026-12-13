<?php

namespace App\Http\Requests\Recruitment\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Unique;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Aturan scope bersama untuk request recruitment (T6D-PR1, #1391).
 *
 * - Record route-bound milik perusahaan lain -> 404 seragam, dicek di authorize() sebelum validasi.
 * - FK payload cabang harus milik perusahaan aktif. Id yang tidak ada dan milik perusahaan lain
 *   menghasilkan 422 yang sama (anti existence-oracle). Cabang legacy `company_id = null` = perusahaan default.
 * - Departemen dan jabatan adalah master referensi tanpa `company_id` (bukan record tenant), sehingga
 *   cukup dicek keberadaannya.
 */
trait ValidatesRecruitmentScope
{
    protected function activeRecruitmentCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    /**
     * Cabang payload harus milik perusahaan aktif. Cabang tidak ada / milik perusahaan lain -> 422 seragam.
     */
    protected function branchInActiveCompanyRule(): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail): void {
            if ($value === null || $value === '') {
                return;
            }

            $branch = Branch::query()->whereKey((int) $value)->first(['id', 'company_id']);

            if ($branch === null) {
                $fail(__('validation.exists', ['attribute' => $attribute]));

                return;
            }

            $companyId = $branch->company_id ?? app(CompanyScopeResolver::class)->defaultCompanyId();

            if ($companyId === null || (int) $companyId !== $this->activeRecruitmentCompanyId()) {
                $fail(__('validation.exists', ['attribute' => $attribute]));
            }
        };
    }

    /**
     * Unik kode lowongan per perusahaan aktif.
     */
    protected function uniqueVacancyCodeRule(?int $ignoreId): Unique
    {
        return Rule::unique('job_vacancies', 'code')
            ->where(fn ($query) => $query->where('company_id', $this->activeRecruitmentCompanyId()))
            ->ignore($ignoreId);
    }

    /**
     * Route-bound record milik perusahaan lain -> 404 (bukan 403).
     */
    protected function assertRecruitmentRecordAccessible(object $record): void
    {
        $recordCompanyId = $record->company_id ?? null;

        if ($recordCompanyId !== null && (int) $recordCompanyId !== $this->activeRecruitmentCompanyId()) {
            throw new NotFoundHttpException;
        }
    }

    /**
     * Pengguna yang dibatasi cabang tidak boleh menulis ke cabang lain: 404 seragam.
     */
    protected function assertBranchWithinUserScope(?int $branchId): void
    {
        $allowed = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeRecruitmentCompanyId(),
        );

        if ($allowed !== null && $branchId !== null && $branchId !== $allowed) {
            throw new NotFoundHttpException;
        }
    }
}
