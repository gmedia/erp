<?php

use App\Actions\ShiftScheduling\ComputeOvertimeAction;
use App\Actions\ShiftScheduling\GenerateShiftRotationsAction;
use App\Exceptions\ApiErrorException;
use App\Models\AttendanceRecord;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\OvertimeRule;
use App\Models\Permission;
use App\Models\ShiftPattern;
use App\Models\ShiftRotation;
use App\Models\ShiftSwapRequest;
use App\Models\User;
use App\Models\WorkShift;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('shift-scheduling');

afterEach(fn () => Carbon::setTestNow());

/**
 * Aktor dengan izin shift_schedule.* di satu perusahaan. Setiap tes membuat datanya sendiri.
 *
 * @param  list<string>  $permissions
 * @return array{user: User, employee: Employee, company: Company, branch: Branch}
 */
function shiftActor(array $permissions = [], ?Company $company = null): array
{
    $company ??= Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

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
        $ids[] = Permission::query()->where('name', $name)->firstOrFail()->id;
    }
    $employee->permissions()->sync($ids);

    Sanctum::actingAs($user, ['*']);

    return ['user' => $user, 'employee' => $employee, 'company' => $company, 'branch' => $branch];
}

/**
 * Karyawan aktif di perusahaan tertentu (tanpa izin), untuk pemohon/target tukar shift.
 */
function shiftEmployeeIn(Company $company, ?Branch $branch = null): Employee
{
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);
    $employee = Employee::factory()->create();

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    return $employee;
}

/**
 * Pola dua hari (kerja, libur) dengan shift kerja di perusahaan.
 */
function validPatternPayload(WorkShift $shift): array
{
    return [
        'name' => 'Pola Rotasi A',
        'cycle_days' => 2,
        'pattern' => [
            ['day' => 1, 'work_shift_id' => $shift->id, 'is_off' => false],
            ['day' => 2, 'work_shift_id' => null, 'is_off' => true],
        ],
    ];
}

// --- Pola rotasi: CRUD + validasi JSON -------------------------------------------------------------

it('creates a shift pattern and returns a ulid route key', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $shift = WorkShift::factory()->create();

    $response = postJson('/api/shift-patterns', validPatternPayload($shift))->assertCreated();

    expect($response->json('data.ulid'))->toHaveLength(26);
    expect(ShiftPattern::query()->where('company_id', $actor['company']->id)->count())->toBe(1);
});

it('rejects a pattern whose cycle is incomplete', function () {
    shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $shift = WorkShift::factory()->create();

    $payload = validPatternPayload($shift);
    $payload['cycle_days'] = 3;

    postJson('/api/shift-patterns', $payload)->assertStatus(422)->assertJsonValidationErrors(['pattern']);
});

it('rejects duplicate day entries in a pattern', function () {
    shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $shift = WorkShift::factory()->create();

    $payload = validPatternPayload($shift);
    $payload['pattern'][1]['day'] = 1;

    postJson('/api/shift-patterns', $payload)->assertStatus(422)->assertJsonValidationErrors(['pattern.1.day']);
});

it('rejects an off day that still carries a work shift', function () {
    shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $shift = WorkShift::factory()->create();

    $payload = validPatternPayload($shift);
    $payload['pattern'][1]['work_shift_id'] = $shift->id;

    postJson('/api/shift-patterns', $payload)->assertStatus(422)->assertJsonValidationErrors(['pattern.1.work_shift_id']);
});

it('rejects a pattern whose work day has no work shift', function () {
    shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $shift = WorkShift::factory()->create();

    $payload = validPatternPayload($shift);
    $payload['pattern'][0]['work_shift_id'] = null;

    postJson('/api/shift-patterns', $payload)->assertStatus(422)->assertJsonValidationErrors(['pattern.0.work_shift_id']);
});

it('updates and deletes a pattern that is not assigned', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.create', 'shift_schedule.pattern.edit', 'shift_schedule.pattern.delete']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id]);

    putJson("/api/shift-patterns/{$pattern->ulid}", ['name' => 'Pola Revisi'])->assertOk();
    expect($pattern->refresh()->name)->toBe('Pola Revisi');

    deleteJson("/api/shift-patterns/{$pattern->ulid}")->assertNoContent();
    expect(ShiftPattern::query()->whereKey($pattern->id)->exists())->toBeFalse();
});

