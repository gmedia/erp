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

/**
 * Aktor dengan izin pivot_report.* di satu perusahaan dan cabang. Setiap tes membuat datanya sendiri.
 *
 * @param  list<string>  $permissions
 * @return array{user: User, company: Company, branch: Branch}
 */
function pivotActor(array $permissions, ?Company $company = null, ?Branch $branch = null): array
{
    $company ??= Company::factory()->create();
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
        $ids[] = Permission::query()->where('name', $name)->firstOrFail()->id;
    }
    $employee->permissions()->sync($ids);

    Sanctum::actingAs($user, ['*']);

    return ['user' => $user, 'company' => $company, 'branch' => $branch];
}

/** @return list<string> */
function pivotRunPermissions(): array
{
    return ['pivot_report', 'pivot_report.run'];
}

/** @return array<string, mixed> */
function pivotRunPayload(array $overrides = []): array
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
 * Sales order minimal milik perusahaan/cabang tertentu (kolom wajib saja).
 */
function pivotSalesOrder(Company $company, Branch $branch, string $status, string $grandTotal, string $orderDate = '2027-01-10'): void
{
    $customer = Customer::factory()->create(['company_id' => $company->id, 'branch_id' => $branch->id]);

    DB::table('sales_orders')->insert([
        'ulid' => strtolower((string) Str::ulid()),
        'order_number' => 'SO-' . strtoupper(Str::random(8)),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'order_date' => $orderDate,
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

// --- Katalog dataset & whitelist --------------------------------------------------------------

it('mengekspos empat dataset whitelist beserta dimensi dan metrik', function () {
    pivotActor(['pivot_report']);

    $response = getJson('/api/pivot-datasets')->assertOk();
    $keys = collect($response->json('data'))->pluck('key')->all();

    expect($keys)->toBe([
        'sales_orders', 'purchase_orders', 'stock_movements', 'journal_entries',
    ]);
    $salesMetrics = collect(collect($response->json('data'))->firstWhere('key', 'sales_orders')['metrics'])->pluck('key');
    expect($salesMetrics)->toContain('count', 'sum:grand_total');
});

it('menolak dataset di luar whitelist dengan 422 seragam', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload(['dataset' => 'users']))
        ->assertStatus(422);
    postJson('/api/pivot-reports/run', pivotRunPayload(['dataset' => 'information_schema.tables']))
        ->assertStatus(422);
});

it('menolak dimensi dan metrik yang tidak terdaftar dengan 422 seragam', function () {
    pivotActor(pivotRunPermissions());

    $invalidDimension = postJson('/api/pivot-reports/run', pivotRunPayload(['rows' => ['password']]));
    $invalidMetric = postJson('/api/pivot-reports/run', pivotRunPayload(['metrics' => ['sum:unit_cost']]));

    $invalidDimension->assertStatus(422);
    $invalidMetric->assertStatus(422);
    // Pesan seragam: tidak membedakan kategori kunci yang salah (tanpa oracle).
    expect($invalidDimension->json('errors'))->toHaveKey('dataset');
    expect($invalidMetric->json('errors'))->toHaveKey('dataset');
});

it('menolak filter dengan dimensi di luar whitelist', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload(['filters' => [
        ['dimension' => 'customer_id; DROP TABLE users', 'value' => 'x'],
    ]]))->assertStatus(422);
});

// --- Batas kardinalitas & rentang tanggal -----------------------------------------------------

it('menolak lebih dari tiga dimensi baris', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload(['rows' => ['status', 'customer', 'branch', 'month']]))
        ->assertStatus(422);
});

it('menolak lebih dari dua dimensi kolom dan lebih dari lima metrik', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload(['columns' => ['status', 'customer', 'month']]))
        ->assertStatus(422);
    postJson('/api/pivot-reports/run', pivotRunPayload(['metrics' => ['count', 'sum:grand_total', 'sum:subtotal', 'count', 'sum:grand_total', 'sum:subtotal']]))
        ->assertStatus(422);
});

