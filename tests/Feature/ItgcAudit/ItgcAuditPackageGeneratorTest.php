<?php

use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\SecurityLog;
use App\Models\SupplierBill;
use App\Models\User;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Services\ItgcAudit\ItgcAuditPackageGenerator;
use App\Support\ExportStorage;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\get;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('itgc-audit');

/**
 * @return array{0: Company, 1: Branch}
 */
function itgcAuditTenant(): array
{
    $company = Company::factory()->create(['is_default' => false, 'is_active' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function itgcAuditFiscalYear(int $year = 2026): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => $year . '-01-01',
        'end_date' => $year . '-12-31',
        'status' => 'open',
    ]);
}

/**
 * @param  list<string>  $permissionNames
 * @param  array<string, mixed>  $employeeOverrides
 * @param  array<string, mixed>  $employmentOverrides
 * @return array{0: User, 1: Employee, 2: Employment}
 */
function itgcAuditEmployee(
    Company $company,
    Branch $branch,
    array $permissionNames = [],
    array $employeeOverrides = [],
    array $employmentOverrides = [],
): array {
    $user = User::factory()->create();
    $employee = Employee::factory()->create(array_merge([
        'user_id' => $user->id,
    ], $employeeOverrides));
    $employment = Employment::factory()->create(array_merge([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
        'employment_status' => 'regular',
        'termination_date' => null,
    ], $employmentOverrides));

    if ($permissionNames !== []) {
        $permissionIds = [];
        foreach ($permissionNames as $name) {
            $permissionIds[] = Permission::query()->firstOrCreate(
                ['name' => $name],
                ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
            )->id;
        }

        $employee->permissions()->sync($permissionIds);
    }

    return [$user, $employee, $employment];
}

function itgcAuditPostedJournal(
    Company $company,
    FiscalYear $fiscalYear,
    string $bookCode,
    string $entryNumber,
    string $entryDate,
    string $debit = '100.00',
    string $credit = '100.00',
    ?Carbon $postedAt = null,
    string $journalType = 'general',
): JournalEntry {
    $journal = JournalEntry::factory()->create([
        'company_id' => $company->id,
        'book_code' => $bookCode,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_number' => $entryNumber,
        'entry_date' => $entryDate,
        'description' => 'ITGC audit test journal',
        'status' => 'posted',
        'journal_type' => $journalType,
        'created_by' => null,
        'posted_by' => null,
        'posted_at' => $postedAt ?? Carbon::parse($entryDate)->setTime(12, 0),
    ]);

    $account = Account::factory()->create();

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journal->id,
        'account_id' => $account->id,
        'debit' => $debit,
        'credit' => '0.00',
    ]);

    JournalEntryLine::factory()->create([
        'journal_entry_id' => $journal->id,
        'account_id' => $account->id,
        'debit' => '0.00',
        'credit' => $credit,
    ]);

    return $journal;
}

function itgcAuditPackageRecord(
    Company $company,
    FiscalYear $fiscalYear,
    string $packageCode,
    string $disk,
    string $path,
    bool $writeFile = true,
): ItgcAuditPackage {
    $bytes = 'PK-ITGC-TEST-' . $packageCode;

    if ($writeFile) {
        Storage::disk($disk)->put($path, $bytes);
    }

    return ItgcAuditPackage::query()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
        'package_code' => $packageCode,
        'status' => ItgcAuditPackage::STATUS_COMPLETED,
        'controls_summary_json' => [],
        'manifest_sha256' => hash('sha256', 'manifest-' . $packageCode),
        'archive_disk' => $disk,
        'archive_path' => $path,
        'archive_size_bytes' => $writeFile ? strlen($bytes) : 0,
        'generated_by' => null,
        'generated_at' => now(),
    ]);
}

/**
 * @return array<string, string>
 */
function itgcAuditZipEntries(ItgcAuditPackage $package): array
{
    $zipPath = tempnam(sys_get_temp_dir(), 'itgc-zip-test-');
    expect($zipPath)->not->toBeFalse();
    file_put_contents((string) $zipPath, (string) Storage::disk($package->archive_disk)->get($package->archive_path));

    $zip = new ZipArchive;
    expect($zip->open((string) $zipPath))->toBeTrue();

    $entries = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = $zip->getNameIndex($index);
        expect($name)->not->toBeFalse();
        $entries[(string) $name] = (string) $zip->getFromName((string) $name);
    }

    $zip->close();
    @unlink((string) $zipPath);

    return $entries;
}

