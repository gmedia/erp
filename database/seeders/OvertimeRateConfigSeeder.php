<?php

namespace Database\Seeders;

use App\Models\OvertimeRateConfig;
use Illuminate\Database\Seeder;

/**
 * Pengali lembur resmi PP 35/2021 (berlaku 2024-01-01, divisor 173). Idempoten.
 */
class OvertimeRateConfigSeeder extends Seeder
{
    private const EFFECTIVE_FROM = '2024-01-01';

    private const HOURLY_DIVISOR = 173;

    public function run(): void
    {
        $tiers = [
            OvertimeRateConfig::DAY_TYPE_WORKDAY => [
                [1, 1, '1.50'],
                [2, null, '2.00'],
            ],
            OvertimeRateConfig::DAY_TYPE_WEEKEND_5DAY => [
                [1, 8, '2.00'],
                [9, 9, '3.00'],
                [10, null, '4.00'],
            ],
            OvertimeRateConfig::DAY_TYPE_WEEKEND_6DAY => [
                [1, 7, '2.00'],
                [8, 8, '3.00'],
                [9, null, '4.00'],
            ],
            OvertimeRateConfig::DAY_TYPE_HOLIDAY => [
                [1, 8, '2.00'],
                [9, 9, '3.00'],
                [10, null, '4.00'],
            ],
        ];

        foreach ($tiers as $dayType => $rows) {
            foreach ($rows as [$from, $to, $multiplier]) {
                OvertimeRateConfig::query()->updateOrCreate(
                    [
                        'day_type' => $dayType,
                        'effective_from' => self::EFFECTIVE_FROM,
                        'hour_tier_from' => $from,
                    ],
                    [
                        'hour_tier_to' => $to,
                        'multiplier' => $multiplier,
                        'hourly_divisor' => self::HOURLY_DIVISOR,
                        'effective_to' => null,
                        'is_active' => true,
                    ],
                );
            }
        }
    }
}
