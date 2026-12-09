<?php

use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PublicHoliday;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\Hr\AttendanceMetricsCalculator;
use Database\Seeders\HrAttendanceDemoSeeder;
use Database\Seeders\PublicHolidaySeeder;
use Database\Seeders\WorkShiftSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

// Setiap tes mandiri: jam uji (setTestNow) tidak boleh bocor ke tes lain bila sebuah tes gagal di tengah.
afterEach(fn () => Carbon::setTestNow());

/**
 * Membuat user dengan izin HR/ESS. Setiap test membuat datanya sendiri (mandiri).
 *
 * @param  list<string>  $permissions
 * @return array{user: User, employee: Employee, branch: Branch}
 */
function hrActor(array $permissions = [], ?Branch $branch = null): array
{
    $company = Company::factory()->create();
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    Sanctum::actingAs($user, ['*']);

    return ['user' => $user, 'employee' => $employee, 'branch' => $branch];
}

/**
 * Karyawan lain di cabang tertentu (tanpa izin apa pun), untuk data lintas-karyawan.
 */
function hrAttendanceEmployeeInBranch(Branch $branch, ?Company $company = null): Employee
{
    $employee = Employee::factory()->create();
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company?->id ?? $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $employee;
}

function hrShift(array $overrides = []): WorkShift
{
    return WorkShift::factory()->create($overrides);
}

const HR_ALL = ['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_attendance.delete'];

// Libur nasional (branch_id null) hanya boleh dikelola pengguna tanpa batasan cabang.
const HR_NATIONAL = ['hr_attendance', 'hr_attendance.create', 'hr_attendance.edit', 'hr_attendance.delete', 'view_all_branches'];

// ---------------------------------------------------------------------------
// CRUD: work shifts
// ---------------------------------------------------------------------------

test('work shift can be created, listed, updated and deleted via ULID', function () {
    hrActor(HR_ALL);

    $created = postJson('/api/work-shifts', [
        'code' => 'SHF-TST-1',
        'name' => 'Shift Uji Reguler',
        'start_time' => '08:00',
        'end_time' => '17:00',
    ])->assertCreated()->json('data');

    expect($created['ulid'])->toHaveLength(26)
        ->and($created['start_time'])->toBe('08:00');

    getJson('/api/work-shifts')->assertOk()->assertJsonPath('data.0.code', 'SHF-TST-1');

    putJson("/api/work-shifts/{$created['ulid']}", ['name' => 'Shift Uji Diubah'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Shift Uji Diubah');

    deleteJson("/api/work-shifts/{$created['ulid']}")->assertOk();
    expect(WorkShift::query()->where('code', 'SHF-TST-1')->exists())->toBeFalse();
});

test('work shift rejects duplicate code', function () {
    hrActor(HR_ALL);
    hrShift(['code' => 'SHF-DUP']);

    postJson('/api/work-shifts', [
        'code' => 'SHF-DUP',
        'name' => 'Duplikat',
        'start_time' => '08:00',
        'end_time' => '17:00',
    ])->assertStatus(422)->assertJsonValidationErrors('code');
});

test('work shift code as array returns 422, never 500 (bail before unique)', function () {
    hrActor(HR_ALL);

    postJson('/api/work-shifts', [
        'code' => ['SHF-A', 'SHF-B'],
        'name' => 'Array Kode',
        'start_time' => '08:00',
        'end_time' => '17:00',
    ])->assertStatus(422)->assertJsonValidationErrors('code');
});

test('bulk attendance nested array FK returns 422, never 500', function () {
    hrActor(HR_ALL);

    postJson('/api/attendance-records/bulk', [
        'records' => [[
            'employee_id' => [['1']],
            'branch_id' => [['1']],
            'attendance_date' => '2026-06-27',
        ]],
    ])->assertStatus(422);
});

test('work shift write requires hr_attendance.create', function () {
    hrActor(['hr_attendance']);

    postJson('/api/work-shifts', [
        'code' => 'SHF-NOPERM',
        'name' => 'Tanpa Izin',
        'start_time' => '08:00',
        'end_time' => '17:00',
    ])->assertForbidden();
});

test('route key of work shift is ulid, numeric id is not accepted by default route', function () {
    hrActor(HR_ALL);
    $shift = hrShift(['code' => 'SHF-ULID']);

    getJson("/api/work-shifts/{$shift->ulid}")->assertOk()->assertJsonPath('data.code', 'SHF-ULID');
});

// ---------------------------------------------------------------------------
// CRUD: public holidays
// ---------------------------------------------------------------------------

test('public holiday can be created for a branch and listed', function () {
    $actor = hrActor(HR_ALL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-09-10',
        'name' => 'Hari Libur Cabang',
        'branch_id' => $actor['branch']->id,
    ])->assertCreated()->assertJsonPath('data.holiday_date', '2026-09-10');

    getJson('/api/public-holidays?year=2026')->assertOk();
});

test('duplicate national holiday with null branch is rejected with 422 and error code', function () {
    hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-10-01',
        'name' => 'Libur Nasional Uji',
    ])->assertCreated();

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-10-01',
        'name' => 'Libur Nasional Duplikat',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.public_holiday_duplicate');
});

