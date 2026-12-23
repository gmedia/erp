<?php

namespace App\Http\Controllers;

use App\Actions\InventoryStocktakes\SyncInventoryStocktakeItemsAction;
use App\Http\Controllers\Concerns\HandlesNestedItemsResponse;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Requests\InventoryStocktakes\UpdateInventoryStocktakeItemsRequest;
use App\Models\InventoryStocktake;
use App\Models\Product;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Http\JsonResponse;

class InventoryStocktakeItemController extends Controller
{
    use HandlesNestedItemsResponse;
    use ResolvesCompanyScope;

    public function getItems(InventoryStocktake $inventoryStocktake): JsonResponse
    {
        return $this->nestedItemsResponse(
            $inventoryStocktake,
            ['items.product', 'items.unit', 'items.countedBy'],
            $this->mapStocktakeItem(...),
        );
    }

    public function syncItems(
        UpdateInventoryStocktakeItemsRequest $request,
        InventoryStocktake $inventoryStocktake,
        SyncInventoryStocktakeItemsAction $action,
    ): JsonResponse {
        $validated = $request->validated();
        StaleRecordGuard::assertNotStale($inventoryStocktake, $validated);

        $action->execute($inventoryStocktake, $validated['items']);

        // Hitungan baris menaikkan versi induk agar klien lain yang masih memegang versi lama
        // mendapat 409 stale_record, bukan menimpa hitungan secara diam-diam (T5C2-PR2, #1369).
        $inventoryStocktake->touch();

        $response = $this->nestedItemsResponse(
            $inventoryStocktake,
            ['items.product', 'items.unit', 'items.countedBy'],
            $this->mapStocktakeItem(...),
        );

        $payload = $response->getData(true);
        $payload['updated_at'] = $inventoryStocktake->updated_at?->toIso8601String();

        return response()->json($payload);
    }

    protected function payloadReferences(): array
    {
        return [
            'items.*.product_id' => Product::class,
        ];
    }

    private function mapStocktakeItem(mixed $item): array
    {
        return [
            'id' => $item->id,
            'product' => [
                'id' => $item->product_id,
                'name' => $item->product->name,
            ],
            'unit' => [
                'id' => $item->unit_id,
                'name' => $item->unit->name,
            ],
            'system_quantity' => (string) $item->system_quantity,
            'counted_quantity' => $item->counted_quantity === null ? null : (string) $item->counted_quantity,
            'variance' => $item->variance === null ? null : (string) $item->variance,
            'result' => $item->result,
            'notes' => $item->notes,
            'counted_by' => $item->countedBy ? [
                'id' => $item->countedBy->id,
                'name' => $item->countedBy->name,
            ] : null,
            'counted_at' => $item->counted_at?->toIso8601String(),
        ];
    }
}
