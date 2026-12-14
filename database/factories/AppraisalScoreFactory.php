<?php

namespace Database\Factories;

use App\Models\AppraisalScore;
use App\Models\EmployeeAppraisal;
use App\Models\KpiIndicator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AppraisalScore>
 */
class AppraisalScoreFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = AppraisalScore::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'employee_appraisal_id' => fn (): int => EmployeeAppraisal::factory()->create()->id,
            'kpi_indicator_id' => fn (): int => KpiIndicator::factory()->create()->id,
            'score' => '80.00',
            'weighted_score' => '0.00',
        ];
    }
}