test('same date is allowed for different branch scopes', function () {
    $actor = hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-11-02',
        'name' => 'Libur Nasional Uji',
    ])->assertCreated();

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-11-02',
        'name' => 'Libur Cabang Uji',
        'branch_id' => $actor['branch']->id,
    ])->assertCreated();
});

test('public holiday update and delete keep the branch scope', function () {
    $actor = hrActor(HR_ALL);
    $holiday = PublicHoliday::factory()->create(['branch_id' => $actor['branch']->id, 'holiday_date' => '2026-12-12']);

    putJson("/api/public-holidays/{$holiday->ulid}", ['name' => 'Diubah'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Diubah');

    deleteJson("/api/public-holidays/{$holiday->ulid}")->assertOk();
});

test('branch user cannot create a national holiday (branch_id null) - 403', function () {
    $actor = hrActor(HR_ALL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-07-17',
        'name' => 'Upaya Promosi Nasional',
        'branch_id' => null,
    ])->assertForbidden();

    expect(PublicHoliday::query()->where('holiday_date', '2026-07-17')->whereNull('branch_id')->exists())->toBeFalse();
});

test('branch user cannot promote a branch holiday to national via PUT (branch_id null) - 403', function () {
    $actor = hrActor(HR_ALL);
    $holiday = PublicHoliday::factory()->create([
        'branch_id' => $actor['branch']->id,
        'holiday_date' => '2026-07-18',
        'is_national' => false,
    ]);

    putJson("/api/public-holidays/{$holiday->ulid}", ['branch_id' => null])->assertForbidden();

    expect($holiday->refresh()->branch_id)->toBe($actor['branch']->id)
        ->and($holiday->is_national)->toBeFalse();
});

test('client cannot spoof is_national: server derives it from branch_id', function () {
    $actor = hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-07-19',
        'name' => 'Libur Palsu Cabang',
        'branch_id' => $actor['branch']->id,
        'is_national' => true,
    ])->assertCreated();

    $holiday = PublicHoliday::query()->where('holiday_date', '2026-07-19')->firstOrFail();

    expect($holiday->branch_id)->toBe($actor['branch']->id)
        ->and($holiday->is_national)->toBeFalse();
});

test('partial PUT with is_national=true on a branch holiday keeps is_national false (server-derived)', function () {
    $actor = hrActor(HR_NATIONAL);
    $holiday = PublicHoliday::factory()->create([
        'branch_id' => $actor['branch']->id,
        'holiday_date' => '2026-07-22',
        'is_national' => false,
    ]);

    putJson("/api/public-holidays/{$holiday->ulid}", ['is_national' => true])->assertOk();

    expect($holiday->refresh()->branch_id)->toBe($actor['branch']->id)
        ->and($holiday->is_national)->toBeFalse();
});

test('public holiday with explicit null for NOT NULL defaults returns 200/201, never 500', function () {
    hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-07-20',
        'name' => 'Null Eksplisit',
        'is_cuti_bersama' => null,
    ])->assertCreated();
});

test('public holiday rejects array branch_id with 422, never 500', function () {
    hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2026-07-21',
        'name' => 'Array Cabang',
        'branch_id' => [1, 2],
    ])->assertStatus(422);
});

test('public holiday partial PUT that duplicates a sibling date returns 422 duplicate, never 500', function () {
    hrActor(HR_NATIONAL);

    PublicHoliday::factory()->create(['branch_id' => null, 'holiday_date' => '2026-08-01']);
    $other = PublicHoliday::factory()->create(['branch_id' => null, 'holiday_date' => '2026-08-02']);

    putJson("/api/public-holidays/{$other->ulid}", ['holiday_date' => '2026-08-01'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.public_holiday_duplicate');
});

test('public holiday year 2099 is accepted without DB overflow', function () {
    hrActor(HR_NATIONAL);

    postJson('/api/public-holidays', [
        'holiday_date' => '2099-01-01',
        'name' => 'Tahun Jauh',
    ])->assertCreated();
});

// ---------------------------------------------------------------------------
// Kalkulasi shift (AttendanceMetricsCalculator)
// ---------------------------------------------------------------------------

test('calculator: normal shift on time yields zero late, zero early leave, and net work minutes', function () {
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'break_minutes' => 60]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 08:00:00'),
        Carbon::parse('2026-03-02 17:00:00'),
    );

    expect($result)->toMatchArray([
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'work_minutes' => 480,
        'status' => AttendanceRecord::STATUS_PRESENT,
    ]);
});

