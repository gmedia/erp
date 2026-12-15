<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\MarketplaceSyncLog;
use App\Models\Product;
use App\Services\Marketplace\Concerns\ResolvesMarketplaceAdapter;
use App\Services\Marketplace\Contracts\MarketplaceAdapter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Basis dorong stok/harga untuk pemetaan produk marketplace (T6C-MKT-PR2, #1461).
 *
 * - Batch dibatasi `marketplace.sync_batch_size` (maksimum keras 500) dan hanya pemetaan aktif.
 * - Adapter di-resolve SEBELUM query/tulis apa pun; koneksi nonaktif/provider tak dikenal gagal
 *   dengan pesan jelas tanpa efek samping.
 * - Kegagalan per item dicatat sebagai log `failed` dan tidak menghentikan item lain.
 */
abstract class AbstractMarketplaceProductPushService
{
    use ResolvesMarketplaceAdapter;

    public const MAX_BATCH_SIZE = 500;

    public function __construct(
        protected readonly MarketplaceSyncLogger $logger,
        protected readonly ?MarketplaceAdapterManager $adapters = null,
    ) {}

    /**
     * @return array{total: int, success: int, failed: int, results: list<array<string, mixed>>}
     */
    public function sync(MarketplaceConnection $connection, ?int $limit = null): array
    {
        $adapter = $this->resolveAdapter($connection, $this->adapters);
        $mappings = $this->batchMappings($connection, $limit);

        if ($mappings === []) {
            return ['total' => 0, 'success' => 0, 'failed' => 0, 'results' => []];
        }

        $context = $this->prepareContext($connection, $mappings);
        $results = [];
        $success = 0;
        $failed = 0;

        foreach ($mappings as $mapping) {
            $product = $mapping->product;
            $baseResult = [
                'mapping_id' => $mapping->id,
                'product_id' => $mapping->product_id,
                'external_product_id' => $mapping->external_product_id,
                'external_sku' => $mapping->external_sku,
            ];

            $value = $this->valueFor($mapping, $product, $context);
            $error = null;

            try {
                $pushed = $this->pushToAdapter($adapter, $connection, $mapping, $value);
            } catch (Throwable $exception) {
                $pushed = false;
                $error = $exception->getMessage();
            }

            $payload = [...$baseResult, $this->valueKey() => $value];

            if ($pushed) {
                $success++;
                $this->logger->log(
                    $connection,
                    MarketplaceSyncLog::DIRECTION_OUTBOUND,
                    $this->entityType(),
                    $mapping->id,
                    MarketplaceSyncLog::STATUS_SUCCESS,
                    null,
                    $payload,
                );
                $results[] = [...$baseResult, 'status' => MarketplaceSyncLog::STATUS_SUCCESS, 'value' => $value];

                continue;
            }

            $failed++;
            $message = $error !== null && $error !== ''
                ? Str::limit($error, 500, '')
                : $this->failureMessage();

            $this->logger->log(
                $connection,
                MarketplaceSyncLog::DIRECTION_OUTBOUND,
                $this->entityType(),
                $mapping->id,
                MarketplaceSyncLog::STATUS_FAILED,
                $message,
                $payload,
            );
            $results[] = [...$baseResult, 'status' => MarketplaceSyncLog::STATUS_FAILED, 'message' => $message];
        }

        if ($success > 0) {
            $connection->forceFill(['last_synced_at' => now()])->save();
        }

        return [
            'total' => count($mappings),
            'success' => $success,
            'failed' => $failed,
            'results' => $results,
        ];
    }

    abstract protected function entityType(): string;

    abstract protected function valueKey(): string;

    abstract protected function failureMessage(): string;

    /**
     * @param  list<MarketplaceProductMapping>  $mappings
     * @return array<int, mixed>
     */
    protected function prepareContext(MarketplaceConnection $connection, array $mappings): array
    {
        return [];
    }

    /**
     * @param  array<int, mixed>  $context
     */
    abstract protected function valueFor(
        MarketplaceProductMapping $mapping,
        Product $product,
        array $context,
    ): int|float;

    abstract protected function pushToAdapter(
        MarketplaceAdapter $adapter,
        MarketplaceConnection $connection,
        MarketplaceProductMapping $mapping,
        int|float $value,
    ): bool;

    /**
     * @return list<MarketplaceProductMapping>
     */
    private function batchMappings(MarketplaceConnection $connection, ?int $limit): array
    {
        $configured = (int) config('marketplace.sync_batch_size', 50);
        $size = max(1, min($limit ?? $configured, self::MAX_BATCH_SIZE));

        return MarketplaceProductMapping::query()
            ->where('marketplace_connection_id', $connection->getKey())
            ->where('is_active', true)
            ->with('product')
            ->orderBy('id')
            ->limit($size)
            ->get()
            ->all();
    }
}