it('menolak rentang tanggal lebih dari 366 hari dan rentang terbalik', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload([
        'date_from' => '2026-01-01',
        'date_to' => '2027-01-03', // 367 hari
    ]))->assertStatus(422);

    postJson('/api/pivot-reports/run', pivotRunPayload([
        'date_from' => '2027-02-01',
        'date_to' => '2027-01-01',
    ]))->assertStatus(422);
});

it('menerima rentang tepat 366 hari', function () {
    pivotActor(pivotRunPermissions());

    postJson('/api/pivot-reports/run', pivotRunPayload([
        'date_from' => '2026-01-01',
        'date_to' => '2027-01-02', // 366 hari
    ]))->assertOk();
});

it('menolak hasil yang melebihi batas sel dengan 422 pivot_report.too_many_cells', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $branch);

    // 5001 pelanggan berbeda, masing-masing satu order: grup per customer = 5001 sel (> MAX_RESULT_CELLS).
    // Kolom customers: branch_id + category_id wajib (tanpa kolom company_id; scope lewat sales_orders).
    $now = now();
    $categoryId = Customer::factory()->create(['branch_id' => $branch->id])->category_id;
    $customerRows = [];
    for ($i = 0; $i < PivotDatasetRegistry::MAX_RESULT_CELLS + 1; $i++) {
        $customerRows[] = [
            'ulid' => strtolower((string) Str::ulid()),
            'name' => 'Pelanggan ' . $i,
            'email' => 'pelanggan-' . $i . '@example.com',
            'phone' => '0800000' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
            'address' => 'Alamat ' . $i,
            'branch_id' => $branch->id,
            'category_id' => $categoryId,
            'status' => 'active',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($customerRows, 500) as $chunk) {
        DB::table('customers')->insert($chunk);
    }

    $customerIds = DB::table('customers')->where('branch_id', $branch->id)->orderBy('id')->pluck('id');
    $orders = [];
    foreach ($customerIds as $index => $customerId) {
        $orders[] = [
            'ulid' => strtolower((string) Str::ulid()),
            'order_number' => 'SO-CELL-' . str_pad((string) $index, 6, '0', STR_PAD_LEFT),
            'customer_id' => $customerId,
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'order_date' => '2027-01-10',
            'billing_mode' => 'standard',
            'currency' => 'IDR',
            'subtotal' => '1.00',
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'grand_total' => '1.00',
            'billed_amount' => '0.00',
            'status' => 'confirmed',
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }
    foreach (array_chunk($orders, 500) as $chunk) {
        DB::table('sales_orders')->insert($chunk);
    }

    postJson('/api/pivot-reports/run', pivotRunPayload([
        'rows' => ['customer'],
        'metrics' => ['count'],
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'pivot_report.too_many_cells');
});

// --- Agregasi BCMath & scope perusahaan/cabang -------------------------------------------------

it('menjumlahkan desimal dengan BCMath tanpa kehilangan presisi float', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $branch);

    // 0.1 + 0.2 pada float = 0.30000000000000004; BCMath harus menghasilkan 0.30 persis.
    pivotSalesOrder($company, $branch, 'confirmed', '0.10');
    pivotSalesOrder($company, $branch, 'confirmed', '0.20');

    $response = postJson('/api/pivot-reports/run', pivotRunPayload([
        'rows' => ['status'],
        'metrics' => ['sum:grand_total', 'count'],
    ]))->assertOk();

    $cell = collect($response->json('data.cells'))->firstWhere('row_key', 'confirmed');
    expect($cell['metrics']['sum:grand_total'])->toBe('0.30')
        ->and($cell['metrics']['count'])->toBe('2');
    expect($response->json('data.totals.sum:grand_total'))->toBe('0.30');
});

it('tidak membocorkan data perusahaan lain ke hasil pivot', function () {
    $mine = Company::factory()->create();
    $other = Company::factory()->create();
    $myBranch = Branch::factory()->create(['company_id' => $mine->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $other->id]);
    pivotActor(pivotRunPermissions(), $mine, $myBranch);

    pivotSalesOrder($mine, $myBranch, 'confirmed', '100.00');
    pivotSalesOrder($other, $otherBranch, 'confirmed', '999.00');

    $response = postJson('/api/pivot-reports/run', pivotRunPayload([
        'metrics' => ['sum:grand_total'],
    ]))->assertOk();

    expect($response->json('data.totals.sum:grand_total'))->toBe('100.00');
});

