<?php

namespace App\Http\Controllers;

use App\Actions\Assets\ExportAssetsAction;
use App\Actions\Assets\ImportAssetsAction;
use App\Actions\Assets\IndexAssetsAction;
use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\DTOs\Assets\UpdateAssetData;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\PersistsCustomFieldValues;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\Assets\ExportAssetRequest;
use App\Http\Requests\Assets\ImportAssetRequest;
use App\Http\Requests\Assets\IndexAssetRequest;
use App\Http\Requests\Assets\StoreAssetRequest;
use App\Http\Requests\Assets\UpdateAssetRequest;
use App\Http\Requests\Concerns\ValidatesCustomFields;
use App\Http\Resources\Assets\AssetCollection;
use App\Http\Resources\Assets\AssetResource;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\AssetMovement;
use App\Models\Employee;
use App\Models\Supplier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

class AssetController extends Controller
{
    use EnforcesBranchRecordScope;
    use PersistsCustomFieldValues;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function index(IndexAssetRequest $request, IndexAssetsAction $action): AssetCollection
    {
        $assets = $action->execute($request, true, $this->resolveBranchFromRequest($request), $this->activeCompanyId($request));

        return new AssetCollection($assets);
    }

    public function store(StoreAssetRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $this->ensureTargetBranchAllowed($validated['branch_id'] ?? null, $this->resolveBranchScope(null));
        $companyId = $this->stampActiveCompany($request, $validated);
        // Angka 0 dari pengguna (aset tidak disusutkan) tetap dipakai; hanya nilai kosong yang diisi dari kategori.
        $validated['useful_life_months'] ??= AssetCategory::query()->find($validated['asset_category_id'])?->useful_life_months_default;

        $asset = DB::transaction(function () use ($request, $validated, $customFields, $companyId): Asset {
            $asset = Asset::create($validated);

            AssetMovement::create([
                'asset_id' => $asset->id,
                'movement_type' => 'acquired',
                'moved_at' => $asset->purchase_date,
                'to_branch_id' => $asset->branch_id,
                'to_location_id' => $asset->asset_location_id,
                'to_department_id' => $asset->department_id,
                'to_employee_id' => $asset->employee_id,
                'notes' => 'Initial acquisition',
                'created_by' => $request->user()->id,
            ]);

            $this->persistCustomFields($request, $customFields, 'assets', $asset->id, $companyId);

            return $asset;
        });

        return response()->json([
            'message' => __('asset_api.created'),
            'data' => new AssetResource($asset),
        ], 201);
    }

    public function show(Asset $asset): AssetResource
    {
        $this->ensureRecordInAllowedBranch($asset->branch_id, $this->resolveBranchScope(null));

        return new AssetResource($asset->load([
            'category',
            'model',
            'branch',
            'location',
            'department',
            'employee',
            'supplier',
            'depreciationExpenseAccount',
            'accumulatedDepreciationAccount',
        ]));
    }

    public function update(UpdateAssetRequest $request, Asset $asset): JsonResponse
    {
        $allowedBranchId = $this->resolveBranchScope(null);
        $this->ensureRecordInAllowedBranch($asset->branch_id, $allowedBranchId);

        $validated = $request->validated();
        $this->ensureTargetBranchAllowed($validated['branch_id'] ?? null, $allowedBranchId);

        $customFields = ValidatesCustomFields::extractCustomFields($validated);
        $data = UpdateAssetData::fromArray($validated);
        $companyId = $this->activeCompanyId($request);

        DB::transaction(function () use ($request, $asset, $data, $customFields, $companyId): void {
            $asset->update($data->toArray());

            $asset->refresh();

            AssetMovement::updateOrCreate(
                [
                    'asset_id' => $asset->id,
                    'movement_type' => 'acquired',
                ],
                [
                    'moved_at' => $asset->purchase_date,
                    'to_branch_id' => $asset->branch_id,
                    'to_location_id' => $asset->asset_location_id,
                    'to_department_id' => $asset->department_id,
                    'to_employee_id' => $asset->employee_id,
                    'notes' => 'Initial acquisition (synced)',
                    'created_by' => $request->user()->id,
                ]
            );

            $this->persistCustomFields($request, $customFields, 'assets', $asset->id, $companyId);
        });

        return response()->json([
            'message' => __('asset_api.updated'),
            'data' => new AssetResource($asset),
        ]);
    }

    public function destroy(Asset $asset): JsonResponse
    {
        $this->ensureRecordInAllowedBranch($asset->branch_id, $this->resolveBranchScope(null));

        $asset->delete();

        return response()->json([
            'message' => __('asset_api.deleted'),
        ]);
    }

    public function profile(Asset $asset): JsonResponse
    {
        $asset->load([
            'category',
            'model',
            'branch',
            'location',
            'department',
            'employee',
            'supplier',
            'movements.asset',
            'movements.fromBranch',
            'movements.toBranch',
            'movements.fromLocation',
            'movements.toLocation',
            'movements.fromEmployee',
            'movements.toEmployee',
            'movements.createdBy',
            'maintenances.supplier',
            'maintenances.createdBy',
            'stocktakeItems.stocktake.branch',
            'stocktakeItems.checkedBy',
            'depreciationLines.run.fiscalYear',
        ]);

        return response()->json([
            'asset' => [
                'data' => new AssetResource($asset),
            ],
        ]);
    }

    public function export(ExportAssetRequest $request, ExportAssetsAction $action): JsonResponse
    {
        return $action->executeForBranch($request, $this->resolveBranchFromRequest($request), ['company_id' => $this->activeCompanyId($request)]);
    }

    public function import(
        ImportAssetRequest $request,
        ImportAssetsAction $action,
        ConsumeImportSpreadsheetAction $consume,
    ): JsonResponse {
        $companyId = $this->activeCompanyId($request);
        $summary = $consume->executeFromRequest(
            $request,
            fn (UploadedFile $file): array => $action->execute($file, $companyId),
        );

        return response()->json($summary);
    }

    protected function payloadReferences(): array
    {
        return [
            'asset_location_id' => AssetLocation::class,
            'employee_id' => Employee::class,
            'supplier_id' => Supplier::class,
        ];
    }
}
