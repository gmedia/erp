<?php

namespace App\Http\Requests\FieldSales\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Models\FieldSalesVisit;
use App\Support\Access\BranchScopeResolver;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cek cakupan cabang Field Sales Visit sebelum validasi payload (anti-oracle 422/403).
 * Cakupan perusahaan sudah ditegakkan middleware controller `ResolvesCompanyScope`.
 */
trait AssertsFieldSalesVisitScope
{
    protected function assertRouteVisitInScope(): void
    {
        $visit = $this->route('visit');

        if (! $visit instanceof FieldSalesVisit) {
            return;
        }

        $user = $this->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($this, $user);
        $allowedBranchId = app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId);

        if ($allowedBranchId !== null && (int) $visit->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    protected function assertPayloadBranchInScope(mixed $rawBranchId): void
    {
        $branchId = null;

        if (is_int($rawBranchId) && $rawBranchId > 0) {
            $branchId = $rawBranchId;
        } elseif (is_string($rawBranchId) && preg_match('/\A[1-9]\d{0,17}\z/', $rawBranchId) === 1) {
            $branchId = (int) $rawBranchId;
        }

        if ($branchId === null) {
            return;
        }

        $user = $this->user();
        $companyId = app(CompanyScopeResolver::class)->resolve($this, $user);
        $allowedBranchId = app(BranchScopeResolver::class)->resolve($user, null, companyId: $companyId);

        if ($allowedBranchId !== null && $branchId !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }
}