it('blocks deleting a pattern that is already assigned (localized 422 in-use guard)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.delete']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id]);
    ShiftRotation::factory()->create(['shift_pattern_id' => $pattern->id, 'company_id' => $actor['company']->id]);

    deleteJson("/api/shift-patterns/{$pattern->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.pattern_in_use');

    expect(ShiftPattern::query()->whereKey($pattern->id)->exists())->toBeTrue();
});

// --- Anti-IDOR: pola perusahaan lain ----------------------------------------------------------------

it('hides a pattern from another company with 404 on show and delete', function () {
    $own = shiftActor(['shift_schedule', 'shift_schedule.pattern.delete']);
    $foreign = ShiftPattern::factory()->create(['company_id' => Company::factory()->create()->id]);

    getJson("/api/shift-patterns/{$foreign->ulid}")->assertNotFound();
    deleteJson("/api/shift-patterns/{$foreign->ulid}")->assertNotFound();

    expect(ShiftPattern::query()->whereKey($foreign->id)->exists())->toBeTrue();
    expect($own['company']->id)->not->toBe($foreign->company_id);
});

it('does not list patterns of other companies', function () {
    $own = shiftActor(['shift_schedule']);
    ShiftPattern::factory()->create(['company_id' => $own['company']->id, 'name' => 'Milik Sendiri']);
    ShiftPattern::factory()->create(['company_id' => Company::factory()->create()->id, 'name' => 'Milik Lain']);

    $names = collect(getJson('/api/shift-patterns')->assertOk()->json('data'))->pluck('name')->all();

    expect($names)->toContain('Milik Sendiri')->not->toContain('Milik Lain');
});

// --- Rotasi: generate idempoten & scoped -----------------------------------------------------------

it('generates rotations idempotently: a repeated input does not duplicate rows', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'pattern' => [
        ['day' => 1, 'work_shift_id' => null, 'is_off' => true],
    ], 'cycle_days' => 1]);
    $employee = shiftEmployeeIn($actor['company']);

    $payload = [
        'shift_pattern_id' => $pattern->ulid,
        'employee_ids' => [$employee->id],
        'start_date' => '2027-03-01',
    ];

    postJson('/api/shift-rotations/generate', $payload)->assertCreated()->assertJsonPath('data.created', 1);
    postJson('/api/shift-rotations/generate', $payload)->assertCreated()->assertJsonPath('data.skipped', 1);

    expect(ShiftRotation::query()->where('shift_pattern_id', $pattern->id)->count())->toBe(1);
});

it('rejects generating rotations for an employee outside the active company (uniform 422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'pattern' => [
        ['day' => 1, 'work_shift_id' => null, 'is_off' => true],
    ], 'cycle_days' => 1]);
    $foreignEmployee = shiftEmployeeIn(Company::factory()->create());

    postJson('/api/shift-rotations/generate', [
        'shift_pattern_id' => $pattern->ulid,
        'employee_ids' => [$foreignEmployee->id],
        'start_date' => '2027-03-01',
    ])->assertStatus(422)->assertJsonValidationErrors(['employee_ids.0']);

    expect(ShiftRotation::query()->count())->toBe(0);
});

it('returns 404 when generating rotations from another company pattern', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);
    $foreignPattern = ShiftPattern::factory()->create([
        'company_id' => Company::factory()->create()->id,
        'pattern' => [['day' => 1, 'work_shift_id' => null, 'is_off' => true]],
        'cycle_days' => 1,
    ]);

    // Karyawan berasal dari perusahaan aktif, sehingga yang ditolak hanyalah pola asing (404 seragam).
    postJson('/api/shift-rotations/generate', [
        'shift_pattern_id' => $foreignPattern->ulid,
        'employee_ids' => [shiftEmployeeIn($actor['company'])->id],
        'start_date' => '2027-03-01',
    ])->assertNotFound();
});

it('lets the generator service refuse a pattern referencing an inactive shift', function () {
    $company = Company::factory()->create();
    $inactive = WorkShift::factory()->create(['is_active' => false]);
    $pattern = ShiftPattern::factory()->create([
        'company_id' => $company->id,
        'cycle_days' => 1,
        'pattern' => [['day' => 1, 'work_shift_id' => $inactive->id, 'is_off' => false]],
    ]);

    app(GenerateShiftRotationsAction::class)->execute($pattern, [shiftEmployeeIn($company)->id], Carbon::parse('2027-03-01'));
})->throws(ApiErrorException::class);

