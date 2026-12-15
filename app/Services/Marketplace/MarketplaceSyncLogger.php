<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceSyncLog;

/**
 * Pencatat jejak sinkronisasi marketplace (T6C-MKT-PR2, #1461) ke `marketplace_sync_logs`.
 */
class MarketplaceSyncLogger
{
    /**
     * @param  array<string, mixed>|null  $payload
     */
    public function log(
        MarketplaceConnection $connection,
        string $direction,
        string $entityType,
        ?int $entityId,
        string $status,
        ?string $message = null,
        ?array $payload = null,
    ): MarketplaceSyncLog {
        return MarketplaceSyncLog::query()->create([
            'marketplace_connection_id' => $connection->getKey(),
            'direction' => $direction,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'status' => $status,
            'message' => $message,
            'payload' => $payload,
            'created_at' => now(),
        ]);
    }
}
