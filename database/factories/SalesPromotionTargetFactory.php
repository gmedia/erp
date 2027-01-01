<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\SalesPromotion;
use App\Models\SalesPromotionTarget;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SalesPromotionTarget>
 */
class SalesPromotionTargetFactory extends Factory
{
    protected $model = SalesPromotionTarget::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'sales_promotion_id' => SalesPromotion::factory(),
            'target_type' => SalesPromotionTarget::TYPE_PRODUCT,
            'target_id' => Product::factory(),
        ];
    }
}
