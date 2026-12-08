<?php

namespace Database\Factories;

use App\Models\Project;
use App\Models\ProjectRevenueRecognition;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ProjectRevenueRecognition>
 */
class ProjectRevenueRecognitionFactory extends Factory
{
    protected $model = ProjectRevenueRecognition::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'project_id' => Project::factory(),
            'company_id' => fn (array $attributes): ?int => Project::query()->whereKey($attributes['project_id'])->value('company_id'),
            'branch_id' => fn (array $attributes): ?int => Project::query()->whereKey($attributes['project_id'])->value('branch_id'),
            'period_year' => 2026,
            'period_month' => 3,
            'recognition_date' => '2026-03-31',
            'estimated_total_cost' => '100000000.00',
            'actual_cost_to_date' => '40000000.00',
            'completion_percentage' => '40.0000',
            'cumulative_recognized_revenue' => '60000000.00',
            'period_recognized_revenue' => '60000000.00',
            'unbilled_revenue_delta' => '60000000.00',
            'deferred_revenue_delta' => '0.00',
            'status' => ProjectRevenueRecognition::STATUS_DRAFT,
        ];
    }
}
