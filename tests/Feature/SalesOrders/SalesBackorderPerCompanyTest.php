<?php

use App\Domain\Company\CompanyScopeResolver;
use App\Jobs\SalesOrders\FillSalesBackordersJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Setting;
use App\Models\StockReservation;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use App\Support\SalesOrders\SalesBackorderSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-orders');

beforeEach(function () {
    Carbon::setTestNow('2026-01-20 09:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
    config(['queue.default' => 'sync']);
    app('queue')->setDefaultDriver('sync');
});

/**
 * @return array{
 *     fiscal_year: FiscalYear,
 *     coa: CoaVersion,
 *     revenue: Account,
 *     unit: Unit,
 *     product: Product
 * }
 */
function perCompanyBackorderSharedSetup(): array
{
    $year = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $year->id, 'status' => 'active']);

    $accounts = [];
    foreach ([['51000', 'expense', 'debit'], ['11300', 'asset', 'debit'], ['11200', 'asset', 'debit'], ['40100', 'revenue', 'credit']] as [$code, $type, $normal]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $type,
            'normal_balance' => $normal,
            'is_active' => true,
        ]);
    }

    $unit = Unit::factory()->create(['name' => 'Botol']);
    $product = Product::factory()->create([
        'name' => 'Air Mineral Kemasan',
        'type' => 'finished_good',
        'status' => 'active',
        'branch_id' => null,
        'unit_id' => $unit->id,
    ]);

    return [
        'fiscal_year' => $year,
        'coa' => $coa,
        'revenue' => $accounts['40100'],
        'unit' => $unit,
        'product' => $product,
    ];
}

/**
 * @param  array{revenue: Account, unit: Unit, product: Product}  $shared
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, customer: Customer}
 */
function perCompanyBackorderEntitySetup(
    array $shared,
    ?bool $backorderEnabled,
    string $initialStock = '2',
    bool $isDefault = false,
): array {
    $company = Company::factory()->create([
        'is_default' => $isDefault,
        'sales_backorder_enabled' => $backorderEnabled,
    ]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
    ]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
    ]);

    if (bccomp($initialStock, '0', 2) > 0) {
        perCompanyReceiveStock($company, $warehouse, $shared['product'], $initialStock);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'customer' => $customer,
    ];
}

function perCompanyReceiveStock(Company $company, Warehouse $warehouse, Product $product, string $quantity): GoodsReceipt
{
    $receipt = GoodsReceipt::factory()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
        'receipt_date' => '2026-01-10',
        'status' => 'confirmed',
    ]);
    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $receipt->id,
        'product_id' => $product->id,
        'quantity_received' => $quantity,
        'quantity_accepted' => $quantity,
        'quantity_rejected' => 0,
        'unit_price' => 1000,
    ]);

    DB::transaction(fn () => app(StockPostingService::class)->postGoodsReceipt($receipt));

    return $receipt;
}

/**
 * @param  array{revenue: Account, product: Product}  $shared
 * @param  array{company: Company, branch: Branch, warehouse: Warehouse, customer: Customer}  $entity
 */
function perCompanyDraftOrder(array $shared, array $entity, string $quantity = '5'): SalesOrder
{
    $order = SalesOrder::factory()->create([
        'company_id' => $entity['company']->id,
        'branch_id' => $entity['branch']->id,
        'customer_id' => $entity['customer']->id,
        'default_warehouse_id' => $entity['warehouse']->id,
        'order_date' => '2026-01-15',
        'status' => SalesOrder::STATUS_DRAFT,
    ]);

    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $shared['product']->id,
        'warehouse_id' => null,
        'account_id' => $shared['revenue']->id,
        'quantity' => $quantity,
        'unit_price' => '4000.00',
        'line_total' => bcmul($quantity, '4000', 2),
        'sort_order' => 1,
    ]);

    return $order;
}

