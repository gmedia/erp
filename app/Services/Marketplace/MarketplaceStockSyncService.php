<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\Branch;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;

/**
 * Dorong stok produk terpetakan ke marketplace (T6C-MKT-PR2, #1461).
 *
 * Stok dihitung dari baris `stock_movements` terbaru per (produk, gudang) — `balance_after`
 * sesuai urutan ledger (moved_at, id) — lalu dijumlahkan pada gudang dalam cakupan cabang
 * koneksi (atau seluruh cabang perusahaan koneksi bila koneksi tidak terikat cabang).
 * Nilai pecahan dibulatkan ke bawah menjadi bilangan bulat dan tidak pernah negatif.
 */
class MarketplaceStockSyncService extends AbstractMarketplaceProductPushService
{
    /**
     * @return array{total: int, success: int, failed: int, results: list<array<string, mixed>>}
     */
    public function push(MarketplaceConnection $connection, ?int $limit = null): array
    {
        return $this->sync($connection, $limit);
    }

    protected function entityType(): string
    {
        return 'stock';
    }

    protected function valueKey(): string
    {
        return 'stock';
    }

    protected function failureMessage(): string
    {
        return 'Marketplace rejected stock update.';
    }

    /**
     * @param  list<MarketplaceProductMapping>  $mappings
     * @return array<int, mixed>
     */
    protected function prepareContext(MarketplaceConnection $connection, array $mappings): array
    {
        $productIds = [];

        foreach ($mappings as $mapping) {
            $productIds[] = (int) $mapping->product_id;
        }

        $productIds = array_values(array_unique($productIds));

        return $this->stockQuantities($productIds, $connection);
    }

    /**
     * @param  array<int, mixed>  $context
     */
    protected function valueFor(
        MarketplaceProductMapping $mapping,
        Product $product,
        array $context,
    ): int|float {
        return isset($context[$product->id]) ? (int) $context[$product->id] : 0;
    }

    protected function pushToAdapter(
        MarketplaceAdapter $adapter,
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int|float $value,
    ): bool {
        return $adapter->pushStock($connection, $mapping, (int) $value);
    }

    /**
     * @param  list<int>  $productIds
     * @return array<int, int>
     */
    private function stockQuantities(array $productIds, MarketplaceConnection $connection): array
    {
        if ($productIds === []) {
            return [];
        }

        $latestIds = StockMovement::query()
            ->from('stock_movements as sm_latest')
            ->select('sm_latest.id')
            ->whereIn('sm_latest.product_id', $productIds)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('stock_movements as sm_newer')
                    ->whereColumn('sm_newer.product_id', 'sm_latest.product_id')
                    ->whereColumn('sm_newer.warehouse_id', 'sm_latest.warehouse_id')
                    ->where(function ($inner): void {
                        $inner->whereColumn('sm_newer.moved_at', '>', 'sm_latest.moved_at')
                            ->orWhere(function ($tie): void {
                                $tie->whereColumn('sm_newer.moved_at', '=', 'sm_latest.moved_at')
                                    ->whereColumn('sm_newer.id', '>', 'sm_latest.id');
                            });
                    });
            });

        $warehouseQuery = Warehouse::query()->select('id');

        if ($connection->branch_id !== null) {
            $warehouseQuery->where('branch_id', $connection->branch_id);
        } elseif ($connection->company_id !== null) {
            $warehouseQuery->whereIn(
                'branch_id',
                Branch::query()->select('id')->where('company_id', $connection->company_id),
            );
        }

        $rows = StockMovement::query()
            ->whereIn('stock_movements.id', $latestIds)
            ->whereIn('stock_movements.warehouse_id', $warehouseQuery)
            ->groupBy('stock_movements.product_id')
            ->selectRaw('stock_movements.product_id as product_id, SUM(stock_movements.balance_after) as quantity')
            ->pluck('quantity', 'product_id');

        $result = [];

        foreach ($rows as $productId => $quantity) {
            $result[(int) $productId] = max(0, (int) floor((float) $quantity));
        }

        return $result;
    }
}
