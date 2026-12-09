<?php

use App\Actions\Approvals\ApproveApprovalRequestAction;
use App\Actions\Approvals\RejectApprovalRequestAction;
use App\Domain\Branch\BranchResolverRegistry;
use App\Listeners\DispatchGenericNotification;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\ApprovalRequest;
use App\Models\ApprovalRequestStep;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Employee;
use App\Models\EmployeeLeaveBalance;
use App\Models\Employment;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Permission;
use App\Models\User;
use App\Support\DocumentNumberResolver;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

/**
 * Permission HR cuti penuh (baca, tulis, hapus, setujui) + ESS untuk tes yang membutuhkan.
 *
 * @return list<string>
 */
function leaveFullPermissions(): array
{
    return ['hr_leave', 'hr_leave.create', 'hr_leave.edit', 'hr_leave.delete', 'hr_leave.approve'];
}

/**
 * Pengguna HR dengan izin cuti; cabang & perusahaan dibuat per pemanggilan (mandiri).
 *
 * @param  list<string>  $permissions
 */
function leaveManagerUser(?Branch $branch, array $permissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Karyawan (tanpa akun login) dengan cabang aktif. `user_id` opsional untuk uji SoD beneficiary.
 */
function leaveEmployee(Branch $branch, ?User $user = null): Employee
{
    $employee = Employee::factory()->create(['user_id' => $user?->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
    ]);

    return $employee->load('currentEmployment');
}

function leaveBranch(): Branch
{
    return Branch::factory()->create();
}

function leaveType(array $overrides = []): LeaveType
{
    return LeaveType::factory()->create($overrides);
}

function leaveBalance(Employee $employee, LeaveType $type, int $year, array $overrides = []): EmployeeLeaveBalance
{
    return EmployeeLeaveBalance::query()->create([
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => $year,
        'entitled_days' => '12.00',
        'carried_over_days' => '0.00',
        'used_days' => '0.00',
        'pending_days' => '0.00',
        ...$overrides,
    ]);
}

/**
 * Pengajuan draft langsung lewat model (bukan API) untuk mengisolasi setiap skenario.
 */
function leaveDraft(Employee $employee, LeaveType $type, string $start, string $end, array $overrides = []): LeaveRequest
{
    $number = 'HR-LV-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT);

    return LeaveRequest::query()->create([
        'request_number' => $number,
        'employee_id' => $employee->id,
        'branch_id' => $employee->currentEmployment->branch_id,
        'company_id' => $employee->currentEmployment->company_id,
        'leave_type_id' => $type->id,
        'start_date' => $start,
        'end_date' => $end,
        'total_days' => '1.00',
        'is_half_day' => false,
        'reason' => 'Keperluan keluarga',
        'status' => LeaveRequest::STATUS_DRAFT,
        'is_locked_by_payroll' => false,
        ...$overrides,
    ]);
}

// ---------------------------------------------------------------------------
// Jenis cuti (leave-types): CRUD penuh
// ---------------------------------------------------------------------------

it('lists leave types with search, active filter, and non-scalar query safety', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    leaveType(['code' => 'ANNUAL', 'name' => 'Cuti Tahunan']);
    leaveType(['code' => 'SICK', 'name' => 'Cuti Sakit', 'is_active' => false]);

    getJson('/api/leave-types?search=Sakit')
        ->assertOk()
        ->assertJsonPath('data.0.code', 'SICK')
        ->assertJsonCount(1, 'data');

    getJson('/api/leave-types?is_active=0')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    getJson('/api/leave-types?search[]=x&is_active[]=1&per_page=500')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('shows a leave type by ulid and returns 404 for an unknown ulid', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'MARRIAGE', 'name' => 'Cuti Menikah']);

    getJson("/api/leave-types/{$type->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $type->ulid)
        ->assertJsonPath('data.code', 'MARRIAGE');

    getJson('/api/leave-types/01ZZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

it('stores a leave type with defaults and 201', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    postJson('/api/leave-types', [
        'code' => 'EMERGENCY',
        'name' => 'Cuti Darurat',
        'default_days_per_year' => '2.00',
    ])
        ->assertCreated()
        ->assertJsonPath('data.code', 'EMERGENCY')
        ->assertJsonPath('data.is_paid', true)
        ->assertJsonPath('data.requires_attachment', false);

    expect(LeaveType::query()->where('code', 'EMERGENCY')->exists())->toBeTrue();
});

it('rejects a leave type store with invalid code, scientific notation, and duplicate code', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    leaveType(['code' => 'DUP']);

    postJson('/api/leave-types', ['code' => 'dup-lower', 'name' => 'X'])->assertUnprocessable();
    postJson('/api/leave-types', ['code' => 'DUP', 'name' => 'X'])->assertUnprocessable();
    postJson('/api/leave-types', ['code' => 'NEW1', 'name' => 'X', 'default_days_per_year' => '1e5'])->assertUnprocessable();
});

it('updates a leave type partially and keeps untouched fields', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'SICK', 'name' => 'Cuti Sakit', 'requires_attachment' => true]);

    putJson("/api/leave-types/{$type->ulid}", ['name' => 'Cuti Sakit Dokter'])
        ->assertOk()
        ->assertJsonPath('data.name', 'Cuti Sakit Dokter')
        ->assertJsonPath('data.requires_attachment', true);

    putJson("/api/leave-types/{$type->ulid}", ['name' => null])->assertUnprocessable();
});

it('deletes an unused leave type and blocks deletion when still in use', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.delete']));

    $free = leaveType(['code' => 'FREE']);
    deleteJson("/api/leave-types/{$free->ulid}")->assertNoContent();

    $used = leaveType(['code' => 'USED']);
    $employee = leaveEmployee($branch);
    leaveBalance($employee, $used, 2026);

    deleteJson("/api/leave-types/{$used->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_type_in_use');

    expect(LeaveType::query()->whereKey($used->id)->exists())->toBeTrue();
});

it('blocks leave type reads and writes without the hr_leave permission', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, []));

    $type = leaveType(['code' => 'NOPERM']);

    getJson('/api/leave-types')->assertForbidden();
    postJson('/api/leave-types', ['code' => 'NEW2', 'name' => 'X'])->assertForbidden();
    putJson("/api/leave-types/{$type->ulid}", ['name' => 'Y'])->assertForbidden();
    deleteJson("/api/leave-types/{$type->ulid}")->assertForbidden();
});

