<?php

namespace Database\Factories;

use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<WebhookDelivery>
 */
class WebhookDeliveryFactory extends Factory
{
    protected $model = WebhookDelivery::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'webhook_endpoint_id' => WebhookEndpoint::factory(),
            'company_id' => fn (array $attributes): int => WebhookEndpoint::query()->whereKey($attributes['webhook_endpoint_id'])->value('company_id'),
            'event' => WebhookEvents::SALES_ORDER_CONFIRMED,
            'idempotency_key' => 'sales_order.confirmed:' . strtolower((string) Str::ulid()),
            'payload' => ['event' => WebhookEvents::SALES_ORDER_CONFIRMED, 'data' => ['order_number' => 'SO-2026-0001']],
            'status' => WebhookDelivery::STATUS_PENDING,
            'attempts' => 0,
        ];
    }
}