/**
 * @return list<array<string, string>>
 */
function itgcAuditCsvRows(string $csv): array
{
    $lines = preg_split('/\r\n|\n|\r/', trim($csv)) ?: [];

    if ($lines === []) {
        return [];
    }

    $headers = str_getcsv((string) array_shift($lines), ',', '"', '');
    $rows = [];

    foreach ($lines as $line) {
        if ($line === '') {
            continue;
        }

        $cells = str_getcsv($line, ',', '"', '');
        $row = [];
        foreach ($headers as $index => $header) {
            $row[(string) $header] = (string) ($cells[$index] ?? '');
        }
        $rows[] = $row;
    }

    return $rows;
}

test('migration creates itgc audit packages schema and seeds permissions idempotently', function () {
    expect(Schema::hasTable('itgc_audit_packages'))->toBeTrue()
        ->and(Schema::hasColumns('itgc_audit_packages', [
            'id',
            'ulid',
            'company_id',
            'fiscal_year_id',
            'period_start',
            'period_end',
            'package_code',
            'status',
            'controls_summary_json',
            'manifest_sha256',
            'archive_disk',
            'archive_path',
            'archive_size_bytes',
            'generated_by',
            'generated_at',
            'created_at',
            'updated_at',
        ]))->toBeTrue();

    $names = ['itgc_audit', 'itgc_audit.generate', 'itgc_audit.export', 'itgc_audit.delete'];
    expect(Permission::query()->whereIn('name', $names)->count())->toBe(4);

    $parent = Permission::query()->where('name', 'itgc_audit')->firstOrFail();
    expect($parent->display_name)->toBe('ITGC Audit Evidence Package')
        ->and($parent->parent_id)->toBeNull();

    foreach (['generate', 'export', 'delete'] as $action) {
        $child = Permission::query()->where('name', 'itgc_audit.' . $action)->firstOrFail();
        expect($child->parent_id)->toBe($parent->id)
            ->and($child->display_name)->not->toBeEmpty();
    }

    $definitions = require database_path('seeders/permissions/itgc-audit.php');
    expect($definitions)->toBe([
        [
            'name' => 'itgc_audit',
            'display_name' => 'ITGC Audit Evidence Package',
            'child' => [
                ['name' => 'itgc_audit.generate', 'display_name' => 'Generate ITGC Audit Evidence Package', 'child' => []],
                ['name' => 'itgc_audit.export', 'display_name' => 'Export ITGC Audit Evidence Package', 'child' => []],
                ['name' => 'itgc_audit.delete', 'display_name' => 'Delete ITGC Audit Evidence Package', 'child' => []],
            ],
        ],
    ]);

    $this->seed(PermissionSeeder::class);
    expect(Permission::query()->whereIn('name', $names)->count())->toBe(4);

    [$company] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();
    $package = ItgcAuditPackage::query()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'period_start' => '2026-01-01',
        'period_end' => '2026-12-31',
        'package_code' => 'ITGC-20260101-20261231-ULIDTEST',
        'status' => ItgcAuditPackage::STATUS_COMPLETED,
        'controls_summary_json' => [],
        'manifest_sha256' => str_repeat('a', 64),
        'archive_disk' => ExportStorage::privateDiskName(),
        'archive_path' => 'itgc-audit/' . $company->id . '/test.zip',
        'archive_size_bytes' => 0,
        'generated_by' => null,
        'generated_at' => now(),
    ]);

    expect(Str::isUlid($package->ulid))->toBeTrue()
        ->and(strlen($package->ulid))->toBe(26)
        ->and($package->getRouteKeyName())->toBe('ulid')
        ->and($package->company?->id)->toBe($company->id)
        ->and($package->fiscalYear?->id)->toBe($fiscalYear->id);
});