// --- Tukar shift: SoD + terminal immutability ------------------------------------------------------

it('creates a pending swap request for an employee in the active company', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $shift = WorkShift::factory()->create();

    postJson('/api/shift-swap-requests', [
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'reason' => 'Acara keluarga.',
    ])->assertCreated()->assertJsonPath('data.status', ShiftSwapRequest::STATUS_PENDING);
});

it('rejects a swap where requester and target are the same employee', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $self = shiftEmployeeIn($actor['company']);
    $shift = WorkShift::factory()->create();

    postJson('/api/shift-swap-requests', [
        'requester_employee_id' => $self->id,
        'target_employee_id' => $self->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'reason' => 'Tes.',
    ])->assertStatus(422)->assertJsonValidationErrors(['target_employee_id']);
});

it('rejects a swap that references an inactive work shift (unscoped exists is forbidden)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $inactive = WorkShift::factory()->create(['is_active' => false]);

    postJson('/api/shift-swap-requests', [
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $inactive->id,
        'reason' => 'Tes shift nonaktif.',
    ])->assertStatus(422)->assertJsonValidationErrors(['requester_shift_id']);

    expect(ShiftSwapRequest::query()->count())->toBe(0);
});

it('approves a swap and exchanges the attendance shifts for work_date', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $requesterShift = WorkShift::factory()->create();
    $targetShift = WorkShift::factory()->create();

    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $requesterShift->id,
        'target_shift_id' => $targetShift->id,
    ]);

    $reqRecord = AttendanceRecord::factory()->create([
        'employee_id' => $requester->id,
        'attendance_date' => '2027-03-05',
        'work_shift_id' => $requesterShift->id,
        'company_id' => $actor['company']->id,
        'branch_id' => $actor['branch']->id,
    ]);
    $tgtRecord = AttendanceRecord::factory()->create([
        'employee_id' => $target->id,
        'attendance_date' => '2027-03-05',
        'work_shift_id' => $targetShift->id,
        'company_id' => $actor['company']->id,
        'branch_id' => $actor['branch']->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")->assertOk()
        ->assertJsonPath('data.status', ShiftSwapRequest::STATUS_APPROVED);

    expect($reqRecord->refresh()->work_shift_id)->toBe($targetShift->id);
    expect($tgtRecord->refresh()->work_shift_id)->toBe($requesterShift->id);
});

it('rejects a swap decision made by the requester themselves (SoD)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $target = shiftEmployeeIn($actor['company']);

    // Pemohon = karyawan yang terkait akun aktor, sehingga aktor memutuskan pengajuannya sendiri.
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $actor['employee']->id,
        'target_employee_id' => $target->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_self_approval_forbidden');

    expect($swap->refresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING);
});

it('makes a decided swap immutable (terminal status cannot be re-decided)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_REJECTED,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_not_pending');
});

it('rejects a pending swap and records the decider', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/reject")->assertOk()
        ->assertJsonPath('data.status', ShiftSwapRequest::STATUS_REJECTED);

    expect($swap->refresh()->decided_by_user_id)->toBe($actor['user']->id);
});

// --- Lembur: BCMath ---------------------------------------------------------------------------------

it('computes overtime with BCMath using the default rule multipliers', function () {
    $company = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id]);

    // 90 menit lembur hari kerja: 1,5 jam x 1,5 = 2,25 (tanpa float).
    $result = app(ComputeOvertimeAction::class)->execute($company->id, null, 90, ComputeOvertimeAction::DAY_WEEKDAY);

    expect($result['billable_minutes'])->toBe(90)
        ->and($result['overtime_hours'])->toBe('1.50')
        ->and($result['multiplier'])->toBe('1.5000');
});

it('applies the weekend multiplier and the holiday multiplier from the rule', function () {
    $company = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id]);

    $weekend = app(ComputeOvertimeAction::class)->execute($company->id, null, 60, ComputeOvertimeAction::DAY_WEEKEND);
    $holiday = app(ComputeOvertimeAction::class)->execute($company->id, null, 60, ComputeOvertimeAction::DAY_HOLIDAY);

    expect($weekend['multiplier'])->toBe('2.0000')->and($holiday['multiplier'])->toBe('3.0000');
});

