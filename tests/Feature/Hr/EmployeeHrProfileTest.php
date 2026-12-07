<?php

use App\Models\Branch;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Support\Privacy\PiiMasker;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('hr');

const HR_NIK = '3174012345678901';
const HR_NPWP = '012345678901234';
const HR_BPJS_KES = '0001234567890';
const HR_BPJS_TK = '12345678901';
const HR_BANK = '1234567890';

/**
 * Payload valid lengkap. Setiap test membuat datanya sendiri (mandiri).
 *
 * @return array<string, mixed>
 */
function hrPayload(array $overrides = []): array
{
    return array_merge([
        'ptkp_status' => 'K/1',
        'marital_status' => 'married',
        'dependents_count' => 1,
        'tax_calculation_method' => 'gross',
        'jkk_risk_group' => 'low',
        'is_bpjs_kesehatan_enrolled' => true,
        'is_bpjs_ketenagakerjaan_enrolled' => true,
        'bank_name' => 'Bank Central Asia',
        'bank_branch' => 'KCP Sudirman',
        'bank_account_holder' => 'Budi Santoso',
        'nik' => HR_NIK,
        'npwp_16' => HR_NPWP,
        'bpjs_kesehatan_no' => HR_BPJS_KES,
        'bpjs_ketenagakerjaan_no' => HR_BPJS_TK,
        'bank_account_number' => HR_BANK,
    ], $overrides);
}

/**
 * Karyawan dengan employment di cabang tertentu, agar isolasi cabang bisa diuji.
 */
function hrEmployeeInBranch(?Branch $branch = null): Employee
{
    $employee = Employee::factory()->create();

    if ($branch !== null) {
        Employment::factory()->withBranch($branch->id)->create([
            'employee_id' => $employee->id,
            'is_current' => true,
        ]);
    }

    return $employee;
}

beforeEach(function () {
    $this->seed(PermissionSeeder::class);
});

test('upsert creates profile with encrypted pii, last4, and blind index', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())
        ->assertOk()
        ->assertJsonPath('data.nik_masked', '************8901');

    $row = DB::table('employee_hr_profiles')->where('employee_id', $employee->id)->first();

    expect($row->nik_encrypted)->not->toBeNull()
        ->and($row->nik_encrypted)->not->toContain(HR_NIK)
        ->and($row->npwp_16_encrypted)->not->toContain(HR_NPWP)
        ->and($row->bpjs_kesehatan_no_encrypted)->not->toContain(HR_BPJS_KES)
        ->and($row->bpjs_ketenagakerjaan_no_encrypted)->not->toContain(HR_BPJS_TK)
        ->and($row->bank_account_number_encrypted)->not->toContain(HR_BANK)
        ->and($row->nik_last4)->toBe('8901')
        ->and($row->nik_hash)->toBe(PiiMasker::blindIndex(HR_NIK, 'nik'))
        ->and($row->npwp_16_hash)->toBe(PiiMasker::blindIndex(HR_NPWP, 'npwp_16'));
});

test('read returns masked pii by default and never plaintext', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee', 'employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();

    getJson("/api/employees/{$employee->id}/hr-profile")
        ->assertOk()
        ->assertJsonPath('data.nik_masked', '************8901')
        ->assertJsonPath('data.bank_account_number_masked', '************7890')
        ->assertJsonMissing(['nik' => HR_NIK])
        ->assertJsonMissing(['bank_account_number' => HR_BANK])
        ->assertDontSee(HR_NIK)
        ->assertDontSee(HR_BANK)
        ->assertJsonMissingPath('data.nik_encrypted')
        ->assertJsonMissingPath('data.nik_hash');
});

test('reveal succeeds for user with hr_payroll.view_sensitive', function () {
    $employee = hrEmployeeInBranch();
    $writer = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($writer, ['*']);
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();

    $viewer = createTestUserWithPermissions(['employee', 'hr_payroll.view_sensitive']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$employee->id}/hr-profile?reveal=1")
        ->assertOk()
        ->assertJsonPath('data.nik', HR_NIK)
        ->assertJsonPath('data.bank_account_number', HR_BANK);
});

test('reveal returns 403 with error code for user without view_sensitive', function () {
    $employee = hrEmployeeInBranch();
    $writer = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($writer, ['*']);
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();

    $viewer = createTestUserWithPermissions(['employee', 'hr_payroll']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$employee->id}/hr-profile?reveal=1")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'hr.pii_reveal_forbidden')
        ->assertDontSee(HR_NIK);
});