test('generates a verifiable six-file ITGC ZIP package with manifest hashes through the API', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();
    [$user] = itgcAuditEmployee($company, $branch, ['itgc_audit', 'itgc_audit.generate']);

    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/itgc-audit/generate', [
        'fiscal_year_id' => $fiscalYear->id,
    ])->assertCreated()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.fiscal_year_id', $fiscalYear->id)
        ->assertJsonPath('data.period_start', '2026-01-01')
        ->assertJsonPath('data.period_end', '2026-12-31')
        ->assertJsonPath('data.status', 'completed');

    $package = ItgcAuditPackage::query()->where('ulid', (string) $response->json('data.ulid'))->firstOrFail();

    expect(Str::isUlid($package->ulid))->toBeTrue()
        ->and($package->archive_disk)->toBe(ExportStorage::privateDiskName())
        ->and($package->archive_path)->toBe('itgc-audit/' . $company->id . '/' . $package->package_code . '.zip')
        ->and(Storage::disk(ExportStorage::privateDiskName())->exists($package->archive_path))->toBeTrue()
        ->and($package->archive_size_bytes)->toBeGreaterThan(0)
        ->and($package->manifest_sha256)->toMatch('/^[a-f0-9]{64}$/')
        ->and($package->controls_summary_json)->toHaveKeys(['AC-01', 'AC-02', 'CM-01', 'OP-01', 'BC-01', 'summary']);

    $entries = itgcAuditZipEntries($package);
    $expectedFiles = [
        'ac-01-access-matrix.csv',
        'ac-02-sod-conflicts.csv',
        'cm-01-journal-integrity.json',
        'op-01-period-cutoff.json',
        'bc-01-security-health.json',
        'manifest.json',
    ];
    $actualFiles = array_keys($entries);
    sort($actualFiles);
    sort($expectedFiles);
    expect($actualFiles)->toBe($expectedFiles);

    $manifestBytes = $entries['manifest.json'];
    $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);

    expect($manifest['company_id'])->toBe($company->id)
        ->and($manifest['fiscal_year_id'])->toBe($fiscalYear->id)
        ->and($manifest['package_code'])->toBe($package->package_code)
        ->and($manifest['files'])->toHaveCount(5)
        ->and($manifest['summary']['pass'] + $manifest['summary']['warning'])->toBe(5)
        ->and(hash('sha256', $manifestBytes))->toBe($package->manifest_sha256);

    $listedNames = [];
    foreach ($manifest['files'] as $fileMeta) {
        $listedNames[] = $fileMeta['name'];
        $bytes = $entries[$fileMeta['name']];

        expect($fileMeta['size_bytes'])->toBe(strlen($bytes))
            ->and($fileMeta['sha256'])->toBe(hash('sha256', $bytes));
    }

    sort($listedNames);
    expect($listedNames)->toBe(array_values(array_diff($expectedFiles, ['manifest.json'])));
});