it('forbids leave type create/edit/delete for a user with hr_leave but no granular right', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'GRANULAR']);

    postJson('/api/leave-types', ['code' => 'NEW3', 'name' => 'X'])->assertForbidden();
    putJson("/api/leave-types/{$type->ulid}", ['name' => 'Y'])->assertForbidden();
    deleteJson("/api/leave-types/{$type->ulid}")->assertForbidden();
});

// ---------------------------------------------------------------------------
// Saldo cuti karyawan (employee-leave-balances)
// ---------------------------------------------------------------------------

it('lists employee leave balances with year and employee filters', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'ANNUAL']);
    $employee = leaveEmployee($branch);
    $other = leaveEmployee($branch);

    leaveBalance($employee, $type, 2026);
    leaveBalance($other, $type, 2025);

    getJson('/api/employee-leave-balances?year=2026')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.year', 2026);

    getJson("/api/employee-leave-balances?employee_id={$other->id}&leave_type_id={$type->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    getJson('/api/employee-leave-balances?year[]=2026&employee_id[]=1')
        ->assertOk();
});

it('scopes employee leave balance listing to the caller branch', function () {
    $branchA = leaveBranch();
    $branchB = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branchA, ['hr_leave']));

    $type = leaveType(['code' => 'SCOPE']);
    leaveBalance(leaveEmployee($branchA), $type, 2026);
    leaveBalance(leaveEmployee($branchB), $type, 2026);

    getJson('/api/employee-leave-balances')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('shows an employee leave balance and computes available days', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'SHOW']);
    $employee = leaveEmployee($branch);
    $balance = leaveBalance($employee, $type, 2026, [
        'entitled_days' => '12.00',
        'carried_over_days' => '2.00',
        'used_days' => '3.00',
        'pending_days' => '1.00',
    ]);

    getJson("/api/employee-leave-balances/{$balance->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $balance->ulid)
        ->assertJsonPath('data.available_days', '10.00');
});

it('returns 404 when a balance belongs to another branch', function () {
    $branchA = leaveBranch();
    $branchB = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branchA, ['hr_leave', 'hr_leave.edit', 'hr_leave.delete']));

    $balance = leaveBalance(leaveEmployee($branchB), leaveType(['code' => 'XBR']), 2026);

    getJson("/api/employee-leave-balances/{$balance->ulid}")->assertNotFound();
    putJson("/api/employee-leave-balances/{$balance->ulid}", ['entitled_days' => '5.00'])->assertNotFound();
    deleteJson("/api/employee-leave-balances/{$balance->ulid}")->assertNotFound();
});

it('stores an employee leave balance with default zero columns', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'STORE']);
    $employee = leaveEmployee($branch);

    postJson('/api/employee-leave-balances', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => 2026,
        'entitled_days' => '12.00',
    ])
        ->assertCreated()
        ->assertJsonPath('data.used_days', '0.00')
        ->assertJsonPath('data.pending_days', '0.00');
});

it('rejects a duplicate employee leave balance (composite unique) with error_code', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'DUPBAL']);
    $employee = leaveEmployee($branch);
    leaveBalance($employee, $type, 2026);

    postJson('/api/employee-leave-balances', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => 2026,
        'entitled_days' => '12.00',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_balance_duplicate');
});

it('rejects negative days and used+pending above entitled+carried over', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'OVER']);
    $employee = leaveEmployee($branch);

    postJson('/api/employee-leave-balances', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => 2026,
        'entitled_days' => '-1.00',
    ])->assertUnprocessable();

    postJson('/api/employee-leave-balances', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => 2026,
        'entitled_days' => '5.00',
        'used_days' => '4.00',
        'pending_days' => '3.00',
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('used_days');
});

it('updates a balance partially and enforces the used+pending invariant using current values', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'UPD']);
    $employee = leaveEmployee($branch);
    $balance = leaveBalance($employee, $type, 2026, [
        'entitled_days' => '12.00',
        'used_days' => '5.00',
        'pending_days' => '2.00',
    ]);

    putJson("/api/employee-leave-balances/{$balance->ulid}", ['carried_over_days' => '1.00'])
        ->assertOk()
        ->assertJsonPath('data.carried_over_days', '1.00')
        ->assertJsonPath('data.used_days', '5.00');

    // used(5) + pending(2) = 7 melebihi entitled(5) + carried_over(1) = 6 -> ditolak.
    putJson("/api/employee-leave-balances/{$balance->ulid}", ['entitled_days' => '5.00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('used_days');

    putJson("/api/employee-leave-balances/{$balance->ulid}", ['year' => 2026])
        ->assertOk();
});

it('rejects a balance update that would duplicate another balance', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'UPDDUP']);
    $employee = leaveEmployee($branch);
    leaveBalance($employee, $type, 2026);
    $second = leaveBalance($employee, $type, 2025);

    putJson("/api/employee-leave-balances/{$second->ulid}", ['year' => 2026])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_balance_duplicate');
});

it('rejects moving a balance to an employee in another branch with 404 before validation', function () {
    $branchA = leaveBranch();
    $branchB = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branchA, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'MOVE']);
    $own = leaveBalance(leaveEmployee($branchA), $type, 2026);
    $foreign = leaveEmployee($branchB);

    putJson("/api/employee-leave-balances/{$own->ulid}", ['employee_id' => $foreign->id, 'year' => 'bukan-angka'])
        ->assertNotFound();
});

it('destroys an idle balance and blocks deletion when days are used or pending', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.delete']));

    $type = leaveType(['code' => 'DEL']);
    $employee = leaveEmployee($branch);

    $idle = leaveBalance($employee, $type, 2026);
    deleteJson("/api/employee-leave-balances/{$idle->ulid}")->assertNoContent();

    $busy = leaveBalance($employee, $type, 2025, ['used_days' => '1.00']);
    deleteJson("/api/employee-leave-balances/{$busy->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_balance_in_use');
});

it('forbids employee leave balance writes without granular permission', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'GBAL']);
    $balance = leaveBalance(leaveEmployee($branch), $type, 2026);

    postJson('/api/employee-leave-balances', [])->assertForbidden();
    putJson("/api/employee-leave-balances/{$balance->ulid}", ['year' => 2027])->assertForbidden();
    deleteJson("/api/employee-leave-balances/{$balance->ulid}")->assertForbidden();
});

// ---------------------------------------------------------------------------
// Pengajuan cuti (leave-requests): CRUD, aturan tanggal & saldo, workflow
// ---------------------------------------------------------------------------

/**
 * Saldo tahun 2026 yang cukup untuk satu pengajuan uji.
 */
