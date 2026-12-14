<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\JobVacancy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobVacancy>
 */
class JobVacancyFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = JobVacancy::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'department_id' => null,
            'position_id' => null,
            'code' => 'LWG-' . $this->faker->unique()->numerify('####'),
            'title' => $this->faker->randomElement(['Staf Akuntansi', 'Admin Gudang', 'Sales Executive', 'Teknisi Produksi']),
            'description' => $this->faker->sentence(12),
            'employment_type' => 'permanent',
            'headcount' => 1,
            'status' => JobVacancy::STATUS_DRAFT,
        ];
    }
}