it('membatasi hasil ke cabang milik user dan tidak melintasi cabang lain', function () {
    $company = Company::factory()->create();
    $myBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $myBranch);

    pivotSalesOrder($company, $myBranch, 'confirmed', '50.00');
    pivotSalesOrder($company, $otherBranch, 'confirmed', '700.00');

    $response = postJson('/api/pivot-reports/run', pivotRunPayload([
        'metrics' => ['sum:grand_total'],
    ]))->assertOk();

    expect($response->json('data.totals.sum:grand_total'))->toBe('50.00');
});

it('mengabaikan permintaan cabang lain di query dan tetap memakai cabang user', function () {
    $company = Company::factory()->create();
    $myBranch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $myBranch);

    pivotSalesOrder($company, $myBranch, 'confirmed', '50.00');
    pivotSalesOrder($company, $otherBranch, 'confirmed', '700.00');

    // Cabang user terikat (bukan view_all_branches): query branch_id diabaikan, hasil tetap 50.00.
    $response = postJson('/api/pivot-reports/run?branch_id=' . $otherBranch->id, pivotRunPayload([
        'metrics' => ['sum:grand_total'],
    ]))->assertOk();

    expect($response->json('data.totals.sum:grand_total'))->toBe('50.00');
});

it('menolak header perusahaan milik perusahaan lain dengan 403 company.scope_forbidden', function () {
    $mine = Company::factory()->create();
    $other = Company::factory()->create();
    pivotActor(pivotRunPermissions(), $mine);

    postJson('/api/pivot-reports/run', pivotRunPayload(), ['X-Company-Id' => (string) $other->id])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

// --- CRUD definisi & anti-IDOR ---------------------------------------------------------------

it('membuat, membaca, dan memperbarui definisi dengan route key ULID', function () {
    $company = Company::factory()->create();
    pivotActor(['pivot_report', 'pivot_report.create', 'pivot_report.edit'], $company);

    $created = postJson('/api/pivot-report-definitions', [
        'name' => 'Penjualan per Status',
        'dataset' => 'sales_orders',
        'config' => ['rows' => ['status'], 'metrics' => ['count']],
    ])->assertCreated();

    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26);

    getJson("/api/pivot-report-definitions/{$ulid}")->assertOk();

    putJson("/api/pivot-report-definitions/{$ulid}", [
        'name' => 'Penjualan per Status (revisi)',
    ])->assertOk()->assertJsonPath('data.name', 'Penjualan per Status (revisi)');
});

it('menolak definisi dengan dimensi di luar whitelist dataset', function () {
    pivotActor(['pivot_report', 'pivot_report.create'], Company::factory()->create());

    postJson('/api/pivot-report-definitions', [
        'name' => 'Tidak valid',
        'dataset' => 'sales_orders',
        'config' => ['rows' => ['password'], 'metrics' => ['count']],
    ])->assertStatus(422);
});

it('menyembunyikan definisi perusahaan lain dengan 404 (anti-IDOR)', function () {
    $mine = Company::factory()->create();
    $other = Company::factory()->create();
    pivotActor(['pivot_report', 'pivot_report.edit', 'pivot_report.delete'], $mine);

    $foreign = PivotReportDefinition::query()->create([
        'company_id' => $other->id,
        'name' => 'Milik lain',
        'dataset' => 'sales_orders',
        'config' => ['metrics' => ['count']],
        'is_shared' => false,
    ]);

    getJson("/api/pivot-report-definitions/{$foreign->ulid}")->assertNotFound();
    putJson("/api/pivot-report-definitions/{$foreign->ulid}", ['name' => 'diubah'])->assertNotFound();
    deleteJson("/api/pivot-report-definitions/{$foreign->ulid}")->assertNotFound();

    expect(PivotReportDefinition::query()->whereKey($foreign->id)->exists())->toBeTrue();
});

it('menolak id numerik sebagai route key definisi (ULID saja)', function () {
    $company = Company::factory()->create();
    pivotActor(['pivot_report'], $company);

    $definition = PivotReportDefinition::query()->create([
        'company_id' => $company->id,
        'name' => 'Numerik',
        'dataset' => 'sales_orders',
        'config' => ['metrics' => ['count']],
        'is_shared' => false,
    ]);

    getJson("/api/pivot-report-definitions/{$definition->id}")->assertNotFound();
});

it('menolak nama definisi duplikat dalam satu perusahaan', function () {
    $company = Company::factory()->create();
    pivotActor(['pivot_report', 'pivot_report.create'], $company);

    PivotReportDefinition::query()->create([
        'company_id' => $company->id,
        'name' => 'Sama',
        'dataset' => 'sales_orders',
        'config' => ['metrics' => ['count']],
        'is_shared' => false,
    ]);

    postJson('/api/pivot-report-definitions', [
        'name' => 'Sama',
        'dataset' => 'sales_orders',
        'config' => ['metrics' => ['count']],
    ])->assertStatus(422);
});

// --- Izin -------------------------------------------------------------------------------------

it('menolak eksekusi tanpa izin pivot_report.run', function () {
    pivotActor(['pivot_report']);

    postJson('/api/pivot-reports/run', pivotRunPayload())->assertForbidden();
});

it('menolak membuat definisi tanpa izin pivot_report.create', function () {
    pivotActor(['pivot_report']);

    postJson('/api/pivot-report-definitions', [
        'name' => 'Tanpa izin',
        'dataset' => 'sales_orders',
        'config' => ['metrics' => ['count']],
    ])->assertForbidden();
});

it('mendaftarkan izin pivot_report ke katalog setelah migrasi', function () {
    foreach (['pivot_report', 'pivot_report.create', 'pivot_report.edit', 'pivot_report.delete', 'pivot_report.run', 'pivot_report.schedule'] as $name) {
        expect(Permission::query()->where('name', $name)->exists())->toBeTrue("izin {$name} tidak ada");
    }

    $parent = Permission::query()->where('name', 'pivot_report')->firstOrFail();
    expect(Permission::query()->where('parent_id', $parent->id)->count())->toBe(5);
});

// --- Ekspor Excel (T6A-PR9, #1421) ------------------------------------------------------------

it('mengekspor hasil pivot ke xlsx dan menolak tanpa izin run', function () {
    Storage::fake(config('filesystems.export_disk', 'public'));

    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $branch);
    pivotSalesOrder($company, $branch, 'confirmed', '120.00');

    $response = postJson('/api/pivot-reports/export', pivotRunPayload(['rows' => ['status'], 'columns' => ['month']]))
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    expect($response->json('filename'))->toEndWith('.xlsx');
    Storage::disk(config('filesystems.export_disk', 'public'))
        ->assertExists('exports/' . $response->json('filename'));
});

