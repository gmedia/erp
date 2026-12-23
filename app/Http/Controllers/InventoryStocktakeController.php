<?php

namespace App\Http\Controllers;

use App\Actions\InventoryStocktakes\CreateStocktakeAdjustmentDraftAction;
use App\Actions\InventoryStocktakes\ExportInventoryStocktakesAction;
use App\Actions\InventoryStocktakes\IndexInventoryStocktakesAction;
use App\Actions\InventoryStocktakes\SyncInventoryStocktakeItemsAction;
use App\DTOs\InventoryStocktakes\UpdateInventoryStocktakeData;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Concerns\StoresItemsInTransaction;
use App\Http\Requests\InventoryStocktakes\ExportInventoryStocktakeRequest;
use App\Http\Requests\InventoryStocktakes\IndexInventoryStocktakeRequest;
use App\Http\Requests\InventoryStocktakes\StoreInventoryStocktakeRequest;
use App\Http\Requests\InventoryStocktakes\UpdateInventoryStocktakeRequest;
use App\Http\Resources\InventoryStocktakes\InventoryStocktakeCollection;
use App\Http\Resources\InventoryStocktakes\InventoryStocktakeResource;
use App\Models\InventoryStocktake;
use App\Models\Product;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;

class InventoryStocktakeController extends Controller
{
    use ResolvesCompanyScope;
    use StoresItemsInTransaction;

    public function index(IndexInventoryStocktakeRequest $request, IndexInventoryStocktakesAction $action): JsonResponse
    {
        $stocktakes = $action->execute($request, $this->activeCompanyId($request));

        return (new InventoryStocktakeCollection($stocktakes))->response();
    }

    public function store(
        StoreInventoryStocktakeRequest $request,
        SyncInventoryStocktakeItemsAction $syncItems,
        CreateStocktakeAdjustmentDraftAction $createDraft,
    ): JsonResponse {
        $data = $request->validated();
        $items = $data['items'] ?? null;
        unset($data['items']);

        $data['created_by'] = Auth::id();

        $isCreatedCompleted = ($data['status'] ?? null) === 'completed';

        if ($isCreatedCompleted) {
            $data['completed_by'] = Auth::id();
            $data['completed_at'] = now()->toIso8601String();
        }

        // Issue #436 butir 6: stocktake yang langsung completed juga membuat draft penyesuaian.
        $stocktake = $this->storeWithSyncedItems(
            attributes: $data,
            items: $items,
            creator: static fn (array $attributes): InventoryStocktake => InventoryStocktake::create($attributes),
            assignDocumentNumber: function (InventoryStocktake $stocktake): void {
                $this->assignSequentialDocumentNumber($stocktake, 'stocktake_number', 'SO');
            },
            syncItems: function (InventoryStocktake $stocktake, array $items) use ($syncItems): void {
                $syncItems->execute($stocktake, $items);
            },
            afterCommit: $isCreatedCompleted
                ? static function (InventoryStocktake $stocktake) use ($createDraft): void {
                    $createDraft->execute($stocktake->refresh());
                }
            : null,
        );

        $stocktake->load([
            'warehouse',
            'productCategory',
            'createdBy',
            'completedBy',
            'items.product',
            'items.unit',
            'items.countedBy',
        ]);

        return (new InventoryStocktakeResource($stocktake))
            ->response()
            ->setStatusCode(201);
    }

    public function show(InventoryStocktake $inventoryStocktake): JsonResponse
    {
        $inventoryStocktake->load([
            'warehouse',
            'productCategory',
            'createdBy',
            'completedBy',
            'items.product',
            'items.unit',
            'items.countedBy',
            'stockAdjustments',
        ]);

        return (new InventoryStocktakeResource($inventoryStocktake))->response();
    }

    public function update(
        UpdateInventoryStocktakeRequest $request,
        InventoryStocktake $inventoryStocktake,
        SyncInventoryStocktakeItemsAction $syncItems,
        CreateStocktakeAdjustmentDraftAction $createDraft,
    ): JsonResponse {
        $validated = $request->validated();
        StaleRecordGuard::assertNotStale($inventoryStocktake, $validated);
        unset($validated[StaleRecordGuard::FIELD]);

        $items = $validated['items'] ?? null;
        unset($validated['items']);

        $targetStatus = $validated['status'] ?? null;

        // Issue #1959: status ikut diperiksa karena stocktake yang dibuka ulang sebelum perbaikan
        // ini masih menyimpan completed_at lama.
        $isCompleting = $targetStatus === 'completed'
            && ($inventoryStocktake->status !== 'completed' || $inventoryStocktake->completed_at === null);

        if ($isCompleting) {
            $validated['completed_by'] = Auth::id();
            $validated['completed_at'] = now()->toIso8601String();
        } elseif (in_array($targetStatus, ['draft', 'in_progress'], true)) {
            $validated['completed_by'] = null;
            $validated['completed_at'] = null;
        }

        $this->updateWithSyncedItems(
            model: $inventoryStocktake,
            attributes: $validated,
            items: $items,
            payloadResolver: static function (array $attributes): array {
                return UpdateInventoryStocktakeData::fromArray($attributes)->toArray();
            },
            syncItems: function (InventoryStocktake $inventoryStocktake, array $items) use ($syncItems): void {
                $syncItems->execute($inventoryStocktake, $items);
            },
            afterCommit: $isCompleting
                ? static function (InventoryStocktake $inventoryStocktake) use ($createDraft): void {
                    $createDraft->execute($inventoryStocktake->refresh());
                }
            : null,
        );

        $inventoryStocktake->load([
            'warehouse',
            'productCategory',
            'items.product',
            'items.unit',
            'items.countedBy',
            'stockAdjustments',
        ]);

        return (new InventoryStocktakeResource($inventoryStocktake))->response();
    }

    public function destroy(InventoryStocktake $inventoryStocktake): JsonResponse
    {
        $inventoryStocktake->update(['status' => 'cancelled']);

        return response()->json(null, 204);
    }

    public function export(
        ExportInventoryStocktakeRequest $request,
        ExportInventoryStocktakesAction $action
    ): JsonResponse {
        return $action->execute($request, ['company_id' => $this->activeCompanyId($request)]);
    }

    protected function payloadReferences(): array
    {
        return [
            'items.*.product_id' => Product::class,
        ];
    }
}
