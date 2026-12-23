<?php

use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\ApprovalFlow;
use App\Models\BpjsRateConfig;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\LeaveType;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Setting;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Operations\CoaIndustryPresetCatalog;
use App\Services\SystemHealth\GoLiveReadinessService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(RefreshDatabase::class)->group('operations');

const BOOTSTRAP_TEST_PASSWORD = 'BootstrapPass1234!';
const BOOTSTRAP_TEST_ENV = 'ERP_TEST_ADMIN_PASSWORD';

function bootstrapSetEnv(string $key, string $value): void
{
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;
    putenv($key . '=' . $value);
}

function bootstrapClearEnv(string $key): void
{
    unset($_ENV[$key], $_SERVER[$key]);
    putenv($key);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bootstrapOptions(array $overrides = []): array
{
    return array_merge([
        '--name' => 'PT Bumi Sentosa Mandiri',
        '--tax-id' => '01.234.567.8-901.000',
        '--currency' => 'IDR',
        '--branch-name' => 'Kantor Pusat',
        '--warehouse-name' => 'Gudang Utama',
        '--warehouse-code' => 'WH-MAIN',
        '--industry' => 'general',
        '--fiscal-year' => (string) (int) date('Y'),
        '--admin-email' => 'owner@perusahaan-uji.example',
        '--admin-name' => 'Administrator',
        '--password-env' => BOOTSTRAP_TEST_ENV,
        '--json' => true,
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $options
 * @return array{0: int, 1: string, 2: array<string, mixed>|null}
 */
function bootstrapRun(array $options, ?string $stdin = null): array
{
    if ($stdin !== null) {
        $command = app(Kernel::class)->all()['erp:bootstrap-company'];
        $input = new ArrayInput($options);
        $input->setInteractive(false);
        $stream = fopen('php://memory', 'r+');

        if (! is_resource($stream)) {
            throw new RuntimeException('Tidak dapat membuat stream memori untuk STDIN.');
        }

        fwrite($stream, $stdin);
        rewind($stream);
        $input->setStream($stream);

        $output = new BufferedOutput;
        $exitCode = $command->run($input, $output);
        fclose($stream);
        $raw = trim($output->fetch());
    } else {
        $exitCode = Artisan::call('erp:bootstrap-company', $options);
        $raw = trim(Artisan::output());
    }

    $decoded = null;

    try {
        $candidate = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $decoded = is_array($candidate) ? $candidate : null;
    } catch (JsonException) {
        $decoded = null;
    }

    return [$exitCode, $raw, $decoded];
}

/**
 * @param  array<string, mixed>  $readiness
 * @return array<string, mixed>
 */
function bootstrapReadinessCheck(array $readiness, string $code): array
{
    $checks = $readiness['checks'] ?? [];
    $check = is_array($checks) ? collect($checks)->firstWhere('code', $code) : null;

    expect($check)->toBeArray();

    return $check;
}

beforeEach(function (): void {
    bootstrapSetEnv(BOOTSTRAP_TEST_ENV, BOOTSTRAP_TEST_PASSWORD);
});

afterEach(function (): void {
    bootstrapClearEnv(BOOTSTRAP_TEST_ENV);
});

test('bootstrap succeeds via password-stdin and creates no opening capital journal', function () {
    $options = bootstrapOptions(['--password-stdin' => true]);
    unset($options['--password-env']);

    [$exitCode, $raw, $summary] = bootstrapRun($options, "Bootstrap Pass 1234!\n");

    expect($exitCode)->toBe(0)
        ->and($summary)->toBeArray()
        ->and($raw)->not->toContain('Bootstrap Pass 1234!')
        ->and($summary['company']['name'] ?? null)->toBe('PT Bumi Sentosa Mandiri')
        ->and($summary['industry'] ?? null)->toBe('general')
        ->and(JournalEntry::query()->count())->toBe(0);

    $user = User::query()->where('email', 'owner@perusahaan-uji.example')->firstOrFail();

    expect(Hash::check('Bootstrap Pass 1234!', (string) $user->password))->toBeTrue();
});

test('bootstrap succeeds via password-env and json output never contains the password', function () {
    [$exitCode, $raw, $summary] = bootstrapRun(bootstrapOptions());

    expect($exitCode)->toBe(0)
        ->and($summary)->toBeArray()
        ->and($raw)->not->toContain(BOOTSTRAP_TEST_PASSWORD)
        ->and(json_encode($summary, JSON_THROW_ON_ERROR))->not->toContain(BOOTSTRAP_TEST_PASSWORD)
        ->and($summary)->not->toHaveKey('password')
        ->and($summary['company']['name'] ?? null)->toBe('PT Bumi Sentosa Mandiri')
        ->and($summary['warnings'] ?? null)->toBe([]);

    $user = User::query()->where('email', 'owner@perusahaan-uji.example')->firstOrFail();

    expect(Hash::check(BOOTSTRAP_TEST_PASSWORD, (string) $user->password))->toBeTrue()
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('bootstrap is idempotent across repeated runs', function () {
    [$firstExit, , $firstSummary] = bootstrapRun(bootstrapOptions());
    expect($firstExit)->toBe(0);

    $company = Company::query()->where('name', 'PT Bumi Sentosa Mandiri')->firstOrFail();
    $coaVersion = CoaVersion::query()->where('status', 'active')->firstOrFail();
    $accountCount = Account::query()->where('coa_version_id', $coaVersion->id)->count();
    $passwordHash = (string) User::query()->where('email', 'owner@perusahaan-uji.example')->value('password');

    [$secondExit, , $secondSummary] = bootstrapRun(bootstrapOptions());

    expect($secondExit)->toBe(0)
        ->and($firstSummary)->toBeArray()
        ->and($secondSummary)->toBeArray()
        ->and(Company::query()->count())->toBe(1)
        ->and(Branch::query()->count())->toBe(1)
        ->and(Warehouse::query()->count())->toBe(1)
        ->and(CoaVersion::query()->where('status', 'active')->count())->toBe(1)
        ->and(FiscalYear::query()->count())->toBe(1)
        ->and(User::query()->count())->toBe(1)
        ->and(Employee::query()->count())->toBe(1)
        ->and(Employment::query()->where('is_current', true)->count())->toBe(1)
        ->and(AccountingBook::query()->where('company_id', $company->id)->where('code', AccountingBook::CODE_STATUTORY)->count())->toBe(1)
        ->and(TaxGroup::query()->where('company_id', $company->id)->count())->toBe(3)
        ->and(TaxRule::query()->where('company_id', $company->id)->count())->toBe(4)
        ->and(Account::query()->where('coa_version_id', $coaVersion->id)->count())->toBe($accountCount)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and((string) User::query()->where('email', 'owner@perusahaan-uji.example')->value('password'))->toBe($passwordHash)
        ->and(Setting::query()->where('key', 'company_name')->value('value'))->toBe('PT Bumi Sentosa Mandiri');

    $employee = Employee::query()->firstOrFail();

    expect($employee->permissions()->count())->toBe(Permission::query()->count());
});

test('bootstrap gives the company its own tax groups and keeps groups that older versions suffixed', function () {
    $other = TaxGroup::factory()->create(['code' => 'PPN-STD', 'company_id' => Company::factory()->create()->id]);
    $before = $other->fresh()->getAttributes();
    [$exitCode] = bootstrapRun(bootstrapOptions());
    expect($exitCode)->toBe(0);

    $company = Company::query()->where('name', 'PT Bumi Sentosa Mandiri')->firstOrFail();
    $own = TaxGroup::query()->where('company_id', $company->id)->where('code', 'PPN-STD')->sole();
    $own->update(['code' => "PPN-STD-C{$company->id}"]);

    [$exitCode] = bootstrapRun(bootstrapOptions());

    expect($exitCode)->toBe(0)
        ->and($other->fresh()->getAttributes())->toBe($before)
        ->and(TaxGroup::query()->where('company_id', $company->id)->where('code', 'like', 'PPN-STD%')->pluck('id')->all())->toBe([$own->id]);
});

test('bootstrap only fills configuration tables and never leaks demo users, companies, or transactions', function () {
    $rows = fn (): array => collect(Schema::getTableListing(DB::getDatabaseName(), schemaQualified: false))
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])
        ->all();
    $before = $rows();

    [$exitCode] = bootstrapRun(bootstrapOptions());
    $after = $rows();

    // Tabel baru di daftar ini berarti bootstrap mulai mengisi sesuatu yang lain; pastikan itu bukan data demo.
    expect($exitCode)->toBe(0)
        ->and(array_keys(array_diff_assoc($after, $before)))->toEqualCanonicalizing([
            'accounting_books', 'accounts', 'activity_log', 'approval_flow_steps', 'approval_flows', 'bpjs_rate_configs',
            'branches', 'coa_versions', 'currencies', 'employee_permission', 'employees', 'employments', 'fiscal_years',
            'leave_types', 'overtime_rate_configs', 'payroll_components', 'pipeline_states', 'pipeline_transition_actions',
            'pipeline_transitions', 'pipelines', 'pph21_progressive_brackets', 'pph21_ptkp_configs', 'pph21_ter_brackets',
            'settings', 'tax_groups', 'tax_rules', 'units', 'users', 'warehouses',
        ])
        ->and(User::query()->pluck('email')->all())->toBe(['owner@perusahaan-uji.example'])
        ->and(Employee::query()->pluck('email')->all())->toBe(['owner@perusahaan-uji.example'])
        ->and(Company::query()->pluck('name')->all())->toBe(['PT Bumi Sentosa Mandiri']);
});

test('bootstrap gives purchase documents and payroll a one-step approval by the administrator', function () {
    [$exitCode] = bootstrapRun(bootstrapOptions());
    expect($exitCode)->toBe(0);

    $flows = ApprovalFlow::query()->with('steps')->get();

    expect($flows->pluck('approvable_type')->all())
        ->toEqualCanonicalizing([PurchaseRequest::class, PurchaseOrder::class, PayrollRun::class]);

    foreach ($flows as $flow) {
        expect($flow->is_active)->toBeTrue()
            ->and($flow->steps->pluck('approver_user_id')->all())->toBe([User::query()->sole()->id]);
    }
});

test('bootstrap rerun keeps reference data and approval flows the company has adjusted', function () {
    [$firstExit] = bootstrapRun(bootstrapOptions());

    LeaveType::query()->where('code', 'ANNUAL')->update(['default_days_per_year' => '14.00']);
    BpjsRateConfig::query()->where('program', 'jkn')->update(['wage_cap' => '13000000.00']);
    Unit::query()->where('name', 'Lembar')->delete();
    ApprovalFlow::query()->where('code', 'purchase_order_default')->update(['name' => 'Persetujuan Manajer Pembelian']);
    // Payroll memakai alur aktif terbaru, jadi alur bawaan kedua akan diam-diam menggantikan alur ini.
    ApprovalFlow::query()->where('approvable_type', PayrollRun::class)->update(['code' => 'payroll_direksi']);

    [$secondExit] = bootstrapRun(bootstrapOptions());

    expect([$firstExit, $secondExit])->toBe([0, 0])
        ->and(LeaveType::query()->where('code', 'ANNUAL')->value('default_days_per_year'))->toBe('14.00')
        ->and(BpjsRateConfig::query()->where('program', 'jkn')->value('wage_cap'))->toBe('13000000.00')
        ->and(Unit::query()->where('name', 'Lembar')->exists())->toBeFalse()
        ->and(ApprovalFlow::query()->where('code', 'purchase_order_default')->value('name'))->toBe('Persetujuan Manajer Pembelian')
        ->and(ApprovalFlow::query()->where('approvable_type', PayrollRun::class)->pluck('code')->all())->toBe(['payroll_direksi']);
});

test('bootstrap satisfies go-live readiness checks except logo and cutover migration', function () {
    [$exitCode] = bootstrapRun(bootstrapOptions([
        '--admin-email' => 'owner@perusahaan-uji.example',
    ]));

    expect($exitCode)->toBe(0);

    $company = Company::query()->where('name', 'PT Bumi Sentosa Mandiri')->firstOrFail();
    $readiness = GoLiveReadinessService::evaluate($company->id);

    expect(bootstrapReadinessCheck($readiness, 'branches_and_warehouses')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'tax_rules')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'fiscal_year')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'coa_structure')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'default_credentials')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'payroll_approval')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'sales_revenue_account')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'purchase_approval')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'payroll_rates')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'reference_data')['status'])->toBe('ok')
        ->and(bootstrapReadinessCheck($readiness, 'cutover_migration')['status'])->toBe('warning');

    $profile = bootstrapReadinessCheck($readiness, 'company_profile');

    expect($profile['status'])->toBe('failed')
        ->and($profile['detail_params']['fields'] ?? null)->toBe('logo');
});