function leaveFundedBalance(Employee $employee, LeaveType $type, string $entitled = '12.00', int $year = 2026): EmployeeLeaveBalance
{
    return leaveBalance($employee, $type, $year, ['entitled_days' => $entitled]);
}

it('lists leave requests with status and employee filters', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'LRIDX']);
    $employee = leaveEmployee($branch);
    leaveDraft($employee, $type, '2026-03-02', '2026-03-02');
    leaveDraft($employee, $type, '2026-04-06', '2026-04-06', ['status' => LeaveRequest::STATUS_APPROVED]);

    getJson('/api/leave-requests?status=approved')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'approved');

    getJson("/api/leave-requests?employee_id={$employee->id}&leave_type_id={$type->id}")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    getJson('/api/leave-requests?status[]=approved&employee_id[]=1')->assertOk();
});

it('shows a leave request by ulid and rejects a foreign-branch request with 404', function () {
    $branchA = leaveBranch();
    $branchB = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branchA, ['hr_leave']));

    $type = leaveType(['code' => 'LRSHOW']);
    $own = leaveDraft(leaveEmployee($branchA), $type, '2026-05-04', '2026-05-04');
    $foreign = leaveDraft(leaveEmployee($branchB), $type, '2026-05-04', '2026-05-04');

    getJson("/api/leave-requests/{$own->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $own->ulid)
        ->assertJsonPath('data.status', 'draft');

    getJson("/api/leave-requests/{$foreign->ulid}")->assertNotFound();
    getJson('/api/leave-requests/01ZZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
});

it('stores a leave request, computes total days inclusively and assigns HR-LV number', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'LRSTORE']);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-06-08',
        'end_date' => '2026-06-10',
        'reason' => 'Acara keluarga',
    ])
        ->assertCreated()
        ->assertJsonPath('data.total_days', '3.00')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.employee.id', $employee->id)
        ->assertJsonPath('data.branch.id', $branch->id);

    $leave = LeaveRequest::query()->latest('id')->firstOrFail();
    expect($leave->request_number)->toStartWith('HR-LV-')
        ->and($leave->company_id)->toBe($employee->currentEmployment->company_id);
});

it('stores a half-day leave as 0.50 only on a single date', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'HALF']);
    $employee = leaveEmployee($branch);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-01',
        'is_half_day' => true,
        'reason' => 'Setengah hari',
    ])
        ->assertCreated()
        ->assertJsonPath('data.total_days', '0.50')
        ->assertJsonPath('data.is_half_day', true);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-02',
        'is_half_day' => true,
        'reason' => 'Salah rentang',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_half_day_single_date');
});

it('rejects a leave request that spans two calendar years', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'XYEAR']);
    $employee = leaveEmployee($branch);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-12-30',
        'end_date' => '2027-01-02',
        'reason' => 'Libur akhir tahun',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_cross_year_not_allowed');
});

it('rejects invalid date formats, reversed ranges, and scientific notation in dates', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'DATEFMT']);
    $employee = leaveEmployee($branch);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '08-06-2026',
        'end_date' => '2026-06-08',
        'reason' => 'Format salah',
    ])->assertUnprocessable();

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-06-10',
        'end_date' => '2026-06-08',
        'reason' => 'Terbalik',
    ])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_invalid_date_range');
});

it('rejects a leave request for an employee without an active branch assignment', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'NOBRANCH']);
    $employee = Employee::factory()->create();

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-06-08',
        'end_date' => '2026-06-08',
        'reason' => 'Tanpa cabang',
    ])->assertNotFound();
});

it('returns 404 before validation when the employee belongs to another branch', function () {
    $branchA = leaveBranch();
    $branchB = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branchA, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'XBRSTORE']);
    $foreign = leaveEmployee($branchB);

    postJson('/api/leave-requests', [
        'employee_id' => $foreign->id,
        'leave_type_id' => $type->id,
        'start_date' => 'bukan-tanggal',
        'reason' => '',
    ])->assertNotFound();
});

it('rejects a store with a non-existent employee or leave type', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    postJson('/api/leave-requests', [
        'employee_id' => 999999,
        'leave_type_id' => 999999,
        'start_date' => '2026-06-08',
        'reason' => 'Tidak ada',
    ])->assertNotFound();

    $employee = leaveEmployee($branch);

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => 999999,
        'start_date' => '2026-06-08',
        'reason' => 'Jenis tidak ada',
    ])->assertUnprocessable();
});

it('updates a draft partially, recomputes total days, and rejects mismatched payload', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'LRUPD']);
    $employee = leaveEmployee($branch);
    $leave = leaveDraft($employee, $type, '2026-08-03', '2026-08-03');

    putJson("/api/leave-requests/{$leave->ulid}", ['end_date' => '2026-08-05'])
        ->assertOk()
        ->assertJsonPath('data.total_days', '3.00')
        ->assertJsonPath('data.reason', 'Keperluan keluarga');

    putJson("/api/leave-requests/{$leave->ulid}", ['end_date' => '2026-08-01'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('end_date');

    putJson("/api/leave-requests/{$leave->ulid}", ['employee_id' => $employee->id + 1])
        ->assertUnprocessable();
});

it('blocks updating a non-draft leave request', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit']));

    $type = leaveType(['code' => 'NOTDRAFT']);
    $leave = leaveDraft(leaveEmployee($branch), $type, '2026-08-03', '2026-08-03', ['status' => LeaveRequest::STATUS_PENDING_APPROVAL]);

    putJson("/api/leave-requests/{$leave->ulid}", ['reason' => 'Ubah'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_not_draft');
});

it('destroys only a draft leave request', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.delete']));

    $type = leaveType(['code' => 'LRDEL']);
    $employee = leaveEmployee($branch);

    $draft = leaveDraft($employee, $type, '2026-09-01', '2026-09-01');
    deleteJson("/api/leave-requests/{$draft->ulid}")->assertNoContent();

    $approved = leaveDraft($employee, $type, '2026-09-02', '2026-09-02', ['status' => LeaveRequest::STATUS_APPROVED]);
    deleteJson("/api/leave-requests/{$approved->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_not_draft');
});

it('submits a draft, reserves pending days, and moves to pending_approval', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'SUBMIT']);
    $employee = leaveEmployee($branch);
    $balance = leaveFundedBalance($employee, $type);
    $leave = leaveDraft($employee, $type, '2026-10-05', '2026-10-06', ['total_days' => '2.00']);

    postJson("/api/leave-requests/{$leave->ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_approval');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('2.00')
        ->and((string) $balance->used_days)->toBe('0.00');
});