test('AC-01 flags terminated employees holding active Sanctum tokens and leaks no secrets into the archive', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    [$otherCompany, $otherBranch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();

    [$terminatedUser] = itgcAuditEmployee(
        $company,
        $branch,
        ['itgc_audit', 'supplier.create'],
        ['employee_id' => 'EMP-TERM-001', 'name' => 'Terminated Token Holder'],
        ['employment_status' => 'terminated', 'termination_date' => now()->subDay()->toDateString()],
    );
    $terminatedPlainToken = $terminatedUser->createToken('itgc-audit-terminated')->plainTextToken;

    [$activeUser] = itgcAuditEmployee(
        $company,
        $branch,
        ['itgc_audit', 'supplier.create', 'supplier.edit'],
        ['employee_id' => 'EMP-ACT-001', 'name' => 'Active Token Holder'],
    );
    $activeUser->createToken('itgc-audit-active');

    itgcAuditEmployee(
        $company,
        $branch,
        [],
        ['employee_id' => 'EMP-TERM-002', 'name' => 'Terminated Without Token'],
        ['employment_status' => 'inactive', 'termination_date' => null],
    );

    [$foreignUser] = itgcAuditEmployee(
        $otherCompany,
        $otherBranch,
        ['itgc_audit'],
        ['employee_id' => 'EMP-FOREIGN-001', 'name' => 'Foreign Terminated Token Holder'],
        ['employment_status' => 'terminated', 'termination_date' => now()->subDay()->toDateString()],
    );
    $foreignUser->createToken('itgc-audit-foreign');

    $passwordHash = (string) $terminatedUser->password;
    $tokenHash = (string) PersonalAccessToken::query()
        ->where('tokenable_id', $terminatedUser->id)
        ->value('token');

    DB::table('users')->where('id', $terminatedUser->id)->update([
        'remember_token' => 'REMEMBER-TOKEN-SECRET-CHECK',
        'two_factor_secret' => 'TWO-FACTOR-SECRET-CHECK',
    ]);

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
        $terminatedUser->id,
    );

    $entries = itgcAuditZipEntries($package);
    $rows = itgcAuditCsvRows($entries['ac-01-access-matrix.csv']);

    $byEmployee = [];
    foreach ($rows as $row) {
        $byEmployee[$row['employee_id']] = $row;
    }

    expect($byEmployee)->toHaveKey('EMP-TERM-001')
        ->and($byEmployee)->toHaveKey('EMP-ACT-001')
        ->and($byEmployee)->toHaveKey('EMP-TERM-002')
        ->and($byEmployee)->not->toHaveKey('EMP-FOREIGN-001');

    expect($byEmployee['EMP-TERM-001']['is_terminated'])->toBe('yes')
        ->and($byEmployee['EMP-TERM-001']['terminated_with_active_token'])->toBe('yes')
        ->and($byEmployee['EMP-TERM-001']['active_token_count'])->toBe('1')
        ->and($byEmployee['EMP-TERM-001']['assigned_permission_count'])->toBe('2')
        ->and($byEmployee['EMP-ACT-001']['is_terminated'])->toBe('no')
        ->and($byEmployee['EMP-ACT-001']['terminated_with_active_token'])->toBe('no')
        ->and($byEmployee['EMP-ACT-001']['active_token_count'])->toBe('1')
        ->and($byEmployee['EMP-TERM-002']['is_terminated'])->toBe('yes')
        ->and($byEmployee['EMP-TERM-002']['terminated_with_active_token'])->toBe('no')
        ->and($byEmployee['EMP-TERM-002']['active_token_count'])->toBe('0');

    $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
    expect($manifest['controls']['AC-01']['status'])->toBe('warning')
        ->and($manifest['controls']['AC-01']['findings_count'])->toBe(1);

    $allArchiveBytes = implode("\n", $entries);
    expect($allArchiveBytes)->not->toContain($passwordHash)
        ->and($allArchiveBytes)->not->toContain($tokenHash)
        ->and($allArchiveBytes)->not->toContain($terminatedPlainToken)
        ->and($allArchiveBytes)->not->toContain('REMEMBER-TOKEN-SECRET-CHECK')
        ->and($allArchiveBytes)->not->toContain('TWO-FACTOR-SECRET-CHECK');
});