test('bootstrap supports every industry preset with 2027 fiscal year and USD currency', function (
    string $industry,
    string $label,
    array $expectedCodes,
) {
    [$exitCode, , $summary] = bootstrapRun(bootstrapOptions([
        '--industry' => $industry,
        '--fiscal-year' => '2027',
        '--currency' => 'USD',
    ]));

    expect($exitCode)->toBe(0)
        ->and($summary)->toBeArray()
        ->and($summary['industry'] ?? null)->toBe($industry)
        ->and($summary['currency']['code'] ?? null)->toBe('USD')
        ->and(JournalEntry::query()->count())->toBe(0);

    $company = Company::query()->where('name', 'PT Bumi Sentosa Mandiri')->firstOrFail();
    $usd = Currency::query()->where('code', 'USD')->firstOrFail();
    $fiscalYear = FiscalYear::query()->where('name', '2027')->firstOrFail();
    $coaVersion = CoaVersion::query()->where('status', 'active')->firstOrFail();

    expect($company->base_currency_id)->toBe($usd->id)
        ->and($usd->is_active)->toBeTrue()
        ->and($usd->is_base)->toBeTrue()
        ->and($fiscalYear->start_date->toDateString())->toBe('2027-01-01')
        ->and($fiscalYear->end_date->toDateString())->toBe('2027-12-31')
        ->and($fiscalYear->status)->toBe('open')
        ->and($coaVersion->fiscal_year_id)->toBe($fiscalYear->id)
        ->and($coaVersion->name)->toBe("COA 2027 ({$label})")
        ->and(CoaVersion::query()->where('status', 'active')->count())->toBe(1);

    $accounts = Account::query()->where('coa_version_id', $coaVersion->id)->get();
    $byId = $accounts->keyBy('id');
    $byCode = $accounts->keyBy('code');

    expect($accounts->pluck('code')->unique()->count())->toBe($accounts->count());

    if ($industry === 'trading') {
        expect($byCode->has('41900'))->toBeTrue()
            ->and($byCode->has('41510'))->toBeFalse();
    }

    foreach ([
        '10000', '11000', '12000', '20000', '21000', '22000', '30000', '40000', '50000', '51400', '70000', '80000',
        '11110', '11120', '11200', '11300', '11400', '11410', '11500', '11900', '12100', '12200', '12500', '12510',
        '21100', '21210', '21300', '21400', '21900', '22500', '31000', '32000', '33000', '34000', '39900',
        '41000', '41200', '41300', '41800', '41900', '51000', '51100', '51200', '51300', '51410', '51420', '51430',
        '51900', '52000', '52100', '53000', '71100', '81100',
    ] as $baseCode) {
        expect($byCode->has($baseCode))->toBeTrue("Kode akun dasar {$baseCode} tidak ditemukan.");
    }

    $parentIds = $accounts->pluck('parent_id')->filter()->unique()->all();

    foreach ($accounts as $account) {
        if ($account->parent_id === null) {
            expect($account->level)->toBe(1);

            continue;
        }

        $parent = $byId->get($account->parent_id);

        expect($parent)->not->toBeNull()
            ->and(in_array($parent->code, CoaIndustryPresetCatalog::GROUP_PARENT_CODES, true))->toBeTrue()
            ->and(in_array($parent->id, $parentIds, true))->toBeTrue();
    }

    foreach ($expectedCodes as $code) {
        $account = $byCode->get($code);

        expect($account)->not->toBeNull();
        $parent = $byId->get($account->parent_id);

        expect($parent)->not->toBeNull()
            ->and(in_array($parent->code, ['11000', '12000', '21000', '30000', '40000', '50000', '51400'], true))->toBeTrue();
    }
})->with([
    'general' => ['general', 'General', []],
    'trading' => ['trading', 'Trading', ['41500', '52400', '52410']],
    'services' => ['services', 'Services', ['11420', '41400', '41410', '52420']],
    'manufacturing' => ['manufacturing', 'Manufacturing', ['11330', '11340', '52140', '52440', '51440']],
]);

