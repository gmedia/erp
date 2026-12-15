<?php

namespace Tests\Support;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use Illuminate\Http\Request;

/**
 * Adapter marketplace palsu untuk menguji resolusi MarketplaceAdapterManager
 * tanpa implementasi penyedia konkret (PR2).
 */
class MarketplaceAdapterTestFake implements MarketplaceAdapter
{
    public function verifyWebhook(Request $request, MarketplaceConnection $connection): bool
    {
        return true;
    }

    public function parseOrderWebhook(array $payload): array
    {
        return [];
    }

    public function pushStock(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int $stock,
    ): bool {
        return true;
    }

    public function pushPrice(
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        float $price,
    ): bool {
        return true;
    }

    public function fetchOrders(MarketplaceConnection $connection, array $options = []): array
    {
        return [];
    }

    public function testConnection(MarketplaceConnection $connection): bool
    {
        return true;
    }
}
