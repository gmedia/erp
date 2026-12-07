<?php

namespace Database\Factories;

use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = Company::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'code' => 'CMP-' . strtoupper($this->faker->unique()->bothify('????######')),
            'name' => $this->faker->company(),
            'is_pkp' => false,
            'ownership_percentage' => '100.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
            'is_default' => false,
            'is_active' => true,
        ];
    }
}