test('bootstrap rejects placeholder company names', function () {
    $options = bootstrapOptions(['--name' => 'PT. Default Company']);
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(1)
        ->and(strtolower($output))->toContain('placeholder')
        ->and(User::query()->count())->toBe(0)
        ->and(FiscalYear::query()->count())->toBe(0);
});

test('bootstrap rejects passwords shorter than twelve characters', function () {
    bootstrapSetEnv(BOOTSTRAP_TEST_ENV, 'short-pass');
    $options = bootstrapOptions();
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('12')
        ->and(User::query()->count())->toBe(0);
});

test('bootstrap rejects invalid industry values', function () {
    $options = bootstrapOptions(['--industry' => 'retail']);
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('general|trading|services|manufacturing')
        ->and(FiscalYear::query()->count())->toBe(0);
});

test('bootstrap rejects when permission master is empty', function () {
    Permission::query()->update(['parent_id' => null]);
    Permission::query()->delete();

    expect(Permission::query()->count())->toBe(0);

    $options = bootstrapOptions();
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(1)
        ->and($output)->toContain('PermissionSeeder')
        ->and(Company::query()->where('name', 'PT Bumi Sentosa Mandiri')->exists())->toBeFalse()
        ->and(User::query()->count())->toBe(0);
});

test('bootstrap refuses to overwrite an installation with other users', function () {
    User::query()->create([
        'name' => 'Existing Operator',
        'email' => 'operator@example.com',
        'password' => 'ExistingPass1234!',
    ]);

    $options = bootstrapOptions();
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(1)
        ->and(strtolower($output))->toContain('pengguna')
        ->and(User::query()->count())->toBe(1)
        ->and(Branch::query()->count())->toBe(0)
        ->and(FiscalYear::query()->count())->toBe(0);
});

