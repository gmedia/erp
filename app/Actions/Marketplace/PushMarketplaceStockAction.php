<?php

declare(strict_types=1);

namespace App\Actions\Marketplace;

use App\Models\MarketplaceConnection;
use App\Services\Marketplace\MarketplaceStockSyncService;

/**
 * Aksi dorong stok produk terpetakan ke marketplace (T6C-MKT-PR2, #1461).
 */
class PushMarketplaceStockAction
{
    public function __construct(private readonly MarketplaceStockSyncService $stock) {}

    /**
     * @return array{total: int, success: int, failed: int, results: list<array<string, mixed>>}
     */
    public function execute(MarketplaceConnection $connection, ?int $limit = null): array
    {
        return $this->stock->sync($connection, $limit);
    }
}
