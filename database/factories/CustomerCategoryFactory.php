<?php

namespace Database\Factories;

use App\Models\CustomerCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<CustomerCategory>
 */
class CustomerCategoryFactory extends Factory
{
    protected $model = CustomerCategory::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Kategori ' . $this->faker->unique()->numberBetween(10000, 999999),
        ];
    }
}