it('rejects submit when the leave balance is insufficient or missing', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'NOBAL']);
    $employee = leaveEmployee($branch);

    $noBalance = leaveDraft($employee, $type, '2026-10-05', '2026-10-05');
    postJson("/api/leave-requests/{$noBalance->ulid}/submit")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_insufficient_balance');

    leaveBalance($employee, $type, 2026, ['entitled_days' => '1.00']);
    $tooMany = leaveDraft($employee, $type, '2026-10-06', '2026-10-08', ['total_days' => '3.00']);
    postJson("/api/leave-requests/{$tooMany->ulid}/submit")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_insufficient_balance');
});

it('rejects submit when the leave type requires an attachment but none is present', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'SICKATT', 'requires_attachment' => true]);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type);
    $leave = leaveDraft($employee, $type, '2026-10-05', '2026-10-05');

    postJson("/api/leave-requests/{$leave->ulid}/submit")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_attachment_required');
});

it('rejects submit on overlapping pending or approved leave of the same employee', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']));

    $type = leaveType(['code' => 'OVERLAP']);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type);

    leaveDraft($employee, $type, '2026-11-02', '2026-11-04', [
        'status' => LeaveRequest::STATUS_APPROVED,
        'total_days' => '3.00',
    ]);
    $clash = leaveDraft($employee, $type, '2026-11-04', '2026-11-05', ['total_days' => '2.00']);

    postJson("/api/leave-requests/{$clash->ulid}/submit")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_date_overlap');
});

it('approves a pending leave directly (no flow), moving pending days to used days', function () {
    $branch = leaveBranch();
    $approver = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    Sanctum::actingAs($approver);

    $type = leaveType(['code' => 'DIRECT']);
    $requester = leaveEmployee($branch);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-10', '2026-11-11', ['total_days' => '2.00']);

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('2.00');

    postJson("/api/leave-requests/{$leave->ulid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by', $approver->id);

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00')
        ->and((string) $balance->used_days)->toBe('2.00');
});

it('rejects a pending leave with a reason, returning pending days to the balance', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']));

    $type = leaveType(['code' => 'REJECT']);
    $requester = leaveEmployee($branch);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-16', '2026-11-16');

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    postJson("/api/leave-requests/{$leave->ulid}/reject", [])->assertUnprocessable();

    postJson("/api/leave-requests/{$leave->ulid}/reject", ['reason' => 'Bentrok dengan proyek'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'Bentrok dengan proyek');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00')
        ->and((string) $balance->used_days)->toBe('0.00');
});

it('cancels a pending leave returning pending days, and an approved leave returning used days', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve', 'hr_leave.edit']));

    $type = leaveType(['code' => 'CANCEL']);
    $requester = leaveEmployee($branch);
    $balance = leaveFundedBalance($requester, $type);

    $pending = leaveDraft($requester, $type, '2026-12-01', '2026-12-01');
    postJson("/api/leave-requests/{$pending->ulid}/submit")->assertOk();
    postJson("/api/leave-requests/{$pending->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00');

    $approvedDraft = leaveDraft($requester, $type, '2026-12-03', '2026-12-03');
    postJson("/api/leave-requests/{$approvedDraft->ulid}/submit")->assertOk();
    postJson("/api/leave-requests/{$approvedDraft->ulid}/approve")->assertOk();

    postJson("/api/leave-requests/{$approvedDraft->ulid}/cancel")->assertOk();

    $balance->refresh();
    expect((string) $balance->used_days)->toBe('0.00');
});

it('cancels a draft without touching balances and refuses cancelling a rejected request', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.edit', 'hr_leave.create', 'hr_leave.approve']));

    $type = leaveType(['code' => 'CNCLDRAFT']);
    $requester = leaveEmployee($branch);
    $balance = leaveFundedBalance($requester, $type);
    $draft = leaveDraft($requester, $type, '2026-12-08', '2026-12-08');

    postJson("/api/leave-requests/{$draft->ulid}/cancel")->assertOk();
    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00');

    $rejected = leaveDraft($requester, $type, '2026-12-09', '2026-12-09', ['status' => LeaveRequest::STATUS_REJECTED]);
    postJson("/api/leave-requests/{$rejected->ulid}/cancel")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_not_cancellable');
});

