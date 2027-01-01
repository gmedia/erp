<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\PurchaseRfq;
use App\Models\PurchaseRfqItem;
use App\Models\Unit;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PurchaseRfqItem>
 */
class PurchaseRfqItemFactory extends Factory
{
    protected $model = PurchaseRfqItem::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'purchase_rfq_id' => PurchaseRfq::factory(),
            'product_id' => Product::factory(),
            'unit_id' => Unit::factory(),
            'description' => fake()->sentence(3),
            'quantity' => '1.0000',
            'target_unit_price' => null,
            'notes' => null,
        ];
    }
}
