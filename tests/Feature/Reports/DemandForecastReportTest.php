<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use App\Services\Inventory\DemandForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('demand-forecast-report');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
});

afterEach(function () {
    Carbon::setTestNow();
});

function dfSales(int $productId, int $warehouseId, string $movedAt, string $quantity): StockMovement
{
    return StockMovement::factory()->create([
        'product_id' => $productId,
        'warehouse_id' => $warehouseId,
        'movement_type' => 'sales',
        'quantity_in' => 0,
        'quantity_out' => $quantity,
        'balance_after' => 0,
        'moved_at' => $movedAt,
        'created_by' => null,
    ]);
}

function dfStockIn(int $productId, int $warehouseId, string $quantity, string $movedAt): StockMovement
{
    return StockMovement::factory()->create([
        'product_id' => $productId,
        'warehouse_id' => $warehouseId,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'balance_after' => $quantity,
        'moved_at' => $movedAt,
        'created_by' => null,
    ]);
}

/**
 * @return array{0: Branch, 1: Warehouse, 2: ProductCategory, 3: Product}
 */
function dfPair(string $productCode = 'P-001', string $productName = 'Produk A'): array
{
    $branch = Branch::factory()->create(['name' => 'Cabang Utama']);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Gudang Utama',
        'code' => 'WH-01',
    ]);
    $category = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $product = Product::factory()->create([
        'code' => $productCode,
        'name' => $productName,
        'product_category_id' => $category->id,
    ]);

    return [$branch, $warehouse, $category, $product];
}

test('it requires stock monitor permission', function () {
    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);

    $this->getJson('/api/reports/demand-forecast')->assertForbidden();
    $this->getJson('/api/reports/demand-forecast/export')->assertForbidden();
});

test('it computes daily moving average and forecast for 30 60 and 90 day horizons', function () {
    [, $warehouse, , $product] = dfPair();
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    for ($i = 0; $i < 90; $i++) {
        dfSales(
            $product->id,
            $warehouse->id,
            $asOf->copy()->subDays($i)->setTime(9, 0)->toDateTimeString(),
            '10',
        );
    }

    dfStockIn($product->id, $warehouse->id, '1000', $asOf->copy()->setTime(12, 0)->toDateTimeString());

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    foreach ([30 => '300.00', 60 => '600.00', 90 => '900.00'] as $horizon => $expected) {
        $this->getJson("/api/reports/demand-forecast?horizon_days={$horizon}&lookback_days=90")
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->has('data', 1)
                ->where('data.0.product.code', 'P-001')
                ->where('data.0.avg_daily_demand', '10.00')
                ->where('data.0.forecast_demand', $expected)
                ->where('data.0.seasonal_index', '1.0000')
                ->where('data.0.confidence', 'high')
                ->where('data.0.available_stock', '1000.00')
                ->where('data.0.suggested_reorder_qty', '0.00')
                ->has('summary')
                ->has('meta')
                ->has('links')
            );
    }

    $this->getJson('/api/reports/demand-forecast?horizon_days=30&lookback_days=180')
        ->assertOk()
        ->assertJsonPath('data.0.avg_daily_demand', '5.00')
        ->assertJsonPath('data.0.forecast_demand', '150.00')
        ->assertJsonPath('summary.total_forecast_demand', '150.00');
});

