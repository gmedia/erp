<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Employee;
use App\Models\EmployeeHrProfile;
use App\Models\Employment;
use App\Support\Privacy\PiiMasker;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\ReportConfigurationSeeder;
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
    $activeCoaVersions = CoaVersion::query()->where('status', 'active')->count();
    $firstCount = $countAccounts();

    $this->seed(CoaSeeder::class);

    expect($countAccounts())->toBe($firstCount)->toBe($activeCoaVersions * 8);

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
        'hr_payroll.export_coretax',
        'ess',
    ])->count();

    $first = $count();
    $this->seed(PermissionSeeder::class);

    expect($count())->toBe($first)->toBe(12);
});

test('permission hr_payroll.export_coretax is registered', function () {
    expect(DB::table('permissions')->where('name', 'hr_payroll.export_coretax')->exists())->toBeTrue();
});

test('accepts all K/I and TK/K ptkp codes including K/I/0..3', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    foreach (['TK/0', 'K/3', 'K/I/0', 'K/I/1', 'K/I/2', 'K/I/3'] as $ptkp) {
        putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['ptkp_status' => $ptkp]))
            ->assertOk()
            ->assertJsonPath('data.ptkp_status', $ptkp);
    }
});

test('payroll expense accounts 52100..52130 are children of 50000, not of leaf 52000', function () {
    $this->seed(CoaSeeder::class);

    $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');
    $parentOf = fn (string $code) => DB::table('accounts')
        ->where('coa_version_id', $coaVersionId)
        ->where('code', $code)
        ->value('parent_id');

    $expenseId = DB::table('accounts')->where('coa_version_id', $coaVersionId)->where('code', '50000')->value('id');
    $leafId = DB::table('accounts')->where('coa_version_id', $coaVersionId)->where('code', '52000')->value('id');

    expect($parentOf('52000'))->toBe($expenseId)
        ->and(DB::table('accounts')->where('parent_id', $leafId)->count())->toBe(0);

    foreach (['52100', '52110', '52120', '52130'] as $code) {
        expect($parentOf($code))->toBe($expenseId);
    }
});

test('journal posting to leaf 52000 succeeds after CoaSeeder', function () {
    $this->seed(CoaSeeder::class);

    $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');
    $expense = Account::query()->where('coa_version_id', $coaVersionId)->where('code', '52000')->firstOrFail();
    $cash = Account::query()->where('coa_version_id', $coaVersionId)->where('code', '11110')->firstOrFail();

    $entry = app(CreateJournalEntryAction::class)->execute([
        'entry_date' => '2026-03-02',
        'description' => 'Beban uji ke akun daun 52000',
        'status' => 'posted',
        'lines' => [
            ['account_id' => $expense->id, 'debit' => 100000, 'credit' => 0],
            ['account_id' => $cash->id, 'debit' => 0, 'credit' => 100000],
        ],
    ]);

    expect($entry->status)->toBe('posted');
});

test('payroll income statement row includes payroll expense codes', function () {
    $this->seed(CoaSeeder::class);
    $this->seed(ReportConfigurationSeeder::class);

    $codes = DB::table('report_sections as rs')
        ->join('report_configurations as rc', 'rc.id', '=', 'rs.report_configuration_id')
        ->where('rc.report_type', 'income_statement')
        ->where('rs.code', 'operating_expense')
        ->value('rs.account_codes');

    expect(json_decode((string) $codes, true))->toContain('52000', '52100', '52110', '52120', '52130');
});

test('payroll liability accounts 21210..21240 are current liabilities at level 3', function () {
    $this->seed(CoaSeeder::class);

    $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');

    foreach (['21210', '21220', '21230', '21240'] as $code) {
        $row = DB::table('accounts')->where('coa_version_id', $coaVersionId)->where('code', $code)->first();

        expect($row->sub_type)->toBe('current_liability')
            ->and((int) $row->level)->toBe(3);
    }
});

test('payroll gl account settings are seeded as null placeholders and exposed in admin settings keys', function () {
    expect(DB::table('settings')->where('key', 'payroll_payable_account_id')->exists())->toBeTrue();

    foreach ([
        'payroll_payable_account_id',
        'payroll_pph21_payable_account_id',
        'payroll_bpjs_kesehatan_payable_account_id',
        'payroll_bpjs_ketenagakerjaan_payable_account_id',
        'payroll_salary_expense_account_id',
        'payroll_allowance_expense_account_id',
        'payroll_bpjs_employer_expense_account_id',
        'payroll_thr_expense_account_id',
    ] as $key) {
        expect(DB::table('settings')->where('key', $key)->exists())->toBeTrue();
    }
});

test('reveal with a broken ciphertext returns 200 with null instead of 500', function () {
    $employee = hrEmployeeInBranch();
    $writer = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($writer, ['*']);
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();

    DB::table('employee_hr_profiles')
        ->where('employee_id', $employee->id)
        ->update(['nik_encrypted' => 'not-a-valid-ciphertext']);

    $viewer = createTestUserWithPermissions(['employee', 'hr_payroll.view_sensitive']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$employee->id}/hr-profile?reveal=1")
        ->assertOk()
        ->assertJsonPath('data.nik', null);
});

