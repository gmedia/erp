<?php

namespace Database\Factories;

use App\Models\JobApplicant;
use App\Models\JobOffer;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<JobOffer>
 */
class JobOfferFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = JobOffer::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'company_id' => fn (array $attributes) => JobApplicant::query()->findOrFail($attributes['job_applicant_id'])->company_id,
            'job_applicant_id' => JobApplicant::factory(),
            'position_id' => null,
            'salary' => $this->faker->randomFloat(2, 4000000, 15000000),
            'status' => JobOffer::STATUS_DRAFT,
            'notes' => null,
        ];
    }
}
