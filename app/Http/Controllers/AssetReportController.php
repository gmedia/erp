<?php

namespace App\Http\Controllers;

use App\Actions\Assets\ExportAssetsAction;
use App\Actions\Assets\IndexAssetsAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Assets\ExportAssetRequest;
use App\Http\Requests\Assets\IndexAssetRequest;
use App\Http\Resources\Assets\AssetCollection;
use Illuminate\Http\JsonResponse;

class AssetReportController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    /**
     * Display the Asset Register report.
     */
    public function register(IndexAssetRequest $request, IndexAssetsAction $action): AssetCollection
    {
        $companyId = $this->activeCompanyId($request);
        $branchId = $this->resolveBranchFromRequest($request);
        $assets = $action->execute($request, enforceBranch: true, forcedBranchId: $branchId, companyId: $companyId);

        return new AssetCollection(
            $assets,
            $action->summarize($request, enforceBranch: true, forcedBranchId: $branchId, companyId: $companyId),
        );
    }

    /**
     * Export the Asset Register report to Excel.
     */
    public function exportRegister(ExportAssetRequest $request, ExportAssetsAction $action): JsonResponse
    {
        return $action->executeForBranch(
            $request,
            $this->resolveBranchFromRequest($request),
            ['company_id' => $this->activeCompanyId($request)],
        );
    }
}
