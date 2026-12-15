<?php

declare(strict_types=1);

namespace App\Services\Marketplace\Concerns;

use App\Exceptions\Marketplace\MarketplaceSyncException;
use App\Models\MarketplaceConnection;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use App\Services\Marketplace\MarketplaceAdapterManager;
use InvalidArgumentException;
use LogicException;

/**
 * Resolusi adapter marketplace dengan validasi koneksi aktif lebih dulu.
 *
 * Semua pemanggil me-resolve adapter SEBELUM menulis data sehingga koneksi nonaktif
 * atau provider tanpa adapter gagal dengan pesan jelas tanpa efek samping parsial.
 */
trait ResolvesMarketplaceAdapter
{
    protected function resolveAdapter(
        MarketplaceConnection $connection,
        ?MarketplaceAdapterManager $manager = null,
    ): MarketplaceAdapter {
        $this->assertConnectionActive($connection);

        $manager ??= app(MarketplaceAdapterManager::class);

        try {
            return $manager->forConnection($connection);
        } catch (InvalidArgumentException|LogicException $exception) {
            throw MarketplaceSyncException::unsupportedProvider((string) $connection->provider, $exception);
        }
    }

    protected function assertConnectionActive(MarketplaceConnection $connection): void
    {
        if (! $connection->is_active) {
            throw MarketplaceSyncException::connectionInactive($connection);
        }
    }
}
