<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionRedemption;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesPromotionRedemption>
 */
class SalesPromotionRedemptionFactory extends Factory
{
    protected $model = SalesPromotionRedemption::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'sales_promotion_id' => SalesPromotion::factory(),
            'sales_promotion_coupon_id' => null,
            'customer_id' => null,
            'reference_type' => 'manual',
            'reference_code' => null,
            'reference_id' => null,
            'discount_amount' => '1000.0000',
            'redeemed_at' => now(),
            'redeemed_by' => null,
        ];
    }
}