it('refuses approve and reject when the leave is not pending', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.approve']));

    $type = leaveType(['code' => 'NOTPEND']);
    $leave = leaveDraft(leaveEmployee($branch), $type, '2026-12-14', '2026-12-14');

    postJson("/api/leave-requests/{$leave->ulid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_not_pending');

    postJson("/api/leave-requests/{$leave->ulid}/reject", ['reason' => 'Tidak'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_not_pending');
});

it('blocks the creator from approving or rejecting their own leave (SoD 403)', function () {
    $branch = leaveBranch();
    $creator = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    Sanctum::actingAs($creator);

    $type = leaveType(['code' => 'SODCRE']);
    $requester = leaveEmployee($branch);
    leaveFundedBalance($requester, $type);

    postJson('/api/leave-requests', [
        'employee_id' => $requester->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-12-21',
        'end_date' => '2026-12-21',
        'reason' => 'Dibuat sendiri',
    ])->assertCreated();

    $leave = LeaveRequest::query()->latest('id')->firstOrFail();
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    postJson("/api/leave-requests/{$leave->ulid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'hr.leave_self_approval_forbidden');

    postJson("/api/leave-requests/{$leave->ulid}/reject", ['reason' => 'Sendiri'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'hr.leave_self_approval_forbidden');
});

it('blocks the beneficiary employee from approving their own leave (SoD 403 via user_id)', function () {
    $branch = leaveBranch();

    // Pengguna pemohon juga memegang izin approve; pembuat pengajuan adalah pengguna lain.
    $beneficiaryUser = leaveManagerUser($branch, ['hr_leave', 'hr_leave.approve']);
    $beneficiary = Employee::query()->where('user_id', $beneficiaryUser->id)->firstOrFail();
    Employment::query()->where('employee_id', $beneficiary->id)->update(['branch_id' => $branch->id]);
    $beneficiary->load('currentEmployment');

    $creatorUser = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']);

    $type = leaveType(['code' => 'SODBEN']);
    $balance = leaveFundedBalance($beneficiary, $type);
    $leave = leaveDraft($beneficiary, $type, '2026-12-22', '2026-12-22', ['created_by' => $creatorUser->id]);

    Sanctum::actingAs($creatorUser);
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    Sanctum::actingAs($beneficiaryUser);
    postJson("/api/leave-requests/{$leave->ulid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'hr.leave_self_approval_forbidden');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('1.00');
});

it('blocks direct approve while an approval flow is still in progress, and cancel does not resurrect it', function () {
    $branch = leaveBranch();
    $requesterUser = User::factory()->create();
    $requester = leaveEmployee($branch, $requesterUser);

    $manager = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve', 'hr_leave.edit']);
    Sanctum::actingAs($manager);

    $type = leaveType(['code' => 'FLOW']);
    $balance = leaveFundedBalance($requester, $type);

    $flow = ApprovalFlow::query()->create([
        'name' => 'Persetujuan Cuti Dua Tahap',
        'code' => 'leave_two_step',
        'approvable_type' => LeaveRequest::class,
        'is_active' => true,
    ]);

    ApprovalFlowStep::query()->create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'name' => 'Atasan Langsung',
        'approver_type' => 'user',
        'approver_user_id' => $manager->id,
    ]);
    ApprovalFlowStep::query()->create([
        'approval_flow_id' => $flow->id,
        'step_order' => 2,
        'name' => 'HR',
        'approver_type' => 'user',
        'approver_user_id' => $manager->id,
    ]);

    $leave = leaveDraft($requester, $type, '2026-12-28', '2026-12-28', ['created_by' => null]);

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk()
        ->assertJsonPath('data.status', 'pending_approval');

    $approval = ApprovalRequest::query()
        ->where('approvable_type', LeaveRequest::class)
        ->where('approvable_id', $leave->id)
        ->firstOrFail();

    // Flow aktif: direct approve dan reject diblokir.
    postJson("/api/leave-requests/{$leave->ulid}/approve")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_approval_flow_active');

    postJson("/api/leave-requests/{$leave->ulid}/reject", ['reason' => 'Tidak'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_approval_flow_active');

    // Pembatalan membatalkan flow dan melewati step pending (anti-kebangkitan).
    postJson("/api/leave-requests/{$leave->ulid}/cancel")->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $approval->refresh();
    expect($approval->status)->toBe('cancelled');
    expect(ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->where('status', 'pending')->count())->toBe(0);
    expect(ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->where('status', 'skipped')->count())->toBeGreaterThan(0);

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00');
});

it('refuses every mutation on a payroll-locked leave request with 422', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.edit', 'hr_leave.delete', 'hr_leave.approve']));

    $type = leaveType(['code' => 'LOCKED']);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type);

    $locked = leaveDraft($employee, $type, '2027-01-04', '2027-01-04', ['is_locked_by_payroll' => true]);
    $pendingLocked = leaveDraft($employee, $type, '2027-01-05', '2027-01-05', [
        'status' => LeaveRequest::STATUS_PENDING_APPROVAL,
        'is_locked_by_payroll' => true,
    ]);

    putJson("/api/leave-requests/{$locked->ulid}", ['reason' => 'Ubah'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
    deleteJson("/api/leave-requests/{$locked->ulid}")
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
    postJson("/api/leave-requests/{$locked->ulid}/submit")
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
    postJson("/api/leave-requests/{$pendingLocked->ulid}/approve")
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
    postJson("/api/leave-requests/{$pendingLocked->ulid}/reject", ['reason' => 'x'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
    postJson("/api/leave-requests/{$pendingLocked->ulid}/cancel")
        ->assertUnprocessable()->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
});

it('forbids leave request writes without the granular permissions', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'GLEAVE']);
    $leave = leaveDraft(leaveEmployee($branch), $type, '2027-01-11', '2027-01-11');

    postJson('/api/leave-requests', [])->assertForbidden();
    putJson("/api/leave-requests/{$leave->ulid}", ['reason' => 'x'])->assertForbidden();
    deleteJson("/api/leave-requests/{$leave->ulid}")->assertForbidden();
    postJson("/api/leave-requests/{$leave->ulid}/approve")->assertForbidden();
    postJson("/api/leave-requests/{$leave->ulid}/reject", ['reason' => 'x'])->assertForbidden();
});

it('stores a leave request with a promoted chunked attachment and reuses the token once only', function () {
    Storage::fake('local');
    Storage::fake(ExportStorage::diskName());

    $branch = leaveBranch();
    $user = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.edit']);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ATTACH', 'requires_attachment' => true]);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type, '12.00', 2027);

    $upload = completedChunkedUpload($user, 'leave_attachment', 'surat-dokter.pdf', 'application/pdf', '%PDF-1.4 sample bytes');

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2027-01-12',
        'end_date' => '2027-01-12',
        'reason' => 'Demam tinggi',
        'attachment_upload_id' => $upload->id,
    ])->assertCreated();

    $leave = LeaveRequest::query()->latest('id')->firstOrFail();
    expect($leave->attachment_path)->not->toBeNull()
        ->and(ChunkedUpload::query()->whereKey($upload->id)->value('used_at'))->not->toBeNull();

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    // Token yang sudah dipakai tidak boleh dipromosikan ulang pada draft lain.
    $other = leaveDraft($employee, $type, '2027-01-20', '2027-01-20');
    putJson("/api/leave-requests/{$other->ulid}", ['attachment_upload_id' => $upload->id])
        ->assertUnprocessable();
});

it('replaces the attachment on a draft through the chunked token on update', function () {
    Storage::fake('local');
    Storage::fake(ExportStorage::diskName());

    $branch = leaveBranch();
    $user = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.edit']);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'REATT', 'requires_attachment' => true]);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type, '12.00', 2027);
    $leave = leaveDraft($employee, $type, '2027-01-21', '2027-01-21');

    $upload = completedChunkedUpload($user, 'leave_attachment', 'surat-dokter.jpg', 'image/jpeg', 'jpeg-bytes');

    putJson("/api/leave-requests/{$leave->ulid}", ['attachment_upload_id' => $upload->id])
        ->assertOk();

    $leave->refresh();
    expect($leave->attachment_path)->not->toBeNull();

    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();
});

it('rejects an attachment token of another purpose or another owner', function () {
    Storage::fake('local');
    Storage::fake(ExportStorage::diskName());

    $branch = leaveBranch();
    $user = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create']);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'BADTOKEN']);
    $employee = leaveEmployee($branch);
    leaveFundedBalance($employee, $type);

    $wrongPurpose = completedChunkedUpload($user, 'test', 'x.txt', 'text/plain', 'x');

    postJson('/api/leave-requests', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'start_date' => '2027-01-13',
        'end_date' => '2027-01-13',
        'reason' => 'Token salah',
        'attachment_upload_id' => $wrongPurpose->id,
    ])->assertUnprocessable();
});

