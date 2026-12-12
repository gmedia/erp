<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan perusahaan/cabang record QC (T6B-PR3, #1334). Dipakai controller
 * rencana dan catatan inspeksi mutu.
 *
 * - Record route-bound lintas perusahaan/cabang -> 404 (anti-IDOR).
 * - FK payload di luar cakupan -> 422 `qc.scope_mismatch` seragam, sehingga id
 *   yang tidak ada dan id milik tenant lain menghasilkan respons identik
 *   (tanpa existence oracle).
 */
trait ScopesQcRecords
{
    use ResolvesBranchScope;

    /**
     * Record route-bound wajib berada di perusahaan aktif dan cabang yang diizinkan; selain itu 404.
     */
    protected function ensureAccessible(Request $request, Model $record): void
    {
        if ((int) $record->getAttribute('company_id') !== $this->activeCompanyId($request)) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->resolveBranchScope(null);
        $branchId = $record->getAttribute('branch_id');

        if ($allowedBranchId !== null && $branchId !== null && (int) $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function assertBranchScope(int $companyId, ?int $branchId): void
    {
        if ($branchId === null) {
            return;
        }

        $branch = Branch::query()->whereKey($branchId)->first(['id', 'company_id']);

        if ($branch === null) {
            throw $this->scopeMismatch();
        }

        $branchCompanyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : app(CompanyScopeResolver::class)->defaultCompanyId();

        if ($branchCompanyId !== $companyId) {
            throw $this->scopeMismatch();
        }

        $allowedBranchId = $this->resolveBranchScope(null);

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw $this->scopeMismatch();
        }
    }

    protected function scopeMismatch(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'qc.scope_mismatch', 'qc_api.scope_mismatch');
    }

    protected function intOrNull(mixed $value): ?int
    {
        if (! is_scalar($value)) {
            return null;
        }

        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id < 1 ? null : (int) $id;
    }
}
