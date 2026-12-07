<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\PayrollRun;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PayrollRun>
 */
class PayrollRunFactory extends Factory
{
    protected $model = PayrollRun::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'document_number' => 'PAY-2026-' . $this->faker->unique()->numerify('######'),
            'branch_id' => Branch::factory(),
            'company_id' => null,
            'period_year' => 2026,
            'period_month' => $this->faker->numberBetween(1, 11),
            'run_type' => PayrollRun::TYPE_REGULAR,
            'status' => PayrollRun::STATUS_DRAFT,
            'employee_count' => 0,
        ];
    }
}
