<?php

namespace Database\Factories;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceOrderMapping;
use App\Models\SalesOrder;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<MarketplaceOrderMapping>
 */
class MarketplaceOrderMappingFactory extends Factory
{
    protected $model = MarketplaceOrderMapping::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'marketplace_connection_id' => MarketplaceConnection::factory(),
            'sales_order_id' => null,
            'external_order_id' => fake()->unique()->numerify('MP-ORD-########'),
            'external_status' => 'paid',
            'metadata' => ['source' => 'webhook'],
            'synced_at' => Carbon::now(),
        ];
    }

    public function forConnection(MarketplaceConnection $connection): static
    {
        return $this->state(fn (): array => ['marketplace_connection_id' => $connection->getKey()]);
    }

    public function forSalesOrder(SalesOrder $salesOrder): static
    {
        return $this->state(fn (): array => ['sales_order_id' => $salesOrder->getKey()]);
    }

    public function unsynced(): static
    {
        return $this->state(fn (): array => ['synced_at' => null]);
    }
}
