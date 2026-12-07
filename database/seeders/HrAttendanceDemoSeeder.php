<?php

namespace Database\Seeders;

use App\Models\AttendanceRecord;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\PublicHoliday;
use App\Models\WorkShift;
use App\Services\Hr\AttendanceMetricsCalculator;
use Database\Factories\EmployeeHrProfileFactory;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo HR: absensi bulan lalu sampai kemarin untuk karyawan demo, plus profil HR
 * (PTKP, BPJS, rekening) dengan PII terenkripsi. Idempoten: dikunci oleh
 * (employee_id, attendance_date) dan employee_id.
 *
 * Mencakup semua status absensi: hadir, terlambat, setengah hari, cuti, dan alpa.
 * Hari Sabtu/Minggu dan hari libur nasional dilewati.
 */
class HrAttendanceDemoSeeder extends Seeder
{
    /** @var list<array{nik: string, npwp: string, bpjs_kes: string, bpjs_tk: string, bank: string, bank_name: string, holder: string, ptkp: string, marital: string, dependents: int}> */
    private const PROFILES = [
        ['nik' => '3174065501900001', 'npwp' => '0912345678901000', 'bpjs_kes' => '0001234567801', 'bpjs_tk' => '20123456781', 'bank' => '5271234501', 'bank_name' => 'Bank Central Asia', 'holder' => 'Rina Kartika', 'ptkp' => 'K/1', 'marital' => 'married', 'dependents' => 1],
        ['nik' => '3174071203880002', 'npwp' => '0923456789012000', 'bpjs_kes' => '0001234567802', 'bpjs_tk' => '20123456782', 'bank' => '1370012345', 'bank_name' => 'Bank Mandiri', 'holder' => 'Admin User', 'ptkp' => 'TK/0', 'marital' => 'single', 'dependents' => 0],
        ['nik' => '3174082207850003', 'npwp' => '0934567890123000', 'bpjs_kes' => '0001234567803', 'bpjs_tk' => '20123456783', 'bank' => '0123456789', 'bank_name' => 'Bank Negara Indonesia', 'holder' => 'Hendra Wijaya', 'ptkp' => 'K/2', 'marital' => 'married', 'dependents' => 2],
        ['nik' => '3174094509820004', 'npwp' => '0945678901234000', 'bpjs_kes' => '0001234567804', 'bpjs_tk' => '20123456784', 'bank' => '8801234567', 'bank_name' => 'Bank Rakyat Indonesia', 'holder' => 'Dewi Anggraini', 'ptkp' => 'K/3', 'marital' => 'married', 'dependents' => 3],
    ];

    public function run(): void
    {
        $shift = WorkShift::query()->where('code', 'SHF-REG')->first();

        if ($shift === null) {
            $this->call(WorkShiftSeeder::class);
            $shift = WorkShift::query()->where('code', 'SHF-REG')->firstOrFail();
        }

        $employees = Employee::query()
            ->with('currentEmployment')
            ->where('employee_id', 'like', 'EMP-%')
            ->orderBy('employee_id')
            ->limit(5)
            ->get();

        $this->seedProfiles($employees->values()->all());
        $this->seedAttendance($employees->values()->all(), $shift);
    }

    /**
     * @param  list<Employee>  $employees
     */
    private function seedProfiles(array $employees): void
    {
        foreach (self::PROFILES as $index => $data) {
            $employee = $employees[$index] ?? null;

            if ($employee === null) {
                continue;
            }

            EmployeeHrProfile::query()->updateOrCreate(
                ['employee_id' => $employee->id],
                [
                    'company_id' => $employee->currentEmployment?->company_id ?? 1,
                    'ptkp_status' => $data['ptkp'],
                    'marital_status' => $data['marital'],
                    'dependents_count' => $data['dependents'],
                    'tax_calculation_method' => 'gross',
                    'jkk_risk_group' => 'low',
                    'is_bpjs_kesehatan_enrolled' => true,
                    'is_bpjs_ketenagakerjaan_enrolled' => true,
                    'bank_name' => $data['bank_name'],
                    'bank_branch' => 'KCP Sudirman',
                    'bank_account_holder' => $data['holder'],
                    ...EmployeeHrProfileFactory::piiColumns('nik', $data['nik']),
                    ...EmployeeHrProfileFactory::piiColumns('npwp_16', $data['npwp']),
                    ...EmployeeHrProfileFactory::piiColumns('bpjs_kesehatan_no', $data['bpjs_kes']),
                    ...EmployeeHrProfileFactory::piiColumns('bpjs_ketenagakerjaan_no', $data['bpjs_tk']),
                    ...EmployeeHrProfileFactory::piiColumns('bank_account_number', $data['bank']),
                ],
            );
        }
    }