test('reveal without view_sensitive is 403 even when the employee has no profile', function () {
    $employee = hrEmployeeInBranch();
    $viewer = createTestUserWithPermissions(['employee', 'hr_payroll']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$employee->id}/hr-profile?reveal=1")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'hr.pii_reveal_forbidden');
});

test('cross-branch put with invalid duplicate pii returns 404 not 422', function () {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();

    $viewer = createTestUserWithPermissions(['employee', 'employee.edit']);
    Employment::factory()->withBranch($ownBranch->id)->create([
        'employee_id' => $viewer->employee->id,
        'is_current' => true,
    ]);

    $outsider = hrEmployeeInBranch($otherBranch);
    $existing = hrEmployeeInBranch($ownBranch);

    $writer = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($writer, ['*']);
    putJson("/api/employees/{$existing->id}/hr-profile", hrPayload())->assertOk();

    Sanctum::actingAs($viewer, ['*']);

    putJson("/api/employees/{$outsider->id}/hr-profile", hrPayload(['nik' => '123']))->assertNotFound();
    putJson("/api/employees/{$outsider->id}/hr-profile", hrPayload())->assertNotFound();
});

test('cross-branch put with non-scalar pii payload returns 404 not 422 (no existence oracle)', function () {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();

    $viewer = createTestUserWithPermissions(['employee', 'employee.edit']);
    Employment::factory()->withBranch($ownBranch->id)->create([
        'employee_id' => $viewer->employee->id,
        'is_current' => true,
    ]);

    $outsider = hrEmployeeInBranch($otherBranch);
    Sanctum::actingAs($viewer, ['*']);

    putJson("/api/employees/{$outsider->id}/hr-profile", ['nik' => ['x']])->assertNotFound();
});

test('admin settings rejects non-scalar and boolean payroll account ids with 422 instead of 500', function () {
    $this->seed(CoaSeeder::class);

    $admin = createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']);
    Sanctum::actingAs($admin, ['*']);

    foreach ([[['x']], true] as $junk) {
        putJson('/api/admin-settings', ['payroll_payable_account_id' => $junk])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['payroll_payable_account_id']);
    }
});

test('admin settings stores and returns a valid leaf payroll account id', function () {
    $this->seed(CoaSeeder::class);

    $coaVersionId = DB::table('coa_versions')->where('name', 'COA 2026 Enhanced')->value('id');
    $leaf = Account::query()
        ->where('coa_version_id', $coaVersionId)
        ->where('code', '21210')
        ->firstOrFail();

    $admin = createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']);
    Sanctum::actingAs($admin, ['*']);

    putJson('/api/admin-settings', ['payroll_payable_account_id' => $leaf->id])->assertOk();

    expect(DB::table('settings')->where('key', 'payroll_payable_account_id')->value('value'))
        ->toBe((string) $leaf->id);

    getJson('/api/admin-settings')
        ->assertOk()
        ->assertJsonPath('settings.accounting.payroll_payable_account_id', (string) $leaf->id);
});

test('check-any permission denies user lacking both and allows OR branch with hr_payroll alone', function () {
    $employee = hrEmployeeInBranch();

    $none = createTestUserWithPermissions(['hr_leave']);
    Sanctum::actingAs($none, ['*']);
    getJson("/api/employees/{$employee->id}/hr-profile")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');

    $payrollOnly = createTestUserWithPermissions(['hr_payroll']);
    Sanctum::actingAs($payrollOnly, ['*']);
    getJson("/api/employees/{$employee->id}/hr-profile")->assertOk();
});

test('reading hr profile without reveal returns null data when no profile exists', function () {
    $employee = hrEmployeeInBranch();
    $viewer = createTestUserWithPermissions(['employee']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/employees/{$employee->id}/hr-profile")
        ->assertOk()
        ->assertExactJson(['data' => null]);
});

test('non-digit pii input returns 422 and does not clear stored value', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();

    foreach (['---', 'abc'] as $junk) {
        putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['nik' => $junk]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nik']);
    }

    expect(DB::table('employee_hr_profiles')->where('employee_id', $employee->id)->value('nik_last4'))
        ->toBe('8901');
});

test('explicit null pii clears the stored value', function () {
    $employee = hrEmployeeInBranch();
    $user = createTestUserWithPermissions(['employee.edit']);
    Sanctum::actingAs($user, ['*']);

    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload())->assertOk();
    putJson("/api/employees/{$employee->id}/hr-profile", hrPayload(['nik' => null]))->assertOk();

    expect(DB::table('employee_hr_profiles')->where('employee_id', $employee->id)->value('nik_last4'))
        ->toBeNull();
});

test('blind index uses config key when set and rejects empty key material', function () {
    config(['privacy.pii_hmac_key' => 'configured-secret']);
    $withConfig = PiiMasker::blindIndex(HR_NIK, 'nik');

    config(['privacy.pii_hmac_key' => null, 'app.key' => 'base64:' . base64_encode(str_repeat('a', 32))]);
    $withDerived = PiiMasker::blindIndex(HR_NIK, 'nik');

    expect($withConfig)->not->toBe($withDerived);

    config(['app.key' => '']);
    expect(fn () => PiiMasker::blindIndex(HR_NIK, 'nik'))->toThrow(RuntimeException::class);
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