test('it applies a bounded seasonal index only when at least 12 months of history exist', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Utama']);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Gudang Utama',
        'code' => 'WH-01',
    ]);
    $category = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $high = Product::factory()->create(['code' => 'HIGH', 'name' => 'High Season', 'product_category_id' => $category->id]);
    $low = Product::factory()->create(['code' => 'LOW', 'name' => 'Low Season', 'product_category_id' => $category->id]);
    $short = Product::factory()->create(['code' => 'SHORT', 'name' => 'Short History', 'product_category_id' => $category->id]);

    $baseMonth = Carbon::parse('2026-06-15')->startOfMonth();

    for ($i = 0; $i < 12; $i++) {
        $date = $baseMonth->copy()->subMonthsNoOverflow($i)->setDay(10)->setTime(9, 0)->toDateTimeString();

        dfSales($high->id, $warehouse->id, $date, $i === 0 ? '1000' : '100');
        dfSales($low->id, $warehouse->id, $date, $i === 0 ? '10' : '1000');

        if ($i < 6) {
            dfSales($short->id, $warehouse->id, $date, '10');
        }
    }

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $rows = collect(
        $this->getJson('/api/reports/demand-forecast?horizon_days=30&lookback_days=365')
            ->assertOk()
            ->json('data'),
    )->keyBy('product.code');

    expect($rows['HIGH']['seasonal_index'])->toBe('2.0000')
        ->and($rows['HIGH']['seasonal_applied'])->toBeTrue()
        ->and($rows['HIGH']['history_months'])->toBe(12)
        ->and($rows['HIGH']['forecast_demand'])->toBe('345.20')
        ->and($rows['LOW']['seasonal_index'])->toBe('0.5000')
        ->and($rows['LOW']['seasonal_applied'])->toBeTrue()
        ->and($rows['SHORT']['seasonal_index'])->toBe('1.0000')
        ->and($rows['SHORT']['seasonal_applied'])->toBeFalse()
        ->and($rows['SHORT']['history_months'])->toBe(6);
});

test('it suggests reorder quantity from forecast available stock and reorder point', function () {
    [$branch, $warehouse, $category, $product] = dfPair('P-REORDER', 'Produk Reorder');
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    for ($i = 0; $i < 30; $i++) {
        dfSales(
            $product->id,
            $warehouse->id,
            $asOf->copy()->subDays($i)->setTime(9, 0)->toDateTimeString(),
            '10',
        );
    }

    dfStockIn($product->id, $warehouse->id, '40', $asOf->copy()->setTime(12, 0)->toDateTimeString());

    WarehouseReorderPoint::factory()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => 20,
        'max_qty' => 100,
        'reorder_qty' => 50,
        'is_active' => true,
    ]);

    StockReservation::factory()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'reserved_qty' => '10.00',
        'fulfilled_qty' => '0.00',
        'released_qty' => '0.00',
        'status' => StockReservation::STATUS_ACTIVE,
        'expires_at' => null,
    ]);

    $plenty = Product::factory()->create([
        'code' => 'P-PLENTY',
        'name' => 'Produk Cukup',
        'product_category_id' => $category->id,
    ]);

    for ($i = 0; $i < 30; $i++) {
        dfSales(
            $plenty->id,
            $warehouse->id,
            $asOf->copy()->subDays($i)->setTime(9, 0)->toDateTimeString(),
            '10',
        );
    }

    dfStockIn($plenty->id, $warehouse->id, '1000', $asOf->copy()->setTime(12, 0)->toDateTimeString());

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $rows = collect(
        $this->getJson('/api/reports/demand-forecast?horizon_days=30&lookback_days=90')
            ->assertOk()
            ->json('data'),
    )->keyBy('product.code');

    expect($rows['P-REORDER']['forecast_demand'])->toBe('100.00')
        ->and($rows['P-REORDER']['on_hand_qty'])->toBe('40.00')
        ->and($rows['P-REORDER']['reserved_qty'])->toBe('10.00')
        ->and($rows['P-REORDER']['available_stock'])->toBe('30.00')
        ->and($rows['P-REORDER']['reorder_point'])->toBe('20.00')
        ->and($rows['P-REORDER']['suggested_reorder_qty'])->toBe('90.00')
        ->and($rows['P-REORDER']['needs_reorder'])->toBeTrue()
        ->and($rows['P-PLENTY']['forecast_demand'])->toBe('100.00')
        ->and($rows['P-PLENTY']['suggested_reorder_qty'])->toBe('0.00')
        ->and($rows['P-PLENTY']['needs_reorder'])->toBeFalse();

    $this->getJson('/api/reports/demand-forecast?horizon_days=30&lookback_days=90&only_reorder=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.code', 'P-REORDER')
        ->assertJsonPath('summary.reorder_items', 1)
        ->assertJsonPath('summary.total_suggested_reorder_qty', '90.00');
});

