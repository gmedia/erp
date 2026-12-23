<?php

namespace Database\Factories;

use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProductionOrder>
 */
class ProductionOrderFactory extends Factory
{
    protected $model = ProductionOrder::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Mulai rencana selalu di masa lalu/sekarang agar tanggal aktual (dateTimeBetween(..., 'now')) valid.
        $plannedStart = fake()->dateTimeBetween('-2 months', 'now');

        return [
            'order_number' => 'PRD-' . date('Y') . '-' . fake()->unique()->numberBetween(100000, 999999),
            'product_id' => Product::factory()->finishedGood(),
            'branch_id' => fake()->optional()->randomElement([1, 2, 3]),
            'quantity' => fake()->numberBetween(10, 500),
            'unit_id' => Unit::factory(),
            'planned_start_date' => $plannedStart,
            'planned_end_date' => fake()->optional(0.7)->dateTimeBetween($plannedStart, '+3 months'),
            // Closure, agar mengikuti status akhir juga saat pemanggil menimpa `status`.
            'actual_start_date' => fn (array $attributes) => in_array($attributes['status'], ['in_progress', 'completed'], true)
                ? fake()->dateTimeBetween($plannedStart, 'now')
                : null,
            'actual_end_date' => fn (array $attributes) => $attributes['status'] === 'completed'
                ? fake()->dateTimeBetween($attributes['actual_start_date'] ?? $plannedStart, 'now')
                : null,
            'status' => fake()->randomElement(['draft', 'in_progress', 'completed', 'cancelled']),
            'total_cost' => fn (array $attributes) => $attributes['status'] === 'completed' ? fake()->randomFloat(2, 1000, 50000) : 0,
            'notes' => fake()->optional()->sentence(),
            'created_by' => fake()->optional(0.7)->passthrough(User::factory()),
        ];
    }

    public function inProgress(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => 'in_progress',
            'planned_start_date' => now()->subDays(fake()->numberBetween(1, 14)),
            'actual_start_date' => now()->subDays(fake()->numberBetween(1, 7)),
            'planned_end_date' => now()->addDays(fake()->numberBetween(1, 14)),
            'actual_end_date' => null,
        ]);
    }

    public function completed(): static
    {
        $plannedStart = now()->subDays(fake()->numberBetween(7, 60));
        $actualStart = fake()->dateTimeBetween($plannedStart, 'now');

        return $this->state(fn (array $attributes) => [
            'status' => 'completed',
            'planned_start_date' => $plannedStart,
            'actual_start_date' => $actualStart,
            'planned_end_date' => now()->subDays(fake()->numberBetween(0, 3)),
            'actual_end_date' => fake()->dateTimeBetween($actualStart, 'now'),
            'total_cost' => fake()->randomFloat(2, 1000, 50000),
        ]);
    }
}
