<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\SalesPromotion;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesPromotion>
 */
class SalesPromotionFactory extends Factory
{
    protected $model = SalesPromotion::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'code' => 'PROMO-' . strtoupper($this->faker->unique()->bothify('??####')),
            'name' => $this->faker->sentence(3),
            'description' => $this->faker->optional()->sentence(),
            'discount_type' => SalesPromotion::DISCOUNT_TYPE_PERCENT,
            'discount_value' => '10.0000',
            'max_discount_amount' => null,
            'min_subtotal' => '0.0000',
            'applies_to' => SalesPromotion::APPLIES_TO_ALL,
            'starts_at' => null,
            'ends_at' => null,
            'max_total_uses' => null,
            'max_uses_per_customer' => null,
            'used_count' => 0,
            'is_stackable' => false,
            'priority' => 0,
            'is_active' => true,
            'requires_coupon' => false,
            'created_by' => null,
            'updated_by' => null,
        ];
    }
}