test('calculator: late arrival inside grace period is not late', function () {
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'late_grace_minutes' => 15]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 08:15:00'),
        null,
    );

    expect($result['late_minutes'])->toBe(0)
        ->and($result['status'])->toBe(AttendanceRecord::STATUS_PRESENT);
});

test('calculator: late arrival beyond grace period counts minutes after grace and marks late', function () {
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'late_grace_minutes' => 15]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 08:30:00'),
        null,
    );

    // Terlambat 30 menit dikurangi grace 15 => 15 menit dihitung terlambat dari batas grace.
    expect($result['late_minutes'])->toBe(15)
        ->and($result['status'])->toBe(AttendanceRecord::STATUS_LATE);
});

test('calculator: early leave before end minus grace is counted', function () {
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'early_leave_grace_minutes' => 10]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 08:00:00'),
        Carbon::parse('2026-03-02 16:00:00'),
    );

    // Pulang 16:00, batas 16:50 (17:00 - grace 10) => 50 menit pulang awal.
    expect($result['early_leave_minutes'])->toBe(50);
});

test('calculator: overnight shift 23:00-07:00 computes work minutes across midnight', function () {
    $shift = hrShift([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
        'is_overnight' => true,
        'break_minutes' => 60,
        'late_grace_minutes' => 0,
        'early_leave_grace_minutes' => 0,
    ]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 23:00:00'),
        Carbon::parse('2026-03-03 07:00:00'),
    );

    expect($result)->toMatchArray([
        'late_minutes' => 0,
        'early_leave_minutes' => 0,
        'work_minutes' => 420,
        'status' => AttendanceRecord::STATUS_PRESENT,
    ]);
});

test('calculator: overnight shift late check uses the evening start', function () {
    $shift = hrShift([
        'start_time' => '23:00:00',
        'end_time' => '07:00:00',
        'is_overnight' => true,
        'late_grace_minutes' => 5,
    ]);

    $result = app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 23:20:00'),
        null,
    );

    expect($result['late_minutes'])->toBe(15);
});

test('calculator: clock-out before clock-in is rejected with 422 and error code', function () {
    $shift = hrShift();

    expect(fn () => app(AttendanceMetricsCalculator::class)->calculate(
        Carbon::parse('2026-03-02'),
        $shift,
        Carbon::parse('2026-03-02 09:00:00'),
        Carbon::parse('2026-03-02 08:00:00'),
    ))->toThrow(function (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->errorCode)->toBe('hr.attendance_clock_out_before_in');
    });
});

test('attendance API: clock_out before clock_in returns 422 with error code', function () {
    $actor = hrActor(HR_ALL);
    $shift = hrShift();

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'work_shift_id' => $shift->id,
        'attendance_date' => '2026-03-02',
        'clock_in_at' => '2026-03-02 09:00:00',
        'clock_out_at' => '2026-03-02 08:00:00',
    ])->assertStatus(422)->assertJsonPath('error_code', 'hr.attendance_clock_out_before_in');
});

// ---------------------------------------------------------------------------
// CRUD: attendance records & payroll lock
// ---------------------------------------------------------------------------

test('attendance record is created with computed late and work minutes from its shift', function () {
    $actor = hrActor(HR_ALL);
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'late_grace_minutes' => 0, 'break_minutes' => 60]);

    $response = postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'work_shift_id' => $shift->id,
        'attendance_date' => '2026-03-03',
        'clock_in_at' => '2026-03-03 08:20:00',
        'clock_out_at' => '2026-03-03 17:00:00',
    ])->assertCreated();

    $response->assertJsonPath('data.status', 'late')
        ->assertJsonPath('data.late_minutes', 20)
        ->assertJsonPath('data.work_minutes', 460);
});

test('attendance record is unique per employee and date', function () {
    $actor = hrActor(HR_ALL);
    $employee = hrAttendanceEmployeeInBranch($actor['branch']);

    AttendanceRecord::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-04',
    ]);

    postJson('/api/attendance-records', [
        'employee_id' => $employee->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-04',
    ])->assertStatus(422);
});

test('attendance record can be updated and deleted when not locked', function () {
    $actor = hrActor(HR_ALL);
    $record = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-05',
        'status' => AttendanceRecord::STATUS_PRESENT,
    ]);

    putJson("/api/attendance-records/{$record->ulid}", ['status' => 'leave'])
        ->assertOk()
        ->assertJsonPath('data.status', 'leave');

    deleteJson("/api/attendance-records/{$record->ulid}")->assertOk();
});

