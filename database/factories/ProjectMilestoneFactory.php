<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectMilestone;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectMilestone>
 */
class ProjectMilestoneFactory extends Factory
{
    protected $model = ProjectMilestone::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'sequence' => $this->faker->unique()->numberBetween(1, 9999),
            'name' => $this->faker->randomElement(['Termin 1 - Uang Muka', 'Termin 2 - Implementasi', 'Termin 3 - Serah Terima']),
            'amount' => '30000000.00',
            'percentage' => '20.00',
            'status' => 'pending',
        ];
    }
}
