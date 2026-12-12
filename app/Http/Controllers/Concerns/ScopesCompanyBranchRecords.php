<?php

namespace App\Http\Controllers\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan perusahaan aktif + cabang untuk record route-bound (404 seragam, anti-oracle).
 *
 * Diperiksa SEBELUM validasi/aksi agar id milik perusahaan/cabang lain tidak membocorkan
 * keberadaannya lewat galat 422. Dipakai bersama controller manufaktur dengan kontrak sama.
 */
trait ScopesCompanyBranchRecords
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;

    protected function ensureInScope(Request $request, Model $record): void
    {
        $branchId = $record->getAttribute('branch_id');
        $branchId = $branchId !== null ? (int) $branchId : null;

        $this->ensureRecordInAllowedBranch($branchId, $this->resolveBranchScope(null));

        $activeCompanyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($activeCompanyId === null) {
            return;
        }

        $recordCompanyId = $record->getAttribute('company_id');

        if ($recordCompanyId === null) {
            $branch = $record->getRelationValue('branch');
            $recordCompanyId = $branch instanceof Model ? $branch->getAttribute('company_id') : null;
        }

        if ($recordCompanyId === null || (int) $recordCompanyId !== $activeCompanyId) {
            throw new NotFoundHttpException;
        }

        $allowedBranchIds = app(BranchScopeResolver::class)->allowedBranchIds(Auth::user(), $activeCompanyId);

        if ($branchId === null || ! in_array($branchId, $allowedBranchIds, true)) {
            throw new NotFoundHttpException;
        }
    }

    protected function intOrNull(mixed $value): ?int
    {
        return is_scalar($value) && ! is_bool($value) && is_numeric($value) ? (int) $value : null;
    }
}