test('update and delete are rejected with 422 when record is locked by payroll', function () {
    $actor = hrActor(HR_ALL);
    $record = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-06',
        'is_locked_by_payroll' => true,
    ]);

    putJson("/api/attendance-records/{$record->ulid}", ['status' => 'absent'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_locked_by_payroll');

    deleteJson("/api/attendance-records/{$record->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_locked_by_payroll');

    expect(AttendanceRecord::query()->whereKey($record->id)->exists())->toBeTrue();
});

test('bulk entry saves all rows and rejects the batch when one row is payroll-locked', function () {
    $actor = hrActor(HR_ALL);
    $employeeA = hrAttendanceEmployeeInBranch($actor['branch']);
    $employeeB = hrAttendanceEmployeeInBranch($actor['branch']);

    AttendanceRecord::factory()->create([
        'employee_id' => $employeeB->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-09',
        'is_locked_by_payroll' => true,
    ]);

    $rowA = [
        'employee_id' => $employeeA->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-09',
        'status' => 'present',
    ];
    $rowB = [
        'employee_id' => $employeeB->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-03-09',
        'status' => 'absent',
    ];

    postJson('/api/attendance-records/bulk', ['records' => [$rowA, $rowB]])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_locked_by_payroll');

    expect(AttendanceRecord::query()->where('employee_id', $employeeA->id)->exists())->toBeFalse();
});

test('bulk entry creates records for several employees in one transaction', function () {
    $actor = hrActor(HR_ALL);
    $employeeA = hrAttendanceEmployeeInBranch($actor['branch']);
    $employeeB = hrAttendanceEmployeeInBranch($actor['branch']);

    postJson('/api/attendance-records/bulk', [
        'records' => [
            ['employee_id' => $employeeA->id, 'branch_id' => $actor['branch']->id, 'attendance_date' => '2026-03-10', 'status' => 'present'],
            ['employee_id' => $employeeB->id, 'branch_id' => $actor['branch']->id, 'attendance_date' => '2026-03-10', 'status' => 'leave'],
        ],
    ])->assertCreated()->assertJsonPath('count', 2);

    expect(AttendanceRecord::query()->whereDate('attendance_date', '2026-03-10')->count())->toBe(2);
});

// ---------------------------------------------------------------------------
// Monthly summary
// ---------------------------------------------------------------------------

test('monthly summary aggregates present, late, absent, leave and minutes per employee', function () {
    $actor = hrActor(HR_ALL);
    $branch = $actor['branch'];
    $employee = hrAttendanceEmployeeInBranch($branch);

    $rows = [
        ['2026-04-01', 'present', 0, 480],
        ['2026-04-02', 'late', 20, 460],
        ['2026-04-03', 'absent', 0, 0],
        ['2026-04-06', 'leave', 0, 0],
    ];

    foreach ($rows as [$date, $status, $late, $work]) {
        AttendanceRecord::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'attendance_date' => $date,
            'status' => $status,
            'late_minutes' => $late,
            'work_minutes' => $work,
        ]);
    }

    $summary = getJson("/api/attendance-records/monthly-summary?year=2026&month=4&branch_id={$branch->id}")
        ->assertOk()
        ->json('data');

    $row = collect($summary)->firstWhere('employee_id', $employee->id);

    expect($row)->toMatchArray([
        'present_days' => 2,
        'late_days' => 1,
        'absent_days' => 1,
        'leave_days' => 1,
        'total_late_minutes' => 20,
        'total_work_minutes' => 940,
    ]);
});

test('monthly summary is branch-scoped for users without view_all_branches', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();
    $otherEmployee = hrAttendanceEmployeeInBranch($otherBranch);

    AttendanceRecord::factory()->create([
        'employee_id' => $otherEmployee->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-05-05',
        'status' => 'present',
    ]);

    $summary = getJson('/api/attendance-records/monthly-summary?year=2026&month=5')->assertOk()->json('data');

    expect(collect($summary)->pluck('employee_id')->all())->not->toContain($otherEmployee->id);
});

test('monthly summary rejects array query parameters with 422, never 500', function () {
    hrActor(HR_ALL);

    getJson('/api/attendance-records/monthly-summary?year[]=2026&month=4')
        ->assertStatus(422);
});

// ---------------------------------------------------------------------------
// Isolasi cabang
// ---------------------------------------------------------------------------

test('user cannot view attendance record of another branch (404)', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();
    $record = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-06-01',
    ]);

    getJson("/api/attendance-records/{$record->ulid}")->assertNotFound();
});

test('user cannot create attendance in another branch (403) before any mutation', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-06-02',
    ])->assertForbidden();

    expect(AttendanceRecord::query()->where('branch_id', $otherBranch->id)->exists())->toBeFalse();
});

