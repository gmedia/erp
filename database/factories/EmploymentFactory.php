<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Employment>
 */
class EmploymentFactory extends Factory
{
    /**
     * The name of the factory's corresponding model.
     */
    protected $model = Employment::class;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // Selaras BranchFactory: berbagi perusahaan default agar skenario single-company tidak lintas
            // perusahaan (T4D-PR3b). Tes lintas perusahaan memberi `company_id` eksplisit.
            // Bila `branch_id` diberikan, perusahaan mengikuti cabang tersebut lebih dulu.
            'company_id' => fn (array $attributes): int => (isset($attributes['branch_id']) ? Branch::query()->whereKey($attributes['branch_id'])->value('company_id') : null)
                ?? Company::query()->orderByDesc('is_default')->orderBy('id')->value('id')
                ?? Company::factory()->create()->id,
            'branch_id' => null,
            'salary' => $this->faker->randomFloat(2, 3000, 15000),
            'hire_date' => $this->faker->date(),
            'termination_date' => null,
            'employment_status' => 'active',
            'is_current' => true,
        ];
    }

    /**
     * Set the department for the employment.
     */
    public function withDepartment(int $departmentId): static
    {
        return $this->state(fn () => [
            'department_id' => $departmentId,
        ]);
    }

    /**
     * Set the position for the employment.
     */
    public function withPosition(int $positionId): static
    {
        return $this->state(fn () => [
            'position_id' => $positionId,
        ]);
    }

    /**
     * Set the branch for the employment.
     */
    public function withBranch(int $branchId): static
    {
        return $this->state(fn () => [
            'branch_id' => $branchId,
        ]);
    }
}
