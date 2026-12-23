<?php

namespace Database\Factories;

use App\Models\InventoryStocktake;
use App\Models\ProductCategory;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InventoryStocktake>
 */
class InventoryStocktakeFactory extends Factory
{
    protected $model = InventoryStocktake::class;

    public function definition(): array
    {
        return [
            'stocktake_number' => null,
            'warehouse_id' => Warehouse::factory(),
            'stocktake_date' => $this->faker->date(),
            'status' => $this->faker->randomElement(['draft', 'in_progress', 'completed', 'cancelled']),
            'product_category_id' => $this->faker->boolean(30) ? ProductCategory::factory() : null,
            'notes' => $this->faker->optional()->sentence(),
            'created_by' => User::factory(),
            // Closure, agar mengikuti status akhir juga saat pemanggil menimpa `status`.
            'completed_by' => fn (array $attributes) => $attributes['status'] === 'completed' ? User::factory() : null,
            'completed_at' => fn (array $attributes) => $attributes['status'] === 'completed' ? now() : null,
        ];
    }
}