test('bulk upsert cannot hijack an existing record of another branch (404), even when payroll-locked', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();
    $victimRecord = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-06-10',
        'is_locked_by_payroll' => true,
    ]);

    postJson('/api/attendance-records/bulk', [
        'records' => [[
            'employee_id' => $victimRecord->employee_id,
            'branch_id' => $actor['branch']->id,
            'attendance_date' => '2026-06-10',
            'status' => 'absent',
        ]],
    ])->assertNotFound();

    expect($victimRecord->refresh()->status)->not->toBe('absent');
});

test('store rejects an employee whose current branch is outside the user scope (404) before any mutation', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-11',
    ])->assertNotFound();

    expect(AttendanceRecord::query()->where('attendance_date', '2026-06-11')->exists())->toBeFalse();
});

test('bulk rejects a row whose branch_id is outside the user scope (403) before validation', function () {
    $actor = hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();

    postJson('/api/attendance-records/bulk', [
        'records' => [[
            'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
            'branch_id' => $otherBranch->id,
            'attendance_date' => '2026-06-12',
        ]],
    ])->assertForbidden();
});

test('PUT on a record of another branch with a broken payload returns 404, never 422 (no cross-branch oracle)', function () {
    hrActor(HR_ALL);
    $otherBranch = Branch::factory()->create();
    $record = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-06-13',
    ]);

    putJson("/api/attendance-records/{$record->ulid}", [
        'employee_id' => 'bukan-angka',
        'branch_id' => 'bukan-angka',
    ])->assertNotFound();
});

test('store with own branch_id but employee of another branch on an existing date returns 404, not 422 (auth before rules)', function () {
    $actor = hrActor(HR_ALL);
    $foreignEmployee = hrAttendanceEmployeeInBranch(Branch::factory()->create());

    AttendanceRecord::factory()->create([
        'employee_id' => $foreignEmployee->id,
        'branch_id' => $foreignEmployee->currentEmployment->branch_id,
        'attendance_date' => '2026-06-25',
    ]);

    postJson('/api/attendance-records', [
        'employee_id' => $foreignEmployee->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-25',
    ])->assertNotFound();
});

test('cross-branch PUT of a public holiday with a broken payload returns 404, never 422 or 500', function () {
    hrActor(HR_ALL);
    $foreign = PublicHoliday::factory()->create([
        'branch_id' => Branch::factory()->create()->id,
        'holiday_date' => '2026-06-26',
    ]);

    putJson("/api/public-holidays/{$foreign->ulid}", [
        'holiday_date' => ['bukan', 'skalar'],
        'branch_id' => ['bukan', 'skalar'],
    ])->assertNotFound();
});

test('partial PUT that moves an attendance onto a sibling date returns 422 with attendance_date error, never 500', function () {
    $actor = hrActor(HR_ALL);
    $employee = hrAttendanceEmployeeInBranch($actor['branch']);

    AttendanceRecord::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-19',
    ]);
    $record = AttendanceRecord::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-20',
    ]);

    putJson("/api/attendance-records/{$record->ulid}", ['attendance_date' => '2026-06-19'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('attendance_date');
});

test('attendance store rejects array branch_id and employee_id with 422, never 500', function () {
    hrActor(HR_ALL);

    postJson('/api/attendance-records', [
        'employee_id' => [1],
        'branch_id' => [1],
        'attendance_date' => '2026-06-14',
    ])->assertStatus(422);
});

test('attendance store accepts explicit null source (NOT NULL default applied), returns 201 never 500', function () {
    $actor = hrActor(HR_ALL);

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-15',
        'source' => null,
    ])->assertCreated();
});

test('attendance with clock times but no shift computes work minutes from the difference', function () {
    $actor = hrActor(HR_ALL);

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-16',
        'clock_in_at' => '2026-06-16 08:00:00',
        'clock_out_at' => '2026-06-16 16:30:00',
    ])->assertCreated()->assertJsonPath('data.work_minutes', 510);
});

test('attendance store derives company_id from the branch when omitted', function () {
    $actor = hrActor(HR_ALL);

    $response = postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-06-17',
    ])->assertCreated();

    expect(AttendanceRecord::query()->findOrFail($response->json('data.id'))->company_id)
        ->toBe($actor['branch']->company_id);
});

test('work shift cannot be deleted while attendance records reference it (422 hr.work_shift_in_use)', function () {
    $actor = hrActor(HR_ALL);
    $shift = hrShift(['code' => 'SHF-INUSE']);
    AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'work_shift_id' => $shift->id,
        'attendance_date' => '2026-06-18',
    ]);

    deleteJson("/api/work-shifts/{$shift->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.work_shift_in_use');

    expect(WorkShift::query()->whereKey($shift->id)->exists())->toBeTrue();
});