test('it returns a clean zero forecast and insufficient history when sales history is empty', function () {
    [$branch, $warehouse, , $product] = dfPair('P-EMPTY', 'Produk Kosong');

    dfStockIn($product->id, $warehouse->id, '50', Carbon::parse('2026-06-15 12:00:00')->toDateTimeString());

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $this->getJson('/api/reports/demand-forecast?horizon_days=30&lookback_days=90')
        ->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json
            ->has('data', 1)
            ->where('data.0.forecast_demand', '0.00')
            ->where('data.0.avg_daily_demand', '0.00')
            ->where('data.0.seasonal_index', '1.0000')
            ->where('data.0.confidence', 'insufficient_history')
            ->where('data.0.available_stock', '50.00')
            ->where('data.0.suggested_reorder_qty', '0.00')
            ->where('data.0.needs_reorder', false)
            ->has('summary')
            ->has('meta')
            ->has('links')
        );

    $row = app(DemandForecastService::class)->forecastPair(
        $product->id,
        $warehouse->id,
        30,
        90,
        $branch->company_id !== null ? (int) $branch->company_id : null,
        Carbon::parse('2026-06-15'),
    );

    expect($row['forecast_demand'])->toBe('0.00')
        ->and($row['confidence'])->toBe('insufficient_history');

    $noMovementProduct = Product::factory()->create(['code' => 'P-NOMOV', 'name' => 'Produk Tanpa Gerak']);

    $this->getJson('/api/reports/demand-forecast?product_id=' . $noMovementProduct->id . '&warehouse_id=' . $warehouse->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.forecast_demand', '0.00')
        ->assertJsonPath('data.0.confidence', 'insufficient_history');
});

test('it returns an empty paginated list when there are no stock pairs', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $this->getJson('/api/reports/demand-forecast')
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0)
        ->assertJsonPath('summary.total_items', 0);
});

