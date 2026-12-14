<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ShiftRotation>
 */
class ShiftRotationFactory extends Factory
{
    public function definition(): array
    {
        $pattern = ShiftPattern::factory();

        return [
            'company_id' => fn (array $attributes) => ShiftPattern::query()->findOrFail($attributes['shift_pattern_id'])->company_id,
            'shift_pattern_id' => $pattern,
            'employee_id' => Employee::factory(),
            'start_date' => now()->startOfMonth()->toDateString(),
            'end_date' => null,
            'status' => ShiftRotation::STATUS_ACTIVE,
        ];
    }
}