test('AC-02 detects all five factual SoD rules including approval-flow membership conflicts', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();

    itgcAuditEmployee($company, $branch, ['supplier.create', 'ap_payment.create'], ['employee_id' => 'EMP-SOD-P2P01']);
    itgcAuditEmployee($company, $branch, ['supplier_bill.approve_match_variance', 'purchase_order.create'], ['employee_id' => 'EMP-SOD-P2P02']);
    itgcAuditEmployee($company, $branch, ['journal_entry.create', 'period_closing.edit'], ['employee_id' => 'EMP-SOD-R2R01']);
    itgcAuditEmployee($company, $branch, ['sales_order.override_credit', 'ar_receipt.create'], ['employee_id' => 'EMP-SOD-O2C01']);
    itgcAuditEmployee($company, $branch, ['production_order.create', 'production_order.release'], ['employee_id' => 'EMP-SOD-MFG01']);

    [$approverUser] = itgcAuditEmployee($company, $branch, ['supplier_bill.create'], ['employee_id' => 'EMP-SOD-APPROVER']);
    $flow = ApprovalFlow::factory()->create([
        'approvable_type' => SupplierBill::class,
        'is_active' => true,
        'created_by' => $approverUser->id,
    ]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $flow->id,
        'step_order' => 1,
        'approver_type' => 'user',
        'approver_user_id' => $approverUser->id,
    ]);

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
    );

    $entries = itgcAuditZipEntries($package);
    $rows = itgcAuditCsvRows($entries['ac-02-sod-conflicts.csv']);
    $rules = array_values(array_unique(array_column($rows, 'rule_code')));
    sort($rules);

    expect($rules)->toBe(['SOD-MFG-01', 'SOD-O2C-01', 'SOD-P2P-01', 'SOD-P2P-02', 'SOD-R2R-01']);

    $byEmployee = [];
    foreach ($rows as $row) {
        $byEmployee[$row['employee_id']] = $row;
    }

    expect($byEmployee['EMP-SOD-P2P01']['rule_code'])->toBe('SOD-P2P-01')
        ->and($byEmployee['EMP-SOD-P2P01']['left_permissions'])->toBe('supplier.create')
        ->and($byEmployee['EMP-SOD-P2P01']['right_permissions'])->toBe('ap_payment.create')
        ->and($byEmployee['EMP-SOD-P2P02']['rule_code'])->toBe('SOD-P2P-02')
        ->and($byEmployee['EMP-SOD-R2R01']['rule_code'])->toBe('SOD-R2R-01')
        ->and($byEmployee['EMP-SOD-O2C01']['rule_code'])->toBe('SOD-O2C-01')
        ->and($byEmployee['EMP-SOD-MFG01']['rule_code'])->toBe('SOD-MFG-01')
        ->and($byEmployee['EMP-SOD-APPROVER']['rule_code'])->toBe('SOD-P2P-02')
        ->and($byEmployee['EMP-SOD-APPROVER']['conflict_source'])->toContain('approval_flow_membership')
        ->and($byEmployee['EMP-SOD-APPROVER']['approval_flow_memberships'])->toContain($flow->code)
        ->and($byEmployee['EMP-SOD-APPROVER']['left_permissions'])->toBe('supplier_bill.approve_match_variance')
        ->and($byEmployee['EMP-SOD-APPROVER']['right_permissions'])->toBe('supplier_bill.create');

    $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);
    expect($manifest['controls']['AC-02']['status'])->toBe('warning')
        ->and($manifest['controls']['AC-02']['findings_count'])->toBe(6);
});

test('AC-02 reports zero conflicts for clean role-separated users', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();

    itgcAuditEmployee($company, $branch, ['supplier.create'], ['employee_id' => 'EMP-CLEAN-VENDOR']);
    itgcAuditEmployee($company, $branch, ['ap_payment.create'], ['employee_id' => 'EMP-CLEAN-AP']);
    itgcAuditEmployee($company, $branch, ['journal_entry.create'], ['employee_id' => 'EMP-CLEAN-JE']);
    itgcAuditEmployee($company, $branch, ['sales_order.create'], ['employee_id' => 'EMP-CLEAN-SALES']);
    itgcAuditEmployee($company, $branch, ['production_order.create'], ['employee_id' => 'EMP-CLEAN-PROD']);

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
    );

    $entries = itgcAuditZipEntries($package);
    $rows = itgcAuditCsvRows($entries['ac-02-sod-conflicts.csv']);
    $manifest = json_decode($entries['manifest.json'], true, 512, JSON_THROW_ON_ERROR);

    expect($rows)->toBe([])
        ->and($manifest['controls']['AC-02']['status'])->toBe('pass')
        ->and($manifest['controls']['AC-02']['findings_count'])->toBe(0);
});