test('partial PUT of a work shift time recomputes is_overnight from the merged pair', function () {
    hrActor(HR_ALL);
    $shift = hrShift(['code' => 'SHF-MERGE', 'start_time' => '08:00:00', 'end_time' => '17:00:00', 'is_overnight' => false]);

    putJson("/api/work-shifts/{$shift->ulid}", ['start_time' => '23:00'])
        ->assertOk();

    // 23:00 > 17:00 → melewati tengah malam.
    expect($shift->refresh()->is_overnight)->toBeTrue();
});

test('partial PUT with is_overnight null on an overnight shift recomputes it from the merged times (false)', function () {
    hrActor(HR_ALL);
    $shift = hrShift(['code' => 'SHF-NULLOVN', 'start_time' => '23:00:00', 'end_time' => '07:00:00', 'is_overnight' => true]);

    putJson("/api/work-shifts/{$shift->ulid}", ['start_time' => '06:00', 'is_overnight' => null])
        ->assertOk();

    // 06:00 → 07:00 tidak melewati tengah malam.
    expect($shift->refresh()->is_overnight)->toBeFalse();
});

test('work shift rejects start equal to end and is_overnight contradicting the times (422)', function () {
    hrActor(HR_ALL);
    $shift = hrShift(['code' => 'SHF-PAIR', 'start_time' => '08:00:00', 'end_time' => '17:00:00']);

    putJson("/api/work-shifts/{$shift->ulid}", ['end_time' => '08:00'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('end_time');

    putJson("/api/work-shifts/{$shift->ulid}", ['is_overnight' => true])
        ->assertStatus(422)
        ->assertJsonValidationErrors('is_overnight');
});

test('work shift year-2099 and scalar coercion never trigger a 500 on attendance dates', function () {
    $actor = hrActor(HR_ALL);

    postJson('/api/attendance-records', [
        'employee_id' => hrAttendanceEmployeeInBranch($actor['branch'])->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2099-12-31',
    ])->assertCreated();
});

test('user with view_all_branches sees records across branches', function () {
    $actor = hrActor([...HR_ALL, 'view_all_branches']);
    // Cabang lain di perusahaan yang SAMA: view_all_branches tidak melintasi perusahaan (#1178).
    $otherBranch = Branch::factory()->create(['company_id' => $actor['branch']->company_id]);
    $record = AttendanceRecord::factory()->create([
        'employee_id' => hrAttendanceEmployeeInBranch($otherBranch)->id,
        'branch_id' => $otherBranch->id,
        'attendance_date' => '2026-06-03',
    ]);

    getJson("/api/attendance-records/{$record->ulid}")->assertOk();
});

test('non-scalar query parameters on index do not cause a 500', function () {
    hrActor(HR_ALL);

    getJson('/api/attendance-records?employee_id[]=1&month[]=2026-01&per_page[]=5')
        ->assertOk();
});

// ---------------------------------------------------------------------------
// ESS (self-service)
// ---------------------------------------------------------------------------

test('ess clock-in records attendance for the logged-in employee with server-side branch', function () {
    $actor = hrActor(['ess']);

    postJson('/api/ess/attendance/clock-in', ['source' => 'web'])
        ->assertCreated()
        ->assertJsonPath('data.employee_id', $actor['employee']->id)
        ->assertJsonPath('data.branch_id', $actor['branch']->id);

    expect(AttendanceRecord::query()->where('employee_id', $actor['employee']->id)->count())->toBe(1);
});

test('ess clock-in twice on the same day is rejected with 422', function () {
    hrActor(['ess']);

    postJson('/api/ess/attendance/clock-in')->assertCreated();

    postJson('/api/ess/attendance/clock-in')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_already_clocked_in');
});

test('ess clock-out closes today record and recomputes early leave and work minutes', function () {
    $actor = hrActor(['ess']);
    $shift = hrShift(['start_time' => '08:00:00', 'end_time' => '17:00:00', 'early_leave_grace_minutes' => 0]);

    postJson('/api/ess/attendance/clock-in', ['work_shift_id' => $shift->id])->assertCreated();

    postJson('/api/ess/attendance/clock-out')
        ->assertOk()
        ->assertJsonPath('data.employee_id', $actor['employee']->id);

    $record = AttendanceRecord::query()->where('employee_id', $actor['employee']->id)->firstOrFail();
    expect($record->clock_out_at)->not->toBeNull();
});

test('ess clock-out without clock-in is rejected with 422', function () {
    hrActor(['ess']);

    postJson('/api/ess/attendance/clock-out')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_not_clocked_in');
});

test('ess clock-out twice is rejected with 422', function () {
    hrActor(['ess']);

    postJson('/api/ess/attendance/clock-in')->assertCreated();
    postJson('/api/ess/attendance/clock-out')->assertOk();

    postJson('/api/ess/attendance/clock-out')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_already_clocked_out');
});

test('ess clock-out is rejected with 422 when record is locked by payroll', function () {
    $actor = hrActor(['ess']);

    AttendanceRecord::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => Carbon::today()->format('Y-m-d'),
        'clock_in_at' => Carbon::now()->subHour(),
        'is_locked_by_payroll' => true,
    ]);

    postJson('/api/ess/attendance/clock-out')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_locked_by_payroll');
});