test('it filters by warehouse product category search and paginates', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang Utama']);
    $warehouseA = Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Gudang A', 'code' => 'WH-A']);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Gudang B', 'code' => 'WH-B']);
    $categoryA = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $categoryB = ProductCategory::factory()->create(['name' => 'Kategori B']);
    $productA = Product::factory()->create(['code' => 'PA-01', 'name' => 'Produk Alfa', 'product_category_id' => $categoryA->id]);
    $productB = Product::factory()->create(['code' => 'PB-01', 'name' => 'Produk Beta', 'product_category_id' => $categoryB->id]);
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    dfSales($productA->id, $warehouseA->id, $asOf->copy()->subDay()->toDateTimeString(), '10');
    dfStockIn($productA->id, $warehouseA->id, '100', $asOf->toDateTimeString());
    dfSales($productB->id, $warehouseB->id, $asOf->copy()->subDay()->toDateTimeString(), '10');
    dfStockIn($productB->id, $warehouseB->id, '100', $asOf->toDateTimeString());

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $this->getJson('/api/reports/demand-forecast?product_category_id=' . $categoryA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.code', 'PA-01');

    $this->getJson('/api/reports/demand-forecast?warehouse_id=' . $warehouseB->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.warehouse.code', 'WH-B');

    $this->getJson('/api/reports/demand-forecast?search=Produk%20Beta')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.code', 'PB-01');

    $this->getJson('/api/reports/demand-forecast?per_page=1&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('meta.current_page', 2);
});

test('it enforces company and branch isolation and rejects foreign warehouses', function () {
    $companyA = Company::factory()->create(['is_default' => true, 'name' => 'Perusahaan A']);
    $companyB = Company::factory()->create(['name' => 'Perusahaan B']);
    $branchA1 = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Cabang A1']);
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Cabang A2']);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'name' => 'Cabang B']);
    $warehouseA1 = Warehouse::factory()->create(['branch_id' => $branchA1->id, 'name' => 'Gudang A1', 'code' => 'WH-A1']);
    $warehouseA2 = Warehouse::factory()->create(['branch_id' => $branchA2->id, 'name' => 'Gudang A2', 'code' => 'WH-A2']);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id, 'name' => 'Gudang B', 'code' => 'WH-B']);
    $category = ProductCategory::factory()->create(['name' => 'Kategori']);
    $product = Product::factory()->create([
        'branch_id' => null,
        'code' => 'P-ISO',
        'name' => 'Produk Isolasi',
        'product_category_id' => $category->id,
    ]);
    $product->forceFill(['company_id' => null])->save();
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    foreach ([$warehouseA1, $warehouseA2, $warehouseB] as $warehouse) {
        dfSales($product->id, $warehouse->id, $asOf->copy()->subDay()->toDateTimeString(), '10');
        dfStockIn($product->id, $warehouse->id, '100', $asOf->toDateTimeString());
    }

    $companyAUser = createCompanyUser($companyA, ['stock_monitor']);
    Sanctum::actingAs($companyAUser, ['*']);

    $ownWarehouses = collect($this->getJson('/api/reports/demand-forecast')->assertOk()->json('data'))
        ->pluck('warehouse.name')
        ->sort()
        ->values()
        ->all();

    expect($ownWarehouses)->toBe(['Gudang A1', 'Gudang A2']);

    $this->getJson('/api/reports/demand-forecast?warehouse_id=' . $warehouseB->id)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $this->getJson('/api/reports/demand-forecast/export?warehouse_id=' . $warehouseB->id)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $allCompaniesUser = createCompanyUser($companyA, ['stock_monitor', 'view_all_companies']);
    Sanctum::actingAs($allCompaniesUser, ['*']);

    $otherCompanyWarehouses = collect(
        $this->getJson('/api/reports/demand-forecast', ['X-Company-Id' => (string) $companyB->id])
            ->assertOk()
            ->json('data'),
    )->pluck('warehouse.name')->all();

    expect($otherCompanyWarehouses)->toBe(['Gudang B']);

    $branchUser = CreatesBranchScopedUser::make($branchA1->id, ['stock_monitor']);
    Sanctum::actingAs($branchUser, ['*']);

    $branchWarehouses = collect($this->getJson('/api/reports/demand-forecast')->assertOk()->json('data'))
        ->pluck('warehouse.name')
        ->all();

    expect($branchWarehouses)->toBe(['Gudang A1']);

    $forcedBranchWarehouses = collect(
        $this->getJson('/api/reports/demand-forecast?branch_id=' . $branchA2->id)
            ->assertOk()
            ->json('data'),
    )->pluck('warehouse.name')->all();

    expect($forcedBranchWarehouses)->toBe(['Gudang A1']);

    $this->getJson('/api/reports/demand-forecast?warehouse_id=' . $warehouseA2->id)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $allBranchesUser = CreatesBranchScopedUser::make($branchA1->id, ['stock_monitor'], ['view_all_branches']);
    Sanctum::actingAs($allBranchesUser, ['*']);

    $allBranchWarehouses = collect($this->getJson('/api/reports/demand-forecast')->assertOk()->json('data'))
        ->pluck('warehouse.name')
        ->sort()
        ->values()
        ->all();

    $requestedBranchWarehouses = collect(
        $this->getJson('/api/reports/demand-forecast?branch_id=' . $branchA2->id)
            ->assertOk()
            ->json('data'),
    )->pluck('warehouse.name')->all();

    expect($allBranchWarehouses)->toBe(['Gudang A1', 'Gudang A2'])
        ->and($requestedBranchWarehouses)->toBe(['Gudang A2']);
});

test('it exports the report as xlsx and csv with sanitized cells', function () {
    Storage::fake('public');
    [$branch, $warehouse, , $product] = dfPair('P-EXP', '=SUM(1,1)');
    $asOf = Carbon::parse('2026-06-15 10:00:00');

    for ($i = 0; $i < 30; $i++) {
        dfSales(
            $product->id,
            $warehouse->id,
            $asOf->copy()->subDays($i)->setTime(9, 0)->toDateTimeString(),
            '10',
        );
    }

    dfStockIn($product->id, $warehouse->id, '25', $asOf->copy()->setTime(12, 0)->toDateTimeString());

    WarehouseReorderPoint::factory()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => 5,
        'max_qty' => 50,
        'reorder_qty' => 20,
        'is_active' => true,
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $response = $this->getJson('/api/reports/demand-forecast/export?horizon_days=30&lookback_days=90')
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    $filename = $response->json('filename');

    expect($filename)
        ->toStartWith('demand_forecast_report_2026-06-15_10-00-00_')
        ->toEndWith('.xlsx');

    Storage::disk('public')->assertExists('exports/' . $filename);

    $rows = Excel::toArray(null, 'exports/' . $filename, 'public')[0];
    $headings = array_shift($rows);
    $nameIndex = array_search('Product Name', $headings, true);
    $forecastIndex = array_search('Forecast Demand', $headings, true);
    $suggestedIndex = array_search('Suggested Reorder Qty', $headings, true);

    expect($rows)->toHaveCount(1)
        ->and($nameIndex)->not->toBeFalse()
        ->and($rows[0][$nameIndex])->toBe("'=SUM(1,1)")
        ->and((float) $rows[0][$forecastIndex])->toBe(100.0)
        ->and((float) $rows[0][$suggestedIndex])->toBe(80.0);

    $csvResponse = $this->getJson('/api/reports/demand-forecast/export?horizon_days=30&lookback_days=90&format=csv')
        ->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    expect($csvResponse->json('filename'))->toEndWith('.csv');
    Storage::disk('public')->assertExists('exports/' . $csvResponse->json('filename'));
});

