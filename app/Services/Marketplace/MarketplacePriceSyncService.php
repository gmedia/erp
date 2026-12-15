<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;

/**
 * Dorong harga jual produk terpetakan ke marketplace (T6C-MKT-PR2, #1461).
 *
 * Sumber harga adalah `products.selling_price` (harga katalog default produk ERP).
 */
class MarketplacePriceSyncService extends AbstractMarketplaceProductPushService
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
        return 'price';
    }

    protected function valueKey(): string
    {
        return 'price';
    }

    protected function failureMessage(): string
    {
        return 'Marketplace rejected price update.';
    }

    /**
     * @param  array<int, mixed>  $context
     */
    protected function valueFor(
        MarketplaceProductMapping $mapping,
        Product $product,
        array $context,
    ): int|float {
        return (float) $product->selling_price;
    }

    protected function pushToAdapter(
        MarketplaceAdapter $adapter,
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int|float $value,
    ): bool {
        return $adapter->pushPrice($connection, $mapping, (float) $value);
    }
}