// ---------------------------------------------------------------------------
// ESS self-service: strict server-side identity, 404 lintas kepemilikan (IDOR)
// ---------------------------------------------------------------------------

/**
 * Akun karyawan self-service: profil karyawan + cabang + izin ess (opsional hr_leave).
 *
 * @return array{user: User, employee: Employee}
 */
function essEmployeeUser(Branch $branch, array $permissions = ['ess']): array
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return ['user' => $user, 'employee' => $employee->load('currentEmployment')];
}

it('returns the caller own leave balances for the requested year only', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ESSBAL']);
    $other = leaveEmployee($branch);

    leaveBalance($me, $type, 2026, ['entitled_days' => '12.00']);
    leaveBalance($other, $type, 2026, ['entitled_days' => '99.00']);

    getJson('/api/ess/leave-balances?year=2026')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee_id', $me->id)
        ->assertJsonPath('data.0.available_days', '12.00');
});

it('lists only the caller own leave requests', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ESSLIST']);
    $other = leaveEmployee($branch);

    leaveDraft($me, $type, '2026-02-02', '2026-02-02');
    leaveDraft($other, $type, '2026-02-03', '2026-02-03');

    getJson('/api/ess/leave-requests')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee.id', $me->id);
});

it('stores a self-service request using the session employee and ignores client employee_id', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ESSSTORE']);
    $other = leaveEmployee($branch);
    leaveFundedBalance($me, $type);

    // employee_id dari klien ditolak (prohibited), bukan diam-diam dipakai.
    postJson('/api/ess/leave-requests', [
        'employee_id' => $other->id,
        'leave_type_id' => $type->id,
        'start_date' => '2026-03-09',
        'end_date' => '2026-03-09',
        'reason' => 'Mengajukan sendiri',
    ])->assertUnprocessable();

    postJson('/api/ess/leave-requests', [
        'leave_type_id' => $type->id,
        'start_date' => '2026-03-09',
        'end_date' => '2026-03-10',
        'reason' => 'Mengajukan sendiri',
    ])
        ->assertCreated()
        ->assertJsonPath('data.employee.id', $me->id)
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.total_days', '2.00');

    expect(LeaveRequest::query()->where('employee_id', $other->id)->exists())->toBeFalse();
});

it('denies ESS routes to a user without an employee profile (no data leak)', function () {
    // Pengguna tanpa profil karyawan tidak punya izin `ess` (middleware 403 lebih dulu).
    Sanctum::actingAs(User::factory()->create());

    getJson('/api/ess/leave-balances')->assertForbidden();
    getJson('/api/ess/leave-requests')->assertForbidden();
});

it('forbids ESS routes without the ess permission', function () {
    $branch = leaveBranch();
    ['user' => $user] = essEmployeeUser($branch, []);
    Sanctum::actingAs($user);

    getJson('/api/ess/leave-balances')->assertForbidden();
    postJson('/api/ess/leave-requests', [])->assertForbidden();
});

it('is immune to IDOR: submit and cancel of another employee leave return 404', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'IDOR']);
    $other = leaveEmployee($branch);
    leaveFundedBalance($other, $type);
    $foreignDraft = leaveDraft($other, $type, '2026-04-01', '2026-04-01');
    $foreignPending = leaveDraft($other, $type, '2026-04-02', '2026-04-02', [
        'status' => LeaveRequest::STATUS_PENDING_APPROVAL,
    ]);

    postJson("/api/ess/leave-requests/{$foreignDraft->ulid}/submit")->assertNotFound();
    postJson("/api/ess/leave-requests/{$foreignPending->ulid}/cancel")->assertNotFound();

    $foreignDraft->refresh();
    expect($foreignDraft->status)->toBe(LeaveRequest::STATUS_DRAFT);
    expect($me->id)->not->toBe($other->id);
});

it('lets an ESS user submit and cancel their own request', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ESSOWN']);
    $balance = leaveFundedBalance($me, $type);
    $leave = leaveDraft($me, $type, '2026-04-06', '2026-04-06');

    postJson("/api/ess/leave-requests/{$leave->ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_approval');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('1.00');

    postJson("/api/ess/leave-requests/{$leave->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00');
});

it('refuses ESS cancel of a payroll-locked own request with 422', function () {
    $branch = leaveBranch();
    ['user' => $user, 'employee' => $me] = essEmployeeUser($branch);
    Sanctum::actingAs($user);

    $type = leaveType(['code' => 'ESSLOCK']);
    $leave = leaveDraft($me, $type, '2026-04-07', '2026-04-07', [
        'status' => LeaveRequest::STATUS_PENDING_APPROVAL,
        'is_locked_by_payroll' => true,
    ]);

    postJson("/api/ess/leave-requests/{$leave->ulid}/cancel")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'hr.leave_locked_by_payroll');
});

it('exposes approval history for a leave request via the entity map', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'HIST']);
    $leave = leaveDraft(leaveEmployee($branch), $type, '2026-04-08', '2026-04-08');

    getJson("/api/entity-states/leave_request/{$leave->id}/approvals")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

// ---------------------------------------------------------------------------
// Alur ApprovalFlow nyata: listener MirrorLeaveApprovalStatus & notifikasi
// ---------------------------------------------------------------------------

/**
 * Flow persetujuan cuti dengan jumlah langkah tertentu; approver = pengguna manajer.
 */
function leaveApprovalFlow(User $approver, int $steps): ApprovalFlow
{
    $flow = ApprovalFlow::query()->create([
        'name' => 'Persetujuan Cuti ' . $steps . ' Tahap',
        'code' => 'leave_flow_' . $steps . '_' . random_int(1, 999999),
        'approvable_type' => LeaveRequest::class,
        'is_active' => true,
    ]);

    for ($order = 1; $order <= $steps; $order++) {
        ApprovalFlowStep::query()->create([
            'approval_flow_id' => $flow->id,
            'step_order' => $order,
            'name' => 'Langkah ' . $order,
            'approver_type' => 'user',
            'approver_user_id' => $approver->id,
        ]);
    }

    return $flow;
}

