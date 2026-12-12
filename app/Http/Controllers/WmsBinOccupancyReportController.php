<?php

namespace App\Http\Controllers;

use App\Actions\Reports\IndexWmsBinOccupancyReportAction;
use App\Domain\Company\CompanyScopeResolver;
use App\Exceptions\ApiErrorException;
use App\Http\Requests\Reports\WmsBinOccupancyReportRequest;
use App\Support\Access\BranchScopeResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

/**
 * Laporan okupansi & utilisasi bin per gudang/zona (T5C1-PR7, #1320).
 *
 * Query dibatasi perusahaan aktif dan cabang gudang yang boleh diakses user; data lintas
 * perusahaan/cabang tidak pernah ikut terhitung.
 */
class WmsBinOccupancyReportController extends Controller
{
    public function index(
        WmsBinOccupancyReportRequest $request,
        IndexWmsBinOccupancyReportAction $action,
    ): JsonResponse {
        $companyId = app(CompanyScopeResolver::class)->resolve($request);

        if ($companyId === null) {
            throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
        }

        $branchId = app(BranchScopeResolver::class)->resolve(
            Auth::user(),
            null,
            companyId: $companyId,
        );

        return response()->json($action->execute($request->validated(), $companyId, $branchId));
    }
}
