<?php

namespace Database\Factories;

use App\Models\MarketplaceConnection;
use App\Models\MarketplaceProductMapping;
use App\Models\Product;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketplaceProductMapping>
 */
class MarketplaceProductMappingFactory extends Factory
{
    protected $model = MarketplaceProductMapping::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'marketplace_connection_id' => MarketplaceConnection::factory(),
            'product_id' => Product::factory(),
            'external_product_id' => fake()->unique()->numerify('MP-########'),
            'external_sku' => strtoupper(fake()->bothify('SKU-####-??')),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    public function forConnection(MarketplaceConnection $connection): static
    {
        return $this->state(fn (): array => ['marketplace_connection_id' => $connection->getKey()]);
    }
}
