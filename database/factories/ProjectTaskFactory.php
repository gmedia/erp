<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectTask;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectTask>
 */
class ProjectTaskFactory extends Factory
{
    protected $model = ProjectTask::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'parent_task_id' => null,
            'code' => '1.' . $this->faker->unique()->numberBetween(1, 99999),
            'name' => $this->faker->randomElement(['Analisis Kebutuhan', 'Desain Solusi', 'Implementasi', 'Uji Penerimaan']),
            'status' => 'todo',
            'estimated_hours' => '40.00',
            'budget_amount' => '5000000.00',
            'sort_order' => 0,
        ];
    }
}
