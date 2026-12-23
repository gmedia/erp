<?php

namespace App\Http\Controllers;

use App\Actions\AssetDashboard\GetAssetDashboardDataAction;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssetDashboardController extends Controller
{
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function getData(Request $request, GetAssetDashboardDataAction $action): JsonResponse
    {
        $branchId = $this->resolveBranchFromRequest($request);

        $data = $action->execute($branchId, $this->activeCompanyId($request));

        return response()->json($data);
    }
}
