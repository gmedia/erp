<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\OvertimeRule;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRule>
 */
class OvertimeRuleFactory extends Factory
{
    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            'work_shift_id' => null,
            'weekday_multiplier' => '1.5000',
            'weekend_multiplier' => '2.0000',
            'holiday_multiplier' => '3.0000',
            'min_minutes' => 30,
            'is_active' => true,
        ];
    }
}
