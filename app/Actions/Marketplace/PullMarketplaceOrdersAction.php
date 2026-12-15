<?php

declare(strict_types=1);

namespace App\Actions\Marketplace;

use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\MarketplaceSyncLog;
use App\Services\Marketplace\Concerns\ResolvesMarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use App\Services\Marketplace\MarketplaceOrderSyncService;
use App\Services\Marketplace\MarketplaceSyncLogger;
use Illuminate\Support\Str;
use Throwable;

/**
 * Tarik pesanan dari marketplace lewat adapter lalu ingest idempoten lewat
 * MarketplaceOrderSyncService (T6C-MKT-PR2, #1461).
 *
 * `fetchOrders` dipanggil sebelum ingest; kegagalan fetch dicatat sebagai log `failed`
 * dan tidak membuat SalesOrder/pemetaan apa pun. Koneksi nonaktif/provider tak dikenal
 * gagal sebelum log dibuat.
 */
class PullMarketplaceOrdersAction
{
    use ResolvesMarketplaceAdapter;

    public function __construct(
        private readonly MarketplaceOrderSyncService $orders,
        private readonly MarketplaceSyncLogger $logger,
        private readonly ?MarketplaceAdapterManager $adapters = null,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     * @return array{fetched: int, imported: int, mappings: list<MarketplaceOrderMapping>}
     */
    public function execute(MarketplaceConnection $connection, array $options = []): array
    {
        $adapter = $this->resolveAdapter($connection, $this->adapters);

        try {
            $orders = $adapter->fetchOrders($connection, $options);
        } catch (Throwable $exception) {
            $this->logger->log(
                $connection,
                MarketplaceSyncLog::DIRECTION_INBOUND,
                'order',
                null,
                MarketplaceSyncLog::STATUS_FAILED,
                Str::limit('Failed to fetch marketplace orders: ' . $exception->getMessage(), 1000, ''),
                [
                    'source' => MarketplaceOrderSyncService::SOURCE_PULL,
                    'options' => $options,
                ],
            );

            throw MarketplaceSyncException::fetchFailed($connection, $exception->getMessage());
        }

        $mappings = $this->orders->ingestMany(
            $connection,
            $orders,
            MarketplaceOrderSyncService::SOURCE_PULL,
        );

        return [
            'fetched' => count($orders),
            'imported' => count($mappings),
            'mappings' => $mappings,
        ];
    }
}
