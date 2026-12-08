<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<WebhookEndpoint>
 */
class WebhookEndpointFactory extends Factory
{
    protected $model = WebhookEndpoint::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'branch_id' => null,
            'name' => 'Integrasi ' . $this->faker->company(),
            'url' => 'https://hooks.example.com/erp/' . $this->faker->unique()->numerify('########'),
            'events' => [WebhookEvents::SALES_ORDER_CONFIRMED, WebhookEvents::WEBHOOK_PING],
            'signing_secret' => WebhookEndpoint::generateSecret(),
            'previous_secret' => null,
            'previous_secret_expires_at' => null,
            'is_active' => true,
            'consecutive_failures' => 0,
            'disabled_at' => null,
            'disabled_reason' => null,
            'last_delivered_at' => null,
            'created_by' => null,
        ];
    }
}