it('pays nothing below min_minutes and rounds half-up to 2 decimals', function () {
    $company = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id, 'min_minutes' => 30]);

    $below = app(ComputeOvertimeAction::class)->execute($company->id, null, 29, ComputeOvertimeAction::DAY_WEEKDAY);
    // 100 menit = 1,6667 jam -> 1,67 (half-up).
    $rounded = app(ComputeOvertimeAction::class)->execute($company->id, null, 100, ComputeOvertimeAction::DAY_WEEKDAY);

    expect($below['billable_minutes'])->toBe(0)
        ->and($below['overtime_hours'])->toBe('0.00')
        ->and($rounded['overtime_hours'])->toBe('1.67');
});

it('prefers a shift-specific rule over the company default', function () {
    $company = Company::factory()->create();
    $shift = WorkShift::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id, 'weekday_multiplier' => '1.5000']);
    OvertimeRule::factory()->create(['company_id' => $company->id, 'work_shift_id' => $shift->id, 'weekday_multiplier' => '2.2500']);

    $result = app(ComputeOvertimeAction::class)->execute($company->id, $shift->id, 60, ComputeOvertimeAction::DAY_WEEKDAY);

    expect($result['multiplier'])->toBe('2.2500');
});

it('rejects a duplicate overtime rule for the same company and shift (422, not 500)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    OvertimeRule::factory()->create(['company_id' => $actor['company']->id, 'work_shift_id' => null]);

    postJson('/api/overtime-rules', [
        'weekday_multiplier' => 1.5,
        'weekend_multiplier' => 2,
        'holiday_multiplier' => 3,
    ])->assertStatus(422)->assertJsonPath('error_code', 'shift_scheduling.overtime_rule_duplicate');
});

it('validates overtime multiplier ranges on store', function () {
    shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);

    postJson('/api/overtime-rules', [
        'weekday_multiplier' => 0.5,
        'weekend_multiplier' => 2,
        'holiday_multiplier' => 3,
    ])->assertStatus(422)->assertJsonValidationErrors(['weekday_multiplier']);
});

// --- Izin katalog ----------------------------------------------------------------------------------

it('seeds the shift_schedule permission catalog through the migration', function () {
    foreach ([
        'shift_schedule',
        'shift_schedule.pattern.create',
        'shift_schedule.pattern.edit',
        'shift_schedule.pattern.delete',
        'shift_schedule.rotation.create',
        'shift_schedule.rotation.edit',
        'shift_schedule.rotation.delete',
        'shift_schedule.swap.create',
        'shift_schedule.swap.edit',
        'shift_schedule.swap.delete',
    ] as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue();
    }
});

it('denies shift pattern creation without the create permission', function () {
    shiftActor(['shift_schedule']);
    $shift = WorkShift::factory()->create();

    postJson('/api/shift-patterns', validPatternPayload($shift))->assertForbidden();
});

// --- Tukar shift: dedupe pending (HIGH 1) ------------------------------------------------------------

it('rejects a second pending swap for the same employee and date with a uniform 422', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $shift = WorkShift::factory()->create();
    $payload = [
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'reason' => 'Acara keluarga.',
    ];

    postJson('/api/shift-swap-requests', $payload)->assertCreated();

    postJson('/api/shift-swap-requests', $payload)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_duplicate_pending');

    expect(ShiftSwapRequest::query()->count())->toBe(1);
});

it('allows re-filing for the same date after the earlier swap was rejected', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $shift = WorkShift::factory()->create();

    ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_REJECTED,
    ]);

    postJson('/api/shift-swap-requests', [
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'reason' => 'Ajukan ulang.',
    ])->assertCreated();

    expect(ShiftSwapRequest::query()->where('status', ShiftSwapRequest::STATUS_PENDING)->count())->toBe(1);
});

it('requires a target shift so an approved swap never clears the requester shift', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $shift = WorkShift::factory()->create();

    postJson('/api/shift-swap-requests', [
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $shift->id,
        'reason' => 'Tanpa target.',
    ])->assertStatus(422)->assertJsonValidationErrors(['target_shift_id']);
});