    /**
     * @param  list<Employee>  $employees
     */
    private function seedAttendance(array $employees, WorkShift $shift): void
    {
        $calculator = app(AttendanceMetricsCalculator::class);
        $holidays = PublicHoliday::query()
            ->whereNull('branch_id')
            ->pluck('holiday_date')
            ->map(fn ($date) => $date->format('Y-m-d'))
            ->all();

        $start = Carbon::now()->subMonthNoOverflow()->startOfMonth();
        $end = Carbon::now()->subDay()->startOfDay();

        foreach ($employees as $employeeIndex => $employee) {
            $employment = $employee->currentEmployment;

            if ($employment === null || $employment->branch_id === null) {
                continue;
            }

            for ($day = $start->copy(); $day->lte($end); $day->addDay()) {
                $dateKey = $day->format('Y-m-d');

                if ($day->isWeekend() || in_array($dateKey, $holidays, true)) {
                    continue;
                }

                $attributes = $this->attendanceFor($day, $employeeIndex, $shift, $calculator);

                AttendanceRecord::query()->updateOrCreate(
                    ['employee_id' => $employee->id, 'attendance_date' => $dateKey],
                    $attributes + [
                        'branch_id' => $employment->branch_id,
                        'company_id' => $employment->company_id,
                        'work_shift_id' => $shift->id,
                        'source' => 'web',
                    ],
                );
            }
        }
    }

    /**
     * Pola deterministik per hari kerja agar seluruh status terwakili tanpa acak.
     *
     * @return array<string, mixed>
     */
    private function attendanceFor(Carbon $day, int $employeeIndex, WorkShift $shift, AttendanceMetricsCalculator $calculator): array
    {
        $slot = ($day->day + $employeeIndex * 3) % 11;
        $date = $day->copy()->startOfDay();

        if ($slot === 7) {
            return $this->manualStatus('leave', 'Cuti tahunan');
        }

        if ($slot === 9 && $employeeIndex % 2 === 0) {
            return $this->manualStatus('absent', 'Tidak hadir tanpa keterangan');
        }

        if ($slot === 10) {
            return $this->manualStatus('half_day', 'Izin keperluan keluarga', $date, '08:03', '12:05', $shift, $calculator);
        }

        $clockIn = $slot === 3 || $slot === 5
            ? sprintf('08:%02d', 20 + $slot * 2)
            : sprintf('07:%02d', 45 + ($day->day % 12));
        $clockOut = sprintf('17:%02d', ($day->day * 3) % 20);

        $metrics = $calculator->calculate(
            $date,
            $shift,
            Carbon::parse($date->format('Y-m-d') . ' ' . $clockIn),
            Carbon::parse($date->format('Y-m-d') . ' ' . $clockOut),
        );

        return [
            'clock_in_at' => Carbon::parse($date->format('Y-m-d') . ' ' . $clockIn),
            'clock_out_at' => Carbon::parse($date->format('Y-m-d') . ' ' . $clockOut),
            'late_minutes' => $metrics['late_minutes'],
            'early_leave_minutes' => $metrics['early_leave_minutes'],
            'work_minutes' => $metrics['work_minutes'],
            'status' => $metrics['status'],
            'notes' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function manualStatus(
        string $status,
        string $notes,
        ?Carbon $date = null,
        ?string $clockIn = null,
        ?string $clockOut = null,
        ?WorkShift $shift = null,
        ?AttendanceMetricsCalculator $calculator = null,
    ): array {
        $attributes = [
            'clock_in_at' => null,
            'clock_out_at' => null,
            'late_minutes' => 0,
            'early_leave_minutes' => 0,
            'work_minutes' => 0,
            'status' => $status,
            'notes' => $notes,
        ];

        if ($date !== null && $clockIn !== null && $clockOut !== null && $shift !== null && $calculator !== null) {
            $in = Carbon::parse($date->format('Y-m-d') . ' ' . $clockIn);
            $out = Carbon::parse($date->format('Y-m-d') . ' ' . $clockOut);
            $metrics = $calculator->calculate($date, $shift, $in, $out);

            $attributes['clock_in_at'] = $in;
            $attributes['clock_out_at'] = $out;
            $attributes['late_minutes'] = $metrics['late_minutes'];
            $attributes['early_leave_minutes'] = $metrics['early_leave_minutes'];
            $attributes['work_minutes'] = $metrics['work_minutes'];
        }

        return $attributes;
    }
}
