<?php

namespace App\Http\Controllers;

use App\Actions\AssetMaintenances\ExportAssetMaintenancesAction;
use App\Actions\AssetMaintenances\IndexAssetMaintenancesAction;
use App\DTOs\AssetMaintenances\UpdateAssetMaintenanceData;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\AssetMaintenances\ExportAssetMaintenanceRequest;
use App\Http\Requests\AssetMaintenances\IndexAssetMaintenanceRequest;
use App\Http\Requests\AssetMaintenances\StoreAssetMaintenanceRequest;
use App\Http\Requests\AssetMaintenances\UpdateAssetMaintenanceRequest;
use App\Http\Resources\AssetMaintenances\AssetMaintenanceCollection;
use App\Http\Resources\AssetMaintenances\AssetMaintenanceResource;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class AssetMaintenanceController extends Controller
{
    use ResolvesCompanyScope;

    public function index(
        IndexAssetMaintenanceRequest $request,
        IndexAssetMaintenancesAction $action
    ): AssetMaintenanceCollection {
        $maintenances = $action->execute($request, $this->activeCompanyId($request));

        return new AssetMaintenanceCollection($maintenances);
    }

    public function store(StoreAssetMaintenanceRequest $request): JsonResponse
    {
        $data = $request->validated();

        if (! array_key_exists('cost', $data) || $data['cost'] === null) {
            $data['cost'] = 0;
        }

        $maintenance = AssetMaintenance::create([
            ...$data,
            'created_by' => Auth::id(),
        ]);

        return response()->json([
            'message' => __('asset_api.maintenance_created'),
            'data' => new AssetMaintenanceResource($maintenance->load(['asset', 'supplier', 'createdBy'])),
        ], 201);
    }

    public function show(AssetMaintenance $asset_maintenance): JsonResponse
    {
        return response()->json([
            'data' => new AssetMaintenanceResource($asset_maintenance->load(['asset', 'supplier', 'createdBy'])),
        ]);
    }

    public function update(UpdateAssetMaintenanceRequest $request, AssetMaintenance $asset_maintenance): JsonResponse
    {
        $dto = UpdateAssetMaintenanceData::fromArray($request->validated());

        $data = $dto->toArray();

        if (array_key_exists('cost', $data) && $data['cost'] === null) {
            $data['cost'] = 0;
        }

        $asset_maintenance->update($data);
        $asset_maintenance->refresh();

        return response()->json([
            'message' => __('asset_api.maintenance_updated'),
            'data' => new AssetMaintenanceResource($asset_maintenance->load(['asset', 'supplier', 'createdBy'])),
        ]);
    }

    public function destroy(AssetMaintenance $asset_maintenance): JsonResponse
    {
        $asset_maintenance->delete();

        return response()->json([
            'message' => __('asset_api.maintenance_deleted'),
        ]);
    }

    public function export(
        ExportAssetMaintenanceRequest $request,
        ExportAssetMaintenancesAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function payloadReferences(): array
    {
        return [
            'asset_id' => Asset::class,
            'supplier_id' => Supplier::class,
        ];
    }
}
