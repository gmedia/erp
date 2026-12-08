<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\Company;
use App\Support\ApiKeys\ApiKeyScopes;
use App\Support\ApiKeys\FieldAllowlistFilter;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Plaintext tidak disimpan; tes yang butuh kunci memakai {@see ApiKey::generateCredentials()}
 * lalu `state()` dengan prefix/hash-nya.
 *
 * @extends Factory<ApiKey>
 */
class ApiKeyFactory extends Factory
{
    protected $model = ApiKey::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $credentials = ApiKey::generateCredentials();
        $scopes = [
            ApiKeyScopes::PRODUCTS_READ,
            ApiKeyScopes::SALES_ORDERS_READ,
            ApiKeyScopes::CUSTOMER_INVOICES_READ,
            ApiKeyScopes::STOCK_READ,
        ];

        return [
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'branch_id' => null,
            'name' => 'Integrasi ' . $this->faker->company(),
            'key_prefix' => $credentials['key_prefix'],
            'key_hash' => $credentials['key_hash'],
            'last4' => $credentials['last4'],
            'scopes' => $scopes,
            'allowed_fields' => FieldAllowlistFilter::normalizeForScopes($scopes, []),
            'allowed_ips' => null,
            'rate_limit_per_minute' => 60,
            'expires_at' => null,
            'revoked_at' => null,
            'last_used_at' => null,
            'created_by' => null,
        ];
    }

    /**
     * Key dengan plaintext yang diketahui pemanggil.
     *
     * @return array{0: ApiKey, 1: string}
     */
    public function createWithPlain(array $attributes = []): array
    {
        $credentials = ApiKey::generateCredentials();

        $apiKey = $this->create([
            ...$attributes,
            'key_prefix' => $credentials['key_prefix'],
            'key_hash' => $credentials['key_hash'],
            'last4' => $credentials['last4'],
        ]);

        return [$apiKey, $credentials['plain']];
    }
}
