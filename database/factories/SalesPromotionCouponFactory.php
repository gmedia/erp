<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionCoupon;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesPromotionCoupon>
 */
class SalesPromotionCouponFactory extends Factory
{
    protected $model = SalesPromotionCoupon::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'sales_promotion_id' => SalesPromotion::factory(),
            'code' => 'KUPON-' . strtoupper($this->faker->unique()->bothify('??####')),
            'max_uses' => null,
            'used_count' => 0,
            'expires_at' => null,
            'is_active' => true,
        ];
    }
}
