<?php

namespace Database\Factories;

use App\Models\Branch;
use App\Models\Company;
use App\Models\ShiftPattern;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShiftPattern>
 */
class ShiftPatternFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'branch_id' => null,
            'name' => 'Pola ' . fake()->unique()->numerify('###'),
            'cycle_days' => 2,
            'pattern' => [
                ['day' => 1, 'work_shift_id' => null, 'is_off' => true],
                ['day' => 2, 'work_shift_id' => null, 'is_off' => true],
            ],
            'is_active' => true,
        ];
    }

    public function forBranch(Branch $branch): static
    {
        return $this->state(fn () => ['branch_id' => $branch->id, 'company_id' => $branch->company_id]);
    }
}
