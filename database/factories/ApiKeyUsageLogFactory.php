<?php

namespace Database\Factories;

use App\Models\ApiKey;
use App\Models\ApiKeyUsageLog;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ApiKeyUsageLog>
 */
class ApiKeyUsageLogFactory extends Factory
{
    protected $model = ApiKeyUsageLog::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $apiKey = ApiKey::factory()->create();

        return [
            'api_key_id' => $apiKey->id,
            'company_id' => $apiKey->company_id,
            'method' => 'GET',
            'path' => '/api/external/v1/products',
            'status_code' => 200,
            'ip_address' => '203.0.113.10',
            'user_agent' => 'integration-client/1.0',
            'duration_ms' => 12,
            'created_at' => now(),
        ];
    }
}
