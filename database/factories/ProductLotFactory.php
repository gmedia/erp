<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductLot>
 */
class ProductLotFactory extends Factory
{
    protected $model = ProductLot::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $manufactureDate = fake()->dateTimeBetween('-6 months', '-1 month');

        return [
            'branch_id' => Branch::factory(),
            'company_id' => fn (): ?int => Company::query()->orderBy('id')->value('id'),
            'product_id' => Product::factory()->state(['tracking_mode' => Product::TRACKING_LOT]),
            // Gudang dan lot berbagi cabang yang sama (branch_id dari baris ini).
            'warehouse_id' => fn (array $attributes) => Warehouse::factory()->create([
                'branch_id' => $attributes['branch_id'],
            ])->id,
            'lot_number' => 'LOT-' . strtoupper(fake()->bothify('??####')),
            'manufacture_date' => $manufactureDate,
            'expiry_date' => fake()->dateTimeBetween('+1 month', '+2 years'),
            'qty_on_hand' => fake()->randomFloat(2, 1, 500),
            'qty_reserved' => 0,
            'unit_cost' => fake()->randomFloat(2, 1, 100000),
            'status' => ProductLot::STATUS_ACTIVE,
            'notes' => null,
        ];
    }

    public function quarantine(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductLot::STATUS_QUARANTINE,
        ]);
    }

    public function expired(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductLot::STATUS_EXPIRED,
            'expiry_date' => fake()->dateTimeBetween('-1 year', '-1 day'),
        ]);
    }

    public function depleted(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => ProductLot::STATUS_DEPLETED,
            'qty_on_hand' => 0,
            'qty_reserved' => 0,
        ]);
    }
}
