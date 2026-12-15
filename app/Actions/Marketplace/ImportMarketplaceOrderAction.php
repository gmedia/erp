<?php

declare(strict_types=1);

namespace App\Actions\Marketplace;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Services\Marketplace\MarketplaceOrderSyncService;

/**
 * Aksi impor satu pesanan marketplace kanonis (T6C-MKT-PR2, #1461).
 */
class ImportMarketplaceOrderAction
{
    public function __construct(private readonly MarketplaceOrderSyncService $orders) {}

    /**
     * @param  array<string, mixed>  $order
     */
    public function execute(
        MarketplaceConnection $connection,
        array $order,
        string $source = MarketplaceOrderSyncService::SOURCE_MANUAL,
    ): MarketplaceOrderMapping {
        return $this->orders->ingest($connection, $order, $source);
    }
}
