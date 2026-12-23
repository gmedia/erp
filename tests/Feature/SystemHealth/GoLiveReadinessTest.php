<?php

use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\BpjsRateConfig;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\MigrationBatch;
use App\Models\PayrollRun;
use App\Models\Pipeline;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Setting;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\BpjsRateSeeder;
use Database\Seeders\LeaveTypeSeeder;
use Database\Seeders\OvertimeRateConfigSeeder;
use Database\Seeders\PayrollComponentSeeder;
use Database\Seeders\Pph21TerSeeder;
use Database\Seeders\PurchasingPipelineSeeder;
use Database\Seeders\UnitSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Health\Models\HealthCheckResultHistoryItem;

uses(RefreshDatabase::class)->group('system-health');

beforeEach(function () {
    Cache::flush();
});

/**
 * @param  array<string, mixed>  $overrides
 */
function goLiveReadinessCompany(array $overrides = []): Company
{
    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true]);

    $currency = Currency::query()->where('code', 'IDR')->first()
        ?? Currency::factory()->base()->create(['company_id' => $company->id]);

    $company->update(array_merge([
        'name' => 'PT Nusantara Produksi Sejahtera',
        'tax_id' => '0123456789012345',
        'base_currency_id' => $currency->id,
        'logo_path' => 'branding/logos/logo-perusahaan.png',
        'is_default' => true,
        'is_active' => true,
    ], $overrides));

    return $company->refresh();
}

/**
 * @param  array<string, array{status: string, message: string, meta?: array<string, mixed>}>  $checks
 */
