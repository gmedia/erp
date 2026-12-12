<?php

namespace App\Http\Requests\Wms\Concerns;

use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Warehouse;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Cakupan perusahaan/cabang bersama request WMS directed putaway (T5C1-PR2, #1310).
 *
 * Dipakai PutawayRecommendationRequest dan WarehousePutawayRuleRequest agar helper scope tidak
 * terduplikasi. Record route-bound milik perusahaan atau cabang lain dijawab 404 SEBELUM validasi.
 */
trait ScopesWmsRequests
{
    private function assertWarehouseAccessible(Warehouse $warehouse): void
    {
        if ($this->warehouseCompanyId($warehouse) !== $this->activeCompanyId()) {
            throw new NotFoundHttpException;
        }

        $allowedBranchId = $this->allowedBranchId();

        if ($allowedBranchId !== null && (int) $warehouse->branch_id !== $allowedBranchId) {
            throw new NotFoundHttpException;
        }
    }

    private function warehouseCompanyId(Warehouse $warehouse): ?int
    {
        if ($warehouse->company_id !== null) {
            return (int) $warehouse->company_id;
        }

        if ($warehouse->branch_id !== null) {
            $companyId = Branch::query()->whereKey($warehouse->branch_id)->value('company_id');

            if ($companyId !== null) {
                return (int) $companyId;
            }
        }

        // Gudang legacy tanpa company_id/cabang dianggap milik perusahaan default.
        return app(CompanyScopeResolver::class)->defaultCompanyId();
    }

    private function activeCompanyId(): int
    {
        $companyId = app(CompanyScopeResolver::class)->resolve($this);

        return $companyId ?? throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
    }

    private function allowedBranchId(): ?int
    {
        return app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $this->activeCompanyId(),
        );
    }
}
