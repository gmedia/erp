<?php

namespace Database\Seeders;

use App\Models\LeaveType;
use Illuminate\Database\Seeder;

/**
 * Jenis cuti standar ketenagakerjaan Indonesia (T3A-PR3a, #1046). Idempoten: kunci `code`.
 */
class LeaveTypeSeeder extends Seeder
{
    public function run(): void
    {
        $types = [
            [
                'code' => 'ANNUAL',
                'name' => 'Cuti Tahunan',
                'default_days_per_year' => '12.00',
                'is_paid' => true,
                'requires_attachment' => false,
                'carry_over_max_days' => '6.00',
            ],
            [
                'code' => 'SICK',
                'name' => 'Cuti Sakit',
                'default_days_per_year' => '0.00',
                'is_paid' => true,
                'requires_attachment' => true,
                'carry_over_max_days' => '0.00',
            ],
            [
                'code' => 'MATERNITY',
                'name' => 'Cuti Melahirkan',
                'default_days_per_year' => '90.00',
                'is_paid' => true,
                'requires_attachment' => true,
                'carry_over_max_days' => '0.00',
            ],
            [
                'code' => 'MARRIAGE',
                'name' => 'Cuti Menikah',
                'default_days_per_year' => '3.00',
                'is_paid' => true,
                'requires_attachment' => false,
                'carry_over_max_days' => '0.00',
            ],
            [
                'code' => 'UNPAID',
                'name' => 'Izin Tanpa Gaji',
                'default_days_per_year' => '0.00',
                'is_paid' => false,
                'requires_attachment' => false,
                'carry_over_max_days' => '0.00',
            ],
        ];

        foreach ($types as $type) {
            LeaveType::query()->updateOrCreate(
                ['code' => $type['code']],
                [...$type, 'is_active' => true],
            );
        }
    }
}
