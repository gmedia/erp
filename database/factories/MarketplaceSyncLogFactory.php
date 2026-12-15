<?php

namespace Database\Factories;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceSyncLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketplaceSyncLog>
 */
class MarketplaceSyncLogFactory extends Factory
{
    protected $model = MarketplaceSyncLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'marketplace_connection_id' => MarketplaceConnection::factory(),
            'direction' => MarketplaceSyncLog::DIRECTION_INBOUND,
            'entity_type' => 'order',
            'entity_id' => null,
            'status' => MarketplaceSyncLog::STATUS_SUCCESS,
            'message' => null,
            'payload' => ['event' => 'order.created'],
        ];
    }

    public function inbound(): static
    {
        return $this->state(fn (): array => ['direction' => MarketplaceSyncLog::DIRECTION_INBOUND]);
    }

    public function outbound(): static
    {
        return $this->state(fn (): array => ['direction' => MarketplaceSyncLog::DIRECTION_OUTBOUND]);
    }

    public function pending(): static
    {
        return $this->state(fn (): array => ['status' => MarketplaceSyncLog::STATUS_PENDING]);
    }

    public function failed(): static
    {
        return $this->state(fn (): array => [
            'status' => MarketplaceSyncLog::STATUS_FAILED,
            'message' => 'Marketplace menolak permintaan sinkronisasi.',
        ]);
    }

    public function forConnection(MarketplaceConnection $connection): static
    {
        return $this->state(fn (): array => ['marketplace_connection_id' => $connection->getKey()]);
    }
}