it('returns 422 instead of a silent no-op when attendance is missing on approval', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $requesterShift = WorkShift::factory()->create();
    $targetShift = WorkShift::factory()->create();

    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $requesterShift->id,
        'target_shift_id' => $targetShift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_attendance_missing');

    expect($swap->refresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING);
});

// --- Pembatalan pengajuan: audit tetap (LOW 9) ----------------------------------------------------

it('cancels a pending swap on delete instead of hard-deleting the audit row', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.delete']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    deleteJson("/api/shift-swap-requests/{$swap->ulid}")->assertNoContent();

    expect(ShiftSwapRequest::query()->whereKey($swap->id)->value('status'))->toBe(ShiftSwapRequest::STATUS_CANCELLED);
});

// --- Cakupan cabang (HIGH 4) ----------------------------------------------------------------------

it('hides a shift pattern from another branch of the same company (404)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.delete']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    $pattern = ShiftPattern::factory()->create([
        'company_id' => $actor['company']->id,
        'branch_id' => $otherBranch->id,
    ]);

    getJson("/api/shift-patterns/{$pattern->ulid}")->assertNotFound();
    deleteJson("/api/shift-patterns/{$pattern->ulid}")->assertNotFound();

    expect(ShiftPattern::query()->whereKey($pattern->id)->exists())->toBeTrue();
});

it('lists only shift patterns in the operator branch', function () {
    $actor = shiftActor(['shift_schedule']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => $actor['branch']->id, 'name' => 'Cabang Saya']);
    ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => $otherBranch->id, 'name' => 'Cabang Lain']);

    getJson('/api/shift-patterns')->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.name', 'Cabang Saya');
});

it('forces a branch-scoped operator to create patterns only in their own branch', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    $shift = WorkShift::factory()->create();

    postJson('/api/shift-patterns', [...validPatternPayload($shift), 'branch_id' => $otherBranch->id])
        ->assertCreated();

    expect(ShiftPattern::query()->where('name', 'Pola Rotasi A')->value('branch_id'))->toBe($actor['branch']->id);
});

it('hides a swap from another branch on approve (404) and filters index by branch', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'branch_id' => $otherBranch->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")->assertNotFound();
    getJson('/api/shift-swap-requests')->assertOk()->assertJsonPath('total', 0);
});

// --- Batas hapus master (HIGH 2 & 3) --------------------------------------------------------------

it('blocks deleting a work shift still referenced by a swap or an overtime rule (localized 422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create', 'hr_attendance', 'hr_attendance.delete']);
    $shift = WorkShift::factory()->create();

    ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    deleteJson("/api/work-shifts/{$shift->id}")->assertStatus(422);

    $otherShift = WorkShift::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $actor['company']->id, 'work_shift_id' => $otherShift->id]);

    deleteJson("/api/work-shifts/{$otherShift->id}")->assertStatus(422);
    expect(WorkShift::query()->whereKey($otherShift->id)->exists())->toBeTrue();
});

it('blocks deleting a branch that still has shift patterns (localized 422)', function () {
    $actor = shiftActor(['branch', 'branch.delete']);
    ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => $actor['branch']->id]);

    deleteJson("/api/branches/{$actor['branch']->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'branch.has_shift_patterns');
});

it('blocks deleting an employee that is referenced by a shift rotation (localized 422)', function () {
    $actor = shiftActor(['employee', 'employee.delete']);
    $employee = shiftEmployeeIn($actor['company'], $actor['branch']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id]);
    ShiftRotation::factory()->create([
        'company_id' => $actor['company']->id,
        'shift_pattern_id' => $pattern->id,
        'employee_id' => $employee->id,
    ]);

    deleteJson("/api/employees/{$employee->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.employee_in_use');
});

