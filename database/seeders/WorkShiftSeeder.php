<?php

namespace Database\Seeders;

use App\Models\WorkShift;
use Illuminate\Database\Seeder;

/**
 * Master shift kerja standar. Idempoten: dikunci oleh `code`.
 */
class WorkShiftSeeder extends Seeder
{
    public function run(): void
    {
        $shifts = [
            [
                'code' => 'SHF-REG',
                'name' => 'Shift Reguler',
                'start_time' => '08:00:00',
                'end_time' => '17:00:00',
                'break_minutes' => 60,
                'late_grace_minutes' => 15,
                'early_leave_grace_minutes' => 15,
                'is_overnight' => false,
            ],
            [
                'code' => 'SHF-PAG',
                'name' => 'Shift Pagi',
                'start_time' => '07:00:00',
                'end_time' => '15:00:00',
                'break_minutes' => 60,
                'late_grace_minutes' => 10,
                'early_leave_grace_minutes' => 10,
                'is_overnight' => false,
            ],
            [
                'code' => 'SHF-SIA',
                'name' => 'Shift Siang',
                'start_time' => '15:00:00',
                'end_time' => '23:00:00',
                'break_minutes' => 60,
                'late_grace_minutes' => 10,
                'early_leave_grace_minutes' => 10,
                'is_overnight' => false,
            ],
            [
                'code' => 'SHF-MAL',
                'name' => 'Shift Malam',
                'start_time' => '23:00:00',
                'end_time' => '07:00:00',
                'break_minutes' => 60,
                'late_grace_minutes' => 10,
                'early_leave_grace_minutes' => 10,
                'is_overnight' => true,
            ],
        ];

        foreach ($shifts as $shift) {
            WorkShift::query()->updateOrCreate(
                ['code' => $shift['code']],
                $shift + ['is_active' => true],
            );
        }
    }
}