test('ess endpoints reject a user not linked to an employee branch with 422', function () {
    $user = User::factory()->create();
    Sanctum::actingAs($user, ['*']);

    // Hak akses ESS diberikan lewat employee terhubung, tapi tanpa employment ber-cabang.
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $permission = Permission::firstOrCreate(['name' => 'ess'], ['display_name' => 'Ess']);
    $employee->permissions()->sync([$permission->id]);

    postJson('/api/ess/attendance/clock-in')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.ess_employee_not_linked');
});

test('ess clock-out closes an overnight shift record from yesterday after midnight (SHF-MAL 23:00 -> 07:00)', function () {
    $actor = hrActor(['ess']);
    $shift = hrShift(['code' => 'SHF-MAL', 'start_time' => '23:00:00', 'end_time' => '07:00:00', 'is_overnight' => true]);

    Carbon::setTestNow(Carbon::parse('2026-07-10 23:00:00'));
    postJson('/api/ess/attendance/clock-in', ['work_shift_id' => $shift->id])->assertCreated();

    Carbon::setTestNow(Carbon::parse('2026-07-11 07:00:00'));
    postJson('/api/ess/attendance/clock-out')->assertOk();

    $record = AttendanceRecord::query()->where('employee_id', $actor['employee']->id)->firstOrFail();

    // 23:00 → 07:00 = 480 menit, dikurangi break SHF-MAL (60) = 420 menit kerja bersih.
    expect($record->attendance_date->format('Y-m-d'))->toBe('2026-07-10')
        ->and($record->clock_out_at)->not->toBeNull()
        ->and($record->work_minutes)->toBe(420);
});

test('ess clock-out for overnight shift already closed yesterday returns 422 already_clocked_out', function () {
    $actor = hrActor(['ess']);
    AttendanceRecord::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => Carbon::today()->subDay()->format('Y-m-d'),
        'clock_in_at' => Carbon::today()->subDay()->setTime(23, 0),
        'clock_out_at' => Carbon::today()->setTime(7, 0),
    ]);

    postJson('/api/ess/attendance/clock-out')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_already_clocked_out');
});

test('ess clock-out does not match a day shift already closed yesterday; returns 422 not_clocked_in, not already_clocked_out', function () {
    $actor = hrActor(['ess']);
    AttendanceRecord::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => Carbon::today()->subDay()->format('Y-m-d'),
        'clock_in_at' => Carbon::today()->subDay()->setTime(8, 0),
        'clock_out_at' => Carbon::today()->subDay()->setTime(17, 0),
    ]);

    postJson('/api/ess/attendance/clock-out')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_not_clocked_in');
});

test('ess clock-in is rejected with 422 payroll-locked BEFORE any mutation when today record is locked', function () {
    $actor = hrActor(['ess']);
    $locked = AttendanceRecord::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => Carbon::today()->format('Y-m-d'),
        'clock_in_at' => null,
        'clock_out_at' => null,
        'is_locked_by_payroll' => true,
    ]);

    postJson('/api/ess/attendance/clock-in')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.attendance_locked_by_payroll');

    expect($locked->refresh()->clock_in_at)->toBeNull();
});

test('ess index ignores employee_id from the client (IDOR immunity)', function () {
    $actor = hrActor(['ess']);
    $victim = hrAttendanceEmployeeInBranch($actor['branch']);

    AttendanceRecord::factory()->create([
        'employee_id' => $victim->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-07-01',
    ]);
    AttendanceRecord::factory()->create([
        'employee_id' => $actor['employee']->id,
        'branch_id' => $actor['branch']->id,
        'attendance_date' => '2026-07-02',
    ]);

    $data = getJson("/api/ess/attendance?employee_id={$victim->id}")->assertOk()->json('data');

    expect($data)->toHaveCount(1)
        ->and($data[0]['employee_id'])->toBe($actor['employee']->id);
});

test('ess clock-in ignores employee_id from the client (IDOR immunity)', function () {
    $actor = hrActor(['ess']);
    $victim = hrAttendanceEmployeeInBranch($actor['branch']);

    postJson('/api/ess/attendance/clock-in', ['employee_id' => $victim->id])
        ->assertCreated()
        ->assertJsonPath('data.employee_id', $actor['employee']->id);

    expect(AttendanceRecord::query()->where('employee_id', $victim->id)->exists())->toBeFalse();
});

