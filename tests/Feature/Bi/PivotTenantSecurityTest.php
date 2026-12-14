<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PivotReportDefinition;
use App\Models\User;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('pivot-report');

beforeEach(function (): void {
    config()->set('filesystems.export_disk', 'local');
    Storage::fake('local');
});

/**
 * Pengguna dengan izin pivot tertentu, penempatan aktif di perusahaan + cabang.
 *
 * @param  list<string>  $permissions
 */
function pivotTenantUser(Company $company, array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::query()->where('name', $name)->firstOrFail()->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/** @return list<string> */
function pivotTenantAllPermissions(): array
{
    return ['pivot_report', 'pivot_report.create', 'pivot_report.edit', 'pivot_report.delete', 'pivot_report.run'];
}

/**
 * Sales order minimal pada perusahaan + cabang tertentu.
 */
function pivotTenantSalesOrder(Company $company, Branch $branch, string $grandTotal, string $status = 'confirmed'): void
{
    $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

    DB::table('sales_orders')->insert([
        'ulid' => strtolower((string) Str::ulid()),
        'order_number' => 'SO-' . strtoupper(Str::random(8)),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'order_date' => '2027-01-10',
        'billing_mode' => 'standard',
        'currency' => 'IDR',
        'subtotal' => $grandTotal,
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => $grandTotal,
        'billed_amount' => '0.00',
        'status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/** @return array<string, mixed> */
function pivotTenantRunPayload(array $overrides = []): array
{
    return array_merge([
        'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
        'date_from' => '2027-01-01',
        'date_to' => '2027-01-31',
        'rows' => ['status'],
        'columns' => [],
        'metrics' => ['count', 'sum:grand_total'],
        'filters' => [],
    ], $overrides);
}

/**
 * Definisi pivot milik perusahaan tertentu (dibuat langsung agar tidak bergantung pada jalur store).
 */
function pivotTenantDefinition(Company $company, string $name, ?User $owner = null): PivotReportDefinition
{
    return PivotReportDefinition::query()->create([
        'company_id' => $company->id,
        'name' => $name,
        'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
        'config' => [
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-31',
            'rows' => ['status'],
            'columns' => [],
            'metrics' => ['count'],
            'filters' => [],
        ],
        'is_shared' => true,
        'created_by' => $owner?->id,
    ]);
}

describe('pivot: isolasi perusahaan', function () {
    test('hasil run dan ekspor hanya menghitung data perusahaan aktif', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $otherBranch = Branch::factory()->create(['company_id' => $other->id]);

        pivotTenantSalesOrder($company, $branch, '100.00');
        pivotTenantSalesOrder($other, $otherBranch, '999999.00', 'billed');

        $user = pivotTenantUser($company, ['pivot_report', 'pivot_report.run']);
        Sanctum::actingAs($user, ['*']);

        $run = postJson('/api/pivot-reports/run', pivotTenantRunPayload())->assertOk();

        expect($run->getContent())->not->toContain('999999.00');
        expect(collect($run->json('data.rows'))->pluck('key')->all())->not->toContain('billed');
        // Hanya satu pesanan milik perusahaan aktif yang boleh terhitung.
        expect((string) collect($run->json('data.totals'))->get('count'))->toBe('1');

        $export = postJson('/api/pivot-reports/export', pivotTenantRunPayload())->assertOk();
        $file = Storage::disk('local')->path('exports/' . $export->json('filename'));
        expect(is_file($file))->toBeTrue();
        expect(file_get_contents($file))->not->toContain('999999');
    });

    test('pengguna cabang tunggal tidak memasukkan cabang lain walau payload memintanya', function () {
        $company = Company::factory()->create();
        $mine = Branch::factory()->create(['company_id' => $company->id]);
        $theirs = Branch::factory()->create(['company_id' => $company->id]);

        pivotTenantSalesOrder($company, $mine, '10.00');
        pivotTenantSalesOrder($company, $theirs, '777777.00');

        Sanctum::actingAs(pivotTenantUser($company, ['pivot_report', 'pivot_report.run'], $mine), ['*']);

        $response = postJson('/api/pivot-reports/run', pivotTenantRunPayload(['branch_id' => $theirs->id]))->assertOk();

        expect($response->getContent())->not->toContain('777777.00');
    });

    test('definisi pivot perusahaan lain tidak bisa dibaca, diubah, atau dihapus (404 seragam)', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        $foreign = pivotTenantDefinition($other, 'Laporan Rahasia Lain');

        Sanctum::actingAs(pivotTenantUser($company, pivotTenantAllPermissions()), ['*']);

        getJson("/api/pivot-report-definitions/{$foreign->ulid}")->assertNotFound();
        putJson("/api/pivot-report-definitions/{$foreign->ulid}", ['name' => 'Diubah'])->assertNotFound();
        deleteJson("/api/pivot-report-definitions/{$foreign->ulid}")->assertNotFound();

        expect($foreign->refresh()->name)->toBe('Laporan Rahasia Lain');
        expect(PivotReportDefinition::query()->whereKey($foreign->id)->exists())->toBeTrue();
    });

    test('daftar definisi hanya memuat milik perusahaan aktif', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        pivotTenantDefinition($company, 'Laporan Milik Kami');
        pivotTenantDefinition($other, 'Laporan Milik Mereka');

        Sanctum::actingAs(pivotTenantUser($company, pivotTenantAllPermissions()), ['*']);

        $response = getJson('/api/pivot-report-definitions')->assertOk();

        expect($response->getContent())
            ->toContain('Laporan Milik Kami')
            ->not->toContain('Laporan Milik Mereka');
    });

    test('nama definisi yang sama di perusahaan lain tidak menimbulkan 422 duplikat', function () {
        $company = Company::factory()->create();
        $other = Company::factory()->create();
        pivotTenantDefinition($other, 'Penjualan Bulanan');

        Sanctum::actingAs(pivotTenantUser($company, pivotTenantAllPermissions()), ['*']);

        postJson('/api/pivot-report-definitions', [
            'name' => 'Penjualan Bulanan',
            'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
            'config' => pivotTenantRunPayload(),
        ])->assertCreated();
    });
});

describe('pivot: izin dan id tidak valid', function () {
    test('preview dan ekspor ditolak 403 tanpa izin pivot_report.run', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(pivotTenantUser($company, ['pivot_report', 'pivot_report.create']), ['*']);

        postJson('/api/pivot-reports/run', pivotTenantRunPayload())->assertForbidden();
        postJson('/api/pivot-reports/export', pivotTenantRunPayload())->assertForbidden();
    });

    test('ubah dan hapus definisi tanpa izin edit/delete ditolak 403', function () {
        $company = Company::factory()->create();
        $definition = pivotTenantDefinition($company, 'Tidak Boleh Diubah');

        Sanctum::actingAs(pivotTenantUser($company, ['pivot_report', 'pivot_report.run']), ['*']);

        putJson("/api/pivot-report-definitions/{$definition->ulid}", ['name' => 'Diubah'])->assertForbidden();
        deleteJson("/api/pivot-report-definitions/{$definition->ulid}")->assertForbidden();

        expect($definition->refresh()->name)->toBe('Tidak Boleh Diubah');
    });

    test('id numerik dan ulid acak pada route definisi pivot tidak menemukan record', function () {
        $company = Company::factory()->create();
        $definition = pivotTenantDefinition($company, 'Ulid Saja');

        Sanctum::actingAs(pivotTenantUser($company, pivotTenantAllPermissions()), ['*']);

        getJson("/api/pivot-report-definitions/{$definition->id}")->assertNotFound();
        getJson('/api/pivot-report-definitions/01HZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    });

    test('dataset di luar whitelist ditolak 422 pada run dan ekspor', function () {
        $company = Company::factory()->create();
        Sanctum::actingAs(pivotTenantUser($company, pivotTenantAllPermissions()), ['*']);

        $payload = pivotTenantRunPayload(['dataset' => 'users']);

        postJson('/api/pivot-reports/run', $payload)->assertUnprocessable();
        postJson('/api/pivot-reports/export', $payload)->assertUnprocessable();
    });
});