test('CM-01 and OP-01 evaluate multi-book balance parity, cutoff coupling, and sanitize formula cells', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear(2026);

    AccountingBook::ensureStatutory($company->id);
    AccountingBook::query()->create([
        'company_id' => $company->id,
        'code' => AccountingBook::CODE_IFRS,
        'name' => 'IFRS Extension Ledger',
        'standard' => 'IFRS',
        'ledger_mode' => AccountingBook::MODE_EXTENSION,
        'base_book_code' => AccountingBook::CODE_STATUTORY,
        'is_active' => true,
    ]);

    itgcAuditEmployee(
        $company,
        $branch,
        ['itgc_audit'],
        ['employee_id' => 'EMP-FORMULA', 'name' => "=CMD|' /C calc'!A0"],
    );

    itgcAuditPostedJournal(
        $company,
        $fiscalYear,
        'STATUTORY',
        'JV-2026-00001',
        '2026-03-10',
        '100.00',
        '100.00',
        Carbon::parse('2026-03-10 12:00:00'),
    );
    itgcAuditPostedJournal(
        $company,
        $fiscalYear,
        'IFRS',
        'JV-2026-00004',
        '2026-03-11',
        '250.00',
        '250.00',
        Carbon::parse('2026-03-11 12:00:00'),
    );

    PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'book_code' => AccountingBook::CODE_IFRS,
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => 3,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'closed',
        'closed_at' => Carbon::parse('2026-04-05 10:00:00'),
        'reopened_at' => null,
        'retained_earnings_account_id' => null,
        'created_by' => null,
    ]);

    // Posted to STATUTORY after the IFRS extension book was closed -> cross-book cutoff violation.
    itgcAuditPostedJournal(
        $company,
        $fiscalYear,
        'STATUTORY',
        'JV-2026-00002',
        '2026-03-15',
        '300.00',
        '300.00',
        Carbon::parse('2026-04-06 09:00:00'),
    );

    // Reopened closing must not be treated as currently closed.
    PeriodClosing::factory()->create([
        'company_id' => $company->id,
        'book_code' => AccountingBook::CODE_STATUTORY,
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => 4,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'reopened',
        'closed_at' => Carbon::parse('2026-05-05 10:00:00'),
        'reopened_at' => Carbon::parse('2026-05-10 09:00:00'),
        'retained_earnings_account_id' => null,
        'created_by' => null,
    ]);
    itgcAuditPostedJournal(
        $company,
        $fiscalYear,
        'STATUTORY',
        'JV-2026-00003',
        '2026-04-15',
        '50.00',
        '50.00',
        Carbon::parse('2026-05-12 09:00:00'),
    );

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
    );

    $entries = itgcAuditZipEntries($package);
    $cm01 = json_decode($entries['cm-01-journal-integrity.json'], true, 512, JSON_THROW_ON_ERROR);
    $books = collect($cm01['books'])->keyBy('book_code');

    expect($cm01['unbalanced_entry_count'])->toBe(0)
        ->and($cm01['sequence_gap_count'])->toBe(0)
        ->and($cm01['status'])->toBe('pass')
        ->and($books['STATUTORY']['balanced'])->toBeTrue()
        ->and($books['STATUTORY']['unbalanced_entry_count'])->toBe(0)
        ->and($books['STATUTORY']['posted_entry_count'])->toBe(3)
        ->and($books['STATUTORY']['total_debit'])->toBe('450.00')
        ->and($books['STATUTORY']['total_credit'])->toBe('450.00')
        ->and($books['IFRS']['balanced'])->toBeTrue()
        ->and($books['IFRS']['unbalanced_entry_count'])->toBe(0)
        ->and($books['IFRS']['posted_entry_count'])->toBe(1)
        ->and($books['IFRS']['total_debit'])->toBe('250.00')
        ->and($books['IFRS']['total_credit'])->toBe('250.00');

    $op01 = json_decode($entries['op-01-period-cutoff.json'], true, 512, JSON_THROW_ON_ERROR);
    expect($op01['closed_period_count'])->toBe(1)
        ->and($op01['violation_count'])->toBe(1)
        ->and($op01['status'])->toBe('warning')
        ->and($op01['violations'][0]['closing_book_code'])->toBe('IFRS')
        ->and($op01['violations'][0]['entry_book_code'])->toBe('STATUTORY')
        ->and($op01['violations'][0]['entry_number'])->toBe('JV-2026-00002')
        ->and($op01['violations'][0]['cross_book_coupled'])->toBeTrue()
        ->and($op01['violations'][0]['reason'])->toBe('posted_after_period_closed');

    $ac01Csv = $entries['ac-01-access-matrix.csv'];
    expect($ac01Csv)->not->toContain("\n=CMD")
        ->and($ac01Csv)->toContain("'=CMD");

    $formulaRow = collect(itgcAuditCsvRows($ac01Csv))->firstWhere('employee_id', 'EMP-FORMULA');
    expect($formulaRow['employee_name'])->toBe(SpreadsheetArchiveGuard::sanitizeCellString("=CMD|' /C calc'!A0"))
        ->and($formulaRow['employee_name'])->toStartWith("'=");
});

