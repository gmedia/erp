<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\MarketplaceConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MarketplaceConnection>
 */
class MarketplaceConnectionFactory extends Factory
{
    protected $model = MarketplaceConnection::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'branch_id' => null,
            'provider' => MarketplaceConnection::PROVIDER_SHOPEE,
            'name' => 'Toko ' . fake()->company() . ' ' . fake()->unique()->numerify('##'),
            'credentials' => [
                'api_key' => 'key-' . fake()->sha256(),
                'api_secret' => 'secret-' . fake()->sha256(),
            ],
            'webhook_secret' => 'whsec_' . fake()->sha256(),
            'config' => [
                'sync_stock' => true,
                'sync_price' => true,
            ],
            'is_active' => true,
            'last_synced_at' => null,
        ];
    }

    public function shopee(): static
    {
        return $this->state(fn (): array => ['provider' => MarketplaceConnection::PROVIDER_SHOPEE]);
    }

    public function tokopedia(): static
    {
        return $this->state(fn (): array => ['provider' => MarketplaceConnection::PROVIDER_TOKOPEDIA]);
    }

    public function inactive(): static
    {
        return $this->state(fn (): array => ['is_active' => false]);
    }

    /**
     * Koneksi terikat satu cabang nyata.
     */
    public function forBranch(Branch $branch): static
    {
        return $this->state(fn (): array => [
            'branch_id' => $branch->getKey(),
            'company_id' => $branch->company_id,
        ]);
    }
}
