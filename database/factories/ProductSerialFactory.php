<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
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
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'product_id' => Product::factory()->state(['tracking_mode' => Product::TRACKING_SERIAL]),
            // Gudang berbagi cabang yang sama dengan serial (branch_id dari baris ini).
            'warehouse_id' => fn (array $attributes) => Warehouse::factory()->create([
                'branch_id' => $attributes['branch_id'],
            ])->id,
            'product_lot_id' => null,
            'serial_number' => 'SN-' . strtoupper(fake()->unique()->bothify('??##########')),
            'status' => ProductSerial::STATUS_IN_STOCK,
            'goods_receipt_item_id' => null,
            'delivery_order_item_id' => null,
            'warranty_end_date' => fake()->optional()->dateTimeBetween('+1 month', '+3 years'),
            'notes' => null,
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
