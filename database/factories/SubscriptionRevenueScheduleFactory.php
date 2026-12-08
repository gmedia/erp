<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionRevenueSchedule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SubscriptionRevenueSchedule>
 */
class SubscriptionRevenueScheduleFactory extends Factory
{
    protected $model = SubscriptionRevenueSchedule::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'subscription_billing_record_id' => SubscriptionBillingRecord::factory(),
            'customer_subscription_id' => fn (array $attributes): int => (int) SubscriptionBillingRecord::query()
                ->whereKey($attributes['subscription_billing_record_id'])
                ->value('customer_subscription_id'),
            'company_id' => fn (array $attributes): ?int => isset($attributes['branch_id'])
                ? Branch::query()->whereKey($attributes['branch_id'])->value('company_id')
                : null,
            'recognition_month' => now()->startOfMonth()->toDateString(),
            'amount' => '1000000.00',
            'exchange_rate' => '1.000000',
            'status' => SubscriptionRevenueSchedule::STATUS_PENDING,
        ];
    }
}