it('finalises an approved leave through a single-step flow and consumes pending into used days', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    // SoD (#1180): pengaju (manager) dan penyetuju harus berbeda.
    $approver = leaveManagerUser($branch, ['hr_leave', 'hr_leave.approve']);
    leaveApprovalFlow($approver, 1);

    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'FLOWOK']);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-02', '2026-11-03', ['total_days' => '2.00']);

    Sanctum::actingAs($manager);
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('2.00');

    $approval = ApprovalRequest::query()
        ->where('approvable_type', LeaveRequest::class)
        ->where('approvable_id', $leave->id)
        ->firstOrFail();

    // Keputusan lewat ApprovalRequest (bukan direct approve) memicu listener final.
    $step = ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->where('step_order', 1)->firstOrFail();
    app(ApproveApprovalRequestAction::class)
        ->execute($approval, $step, (int) $approver->id, 'Disetujui');

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequest::STATUS_APPROVED)
        ->and($leave->approved_at)->not->toBeNull();

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00')
        ->and((string) $balance->used_days)->toBe('2.00');
});

it('moves a multi-step flow through in_progress without consuming balance until the final step', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    // SoD (#1180): pengaju (manager) dan penyetuju harus berbeda.
    $approver = leaveManagerUser($branch, ['hr_leave', 'hr_leave.approve']);
    leaveApprovalFlow($approver, 2);

    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'FLOWSTEP']);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-09', '2026-11-09');

    Sanctum::actingAs($manager);
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    $approval = ApprovalRequest::query()
        ->where('approvable_type', LeaveRequest::class)
        ->where('approvable_id', $leave->id)
        ->firstOrFail();

    $first = ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->where('step_order', 1)->firstOrFail();
    app(ApproveApprovalRequestAction::class)
        ->execute($approval, $first, (int) $approver->id, null);

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequest::STATUS_PENDING_APPROVAL);

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('1.00')
        ->and((string) $balance->used_days)->toBe('0.00');
});

it('rejects a leave through a flow and returns pending days with the reason stored', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    leaveApprovalFlow($manager, 1);

    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'FLOWREJ']);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-12', '2026-11-12');

    Sanctum::actingAs($manager);
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    $approval = ApprovalRequest::query()
        ->where('approvable_type', LeaveRequest::class)
        ->where('approvable_id', $leave->id)
        ->firstOrFail();
    $step = ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->firstOrFail();

    app(RejectApprovalRequestAction::class)
        ->execute($approval, $step, (int) $manager->id, 'Tidak sesuai kebijakan');

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequest::STATUS_REJECTED)
        ->and($leave->rejection_reason)->toBe('Tidak sesuai kebijakan');

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('0.00')
        ->and((string) $balance->used_days)->toBe('0.00');
});

it('ignores approval events for a leave that is no longer pending (listener guard)', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, ['hr_leave', 'hr_leave.create', 'hr_leave.approve']);
    // SoD (#1180): pengaju (manager) dan penyetuju harus berbeda.
    $approver = leaveManagerUser($branch, ['hr_leave', 'hr_leave.approve']);
    leaveApprovalFlow($approver, 1);

    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'FLOWGUARD']);
    $balance = leaveFundedBalance($requester, $type);
    $leave = leaveDraft($requester, $type, '2026-11-13', '2026-11-13');

    Sanctum::actingAs($manager);
    postJson("/api/leave-requests/{$leave->ulid}/submit")->assertOk();

    $approval = ApprovalRequest::query()
        ->where('approvable_type', LeaveRequest::class)
        ->where('approvable_id', $leave->id)
        ->firstOrFail();

    // Status sudah dibatalkan di luar alur: listener harus diam (tanpa mengubah saldo).
    $leave->update(['status' => LeaveRequest::STATUS_CANCELLED]);
    $step = ApprovalRequestStep::query()->where('approval_request_id', $approval->id)->firstOrFail();

    app(ApproveApprovalRequestAction::class)
        ->execute($approval, $step, (int) $approver->id, null);

    $leave->refresh();
    expect($leave->status)->toBe(LeaveRequest::STATUS_CANCELLED);

    $balance->refresh();
    expect((string) $balance->pending_days)->toBe('1.00')
        ->and((string) $balance->used_days)->toBe('0.00');
});

it('resolves leave request approval notifications to the ulid-based target url', function () {
    $branch = leaveBranch();
    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'NOTIF']);
    $leave = leaveDraft($requester, $type, '2026-11-16', '2026-11-16');

    $manager = leaveManagerUser($branch, []);

    $approval = ApprovalRequest::query()->create([
        'approval_flow_id' => leaveApprovalFlow($manager, 1)->id,
        'approvable_type' => LeaveRequest::class,
        'approvable_id' => $leave->id,
        'branch_id' => $branch->id,
        'current_step_order' => 1,
        'status' => 'pending',
        'submitted_by' => $manager->id,
        'submitted_at' => now(),
    ]);

    $listener = app(DispatchGenericNotification::class);
    $method = new ReflectionMethod($listener, 'targetUrlFor');
    $method->setAccessible(true);

    expect($method->invoke($listener, $approval))->toBe("/hr/leaves/{$leave->ulid}");

    // Approvable yang sudah hilang jatuh kembali ke halaman persetujuan umum.
    $orphan = clone $approval;
    $orphan->approvable_id = 999999;
    expect($method->invoke($listener, $orphan))->toBe('/my-approvals');
});

it('resolves leave request branch and document number through the shared registries', function () {
    $branch = leaveBranch();
    $requester = leaveEmployee($branch);
    $type = leaveType(['code' => 'REGISTRY']);
    $leave = leaveDraft($requester, $type, '2026-11-17', '2026-11-17');

    $registry = app(BranchResolverRegistry::class);
    expect($registry->isRegistered(LeaveRequest::class))->toBeTrue()
        ->and($registry->resolve($leave))->toBe($branch->id);

    $numbers = app(DocumentNumberResolver::class);
    expect($numbers->resolve(LeaveRequest::class, $leave->id))->toBe($leave->request_number);
});

// ---------------------------------------------------------------------------
// Hardening PR #1048 (B1–B4): input ketat, bail, anchor \z, dan null eksplisit
// ---------------------------------------------------------------------------

it('rejects a boolean employee_id from a branch user with 422 and writes nothing (cross-branch bypass)', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    $type = leaveType(['code' => 'BOOLID']);
    $before = EmployeeLeaveBalance::query()->count();

    postJson('/api/employee-leave-balances', [
        'employee_id' => true,
        'leave_type_id' => $type->id,
        'year' => 2026,
    ])->assertStatus(422);

    postJson('/api/leave-requests', [
        'employee_id' => true,
        'leave_type_id' => $type->id,
        'start_date' => '2026-11-17',
        'reason' => 'Uji',
    ])->assertStatus(422);

    expect(EmployeeLeaveBalance::query()->count())->toBe($before);
});

