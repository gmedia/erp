<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\KpiIndicator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<KpiIndicator>
 */
class KpiIndicatorFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = KpiIndicator::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'code' => strtoupper($this->faker->unique()->bothify('KPI-###??')),
            'name' => 'Pencapaian ' . $this->faker->unique()->words(2, true),
            'weight' => '25.0000',
            'max_score' => '100.00',
            'is_active' => true,
        ];
    }
}
