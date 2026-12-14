<?php

namespace Database\Factories;

use App\Models\AppraisalCycle;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeAppraisal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EmployeeAppraisal>
 */
class EmployeeAppraisalFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = EmployeeAppraisal::class;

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
            'branch_id' => null,
            'appraisal_cycle_id' => fn (): int => AppraisalCycle::factory()->create()->id,
            'employee_id' => fn (): int => Employee::factory()->create()->id,
            'reviewer_user_id' => null,
            'status' => EmployeeAppraisal::STATUS_DRAFT,
            'total_score' => '0.00',
            'notes' => null,
        ];
    }
}