it('rejects non-canonical employee and leave type ids (float, signed, array) with 422', function (mixed $badId) {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    $employee = leaveEmployee($branch);
    $type = leaveType(['code' => 'BADID' . random_int(100, 999)]);

    postJson('/api/employee-leave-balances', [
        'employee_id' => $badId,
        'leave_type_id' => $type->id,
        'year' => 2026,
    ])->assertStatus(422);

    postJson('/api/leave-requests', [
        'employee_id' => $badId,
        'leave_type_id' => $type->id,
        'start_date' => '2026-11-17',
        'reason' => 'Uji',
    ])->assertStatus(422);

    expect(EmployeeLeaveBalance::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
})->with([
    'bool true' => [true],
    'float string' => ['1.5'],
    'plus sign' => ['+1'],
    'nested array' => [[1]],
]);

it('keeps non-scalar query filters safe on HR leave listings', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    getJson('/api/employee-leave-balances?year[]=2026')->assertOk();
    getJson('/api/employee-leave-balances?year=1.5')->assertOk();
    getJson('/api/leave-requests?employee_id[]=1&leave_type_id=1.5&per_page=1.5')->assertOk();
});

it('answers nested array input on DB-backed fields with 422 instead of 500', function (string $kind) {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    $employee = leaveEmployee($branch);
    $type = leaveType(['code' => 'NESTED' . random_int(100, 999)]);

    $response = match ($kind) {
        'balance employee_id' => postJson('/api/employee-leave-balances', ['employee_id' => [[$employee->id], [2]], 'leave_type_id' => $type->id, 'year' => 2026]),
        'balance leave_type_id' => postJson('/api/employee-leave-balances', ['employee_id' => $employee->id, 'leave_type_id' => [[$type->id], [2]], 'year' => 2026]),
        'leave employee_id' => postJson('/api/leave-requests', ['employee_id' => [[$employee->id], [2]], 'leave_type_id' => $type->id, 'start_date' => '2026-11-17', 'reason' => 'Uji']),
        'leave type code' => postJson('/api/leave-types', ['code' => ['ANNUAL'], 'name' => 'Tahunan']),
    };

    $response->assertStatus(422);
})->with([
    'balance employee_id' => ['balance employee_id'],
    'balance leave_type_id' => ['balance leave_type_id'],
    'leave employee_id' => ['leave employee_id'],
    'leave type code' => ['leave type code'],
]);

it('never stores a newline in regex-anchored fields and rejects an embedded newline with 422', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    // Trailing newline dibuang TrimStrings (framework) sebelum regex, jadi nilai tersimpan bersih.
    postJson('/api/leave-types', [
        'code' => "ANNUAL\n",
        'name' => 'Tahunan',
    ])->assertCreated()->assertJsonPath('data.code', 'ANNUAL');

    expect(LeaveType::query()->where('code', "ANNUAL\n")->exists())->toBeFalse();

    // Newline di tengah tidak diperbaiki framework: \z menolaknya dengan 422 (bukan 500).
    postJson('/api/leave-types', [
        'code' => "AN\nNUAL",
        'name' => 'Tahunan',
    ])->assertStatus(422);

    $employee = leaveEmployee($branch);
    $type = leaveType(['code' => 'NLDAYS']);

    postJson('/api/employee-leave-balances', [
        'employee_id' => $employee->id,
        'leave_type_id' => $type->id,
        'year' => 2026,
        'entitled_days' => "12\n3",
    ])->assertStatus(422);

    expect(EmployeeLeaveBalance::query()->where('employee_id', $employee->id)->exists())->toBeFalse();
});

it('answers explicit null on NOT NULL defaulted columns with 422 instead of a database error', function () {
    $branch = leaveBranch();
    $manager = leaveManagerUser($branch, leaveFullPermissions());
    Sanctum::actingAs($manager);

    postJson('/api/leave-types', [
        'code' => 'TEST_NULL',
        'name' => 'Test',
        'default_days_per_year' => null,
    ])->assertStatus(422);

    expect(LeaveType::query()->where('code', 'TEST_NULL')->exists())->toBeFalse();
});

it('searches leave requests by request number, reason, and employee name', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $type = leaveType(['code' => 'LRSRCH']);
    $budi = leaveEmployee($branch);
    $budi->update(['name' => 'Budi Pencari']);
    $sari = leaveEmployee($branch);
    $sari->update(['name' => 'Sari Lainnya']);

    leaveDraft($budi, $type, '2026-03-02', '2026-03-02', ['request_number' => 'HR-LV-SRCH01', 'reason' => 'Acara keluarga']);
    leaveDraft($sari, $type, '2026-03-03', '2026-03-03', ['request_number' => 'HR-LV-SRCH02', 'reason' => 'Berobat jalan']);

    getJson('/api/leave-requests?search=SRCH01')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.request_number', 'HR-LV-SRCH01');

    getJson('/api/leave-requests?search=' . urlencode('Berobat'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.request_number', 'HR-LV-SRCH02');

    getJson('/api/leave-requests?search=' . urlencode('Budi Pencari'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.request_number', 'HR-LV-SRCH01');

    getJson('/api/leave-requests?search=tidak-ada-hasil')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    getJson('/api/leave-requests?search[]=x')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('searches employee leave balances by employee and leave type name', function () {
    $branch = leaveBranch();
    Sanctum::actingAs(leaveManagerUser($branch, ['hr_leave']));

    $annual = leaveType(['code' => 'BALSRCHA', 'name' => 'Cuti Tahunan Cari']);
    $sick = leaveType(['code' => 'BALSRCHB', 'name' => 'Cuti Sakit Cari']);
    $budi = leaveEmployee($branch);
    $budi->update(['name' => 'Budi Saldo']);
    $sari = leaveEmployee($branch);
    $sari->update(['name' => 'Sari Saldo']);

    leaveBalance($budi, $annual, 2026);
    leaveBalance($sari, $sick, 2026);

    getJson('/api/employee-leave-balances?search=' . urlencode('Budi Saldo'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee_id', $budi->id);

    getJson('/api/employee-leave-balances?search=' . urlencode('Sakit Cari'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.employee_id', $sari->id);

    getJson('/api/employee-leave-balances?search[]=x')
        ->assertOk()
        ->assertJsonCount(2, 'data');
});