test('bootstrap warns when using a demo account email', function () {
    $options = bootstrapOptions(['--admin-email' => 'admin@example.com']);
    unset($options['--json']);

    [$exitCode, $output] = bootstrapRun($options);

    expect($exitCode)->toBe(0)
        ->and(strtolower($output))->toContain('demo')
        ->and(strtolower($output))->toContain('default credentials')
        ->and(User::query()->where('email', 'admin@example.com')->exists())->toBeTrue();
});

test('bootstrap rejects conflicting password sources and missing non-interactive password', function () {
    $conflicting = bootstrapOptions(['--password-stdin' => true]);
    unset($conflicting['--json']);

    [$conflictExit, $conflictOutput] = bootstrapRun($conflicting);

    expect($conflictExit)->toBe(1)
        ->and($conflictOutput)->toContain('bukan keduanya');

    $missing = bootstrapOptions(['--no-interaction' => true]);
    unset($missing['--password-env'], $missing['--json']);

    [$missingExit, $missingOutput] = bootstrapRun($missing);

    expect($missingExit)->toBe(1)
        ->and($missingOutput)->toContain('Password administrator wajib');
});

test('bootstrap requires --force on production without interactive confirmation', function () {
    $originalEnvironment = app()->environment();

    try {
        app()->detectEnvironment(fn () => 'production');
        config(['app.env' => 'production']);

        $options = bootstrapOptions(['--no-interaction' => true]);
        unset($options['--json']);

        [$exitCode, $output] = bootstrapRun($options);

        expect($exitCode)->toBe(1)
            ->and($output)->toContain('--force');
    } finally {
        app()->detectEnvironment(fn () => $originalEnvironment);
        config(['app.env' => $originalEnvironment]);
    }
});
