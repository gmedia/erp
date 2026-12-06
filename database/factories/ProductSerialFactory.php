<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductSerial;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductSerial>
 */
class ProductSerialFactory extends Factory
{
    protected $model = ProductSerial::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'branch_id' => Branch::factory(),
            'company_id' => 1,
            'product_id' => Product::factory()->state(['tracking_mode' => Product::TRACKING_SERIAL]),
            'warehouse_id' => Warehouse::factory(),
            'product_lot_id' => null,
            'serial_number' => 'SN-' . strtoupper(fake()->unique()->bothify('??##########')),
            'status' => ProductSerial::STATUS_IN_STOCK,
            'goods_receipt_item_id' => null,
            'delivery_order_item_id' => null,
            'warranty_end_date' => fake()->optional()->dateTimeBetween('+1 month', '+3 years'),
            'notes' => fake()->optional()->sentence(),
        ];
    }

    public function reserved(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductSerial::STATUS_RESERVED,
        ]);
    }

    public function dispatched(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductSerial::STATUS_DISPATCHED,
        ]);
    }

    public function returned(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductSerial::STATUS_RETURNED,
        ]);
    }

    public function scrapped(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductSerial::STATUS_SCRAPPED,
        ]);
    }
}