test('CM-01 detects sequence gaps, excludes closing entries, flags unbalanced books, and counts post-posting line mutations', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear(2026);
    $postedAt = now()->subHour();

    $first = itgcAuditPostedJournal($company, $fiscalYear, 'STATUTORY', 'JV-2026-00001', '2026-02-10', '100.00', '100.00', $postedAt);
    itgcAuditPostedJournal($company, $fiscalYear, 'STATUTORY', 'JV-2026-00003', '2026-02-11', '100.00', '100.00', $postedAt);
    itgcAuditPostedJournal($company, $fiscalYear, 'STATUTORY', 'CL-2026-00001', '2026-02-28', '100.00', '100.00', $postedAt, 'closing');
    itgcAuditPostedJournal($company, $fiscalYear, 'STATUTORY', 'JV-2026-CL-0002', '2026-02-28', '100.00', '100.00', $postedAt, 'closing');
    itgcAuditPostedJournal($company, $fiscalYear, 'TAX', 'JV-2026-00004', '2026-02-12', '100.00', '50.00', $postedAt);

    $first->lines()->firstOrFail()->update(['memo' => 'post-posting mutation']);

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
    );

    $entries = itgcAuditZipEntries($package);
    $cm01 = json_decode($entries['cm-01-journal-integrity.json'], true, 512, JSON_THROW_ON_ERROR);
    $books = collect($cm01['books'])->keyBy('book_code');

    expect($cm01['unbalanced_entry_count'])->toBe(1)
        ->and($cm01['post_posting_mutation_count'])->toBe(1)
        ->and($cm01['sequence_gap_count'])->toBe(1)
        ->and($cm01['status'])->toBe('warning')
        ->and($books['STATUTORY']['balanced'])->toBeTrue()
        ->and($books['STATUTORY']['unbalanced_entry_count'])->toBe(0)
        ->and($books['STATUTORY']['post_posting_mutation_count'])->toBe(1)
        ->and($books['STATUTORY']['post_posting_mutations'][0]['entry_number'])->toBe('JV-2026-00001')
        ->and($books['STATUTORY']['sequence_analysis']['gap_count'])->toBe(1)
        ->and($books['STATUTORY']['sequence_analysis']['gaps'][0]['prefix'])->toBe('JV-2026')
        ->and($books['STATUTORY']['sequence_analysis']['gaps'][0]['from'])->toBe(2)
        ->and($books['STATUTORY']['sequence_analysis']['gaps'][0]['to'])->toBe(2)
        ->and($books['STATUTORY']['sequence_analysis']['excluded_closing_entry_count'])->toBe(2)
        ->and($books['STATUTORY']['sequence_analysis']['note'])->toContain('CL-*')
        ->and($books['TAX']['balanced'])->toBeFalse()
        ->and($books['TAX']['unbalanced_entry_count'])->toBe(1)
        ->and($books['TAX']['unbalanced_entries'][0]['entry_number'])->toBe('JV-2026-00004');
});

test('BC-01 summarizes only company-scoped security logs and current health snapshot', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$company, $branch] = itgcAuditTenant();
    [$otherCompany, $otherBranch] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();

    [$user] = itgcAuditEmployee($company, $branch, ['itgc_audit'], ['employee_id' => 'EMP-SEC-A']);
    [$foreignUser] = itgcAuditEmployee($otherCompany, $otherBranch, ['itgc_audit'], ['employee_id' => 'EMP-SEC-B']);

    SecurityLog::factory()->create([
        'user_id' => $user->id,
        'event' => SecurityLog::EVENT_LOGIN_SUCCESS,
    ]);
    SecurityLog::factory()->failed((string) $user->email)->create();
    SecurityLog::factory()->create([
        'user_id' => $foreignUser->id,
        'event' => SecurityLog::EVENT_LOGIN_SUCCESS,
    ]);

    $package = app(ItgcAuditPackageGenerator::class)->generate(
        $company->id,
        $fiscalYear,
        '2026-01-01',
        '2026-12-31',
    );

    $entries = itgcAuditZipEntries($package);
    $bc01 = json_decode($entries['bc-01-security-health.json'], true, 512, JSON_THROW_ON_ERROR);

    expect($bc01['security_logs']['total_events'])->toBe(2)
        ->and($bc01['security_logs']['event_counts'][SecurityLog::EVENT_LOGIN_SUCCESS])->toBe(1)
        ->and($bc01['security_logs']['event_counts'][SecurityLog::EVENT_LOGIN_FAILED])->toBe(1)
        ->and($bc01['security_logs']['failed_login_count'])->toBe(1)
        ->and($bc01['security_logs']['recent_events'])->toHaveCount(2)
        ->and(array_column($bc01['security_logs']['recent_events'], 'user_id'))->not->toContain($foreignUser->id)
        ->and($bc01['system_health']['components'])->not->toBeEmpty()
        ->and($bc01['system_health']['overall'])->toBeIn(['ok', 'warning', 'failed', 'unknown']);
});