test('plaintext pii never leaks into activity_log on create, update, or reveal', function () {
    $employee = hrEmployeeInBranch();
    $writer = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($writer, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload([
        'nik' => '3174019876543210',
        'bank_account_number' => '9988776655',
    ]))->assertOk();

    $viewer = createTestUserWithPermissions(['employee', 'hr_payroll.view_sensitive']);
    Sanctum::actingAs($viewer, ['*']);
    getJson("/api/employees/{$employee->id}/hr-profile?reveal=1")->assertOk();

    $logs = DB::table('activity_log')->get();

    // Pastikan log memang terisi (bukan kosong), agar asersi di bawah tidak lolos secara vakum.
    expect($logs->where('subject_type', EmployeeHrProfile::class)->count())->toBeGreaterThan(0);

    $blob = $logs->map(fn ($log) => (string) $log->properties . (string) $log->description)->implode(' ');

    foreach ([HR_NIK, '3174019876543210', HR_NPWP, HR_BPJS_KES, HR_BPJS_TK, HR_BANK, '9988776655'] as $plaintext) {
        expect($blob)->not->toContain($plaintext);
    }

    expect($logs->where('description', 'hr.pii_revealed'))->toHaveCount(1);
});

test('rejects nik that is not 16 digits with 422', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['nik' => '12345']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['nik']);
});

test('rejects duplicate nik belonging to another employee with 422', function () {
    $first = hrEmployeeInBranch();
    $second = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$first->id}/hr-profile", hrPayload())->assertOk();

    putJson("/api/employees/{$second->id}/hr-profile", hrPayload())
        ->assertStatus(422)
        ->assertJsonValidationErrors(['nik']);
});

test('keeps the same nik when updating the same employee', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['marital_status' => 'divorced']))
        ->assertOk();
});

test('rejects invalid ptkp status with 422', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['ptkp_status' => 'XX/9']))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ptkp_status']);
});

test('rejects non-scalar payload value with 422', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['nik' => ['16' => HR_NIK]]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'hr.payload_invalid');
});

test('branch-scoped user gets 404 for employee outside their branch', function () {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();

    $viewer = createTestUserWithPermissions(['employee', 'employee.edit']);
    Employment::factory()->withBranch($ownBranch->id)->create([
        'employee_id' => $viewer->employee->id,
        'is_current' => true,
    ]);

    $outsider = hrEmployeeInBranch($otherBranch);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$outsider->id}/hr-profile")->assertNotFound();
    putJson("/api/employees/{$outsider->id}/hr-profile", hrPayload())->assertNotFound();
});

test('branch-scoped user can access employee in their own branch', function () {
    $branch = Branch::factory()->create();

    $viewer = createTestUserWithPermissions(['employee', 'employee.edit']);
    Employment::factory()->withBranch($branch->id)->create([
        'employee_id' => $viewer->employee->id,
        'is_current' => true,
    ]);

    $colleague = hrEmployeeInBranch($branch);
    Sanctum::actingAs($viewer, ['*']);

    putJson("/api/employees/{$colleague->id}/hr-profile", hrPayload())->assertOk();
});

test('ensurePayrollAccounts is idempotent and does not overwrite admin mapping', function () {
    $this->seed(CoaSeeder::class);

    $countAccounts = fn () => DB::table('accounts')->whereIn('code', ['21210', '21220', '21230', '21240', '52100', '52110', '52120', '52130'])->count();
    $firstCount = $countAccounts();

    $this->seed(CoaSeeder::class);

    expect($countAccounts())->toBe($firstCount)->toBe(8);

    $customId = DB::table('settings')->where('key', 'payroll_payable_account_id')->value('value');
    expect($customId)->not->toBeNull();
    DB::table('settings')->where('key', 'payroll_payable_account_id')->update(['value' => '999999']);

    $this->seed(CoaSeeder::class);

    expect(DB::table('settings')->where('key', 'payroll_payable_account_id')->value('value'))->toBe('999999');

    DB::table('settings')->where('key', 'payroll_payable_account_id')->update(['value' => $customId]);
});

test('hr permissions seeder is idempotent', function () {
    $count = fn () => DB::table('permissions')->whereIn('name', [
        'hr_attendance', 'hr_attendance.export',
        'hr_leave', 'hr_leave.approve',
        'hr_overtime', 'hr_overtime.approve',
        'hr_payroll', 'hr_payroll.view_sensitive', 'hr_payroll.post', 'hr_payroll.reverse',
        'ess',
    ])->count();

    $first = $count();
    $this->seed(PermissionSeeder::class);

    expect($count())->toBe($first)->toBe(11);
});

test('payroll pii helper masks and normalizes values', function () {
    expect(PiiMasker::normalizeDigits('3174-0123 4567.8901'))->toBe(HR_NIK)
        ->and(PiiMasker::extractLast4('3174-0123 4567.8901'))->toBe('8901')
        ->and(PiiMasker::extractLast4(null))->toBeNull()
        ->and(PiiMasker::mask('8901', 16))->toBe('************8901')
        ->and(PiiMasker::blindIndex(HR_NIK, 'nik'))->not->toBe(PiiMasker::blindIndex(HR_NIK, 'npwp_16'));
});

test('profile model excludes all encrypted and hash columns from audit log options', function () {
    $profile = new EmployeeHrProfile;
    $options = (fn () => $this->auditExcludedAttributes())->call($profile);

    foreach ([...EmployeeHrProfile::ENCRYPTED_FIELDS, ...EmployeeHrProfile::HASH_FIELDS] as $column) {
        expect($options)->toContain($column);
    }
});