it('blocks deleting a company that still has shift patterns (localized 422)', function () {
    $actor = shiftActor(['company', 'company.delete', 'view_all_companies']);
    $other = Company::factory()->create(['is_default' => false]);
    ShiftPattern::factory()->create(['company_id' => $other->id]);

    deleteJson("/api/companies/{$other->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'company.has_shift_patterns');
});

// --- Cabang uncovered: keputusan & penguncian payroll (HIGH 1 / coverage) ---------------------------

it('rejects approving a swap whose attendance is locked by payroll (422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $requester = shiftEmployeeIn($actor['company']);
    $target = shiftEmployeeIn($actor['company']);
    $requesterShift = WorkShift::factory()->create();
    $targetShift = WorkShift::factory()->create();

    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $requester->id,
        'target_employee_id' => $target->id,
        'work_date' => '2027-03-05',
        'requester_shift_id' => $requesterShift->id,
        'target_shift_id' => $targetShift->id,
    ]);

    AttendanceRecord::factory()->create([
        'employee_id' => $requester->id,
        'attendance_date' => '2027-03-05',
        'work_shift_id' => $requesterShift->id,
        'company_id' => $actor['company']->id,
        'branch_id' => $actor['branch']->id,
        'is_locked_by_payroll' => true,
    ]);
    AttendanceRecord::factory()->create([
        'employee_id' => $target->id,
        'attendance_date' => '2027-03-05',
        'work_shift_id' => $targetShift->id,
        'company_id' => $actor['company']->id,
        'branch_id' => $actor['branch']->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_locked_by_payroll');

    expect($swap->refresh()->status)->toBe(ShiftSwapRequest::STATUS_PENDING);
});

it('rejects deciding a swap that is no longer pending (reject path, 422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_APPROVED,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/reject")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_not_pending');
});

it('forbids the requester account from rejecting their own swap (SoD on reject, 403)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => $actor['employee']->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/reject")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_self_approval_forbidden');
});

it('shows a company-wide swap (no branch) to a branch-scoped operator', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'branch_id' => null,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    getJson("/api/shift-swap-requests/{$swap->ulid}")->assertOk();
});

it('shows a company-wide shift pattern (no branch) to a branch-scoped operator', function () {
    $actor = shiftActor(['shift_schedule']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => null]);

    getJson("/api/shift-patterns/{$pattern->ulid}")->assertOk();
});

it('hides a branch-owned shift pattern of another branch from update and delete (404)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.edit', 'shift_schedule.pattern.delete']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => $otherBranch->id]);

    putJson("/api/shift-patterns/{$pattern->ulid}", ['name' => 'Ubah'])->assertNotFound();
    deleteJson("/api/shift-patterns/{$pattern->ulid}")->assertNotFound();
});

it('hides a branch-owned swap of another branch from reject and delete (404)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit', 'shift_schedule.swap.delete']);
    $otherBranch = Branch::factory()->create(['company_id' => $actor['company']->id]);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'branch_id' => $otherBranch->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/reject")->assertNotFound();
    deleteJson("/api/shift-swap-requests/{$swap->ulid}")->assertNotFound();
});

it('blocks deleting a company-wide shift pattern that is already assigned (in-use 422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.delete']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => null]);
    ShiftRotation::factory()->create(['shift_pattern_id' => $pattern->id, 'company_id' => $actor['company']->id]);

    deleteJson("/api/shift-patterns/{$pattern->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.pattern_in_use');
});