test('download and delete endpoints enforce permissions and strict multi-company isolation', function () {
    Storage::fake(ExportStorage::privateDiskName());

    [$companyA, $branchA] = itgcAuditTenant();
    [$companyB, $branchB] = itgcAuditTenant();
    $fiscalYear = itgcAuditFiscalYear();

    $disk = ExportStorage::privateDiskName();
    $packageA = itgcAuditPackageRecord(
        $companyA,
        $fiscalYear,
        'ITGC-20260101-20261231-AAAA1111',
        $disk,
        'itgc-audit/' . $companyA->id . '/a.zip',
    );
    $packageB = itgcAuditPackageRecord(
        $companyB,
        $fiscalYear,
        'ITGC-20260101-20261231-BBBB2222',
        $disk,
        'itgc-audit/' . $companyB->id . '/b.zip',
    );

    [$reader] = itgcAuditEmployee($companyA, $branchA, ['itgc_audit']);
    Sanctum::actingAs($reader, ['*']);

    getJson('/api/itgc-audit')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.ulid', $packageA->ulid);

    getJson('/api/itgc-audit/' . $packageA->ulid)
        ->assertOk()
        ->assertJsonPath('data.ulid', $packageA->ulid);

    getJson('/api/itgc-audit/' . $packageB->ulid)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson('/api/itgc-audit/' . $packageA->id)->assertNotFound();
    getJson('/api/itgc-audit/' . (string) Str::ulid())->assertNotFound();

    getJson('/api/itgc-audit/' . $packageA->ulid . '/download')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
    deleteJson('/api/itgc-audit/' . $packageA->ulid)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
    postJson('/api/itgc-audit/generate', ['fiscal_year_id' => $fiscalYear->id])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');

    [$exporter] = itgcAuditEmployee($companyA, $branchA, ['itgc_audit', 'itgc_audit.export', 'itgc_audit.delete']);
    Sanctum::actingAs($exporter, ['*']);

    get('/api/itgc-audit/' . $packageA->ulid . '/download')
        ->assertOk()
        ->assertDownload($packageA->package_code . '.zip');

    getJson('/api/itgc-audit/' . $packageB->ulid . '/download')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    deleteJson('/api/itgc-audit/' . $packageB->ulid)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect(ItgcAuditPackage::query()->whereKey($packageB->id)->exists())->toBeTrue()
        ->and(Storage::disk($disk)->exists($packageB->archive_path))->toBeTrue();

    deleteJson('/api/itgc-audit/' . $packageA->ulid)->assertNoContent();

    expect(ItgcAuditPackage::query()->whereKey($packageA->id)->exists())->toBeFalse()
        ->and(Storage::disk($disk)->exists($packageA->archive_path))->toBeFalse();

    $missingFilePackage = itgcAuditPackageRecord(
        $companyA,
        $fiscalYear,
        'ITGC-20260101-20261231-MISSING1',
        $disk,
        'itgc-audit/' . $companyA->id . '/missing.zip',
        false,
    );

    getJson('/api/itgc-audit/' . $missingFilePackage->ulid . '/download')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'itgc_audit.archive_not_ready');

    [$generator] = itgcAuditEmployee($companyA, $branchA, ['itgc_audit', 'itgc_audit.generate']);
    Sanctum::actingAs($generator, ['*']);

    postJson('/api/itgc-audit/generate', [
        'fiscal_year_id' => $fiscalYear->id,
        'period_start' => '2026-12-31',
        'period_end' => '2026-01-01',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['period_end']);

    $created = postJson('/api/itgc-audit/generate', ['fiscal_year_id' => $fiscalYear->id])
        ->assertCreated()
        ->assertJsonPath('data.status', 'completed');

    expect(ItgcAuditPackage::query()->where('ulid', (string) $created->json('data.ulid'))->exists())->toBeTrue();
});
