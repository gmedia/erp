<?php

namespace Database\Seeders;

use App\Models\PublicHoliday;
use Illuminate\Database\Seeder;

/**
 * Hari libur nasional Indonesia tahun 2026 (berlaku semua cabang: branch_id = null).
 *
 * Tanggal hijriah (Idul Fitri, Idul Adha, Isra Mikraj, Maulid) mengikuti penetapan
 * pemerintah dan dapat bergeser; tinjau ulang setiap awal tahun.
 *
 * Idempoten: dikunci oleh (holiday_date, branch_scope_key) sesuai unique index.
 */
class PublicHolidaySeeder extends Seeder
{
    public function run(): void
    {
        $holidays = [
            ['2026-01-01', 'Tahun Baru Masehi', false],
            ['2026-01-16', 'Isra Mikraj Nabi Muhammad SAW', false],
            ['2026-02-17', 'Tahun Baru Imlek 2577 Kongzili', false],
            ['2026-03-19', 'Hari Suci Nyepi Tahun Baru Saka 1948', false],
            ['2026-03-20', 'Idul Fitri 1447 H', false],
            ['2026-03-21', 'Idul Fitri 1447 H', false],
            ['2026-03-23', 'Cuti Bersama Idul Fitri 1447 H', true],
            ['2026-03-24', 'Cuti Bersama Idul Fitri 1447 H', true],
            ['2026-04-03', 'Wafat Yesus Kristus', false],
            ['2026-04-05', 'Hari Raya Paskah', false],
            ['2026-05-01', 'Hari Buruh Internasional', false],
            ['2026-05-14', 'Kenaikan Yesus Kristus', false],
            ['2026-05-15', 'Cuti Bersama Kenaikan Yesus Kristus', true],
            ['2026-05-27', 'Idul Adha 1447 H', false],
            ['2026-05-31', 'Hari Raya Waisak 2570 BE', false],
            ['2026-06-01', 'Hari Lahir Pancasila', false],
            ['2026-06-16', 'Tahun Baru Islam 1448 H', false],
            ['2026-08-17', 'Hari Kemerdekaan Republik Indonesia', false],
            ['2026-08-25', 'Maulid Nabi Muhammad SAW', false],
            ['2026-12-24', 'Cuti Bersama Natal', true],
            ['2026-12-25', 'Hari Raya Natal', false],
        ];

        foreach ($holidays as [$date, $name, $isCutiBersama]) {
            PublicHoliday::query()->updateOrCreate(
                ['holiday_date' => $date, 'branch_id' => null],
                [
                    'name' => $name,
                    'company_id' => 1,
                    'is_national' => true,
                    'is_cuti_bersama' => $isCutiBersama,
                    'notes' => null,
                ],
            );
        }
    }
}
