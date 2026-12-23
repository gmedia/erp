<?php

namespace App\Http\Controllers;

use App\Actions\AssetStocktakes\SyncAssetStocktakeItemsAction;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\AssetStocktakes\UpdateAssetStocktakeItemRequest;
use App\Http\Resources\AssetStocktakes\AssetStocktakeItemResource;
use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\AssetStocktake;
use App\Models\AssetStocktakeItem;
use App\Models\Branch;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssetStocktakeItemController extends Controller
{
    use ResolvesCompanyScope;

    /**
     * Get items for a stocktake.
     * If no items exist, generate expected items from active assets.
     */
    public function getItems(Request $request, AssetStocktake $assetStocktake): JsonResponse
    {
        $items = $assetStocktake->items()->with(['asset'])->get();

        if ($items->isEmpty()) {
            // Aset atau lokasi perusahaan lain (data lama) akan ditolak saat hitungan disimpan, jadi tidak ditawarkan.
            $companyId = $this->activeCompanyId($request);
            $assets = Asset::where('branch_id', $assetStocktake->branch_id)
                ->where('status', 'active')
                ->with(['location' => fn ($location) => $location->scopes(['forCompany' => [$companyId]])]);
            CompanyQueryScope::apply($assets, $companyId);

            $items = $assets->get()->map(function ($asset) use ($assetStocktake) {
                $item = new AssetStocktakeItem([
                    'asset_stocktake_id' => $assetStocktake->id,
                    'asset_id' => $asset->id,
                    'expected_branch_id' => $asset->branch_id,
                    'expected_location_id' => $asset->location?->id,
                ]);
                $item->setRelation('asset', $asset);

                return $item;
            });
        }

        return AssetStocktakeItemResource::collection($items)->response();
    }

    /**
     * Sync/bulk update items for a stocktake.
     */
    public function syncItems(UpdateAssetStocktakeItemRequest $request, AssetStocktake $assetStocktake): JsonResponse
    {
        (new SyncAssetStocktakeItemsAction)->execute($assetStocktake, $request->validated());

        return response()->json([
            'message' => __('asset_api.stocktake_items_updated'),
        ]);
    }

    protected function payloadReferences(): array
    {
        return [
            'items.*.asset_id' => Asset::class,
            'items.*.expected_branch_id' => Branch::class,
            'items.*.expected_location_id' => AssetLocation::class,
            'items.*.found_branch_id' => Branch::class,
            'items.*.found_location_id' => AssetLocation::class,
        ];
    }
}
