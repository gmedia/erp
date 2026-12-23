<?php

namespace App\Http\Controllers;

use App\Actions\AssetDepreciationRuns\CalculateDepreciationAction;
use App\Actions\AssetDepreciationRuns\IndexAssetDepreciationLinesAction;
use App\Actions\AssetDepreciationRuns\IndexAssetDepreciationRunsAction;
use App\Actions\AssetDepreciationRuns\PostDepreciationToJournalAction;
use App\Actions\AssetDepreciationRuns\VoidDepreciationRunAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\AssetDepreciationRuns\CalculateDepreciationRequest;
use App\Http\Requests\AssetDepreciationRuns\IndexAssetDepreciationRunRequest;
use App\Http\Resources\AssetDepreciationRuns\AssetDepreciationLineCollection;
use App\Http\Resources\AssetDepreciationRuns\AssetDepreciationRunCollection;
use App\Http\Resources\AssetDepreciationRuns\AssetDepreciationRunResource;
use App\Models\AssetDepreciationRun;
use Illuminate\Http\JsonResponse;

class AssetDepreciationRunController extends Controller
{
    use ResolvesCompanyScope;

    public function apiIndex(
        IndexAssetDepreciationRunRequest $request,
        IndexAssetDepreciationRunsAction $action,
    ): JsonResponse {
        $runs = $action->execute($request, $this->activeCompanyId($request));

        return (new AssetDepreciationRunCollection($runs))->response();
    }

    public function calculate(CalculateDepreciationRequest $request, CalculateDepreciationAction $action): JsonResponse
    {
        $validated = $request->validated();
        $this->stampActiveCompany($request, $validated);
        $run = $action->execute($validated);

        return response()->json([
            'message' => __('asset_api.depreciation_calculated'),
            'run' => new AssetDepreciationRunResource($run),
        ]);
    }

    public function lines(
        AssetDepreciationRun $assetDepreciationRun,
        IndexAssetDepreciationLinesAction $action,
    ): JsonResponse {
        $lines = $action->execute($assetDepreciationRun);

        return (new AssetDepreciationLineCollection($lines))->response();
    }

    public function postToJournal(
        AssetDepreciationRun $assetDepreciationRun,
        PostDepreciationToJournalAction $action,
    ): JsonResponse {
        $action->execute($assetDepreciationRun);

        return response()->json([
            'message' => __('asset_api.depreciation_posted'),
            'run' => new AssetDepreciationRunResource($assetDepreciationRun->fresh()),
        ]);
    }

    public function void(
        AssetDepreciationRun $assetDepreciationRun,
        VoidDepreciationRunAction $action,
    ): JsonResponse {
        $run = $action->execute($assetDepreciationRun);

        return response()->json([
            'message' => __('asset_depreciation_runs.voided'),
            'run' => new AssetDepreciationRunResource($run),
        ]);
    }
}