test('pengaturan backorder per perusahaan menimpa pengaturan global dan mewarisi saat null', function () {
    $shared = perCompanyBackorderSharedSetup();
    $entityA = perCompanyBackorderEntitySetup($shared, true, '2', isDefault: true);
    $entityB = perCompanyBackorderEntitySetup($shared, false, '2');
    $entityC = perCompanyBackorderEntitySetup($shared, null, '2');

    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
        'view_all_companies', 'view_all_branches',
    ]), ['*']);

    // Global nonaktif: A (aktif) tetap lolos, B (nonaktif) ditolak, C (warisan global) ditolak.
    Setting::set('sales_backorder_enabled', false);

    expect(SalesBackorderSettings::enabled($entityA['company']->id))->toBeTrue()
        ->and(SalesBackorderSettings::enabled($entityB['company']->id))->toBeFalse()
        ->and(SalesBackorderSettings::enabled($entityC['company']->id))->toBeFalse()
        ->and(SalesBackorderSettings::enabled(null))->toBeFalse();

    $orderA1 = perCompanyDraftOrder($shared, $entityA, '5');
    $orderB1 = perCompanyDraftOrder($shared, $entityB, '5');
    $orderC1 = perCompanyDraftOrder($shared, $entityC, '5');

    postJson("/api/sales-orders/{$orderA1->ulid}/confirm", [], ['X-Company-Id' => (string) $entityA['company']->id])
        ->assertOk()
        ->assertJsonPath('data.status', SalesOrder::STATUS_CONFIRMED)
        ->assertJsonPath('data.items.0.shortage_stock_quantity', '3.00');

    postJson("/api/sales-orders/{$orderB1->ulid}/confirm", [], ['X-Company-Id' => (string) $entityB['company']->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', __('sales_orders.insufficient_stock'));

    postJson("/api/sales-orders/{$orderC1->ulid}/confirm", [], ['X-Company-Id' => (string) $entityC['company']->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', __('sales_orders.insufficient_stock'));

    // Global aktif: A tetap aktif, B tetap ditolak (override nonaktif), C sekarang lolos (warisan global).
    Setting::set('sales_backorder_enabled', true);

    expect(SalesBackorderSettings::enabled($entityA['company']->id))->toBeTrue()
        ->and(SalesBackorderSettings::enabled($entityB['company']->id))->toBeFalse()
        ->and(SalesBackorderSettings::enabled($entityC['company']->id))->toBeTrue()
        ->and(SalesBackorderSettings::enabled(null))->toBeTrue();

    $orderB2 = perCompanyDraftOrder($shared, $entityB, '5');
    $orderC2 = perCompanyDraftOrder($shared, $entityC, '5');

    postJson("/api/sales-orders/{$orderB2->ulid}/confirm", [], ['X-Company-Id' => (string) $entityB['company']->id])
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', __('sales_orders.insufficient_stock'));

    postJson("/api/sales-orders/{$orderC2->ulid}/confirm", [], ['X-Company-Id' => (string) $entityC['company']->id])
        ->assertOk()
        ->assertJsonPath('data.status', SalesOrder::STATUS_CONFIRMED)
        ->assertJsonPath('data.items.0.shortage_stock_quantity', '3.00');
});

test('endpoint perusahaan mendukung simpan, ubah parsial, reset ke warisan global, dan menolak nilai tidak valid', function () {
    Sanctum::actingAs(createTestUserWithPermissions([
        'company', 'company.create', 'company.edit', 'view_all_companies',
    ]), ['*']);

    $created = postJson('/api/companies', [
        'code' => 'BOCO-01',
        'name' => 'PT Distribusi Nusantara',
        'ownership_percentage' => '100.00',
        'consolidation_method' => 'full',
        'sales_backorder_enabled' => true,
    ])->assertCreated()
        ->assertJsonPath('data.sales_backorder_enabled', true);

    $ulid = $created->json('data.ulid');

    // PUT parsial tanpa field tidak menimpa override yang sudah disimpan.
    putJson("/api/companies/{$ulid}", ['name' => 'PT Distribusi Nusantara Tbk'])
        ->assertOk()
        ->assertJsonPath('data.sales_backorder_enabled', true);

    putJson("/api/companies/{$ulid}", ['sales_backorder_enabled' => false])
        ->assertOk()
        ->assertJsonPath('data.sales_backorder_enabled', false);

    // Null mengembalikan ke pewarisan global.
    putJson("/api/companies/{$ulid}", ['sales_backorder_enabled' => null])
        ->assertOk()
        ->assertJsonPath('data.sales_backorder_enabled', null);

    putJson("/api/companies/{$ulid}", ['sales_backorder_enabled' => 'mungkin'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('sales_backorder_enabled');

    getJson("/api/companies/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.sales_backorder_enabled', null);
});

test('pengguna satu perusahaan tidak dapat mengubah pengaturan backorder perusahaan lain', function () {
    $companyA = Company::factory()->create(['is_default' => true, 'sales_backorder_enabled' => null]);
    $companyB = Company::factory()->create(['sales_backorder_enabled' => false]);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);

    $companyAEditor = CreatesBranchScopedUser::make($branchA->id, ['company', 'company.edit']);
    Sanctum::actingAs($companyAEditor, ['*']);

    // Perusahaan sendiri boleh diubah.
    putJson("/api/companies/{$companyA->ulid}", ['sales_backorder_enabled' => true])
        ->assertOk()
        ->assertJsonPath('data.sales_backorder_enabled', true);

    // Perusahaan lain ditolak 403 dan nilainya tidak berubah.
    putJson("/api/companies/{$companyB->ulid}", ['sales_backorder_enabled' => true])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    expect($companyB->fresh()->sales_backorder_enabled)->toBeFalse();

    // Tanpa izin company.edit, perusahaan sendiri pun ditolak 403.
    $viewerOnly = CreatesBranchScopedUser::make($branchA->id, ['company']);
    Sanctum::actingAs($viewerOnly, ['*']);

    putJson("/api/companies/{$companyA->ulid}", ['sales_backorder_enabled' => false])
        ->assertForbidden();

    expect($companyA->fresh()->sales_backorder_enabled)->toBeTrue();
});

test('job alokasi backorder mengirim company_id ke antrean saat Queue::fake aktif', function () {
    Queue::fake([FillSalesBackordersJob::class]);

    $shared = perCompanyBackorderSharedSetup();
    // Perusahaan default berbeda dari perusahaan target agar terbukti company_id tidak jatuh ke default.
    perCompanyBackorderEntitySetup($shared, false, '0', isDefault: true);
    $targetEntity = perCompanyBackorderEntitySetup($shared, true, '0');

    Setting::set('sales_backorder_enabled', false);

    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
        'view_all_companies', 'view_all_branches',
    ]), ['*']);

    $order = perCompanyDraftOrder($shared, $targetEntity, '5');
    postJson("/api/sales-orders/{$order->ulid}/confirm", [], ['X-Company-Id' => (string) $targetEntity['company']->id])
        ->assertOk();

    perCompanyReceiveStock($targetEntity['company'], $targetEntity['warehouse'], $shared['product'], '4');

    Queue::assertPushed(FillSalesBackordersJob::class, 1);
    Queue::assertPushed(FillSalesBackordersJob::class, fn (FillSalesBackordersJob $job): bool => $job->productId === $shared['product']->id
        && $job->warehouseId === $targetEntity['warehouse']->id
        && $job->companyId === $targetEntity['company']->id
        && $job->uniqueId() === $shared['product']->id . ':' . $targetEntity['warehouse']->id);
});

test('job alokasi backorder diproses via worker queue database tanpa konteks HTTP dan menghormati company_id', function () {
    $shared = perCompanyBackorderSharedSetup();
    // Perusahaan B adalah default (aktif juga), Perusahaan A non-default (aktif).
    $entityB = perCompanyBackorderEntitySetup($shared, true, '0', isDefault: true);
    $entityA = perCompanyBackorderEntitySetup($shared, true, '0');

    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
        'view_all_companies', 'view_all_branches',
    ]), ['*']);

    $orderA = perCompanyDraftOrder($shared, $entityA, '5');
    $orderB = perCompanyDraftOrder($shared, $entityB, '5');

    postJson("/api/sales-orders/{$orderA->ulid}/confirm", [], ['X-Company-Id' => (string) $entityA['company']->id])
        ->assertOk()
        ->assertJsonPath('data.items.0.shortage_stock_quantity', '5.00');

    postJson("/api/sales-orders/{$orderB->ulid}/confirm", [], ['X-Company-Id' => (string) $entityB['company']->id])
        ->assertOk()
        ->assertJsonPath('data.items.0.shortage_stock_quantity', '5.00');

    // Aktifkan driver database sebelum stok masuk agar job alokasi masuk ke tabel jobs (bukan sync).
    config(['queue.default' => 'database']);
    app('queue')->setDefaultDriver('database');

    // Stok masuk hanya ke gudang Perusahaan A; pekerjaan masuk ke tabel jobs (belum dieksekusi).
    perCompanyReceiveStock($entityA['company'], $entityA['warehouse'], $shared['product'], '4');

    expect(DB::table('jobs')->where('payload', 'like', '%FillSalesBackordersJob%')->count())->toBe(1)
        ->and(StockReservation::query()->where('sales_order_id', $orderA->id)->count())->toBe(0)
        ->and(StockReservation::query()->where('sales_order_id', $orderB->id)->count())->toBe(0);

    // Hapus seluruh konteks HTTP/Auth sebelum worker memproses antrean.
    app('auth')->forgetGuards();
    app()->instance('request', Request::create('/'));
    expect(app(CompanyScopeResolver::class)->activeCompanyId())->toBeNull()
        ->and(app('auth')->guard()->user())->toBeNull();

    $worker = app('queue.worker');
    $worker->shouldQuit = false;
    $worker->paused = false;

    Artisan::call('queue:work', [
        'connection' => 'database',
        '--stop-when-empty' => true,
        '--sleep' => 0,
        '--tries' => 1,
        '--memory' => 4096,
        '--force' => true,
    ]);

    expect(DB::table('jobs')->count())->toBe(0);

    $reservationA = StockReservation::query()->where('sales_order_id', $orderA->id)->firstOrFail();
    expect((string) $reservationA->reserved_qty)->toBe('4.00')
        ->and((int) $reservationA->company_id)->toBe($entityA['company']->id)
        ->and((int) $reservationA->warehouse_id)->toBe($entityA['warehouse']->id)
        ->and(StockReservation::query()->where('sales_order_id', $orderB->id)->count())->toBe(0);
});
