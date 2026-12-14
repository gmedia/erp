<?php

namespace Database\Factories;

use App\Models\JobApplicant;
use App\Models\JobVacancy;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobApplicant>
 */
class JobApplicantFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = JobApplicant::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = $this->faker->name();

        return [
            'company_id' => fn (array $attributes) => JobVacancy::query()->findOrFail($attributes['job_vacancy_id'])->company_id,
            'branch_id' => null,
            'job_vacancy_id' => JobVacancy::factory(),
            'name' => $name,
            'email' => $this->faker->unique()->safeEmail(),
            'phone' => '08' . $this->faker->numerify('##########'),
            'resume_upload_id' => null,
            'resume_path' => null,
            'source' => 'walk_in',
            'stage' => JobApplicant::STAGE_APPLIED,
            'applied_at' => now(),
            'notes' => null,
            'converted_employee_id' => null,
        ];
    }
}