test('it validates horizon and lookback options', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['stock_monitor']), ['*']);

    $this->getJson('/api/reports/demand-forecast?horizon_days=45')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('horizon_days');

    $this->getJson('/api/reports/demand-forecast?lookback_days=45')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('lookback_days');
});

test('it rejects foreign-company products and categories and allows global rows', function () {
    $companyA = Company::factory()->create(['is_default' => true, 'name' => 'Perusahaan A']);
    $companyB = Company::factory()->create(['name' => 'Perusahaan B']);
    $branchA = Branch::factory()->create(['company_id' => $companyA->id, 'name' => 'Cabang A']);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'name' => 'Cabang B']);
    $warehouseA = Warehouse::factory()->create([
        'company_id' => $companyA->id,
        'branch_id' => $branchA->id,
        'name' => 'Gudang A',
        'code' => 'WH-A',
    ]);

    $categoryA = ProductCategory::factory()->create(['company_id' => $companyA->id, 'name' => 'Kategori A']);
    $categoryB = ProductCategory::factory()->create(['company_id' => $companyB->id, 'name' => 'Kategori B']);
    $categoryGlobal = ProductCategory::factory()->create(['company_id' => null, 'name' => 'Kategori Global']);

    $productA = Product::factory()->create([
        'company_id' => $companyA->id,
        'branch_id' => $branchA->id,
        'product_category_id' => $categoryA->id,
        'code' => 'PA-OWN',
        'name' => 'Produk Sendiri',
    ]);
    $productB = Product::factory()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
        'product_category_id' => $categoryB->id,
        'code' => 'PB-FOREIGN',
        'name' => 'Produk Asing',
    ]);
    $globalProduct = Product::factory()->create([
        'branch_id' => null,
        'product_category_id' => $categoryGlobal->id,
        'code' => 'PG-GLOBAL',
        'name' => 'Produk Global',
    ]);
    $globalProduct->forceFill(['company_id' => null])->save();

    Sanctum::actingAs(createCompanyUser($companyA, ['stock_monitor']), ['*']);

    $this->getJson("/api/reports/demand-forecast?warehouse_id={$warehouseA->id}&product_id={$productB->id}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $this->getJson("/api/reports/demand-forecast/export?warehouse_id={$warehouseA->id}&product_id={$productB->id}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $this->getJson("/api/reports/demand-forecast?warehouse_id={$warehouseA->id}&product_category_id={$categoryB->id}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $this->getJson("/api/reports/demand-forecast?warehouse_id={$warehouseA->id}&category_id={$categoryB->id}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $this->getJson("/api/reports/demand-forecast?warehouse_id={$warehouseA->id}&product_id={$productA->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.code', 'PA-OWN');

    $this->getJson("/api/reports/demand-forecast?warehouse_id={$warehouseA->id}&product_id={$globalProduct->id}&product_category_id={$categoryGlobal->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.code', 'PG-GLOBAL')
        ->assertJsonPath('data.0.product.category.name', 'Kategori Global');

    // Defense-in-depth: foreign product is never emitted by the service even without controller validation.
    $serviceRows = app(DemandForecastService::class)->forecast([
        'company_id' => $companyA->id,
        'warehouse_id' => $warehouseA->id,
        'product_id' => $productB->id,
    ])['rows'];

    expect($serviceRows)->toBe([]);
});
