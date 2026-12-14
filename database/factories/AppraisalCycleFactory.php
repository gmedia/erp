<?php

namespace Database\Factories;

use App\Models\AppraisalCycle;
use App\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppraisalCycle>
 */
class AppraisalCycleFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = AppraisalCycle::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $year = $this->faker->numberBetween(2025, 2027);

        return [
            'company_id' => fn (): int => Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'branch_id' => null,
            'name' => 'Penilaian Kinerja ' . $year . ' ' . $this->faker->unique()->bothify('??##'),
            'period_start' => "{$year}-01-01",
            'period_end' => "{$year}-12-31",
            'status' => AppraisalCycle::STATUS_DRAFT,
            'closed_at' => null,
        ];
    }
}
