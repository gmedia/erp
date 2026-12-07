<?php

namespace Database\Factories;

use App\Models\OvertimeRateConfig;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<OvertimeRateConfig>
 */
class OvertimeRateConfigFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'day_type' => OvertimeRateConfig::DAY_TYPE_WORKDAY,
            'hour_tier_from' => 1,
            'hour_tier_to' => 1,
            'multiplier' => '1.50',
            'hourly_divisor' => 173,
            'effective_from' => '2024-01-01',
            'effective_to' => null,
            'is_active' => true,
        ];
    }
}