it('menolak ekspor tanpa izin pivot_report.run', function () {
    $company = Company::factory()->create();
    pivotActor(['pivot_report'], $company);

    postJson('/api/pivot-reports/export', pivotRunPayload())->assertForbidden();
});

it('menerapkan batas validasi yang sama pada ekspor', function () {
    $company = Company::factory()->create();
    pivotActor(pivotRunPermissions(), $company);

    postJson('/api/pivot-reports/export', pivotRunPayload(['dataset' => 'users']))
        ->assertStatus(422);
});

it('mengelompokkan dimensi bulan (DATE_FORMAT) tanpa backtick pada eksekusi', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    pivotActor(pivotRunPermissions(), $company, $branch);
    pivotSalesOrder($company, $branch, 'confirmed', '10.00', '2027-01-05');
    pivotSalesOrder($company, $branch, 'confirmed', '20.00', '2027-02-05');

    postJson('/api/pivot-reports/run', pivotRunPayload([
        'rows' => ['month'],
        'metrics' => ['sum:grand_total'],
        'date_from' => '2027-01-01',
        'date_to' => '2027-02-28',
    ]))
        ->assertOk()
        ->assertJsonPath('data.rows.0.key', '2027-01')
        ->assertJsonPath('data.rows.1.key', '2027-02');
});