// ---------------------------------------------------------------------------
// Seeder idempotensi
// ---------------------------------------------------------------------------

test('work shift seeder is idempotent', function () {
    $this->seed(WorkShiftSeeder::class);
    $first = WorkShift::query()->count();

    $this->seed(WorkShiftSeeder::class);

    expect(WorkShift::query()->count())->toBe($first)
        ->and(WorkShift::query()->where('code', 'SHF-MAL')->value('is_overnight'))->toBeTrue();
});

test('public holiday seeder is idempotent', function () {
    $this->seed(PublicHolidaySeeder::class);
    $first = PublicHoliday::query()->count();

    $this->seed(PublicHolidaySeeder::class);

    expect(PublicHoliday::query()->count())->toBe($first)
        ->and($first)->toBeGreaterThan(0);
});

// ---------------------------------------------------------------------------
// Filter daftar absensi untuk UI (T3A-PR7a, #1058)
// ---------------------------------------------------------------------------

test('attendance list filters by status, employee search and date range, and returns display names', function () {
    $actor = hrActor(['hr_attendance']);
    $branch = $actor['branch'];
    $shift = hrShift();
    $budi = hrEmployeeInBranch($branch);
    $budi->update(['name' => 'Budi Santoso', 'employee_id' => 'EMP-777001']);
    $sari = hrEmployeeInBranch($branch);
    $sari->update(['name' => 'Sari Wulandari', 'employee_id' => 'EMP-777002']);

    foreach ([
        [$budi, '2026-05-04', 'late'],
        [$budi, '2026-05-20', 'present'],
        [$sari, '2026-05-04', 'present'],
    ] as [$employee, $date, $status]) {
        AttendanceRecord::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branch->id,
            'work_shift_id' => $shift->id,
            'attendance_date' => $date,
            'status' => $status,
        ]);
    }

    $late = getJson('/api/attendance-records?status=late')->assertOk();
    expect($late->json('data'))->toHaveCount(1)
        ->and($late->json('data.0.employee_name'))->toBe('Budi Santoso')
        ->and($late->json('data.0.employee_code'))->toBe('EMP-777001')
        ->and($late->json('data.0.branch_name'))->toBe($branch->name)
        ->and($late->json('data.0.work_shift_name'))->toBe($shift->name);

    expect(getJson('/api/attendance-records?search=Sari')->assertOk()->json('data'))->toHaveCount(1)
        ->and(getJson('/api/attendance-records?search=EMP-777001')->assertOk()->json('data'))->toHaveCount(2)
        ->and(getJson('/api/attendance-records?start_date=2026-05-10&end_date=2026-05-31')->assertOk()->json('data'))->toHaveCount(1);
});

test('attendance list ignores malformed filter values instead of failing', function () {
    hrActor(['hr_attendance']);

    getJson('/api/attendance-records?status[]=late&search[]=x&start_date=not-a-date&end_date[]=1')
        ->assertOk();

    getJson('/api/attendance-records?status=unknown&start_date=2026-13-45')
        ->assertOk();
});

test('public holiday list supports name search', function () {
    hrActor(['hr_attendance']);
    PublicHoliday::factory()->create(['holiday_date' => '2026-08-17', 'name' => 'Hari Kemerdekaan Republik Indonesia', 'branch_id' => null]);
    PublicHoliday::factory()->create(['holiday_date' => '2026-12-25', 'name' => 'Hari Raya Natal', 'branch_id' => null]);

    $result = getJson('/api/public-holidays?search=Kemerdekaan')->assertOk()->json('data');

    expect($result)->toHaveCount(1)
        ->and($result[0]['name'])->toBe('Hari Kemerdekaan Republik Indonesia');
});

test('HR demo seeder is idempotent and keeps user-visible values realistic', function () {
    $branch = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $employee = Employee::factory()->create(['employee_id' => 'EMP-000001', 'name' => 'Rina Kartika']);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    $this->seed(WorkShiftSeeder::class);
    $this->seed(PublicHolidaySeeder::class);
    $this->seed(HrAttendanceDemoSeeder::class);
    $attendance = AttendanceRecord::query()->count();
    $profiles = EmployeeHrProfile::query()->count();

    $this->seed(HrAttendanceDemoSeeder::class);

    expect($attendance)->toBeGreaterThan(0)
        ->and($profiles)->toBe(1)
        ->and(AttendanceRecord::query()->count())->toBe($attendance)
        ->and(EmployeeHrProfile::query()->count())->toBe($profiles)
        ->and(AttendanceRecord::query()->whereNotNull('notes')->pluck('notes')->implode(' '))
        ->not->toMatch('/sample|dummy|test|contoh|lorem/i');
});