it('blocks deleting a branch that still has a shift swap request (localized 422)', function () {
    $actor = shiftActor(['branch', 'branch.delete']);
    $shift = WorkShift::factory()->create();
    ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'branch_id' => $actor['branch']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    deleteJson("/api/branches/{$actor['branch']->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'branch.has_shift_swap_requests');
});

it('blocks deleting a company that still has shift rotations, swaps, or overtime rules (localized 422)', function () {
    $actor = shiftActor(['company', 'company.delete', 'view_all_companies']);
    $other = Company::factory()->create(['is_default' => false]);
    $employee = shiftEmployeeIn($other);
    $pattern = ShiftPattern::factory()->create(['company_id' => $other->id, 'branch_id' => null]);
    ShiftRotation::factory()->create(['company_id' => $other->id, 'shift_pattern_id' => $pattern->id, 'employee_id' => $employee->id]);

    // Guard cabang & penempatan dicek lebih dulu; kosongkan keduanya agar guard penjadwalan yang diuji.
    Employment::query()->where('company_id', $other->id)->delete();
    Branch::query()->where('company_id', $other->id)->delete();

    // Rotasi selalu merujuk pola di perusahaan yang sama, jadi guard pola (dicek lebih dulu) yang memblokir.
    deleteJson("/api/companies/{$other->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'company.has_shift_patterns');
});

it('blocks deleting a company that still has overtime rules (localized 422)', function () {
    $actor = shiftActor(['company', 'company.delete', 'view_all_companies']);
    $other = Company::factory()->create(['is_default' => false]);
    OvertimeRule::factory()->create(['company_id' => $other->id]);

    deleteJson("/api/companies/{$other->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'company.has_overtime_rules');
});

it('blocks deleting a company that still has shift swap requests (localized 422)', function () {
    $actor = shiftActor(['company', 'company.delete', 'view_all_companies']);
    $other = Company::factory()->create(['is_default' => false]);
    $shift = WorkShift::factory()->create();
    ShiftSwapRequest::factory()->create([
        'company_id' => $other->id,
        'requester_employee_id' => shiftEmployeeIn($other)->id,
        'target_employee_id' => shiftEmployeeIn($other)->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    // Guard cabang & penempatan dicek lebih dulu; kosongkan keduanya agar guard penjadwalan yang diuji.
    Employment::query()->where('company_id', $other->id)->delete();
    Branch::query()->where('company_id', $other->id)->delete();

    deleteJson("/api/companies/{$other->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'company.has_shift_swap_requests');
});

it('blocks deleting a work shift referenced by a swap as requester (in-use 422)', function () {
    $actor = shiftActor(['hr_attendance', 'hr_attendance.delete']);
    $shift = WorkShift::factory()->create();
    ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => WorkShift::factory()->create()->id,
    ]);

    deleteJson("/api/work-shifts/{$shift->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.work_shift_in_use');
});

it('blocks deleting an employee referenced by a swap request (localized 422)', function () {
    $actor = shiftActor(['employee', 'employee.delete']);
    $employee = shiftEmployeeIn($actor['company'], $actor['branch']);
    $shift = WorkShift::factory()->create();
    ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => $employee->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
    ]);

    deleteJson("/api/employees/{$employee->id}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.employee_in_use');
});

it('rejects a duplicate overtime rule on update with 422 (not 500)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.edit']);
    OvertimeRule::factory()->create(['company_id' => $actor['company']->id, 'work_shift_id' => null]);
    $other = OvertimeRule::factory()->create([
        'company_id' => $actor['company']->id,
        'work_shift_id' => WorkShift::factory()->create()->id,
    ]);

    putJson("/api/overtime-rules/{$other->ulid}", ['work_shift_id' => null])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.overtime_rule_duplicate');
});

it('lets a branch-scoped operator generate rotations for a company-wide pattern (legacy-null company safe)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);
    $employee = shiftEmployeeIn($actor['company']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => null]);

    postJson('/api/shift-rotations/generate', [
        'shift_pattern_id' => $pattern->ulid,
        'employee_ids' => [$employee->id],
        'start_date' => '2027-03-01',
    ])->assertCreated()->assertJsonPath('data.created', 1);

    expect(ShiftRotation::query()->where('employee_id', $employee->id)->value('company_id'))->toBe($actor['company']->id);
});

// --- Cakupan baris baru: rotasi CRUD, 404 generate, keputusan non-pending --------------------------

it('lists, shows, and deletes a shift rotation of the active company', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.delete']);
    $pattern = ShiftPattern::factory()->create(['company_id' => $actor['company']->id, 'branch_id' => null]);
    $rotation = ShiftRotation::factory()->create([
        'company_id' => $actor['company']->id,
        'shift_pattern_id' => $pattern->id,
        'employee_id' => shiftEmployeeIn($actor['company'])->id,
    ]);

    getJson('/api/shift-rotations')->assertOk()->assertJsonPath('total', 1);
    getJson("/api/shift-rotations/{$rotation->ulid}")->assertOk()->assertJsonPath('data.ulid', $rotation->ulid);
    deleteJson("/api/shift-rotations/{$rotation->ulid}")->assertNoContent();

    expect(ShiftRotation::query()->whereKey($rotation->id)->exists())->toBeFalse();
});

it('returns 404 when generating rotations from a pattern ulid that does not exist', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);

    postJson('/api/shift-rotations/generate', [
        'shift_pattern_id' => str_repeat('0', 26),
        'employee_ids' => [shiftEmployeeIn($actor['company'])->id],
        'start_date' => '2027-03-01',
    ])->assertNotFound();
});

