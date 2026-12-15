<?php

namespace App\Http\Controllers\Marketplace;

use App\Actions\Marketplace\PullMarketplaceOrdersAction;
use App\Actions\Marketplace\PushMarketplacePriceAction;
use App\Actions\Marketplace\PushMarketplaceStockAction;
use App\Exceptions\ApiErrorException;
use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Http\Controllers\Concerns\EnforcesBranchRecordScope;
use App\Http\Controllers\Concerns\ResolvesBranchScope;
use App\Http\Controllers\Concerns\ResolvesCompanyScope;
use App\Http\Controllers\Controller;
use App\Models\MarketplaceConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pemicu sinkronisasi manual marketplace (T6C-MKT-PR3, #1462).
 *
 * Endpoint memanggil aksi PR2 (`PushMarketplaceStockAction`, `PushMarketplacePriceAction`,
 * `PullMarketplaceOrdersAction`) yang sudah mencatat log sinkronisasi per item/pesanan.
 */
class MarketplaceSyncController extends Controller
{
    use EnforcesBranchRecordScope;
    use ResolvesBranchScope;
    use ResolvesCompanyScope;

    public function syncStock(
        Request $request,
        MarketplaceConnection $connection,
        PushMarketplaceStockAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $limit = $this->validatedLimit($request);

        return $this->run(fn (): array => $action->execute($connection, $limit));
    }

    public function syncPrices(
        Request $request,
        MarketplaceConnection $connection,
        PushMarketplacePriceAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $limit = $this->validatedLimit($request);

        return $this->run(fn (): array => $action->execute($connection, $limit));
    }

    public function syncOrders(
        Request $request,
        MarketplaceConnection $connection,
        PullMarketplaceOrdersAction $action,
    ): JsonResponse {
        $this->ensureRecordInAllowedBranch($connection->branch_id, $this->resolveBranchScope(null));
        $validated = $request->validate([
            'options' => ['sometimes', 'nullable', 'array'],
        ]);
        $options = is_array($validated['options'] ?? null) ? $validated['options'] : [];

        return $this->run(function () use ($connection, $action, $options): array {
            $result = $action->execute($connection, $options);
            $mappings = [];

            foreach ($result['mappings'] as $mapping) {
                $mappings[] = [
                    'id' => $mapping->id,
                    'ulid' => $mapping->ulid,
                    'external_order_id' => $mapping->external_order_id,
                    'external_status' => $mapping->external_status,
                    'sales_order_id' => $mapping->sales_order_id,
                    'synced_at' => $mapping->synced_at?->toIso8601String(),
                ];
            }

            return [
                'fetched' => $result['fetched'],
                'imported' => $result['imported'],
                'mappings' => $mappings,
            ];
        });
    }

    /**
     * @param  callable(): array<string, mixed>  $callback
     */
    private function run(callable $callback): JsonResponse
    {
        try {
            $summary = $callback();
        } catch (MarketplaceSyncException $exception) {
            throw ApiErrorException::translated(422, 'marketplace.sync_failed', 'marketplace.sync_failed', [
                'reason' => $exception->getMessage(),
            ]);
        }

        return response()->json(['data' => $summary]);
    }

    private function validatedLimit(Request $request): ?int
    {
        $validated = $request->validate([
            'limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:500'],
        ]);
        $limit = $validated['limit'] ?? null;

        if (is_int($limit)) {
            return $limit;
        }

        return is_string($limit) && ctype_digit($limit) ? (int) $limit : null;
    }
}
