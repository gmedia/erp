<?php

namespace App\Http\Requests\Manufacturing\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Helper bersama FormRequest inspeksi mutu (T6B-PR3, #1334).
 *
 * Semua FK payload divalidasi controller dengan kode 422 yang sama
 * (`qc.scope_mismatch`), sehingga id milik perusahaan/cabang lain tidak pernah
 * menjadi oracle keberadaan data. Route-bound record tetap 404 lewat middleware
 * `ResolvesCompanyScope` + `authorize()` FormRequest.
 */
trait ScopesQcPayload
{
    protected function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    protected function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId(),
        );
    }

    /**
     * Cabang record harus berada di perusahaan aktif dan (bila user terikat cabang) cabang user.
     * Record tanpa cabang dianggap lintas cabang dalam perusahaan dan tetap dapat diakses.
     */
    protected function assertBranchAccessible(?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $companyId = Branch::query()->whereKey($branchId)->value('company_id');

        if ($companyId !== null && (int) $companyId !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'qc.scope_mismatch', 'qc_api.scope_mismatch');
    }
}