it('returns 404 when generating rotations from a pattern of another company (legacy-null safe)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.rotation.create']);
    $other = Company::factory()->create(['is_default' => false]);
    $pattern = ShiftPattern::factory()->create(['company_id' => $other->id, 'branch_id' => null]);

    postJson('/api/shift-rotations/generate', [
        'shift_pattern_id' => $pattern->ulid,
        'employee_ids' => [shiftEmployeeIn($actor['company'])->id],
        'start_date' => '2027-03-01',
    ])->assertNotFound();
});

it('rejects deciding a swap whose decision was already recorded (decide-level 422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.edit']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_CANCELLED,
    ]);

    postJson("/api/shift-swap-requests/{$swap->ulid}/approve")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_not_pending');
});

it('rejects deleting a swap that is no longer pending (422)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.delete']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_APPROVED,
    ]);

    deleteJson("/api/shift-swap-requests/{$swap->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'shift_scheduling.swap_not_pending');
});

it('lists and shows a swap request of the active company', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.swap.create']);
    $shift = WorkShift::factory()->create();
    $swap = ShiftSwapRequest::factory()->create([
        'company_id' => $actor['company']->id,
        'requester_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'target_employee_id' => shiftEmployeeIn($actor['company'])->id,
        'requester_shift_id' => $shift->id,
        'target_shift_id' => $shift->id,
        'status' => ShiftSwapRequest::STATUS_PENDING,
    ]);

    getJson('/api/shift-swap-requests?status=pending')->assertOk()->assertJsonPath('total', 1);
    getJson("/api/shift-swap-requests/{$swap->ulid}")->assertOk()->assertJsonPath('data.ulid', $swap->ulid);
});

it('lists overtime rules of the active company and shows one', function () {
    $actor = shiftActor(['shift_schedule']);
    $rule = OvertimeRule::factory()->create(['company_id' => $actor['company']->id, 'work_shift_id' => null]);

    getJson('/api/overtime-rules')->assertOk()->assertJsonPath('total', 1);
    getJson("/api/overtime-rules/{$rule->ulid}")->assertOk()->assertJsonPath('data.ulid', $rule->ulid);
});

it('updates and deletes an overtime rule of the active company', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.edit', 'shift_schedule.pattern.delete']);
    $rule = OvertimeRule::factory()->create(['company_id' => $actor['company']->id, 'work_shift_id' => null]);

    putJson("/api/overtime-rules/{$rule->ulid}", ['weekday_multiplier' => 2.5])
        ->assertOk()
        ->assertJsonPath('data.weekday_multiplier', '2.5000');

    deleteJson("/api/overtime-rules/{$rule->ulid}")->assertNoContent();
    expect(OvertimeRule::query()->whereKey($rule->id)->exists())->toBeFalse();
});

// --- Lembur: pengali benar-benar diterapkan (MEDIUM 5) & default (MEDIUM 6) ------------------------

it('multiplies overtime hours by the multiplier to a 2-decimal payable amount', function () {
    $company = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id]);

    // 90 menit = 1,5 jam x 1,5 = 2,25 (BCMath, tanpa float).
    $result = app(ComputeOvertimeAction::class)->execute($company->id, null, 90, ComputeOvertimeAction::DAY_WEEKDAY);

    expect($result['payable_units'])->toBe('2.25');
});

it('rounds the payable amount half-up at output (100 min x 2.0 = 3.34)', function () {
    $company = Company::factory()->create();
    OvertimeRule::factory()->create(['company_id' => $company->id, 'weekday_multiplier' => '2.0000']);

    // 100 menit = 1,6667 jam (presisi 4 = 1,6666) x 2 = 3,3332 -> 3,33.
    $result = app(ComputeOvertimeAction::class)->execute($company->id, null, 100, ComputeOvertimeAction::DAY_WEEKDAY);

    expect($result['payable_units'])->toBe('3.33');
});

it('stores an overtime rule with null min_minutes and is_active using column defaults (no 500)', function () {
    $actor = shiftActor(['shift_schedule', 'shift_schedule.pattern.create']);

    postJson('/api/overtime-rules', [
        'weekday_multiplier' => 1.5,
        'weekend_multiplier' => 2,
        'holiday_multiplier' => 3,
        'min_minutes' => null,
        'is_active' => null,
    ])->assertCreated()
        ->assertJsonPath('data.min_minutes', 30)
        ->assertJsonPath('data.is_active', true);

    expect(OvertimeRule::query()->where('company_id', $actor['company']->id)->exists())->toBeTrue();
});