function goLiveReadinessStoreHealth(array $checks): void
{
    $batch = (string) Str::uuid();

    foreach ($checks as $name => $check) {
        HealthCheckResultHistoryItem::create([
            'check_name' => $name,
            'check_label' => ucfirst($name),
            'status' => $check['status'],
            'notification_message' => $check['message'],
            'short_summary' => $check['status'],
            'meta' => $check['meta'] ?? [],
            'ended_at' => now(),
            'batch' => $batch,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}

function goLiveReadinessHealthyHealth(): void
{
    goLiveReadinessStoreHealth([
        'backup' => ['status' => 'ok', 'message' => 'Backup is fresh.'],
        'queue' => ['status' => 'ok', 'message' => 'Queue is running.'],
        'scheduler' => ['status' => 'ok', 'message' => 'Scheduler is running.'],
        'production_config' => ['status' => 'ok', 'message' => 'Configuration is correct.'],
    ]);
}

function goLiveReadinessApprovalFlow(string $approvableType, ?User $approver = null): ApprovalFlow
{
    $flow = ApprovalFlow::factory()->create([
        'approvable_type' => $approvableType,
        'is_active' => true,
        'conditions' => null,
    ]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $flow->id,
        'approver_type' => 'user',
        'approver_user_id' => ($approver ?? User::factory()->create())->id,
    ]);

    return $flow;
}

/** Semua pengaturan yang diisi erp:bootstrap-company untuk membeli, menjual, dan menggaji (#1949). */
function goLiveReadinessOperationalSetup(): void
{
    foreach ([
        UnitSeeder::class,
        LeaveTypeSeeder::class,
        OvertimeRateConfigSeeder::class,
        PayrollComponentSeeder::class,
        BpjsRateSeeder::class,
        Pph21TerSeeder::class,
        PurchasingPipelineSeeder::class,
    ] as $seeder) {
        (new $seeder)->run();
    }

    foreach ([PurchaseRequest::class, PurchaseOrder::class, PayrollRun::class] as $approvableType) {
        goLiveReadinessApprovalFlow($approvableType);
    }
}

function goLiveReadinessCheck(string $code): array
{
    return collect(test()->getJson('/api/system-health/readiness')->assertOk()->json('checks'))->firstWhere('code', $code);
}

function goLiveReadinessReadyCompany(): Company
{
    $company = goLiveReadinessCompany();

    $branch = Branch::factory()->create(['company_id' => $company->id]);
    Warehouse::factory()->create(['branch_id' => $branch->id]);
    TaxRule::factory()->create(['company_id' => $company->id, 'is_active' => true]);
    MigrationBatch::create([
        'company_id' => $company->id,
        'name' => 'Cutover awal',
        'status' => MigrationBatch::STATUS_COMMITTED,
        'committed_at' => now(),
    ]);

    FiscalYear::factory()->create([
        'name' => (string) now()->year,
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    $coaVersion = CoaVersion::factory()->create(['status' => 'active']);
    Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'code' => '41000',
        'is_active' => true,
    ]);

    goLiveReadinessOperationalSetup();
    goLiveReadinessHealthyHealth();

    return $company;
}

test('authorized user receives every readiness check with company and installation scopes', function () {
    $company = goLiveReadinessReadyCompany();
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/readiness');

    $response->assertOk()
        ->assertJsonStructure([
            'overall_status',
            'score',
            'max_score',
            'company_id',
            'checks' => [[
                'code',
                'scope',
                'status',
                'title_key',
                'detail_key',
                'detail_params',
                'action_url',
            ]],
        ]);

    $data = $response->json();

    expect($data['overall_status'])->toBe('ready')
        ->and($data['score'])->toBe(13)
        ->and($data['max_score'])->toBe(13)
        ->and($data['company_id'])->toBe($company->id)
        ->and(array_column($data['checks'], 'code'))->toBe([
            'company_profile',
            'branches_and_warehouses',
            'tax_rules',
            'cutover_migration',
            'payroll_approval',
            'fiscal_year',
            'coa_structure',
            'sales_revenue_account',
            'purchase_approval',
            'payroll_rates',
            'reference_data',
            'default_credentials',
            'operational_health',
        ])
        ->and(collect($data['checks'])->every(fn (array $check): bool => $check['status'] === 'ok'))->toBeTrue();

    expect(collect($data['checks'])->pluck('scope', 'code')->all())->toBe([
        'company_profile' => 'company',
        'branches_and_warehouses' => 'company',
        'tax_rules' => 'company',
        'cutover_migration' => 'company',
        'payroll_approval' => 'company',
        'fiscal_year' => 'installation',
        'coa_structure' => 'installation',
        'sales_revenue_account' => 'installation',
        'purchase_approval' => 'installation',
        'payroll_rates' => 'installation',
        'reference_data' => 'installation',
        'default_credentials' => 'installation',
        'operational_health' => 'installation',
    ]);

    expect(collect($data['checks'])->pluck('action_url', 'code')->all())->toBe([
        'company_profile' => '/companies',
        'branches_and_warehouses' => '/branches',
        'tax_rules' => '/tax-rules',
        'cutover_migration' => '/settings/data-migration',
        'payroll_approval' => '/approval-flows',
        'fiscal_year' => '/fiscal-years',
        'coa_structure' => '/coa-versions',
        'sales_revenue_account' => '/accounts',
        'purchase_approval' => '/approval-flows',
        'payroll_rates' => '/hr/payroll-settings',
        'reference_data' => '/units',
        'default_credentials' => '/users',
        'operational_health' => '/system-health',
    ]);

    $en = translationsAll('en');
    $id = translationsAll('id');

    foreach ($data['checks'] as $check) {
        expect(array_key_exists($check['title_key'], $en))->toBeTrue($check['title_key'])
            ->and(array_key_exists($check['title_key'], $id))->toBeTrue($check['title_key'])
            ->and(array_key_exists($check['detail_key'], $en))->toBeTrue($check['detail_key'])
            ->and(array_key_exists($check['detail_key'], $id))->toBeTrue($check['detail_key']);
    }
});

test('readiness endpoint requires authentication and system_health permission', function () {
    $this->getJson('/api/system-health/readiness')->assertUnauthorized();

    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
    $this->getJson('/api/system-health/readiness')->assertForbidden();

    Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']), ['*']);
    $this->getJson('/api/system-health/readiness')->assertForbidden();
});

test('foreign X-Company-Id is rejected fail-closed without view_all_companies', function () {
    goLiveReadinessCompany();
    $other = Company::factory()->create(['name' => 'PT Mitra Lintas Entitas']);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $this->getJson('/api/system-health/readiness', ['X-Company-Id' => (string) $other->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs(
        createTestUserWithPermissions(['system_health', 'view_all_companies']),
        ['*'],
    );

    $this->getJson('/api/system-health/readiness', ['X-Company-Id' => (string) $other->id])
        ->assertOk()
        ->assertJsonPath('company_id', $other->id);
});

test('default demo password is reported as warning and cache self-invalidates on password change', function () {
    goLiveReadinessCompany();
    $demo = User::factory()->create([
        'email' => 'rina.kartika@example.com',
        'password' => 'password',
    ]);
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $first = $this->getJson('/api/system-health/readiness')->assertOk();
    $check = collect($first->json('checks'))->firstWhere('code', 'default_credentials');

    expect($check['status'])->toBe('warning')
        ->and($check['detail_params'])->toBe(['count' => '1']);

    $oldKey = "readiness:default_pw:{$demo->id}:" . hash('sha256', (string) $demo->password);
    expect(Cache::has($oldKey))->toBeTrue();

    // Cached false proves the endpoint reuses the cache instead of running bcrypt again.
    Cache::put($oldKey, false, 3600);
    $cached = $this->getJson('/api/system-health/readiness')->assertOk();
    expect(collect($cached->json('checks'))->firstWhere('code', 'default_credentials')['status'])
        ->toBe('ok');

    $demo->update(['password' => 'S3cure-New-Password!']);
    $changed = $this->getJson('/api/system-health/readiness')->assertOk();
    expect(collect($changed->json('checks'))->firstWhere('code', 'default_credentials')['status'])
        ->toBe('ok');

    $newKey = "readiness:default_pw:{$demo->id}:" . hash('sha256', (string) $demo->fresh()->password);
    expect($newKey)->not->toBe($oldKey)
        ->and(Cache::has($newKey))->toBeTrue();
});

test('operational health sanitizes stored messages and never leaks secrets, ips, urls or paths', function () {
    goLiveReadinessCompany();
    $secret = 'TOPSECRETVALUE98765';

    goLiveReadinessStoreHealth([
        'backup' => ['status' => 'ok', 'message' => 'Backup is fresh.'],
        'queue' => [
            'status' => 'failed',
            'message' => "Queue failed at https://internal.example.test/hook from 10.20.30.40 with password=supersecret and AWS_SECRET_ACCESS_KEY={$secret} in /var/www/app/.env",
        ],
        'scheduler' => ['status' => 'ok', 'message' => 'Scheduler is running.'],
        'production_config' => ['status' => 'ok', 'message' => 'Configuration is correct.'],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/readiness')->assertOk();
    $body = (string) $response->getContent();
    $check = collect($response->json('checks'))->firstWhere('code', 'operational_health');

    expect($check['status'])->toBe('failed')
        ->and($body)->not->toContain('https://internal.example.test')
        ->not->toContain('10.20.30.40')
        ->not->toContain('supersecret')
        ->not->toContain($secret)
        ->not->toContain('/var/www/app/.env')
        ->and($check['detail_params']['detail'] ?? '')
        ->toContain('[url disembunyikan]')
        ->toContain('[alamat disembunyikan]')
        ->toContain('[kredensial disembunyikan]')
        ->toContain('[path disembunyikan]');
});

test('operational health localizes stored message codes with sanitized parameters', function () {
    goLiveReadinessCompany();

    goLiveReadinessStoreHealth([
        'backup' => [
            'status' => 'failed',
            'message' => 'Latest backup is more than 26 hours old.',
            'meta' => [
                'message_code' => 'system_health.backup.stale',
                'message_params' => ['hours' => 26],
            ],
        ],
        'queue' => ['status' => 'ok', 'message' => 'Queue is running.'],
        'scheduler' => ['status' => 'ok', 'message' => 'Scheduler is running.'],
        'production_config' => ['status' => 'ok', 'message' => 'Configuration is correct.'],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $id = collect(
        $this->getJson('/api/system-health/readiness', ['X-Locale' => 'id'])
            ->assertOk()
            ->json('checks'),
    )->firstWhere('code', 'operational_health');

    expect($id['status'])->toBe('failed')
        ->and($id['detail_params']['detail'])->toBe('Backup terakhir lebih dari 26 jam lalu.')
        ->and($id['detail_params']['detail'])->not->toContain(':hours');

    $en = collect(
        $this->getJson('/api/system-health/readiness', ['X-Locale' => 'en'])
            ->assertOk()
            ->json('checks'),
    )->firstWhere('code', 'operational_health');

    expect($en['detail_params']['detail'])->toBe('Latest backup is more than 26 hours old.')
        ->and($en['detail_params']['detail'])->not->toContain(':hours');
});

test('operational health localizes spatie package messages from stored meta fallback', function () {
    goLiveReadinessCompany();

    goLiveReadinessStoreHealth([
        'backup' => ['status' => 'ok', 'message' => 'Backup is fresh.'],
        'queue' => ['status' => 'ok', 'message' => 'Queue is running.'],
        'scheduler' => ['status' => 'failed', 'message' => 'The schedule did not run yet.'],
        'production_config' => ['status' => 'ok', 'message' => 'Configuration is correct.'],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $id = collect(
        $this->getJson('/api/system-health/readiness', ['X-Locale' => 'id'])
            ->assertOk()
            ->json('checks'),
    )->firstWhere('code', 'operational_health');

    expect($id['status'])->toBe('failed')
        ->and($id['detail_params']['detail'])
        ->toBe('Penjadwal belum pernah berjalan — jalankan schedule:work atau cron schedule:run tiap menit.')
        ->and($id['detail_params']['detail'])->not->toContain('The schedule did not run yet.');

    $en = collect(
        $this->getJson('/api/system-health/readiness', ['X-Locale' => 'en'])
            ->assertOk()
            ->json('checks'),
    )->firstWhere('code', 'operational_health');

    expect($en['detail_params']['detail'])
        ->toBe('Scheduler has never run — run schedule:work or cron schedule:run every minute.');
});

test('operational health sanitizes stored message params before interpolation', function () {
    goLiveReadinessCompany();
    $secret = 'TOPSECRETPARAM98765';

    goLiveReadinessStoreHealth([
        'backup' => [
            'status' => 'failed',
            'message' => 'Backup destination is unreachable.',
            'meta' => [
                'message_code' => 'system_health.backup.unreachable',
                'message_params' => [
                    'error' => "https://internal.example.test/hook from 10.20.30.40 with password=supersecret and AWS_SECRET_ACCESS_KEY={$secret} in /var/www/app/.env",
                ],
            ],
        ],
        'queue' => ['status' => 'ok', 'message' => 'Queue is running.'],
        'scheduler' => ['status' => 'ok', 'message' => 'Scheduler is running.'],
        'production_config' => ['status' => 'ok', 'message' => 'Configuration is correct.'],
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/readiness', ['X-Locale' => 'en'])->assertOk();
    $body = (string) $response->getContent();
    $check = collect($response->json('checks'))->firstWhere('code', 'operational_health');

    expect($check['status'])->toBe('failed')
        ->and($body)->not->toContain('https://internal.example.test')
        ->not->toContain('10.20.30.40')
        ->not->toContain('supersecret')
        ->not->toContain($secret)
        ->not->toContain('/var/www/app/.env')
        ->and($check['detail_params']['detail'])
        ->toBe('Backup destination is unreachable ([url disembunyikan] from [alamat disembunyikan] with [kredensial disembunyikan] and [kredensial disembunyikan] in [path disembunyikan]).');
});

test('operational health reads stored results without running live checks', function () {
    goLiveReadinessCompany();
    goLiveReadinessHealthyHealth();
    $countBefore = HealthCheckResultHistoryItem::query()->count();

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $response = $this->getJson('/api/system-health/readiness')->assertOk();
    $check = collect($response->json('checks'))->firstWhere('code', 'operational_health');

    expect($check['status'])->toBe('ok')
        ->and(HealthCheckResultHistoryItem::query()->count())->toBe($countBefore);
});

test('company-scoped checks only count the active company data', function () {
    $company = goLiveReadinessCompany();
    $other = Company::factory()->create(['name' => 'PT Mitra Sejahtera Abadi']);

    Branch::factory()->create(['company_id' => $other->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $other->id]);
    Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    TaxRule::factory()->create(['company_id' => $other->id, 'is_active' => true]);

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $checks = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->keyBy('code');

    expect($checks['branches_and_warehouses']['status'])->toBe('failed')
        ->and($checks['branches_and_warehouses']['detail_params'])
        ->toBe(['branches' => '0', 'warehouses' => '0'])
        ->and($checks['tax_rules']['status'])->toBe('failed')
        ->and($checks['tax_rules']['detail_params'])->toBe(['count' => '0']);

    $branch = Branch::factory()->create(['company_id' => $company->id]);
    Warehouse::factory()->create(['branch_id' => $branch->id]);
    TaxRule::factory()->create(['company_id' => $company->id, 'is_active' => true]);

    $checks = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->keyBy('code');

    expect($checks['branches_and_warehouses']['status'])->toBe('ok')
        ->and($checks['tax_rules']['status'])->toBe('ok');
});

test('company profile flags placeholder name and accepts default company logo setting', function () {
    $company = goLiveReadinessCompany([
        'name' => 'PT. Default Company',
        'logo_path' => null,
    ]);
    Setting::query()->updateOrCreate(
        ['key' => 'company_logo_path'],
        ['group' => 'general', 'value' => 'branding/logos/logo-default.png', 'type' => 'string'],
    );

    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $check = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->firstWhere('code', 'company_profile');

    expect($check['status'])->toBe('failed')
        ->and($check['detail_params']['fields'])->toContain('name')
        ->and($check['detail_params']['fields'])->not->toContain('logo');

    $company->update(['name' => 'PT Nusantara Produksi Sejahtera']);

    $check = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->firstWhere('code', 'company_profile');

    expect($check['status'])->toBe('ok');
});

test('readiness company profile field tokens are translated in both locales', function () {
    $en = translationsAll('en');
    $id = translationsAll('id');

    $expectedEn = [
        'system_health.readiness.fields.name' => 'company name',
        'system_health.readiness.fields.tax_id' => 'tax ID (NPWP)',
        'system_health.readiness.fields.base_currency' => 'base currency',
        'system_health.readiness.fields.logo' => 'company logo',
    ];

    $expectedId = [
        'system_health.readiness.fields.name' => 'nama perusahaan',
        'system_health.readiness.fields.tax_id' => 'NPWP',
        'system_health.readiness.fields.base_currency' => 'mata uang dasar',
        'system_health.readiness.fields.logo' => 'logo perusahaan',
    ];

    foreach ($expectedEn as $key => $value) {
        expect($en)->toHaveKey($key)
            ->and($en[$key])->toBe($value)
            ->and($id)->toHaveKey($key)
            ->and($id[$key])->toBe($expectedId[$key]);
    }
});

test('cutover migration is advisory until a batch is committed', function () {
    $company = goLiveReadinessCompany();
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    $check = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->firstWhere('code', 'cutover_migration');

    expect($check['status'])->toBe('warning')
        ->and($check['detail_key'])->toBe('system_health.readiness.details.cutover_migration_not_used');

    MigrationBatch::create([
        'company_id' => $company->id,
        'status' => MigrationBatch::STATUS_COMMITTED,
        'committed_at' => now(),
    ]);

    $check = collect($this->getJson('/api/system-health/readiness')->assertOk()->json('checks'))
        ->firstWhere('code', 'cutover_migration');

    expect($check['status'])->toBe('ok');
});

test('installation checks are not filtered by active company', function () {
    goLiveReadinessCompany();
    $other = Company::factory()->create(['name' => 'PT Mitra Lintas Nusantara']);

    FiscalYear::factory()->create([
        'name' => (string) now()->year,
        'start_date' => now()->startOfYear()->toDateString(),
        'end_date' => now()->endOfYear()->toDateString(),
        'status' => 'open',
    ]);

    $coaVersion = CoaVersion::factory()->create(['status' => 'active']);
    Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'is_active' => true,
    ]);
    goLiveReadinessHealthyHealth();

    Sanctum::actingAs(
        createTestUserWithPermissions(['system_health', 'view_all_companies']),
        ['*'],
    );

    $checks = collect(
        $this->getJson('/api/system-health/readiness', ['X-Company-Id' => (string) $other->id])
            ->assertOk()
            ->json('checks'),
    )->keyBy('code');

    expect($checks['fiscal_year']['status'])->toBe('ok')
        ->and($checks['coa_structure']['status'])->toBe('ok')
        ->and($checks['operational_health']['status'])->toBe('ok');
});

test('purchasing, selling, and payroll checks fail with translated details until their setup exists', function () {
    goLiveReadinessCompany();
    CoaVersion::factory()->create(['status' => 'active']);
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    foreach (['payroll_approval', 'sales_revenue_account', 'purchase_approval', 'payroll_rates', 'reference_data'] as $code) {
        $check = goLiveReadinessCheck($code);

        expect($check['status'])->toBe('failed', $code);

        foreach (['en', 'id'] as $locale) {
            expect(translationsAll($locale))->toHaveKeys([$check['title_key'], $check['detail_key']]);
        }
    }
});

test('purchase approval needs an active pipeline and approval flow for both requests and orders', function () {
    goLiveReadinessCompany();
    goLiveReadinessOperationalSetup();
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    expect(goLiveReadinessCheck('purchase_approval')['status'])->toBe('ok');

    Pipeline::query()->where('entity_type', PurchaseOrder::class)->update(['is_active' => false]);

    expect(goLiveReadinessCheck('purchase_approval'))
        ->toMatchArray(['status' => 'failed', 'detail_params' => ['pipelines' => '1', 'flows' => '2', 'total' => '2']]);

    Pipeline::query()->update(['is_active' => true]);
    ApprovalFlow::query()->where('approvable_type', PurchaseRequest::class)->update(['is_active' => false]);

    expect(goLiveReadinessCheck('purchase_approval'))
        ->toMatchArray(['status' => 'failed', 'detail_params' => ['pipelines' => '2', 'flows' => '1', 'total' => '2']]);
});

test('payroll approval warns while the approver is paid in the same branch as other employees', function () {
    $company = goLiveReadinessCompany();
    $employ = function (Branch $branch, ?User $user = null) use ($company): Employment {
        return Employment::factory()->create([
            'employee_id' => Employee::factory()->create(['user_id' => $user?->id])->id,
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    };
    $approver = User::factory()->create();
    $headOffice = Branch::factory()->create(['company_id' => $company->id]);
    $placement = $employ($headOffice, $approver);
    goLiveReadinessApprovalFlow(PayrollRun::class, $approver);
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    expect(goLiveReadinessCheck('payroll_approval')['status'])->toBe('ok');

    $employ($headOffice);

    expect(goLiveReadinessCheck('payroll_approval'))->toMatchArray([
        'status' => 'warning',
        'detail_key' => 'system_health.readiness.details.payroll_approval_blocked',
        'detail_params' => ['branches' => '1'],
    ]);

    // Penyetuju dari cabang lain bukan penerima gaji di cabang yang dibayar.
    $placement->update(['branch_id' => Branch::factory()->create(['company_id' => $company->id])->id]);

    expect(goLiveReadinessCheck('payroll_approval')['status'])->toBe('ok');
});

test('payroll rates need every BPJS program in force today but only one JKK risk level', function () {
    goLiveReadinessCompany();
    goLiveReadinessOperationalSetup();
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);

    BpjsRateConfig::query()->whereIn('program', ['jkk_very_low', 'jkk_medium', 'jkk_high', 'jkk_very_high'])->update(['is_active' => false]);
    expect(goLiveReadinessCheck('payroll_rates')['status'])->toBe('ok');

    BpjsRateConfig::query()->where('program', 'jp')->update(['effective_to' => now()->subDay()->toDateString()]);
    expect(goLiveReadinessCheck('payroll_rates')['status'])->toBe('failed');
});

test('reference data check fails when any of its master lists is empty', function () {
    goLiveReadinessCompany();
    goLiveReadinessOperationalSetup();
    Sanctum::actingAs(createTestUserWithPermissions(['system_health']), ['*']);
    expect(goLiveReadinessCheck('reference_data')['status'])->toBe('ok');

    Unit::query()->delete();

    expect(goLiveReadinessCheck('reference_data'))
        ->toMatchArray(['status' => 'failed', 'detail_params' => ['units' => '0', 'leave_types' => '5', 'components' => '9', 'overtime' => '11']]);
});

test('indonesian readiness details avoid borrowed english terms and preserve placeholders', function () {
    $details = [];

    foreach (translationsAll('id') as $key => $value) {
        if (str_starts_with($key, 'system_health.readiness.details.') && is_string($value)) {
            $details[$key] = $value;
        }
    }

    expect($details)->not->toBeEmpty();

    foreach ($details as $value) {
        expect($value)->not->toMatch('/\b(field|advisory|batch|postable)\b/i');
    }

    expect($details['system_health.readiness.details.company_profile_incomplete'] ?? '')
        ->toContain(':fields')
        ->and($details['system_health.readiness.details.coa_structure'] ?? '')
        ->toContain(':version')
        ->toContain(':accounts');
});
