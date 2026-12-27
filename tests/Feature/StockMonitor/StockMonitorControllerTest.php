<?php

use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\StockMovement;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\Fluent\AssertableJson;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('stock-monitor');

test('it requires permission to access stock monitor', function () {
    $otherUser = createTestUserWithPermissions([]);

    Sanctum::actingAs($otherUser, ['*']);
    getJson('/api/stock-monitor')
        ->assertForbidden();
});

test('it returns current stock snapshot per product and warehouse', function () {
    $branch = Branch::factory()->create(['name' => 'Jakarta']);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Gudang A',
    ]);
    $category = ProductCategory::factory()->create(['name' => 'ATK']);
    $product = Product::factory()->create([
        'product_category_id' => $category->id,
        'name' => 'Kertas A4',
        'code' => 'P-001',
        'cost' => 5000,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'balance_after' => 25,
        'average_cost_after' => 6000,
        'moved_at' => now()->subDay(),
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'balance_after' => 10,
        'average_cost_after' => 7000,
        'moved_at' => now(),
    ]);

    $user = createTestUserWithPermissions(['stock_monitor']);

    Sanctum::actingAs($user, ['*']);
    $response = getJson('/api/stock-monitor?per_page=10');
    $response->assertOk()
        ->assertJson(fn (AssertableJson $json) => $json
            ->has('data', 1)
            ->where('data.0.product.name', 'Kertas A4')
            ->where('data.0.warehouse.name', 'Gudang A')
            ->where('data.0.quantity_on_hand', '10.00')
            ->where('summary.total_items', 1)
            ->where('summary.total_quantity', '10')
            ->has('meta')
            ->has('links')
        );
});

test('it can filter by branch, warehouse, category, product, and low stock threshold', function () {
    $branchA = Branch::factory()->create(['name' => 'Cabang A']);
    $branchB = Branch::factory()->create(['name' => 'Cabang B']);
    $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id, 'name' => 'Warehouse A']);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id, 'name' => 'Warehouse B']);
    $categoryA = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $categoryB = ProductCategory::factory()->create(['name' => 'Kategori B']);
    $productA = Product::factory()->create(['name' => 'Produk A', 'product_category_id' => $categoryA->id]);
    $productB = Product::factory()->create(['name' => 'Produk B', 'product_category_id' => $categoryB->id]);

    StockMovement::factory()->create([
        'product_id' => $productA->id,
        'warehouse_id' => $warehouseA->id,
        'balance_after' => 5,
    ]);

    StockMovement::factory()->create([
        'product_id' => $productB->id,
        'warehouse_id' => $warehouseB->id,
        'balance_after' => 50,
    ]);

    $user = createTestUserWithPermissions(['stock_monitor']);

    Sanctum::actingAs($user, ['*']);
    getJson('/api/stock-monitor?branch_id=' . $branchA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.warehouse.branch.id', $branchA->id);

    getJson('/api/stock-monitor?warehouse_id=' . $warehouseA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.warehouse.id', $warehouseA->id);

    getJson('/api/stock-monitor?category_id=' . $categoryA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.category.id', $categoryA->id);

    getJson('/api/stock-monitor?product_id=' . $productA->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.id', $productA->id);

    getJson('/api/stock-monitor?low_stock_threshold=10')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.product.id', $productA->id);
});

test('it preserves filter query string in pagination links', function () {
    $branch = Branch::factory()->create(['name' => 'Cabang A']);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Warehouse A']);
    $category = ProductCategory::factory()->create(['name' => 'Kategori A']);
    $productA = Product::factory()->create(['name' => 'Produk A', 'product_category_id' => $category->id]);
    $productB = Product::factory()->create(['name' => 'Produk B', 'product_category_id' => $category->id]);

    StockMovement::factory()->create([
        'product_id' => $productA->id,
        'warehouse_id' => $warehouse->id,
        'balance_after' => 5,
    ]);

    StockMovement::factory()->create([
        'product_id' => $productB->id,
        'warehouse_id' => $warehouse->id,
        'balance_after' => 8,
    ]);

    $user = createTestUserWithPermissions(['stock_monitor']);

    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/stock-monitor?branch_id=' . $branch->id . '&per_page=1');

    $response->assertOk()
        ->assertJsonCount(1, 'data');

    expect($response->json('links.next'))
        ->toContain('branch_id=' . $branch->id)
        ->toContain('per_page=1')
        ->toContain('page=2');
});

test('it computes sql summary matching fixture sums with moved_at then id latest ordering and breakdowns', function () {
    $branchA = Branch::factory()->create(['name' => 'Branch Alpha']);
    $branchB = Branch::factory()->create(['name' => 'Branch Beta']);
    $whA1 = Warehouse::factory()->create(['branch_id' => $branchA->id, 'name' => 'WH Alpha 1']);
    $whA2 = Warehouse::factory()->create(['branch_id' => $branchA->id, 'name' => 'WH Alpha 2']);
    $whB1 = Warehouse::factory()->create(['branch_id' => $branchB->id, 'name' => 'WH Beta 1']);
    $whNoBranch = Warehouse::factory()->create(['branch_id' => null, 'name' => 'WH Tanpa Cabang']);
    $catA = ProductCategory::factory()->create(['name' => 'Alpha Cat']);
    $catB = ProductCategory::factory()->create(['name' => 'Beta Cat']);
    $catC = ProductCategory::factory()->create(['name' => 'Gamma Cat']);

    $p1 = Product::factory()->create(['name' => 'Produk 1', 'code' => 'PRD-001', 'product_category_id' => $catA->id, 'cost' => 1000]);
    $p2 = Product::factory()->create(['name' => 'Produk 2', 'code' => 'PRD-002', 'product_category_id' => $catA->id, 'cost' => 2000]);
    $p3 = Product::factory()->create(['name' => 'Produk 3', 'code' => 'PRD-003', 'product_category_id' => $catB->id, 'cost' => 3000]);
    $p4 = Product::factory()->create(['name' => 'Produk 4', 'code' => 'PRD-004', 'product_category_id' => $catB->id, 'cost' => 500]);
    $p5 = Product::factory()->create(['name' => 'Produk 5', 'code' => 'PRD-005', 'product_category_id' => $catC->id, 'cost' => 250]);

    // Diposting tidak berurutan waktu: baris id lebih besar justru moved_at lebih lama (W7-04).
    StockMovement::factory()->create([
        'product_id' => $p1->id, 'warehouse_id' => $whA1->id,
        'moved_at' => '2026-03-10 10:00:00', 'balance_after' => 40, 'average_cost_after' => 1200,
    ]);
    StockMovement::factory()->create([
        'product_id' => $p1->id, 'warehouse_id' => $whA1->id,
        'moved_at' => '2026-03-01 10:00:00', 'balance_after' => 90, 'average_cost_after' => 999,
    ]);

    // Tie moved_at identik: id terbesar yang menang.
    StockMovement::factory()->create([
        'product_id' => $p2->id, 'warehouse_id' => $whA1->id,
        'moved_at' => '2026-03-10 10:00:00', 'balance_after' => 10, 'average_cost_after' => 1000,
    ]);
    StockMovement::factory()->create([
        'product_id' => $p2->id, 'warehouse_id' => $whA1->id,
        'moved_at' => '2026-03-10 10:00:00', 'balance_after' => 15, 'average_cost_after' => 2000,
    ]);

    StockMovement::factory()->create([
        'product_id' => $p3->id, 'warehouse_id' => $whA2->id,
        'moved_at' => '2026-03-11 08:00:00', 'balance_after' => 5, 'average_cost_after' => 3000,
    ]);
    StockMovement::factory()->create([
        'product_id' => $p4->id, 'warehouse_id' => $whB1->id,
        'moved_at' => '2026-03-12 08:00:00', 'balance_after' => 100, 'average_cost_after' => 500,
    ]);
    StockMovement::factory()->create([
        'product_id' => $p5->id, 'warehouse_id' => $whNoBranch->id,
        'moved_at' => '2026-03-12 09:00:00', 'balance_after' => 8, 'average_cost_after' => 250,
    ]);

    $user = createTestUserWithPermissions(['stock_monitor']);
    Sanctum::actingAs($user, ['*']);

    $response = getJson('/api/stock-monitor?per_page=2&page=2')->assertOk();
    $summary = $response->json('summary');

    expect($response->json('meta.total'))->toBe(5)
        ->and($response->json('meta.last_page'))->toBe(3)
        ->and($response->json('data'))->toHaveCount(2)
        ->and($summary['total_items'])->toBe(5)
        ->and($summary['total_quantity'])->toBe('168')
        ->and($summary['total_stock_value'])->toBe('145000')
        ->and($summary['low_stock_items'])->toBe(2)
        ->and($summary['in_transit'])->toHaveKeys(['total_items', 'total_quantity', 'total_value', 'rows']);

    $byWarehouse = collect($summary['by_warehouse'])->keyBy('name');
    expect($byWarehouse['WH Alpha 1'])->toBe(['name' => 'WH Alpha 1', 'quantity' => '55', 'value' => '78000'])
        ->and($byWarehouse['WH Alpha 2'])->toBe(['name' => 'WH Alpha 2', 'quantity' => '5', 'value' => '15000'])
        ->and($byWarehouse['WH Beta 1'])->toBe(['name' => 'WH Beta 1', 'quantity' => '100', 'value' => '50000'])
        ->and($byWarehouse['WH Tanpa Cabang'])->toBe(['name' => 'WH Tanpa Cabang', 'quantity' => '8', 'value' => '2000']);

    $byCategory = collect($summary['by_category'])->keyBy('name');
    expect($byCategory['Alpha Cat'])->toBe(['name' => 'Alpha Cat', 'quantity' => '55', 'value' => '78000'])
        ->and($byCategory['Beta Cat'])->toBe(['name' => 'Beta Cat', 'quantity' => '105', 'value' => '65000'])
        ->and($byCategory['Gamma Cat'])->toBe(['name' => 'Gamma Cat', 'quantity' => '8', 'value' => '2000']);

    $byBranch = collect($summary['by_branch'])->keyBy('name');
    expect($byBranch['Branch Alpha'])->toBe(['name' => 'Branch Alpha', 'quantity' => '60', 'value' => '93000'])
        ->and($byBranch['Branch Beta'])->toBe(['name' => 'Branch Beta', 'quantity' => '100', 'value' => '50000'])
        ->and($byBranch['-'])->toBe(['name' => '-', 'quantity' => '8', 'value' => '2000']);

    // Filter threshold juga membatasi baris snapshot pada summary (perilaku lama dipertahankan).
    getJson('/api/stock-monitor?low_stock_threshold=20&per_page=50')
        ->assertOk()
        ->assertJsonPath('summary.total_items', 3)
        ->assertJsonPath('summary.low_stock_items', 3)
        ->assertJsonPath('summary.total_quantity', '28')
        ->assertJsonPath('meta.total', 3);
});

test('it keeps snapshot query count bounded without correlated anti-join on latest subquery', function () {
    $warehouse = Warehouse::factory()->create();
    $category = ProductCategory::factory()->create();

    $seedPairs = function (int $start, int $count) use ($warehouse, $category): void {
        for ($i = $start; $i < $start + $count; $i++) {
            $product = Product::factory()->create([
                'product_category_id' => $category->id,
                'code' => 'PAIR-' . $i,
                'cost' => 100,
            ]);
            StockMovement::factory()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'moved_at' => '2026-03-01 09:00:00',
                'balance_after' => 10,
                'average_cost_after' => 100,
            ]);
            StockMovement::factory()->create([
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'moved_at' => '2026-03-05 09:00:00',
                'balance_after' => 20,
                'average_cost_after' => 100,
            ]);
        }
    };

    $user = createTestUserWithPermissions(['stock_monitor']);
    Sanctum::actingAs($user, ['*']);

    $seedPairs(1, 4);
    DB::flushQueryLog();
    DB::enableQueryLog();
    getJson('/api/stock-monitor?per_page=25')->assertOk()->assertJsonPath('summary.total_items', 4);
    $smallCount = count(DB::getQueryLog());
    DB::disableQueryLog();
    DB::flushQueryLog();

    $seedPairs(10, 40);
    DB::enableQueryLog();
    getJson('/api/stock-monitor?per_page=25')->assertOk()->assertJsonPath('summary.total_items', 44);
    $log = DB::getQueryLog();
    $largeCount = count($log);
    DB::disableQueryLog();
    DB::flushQueryLog();

    expect($largeCount)->toBeLessThanOrEqual($smallCount + 2)
        ->and($largeCount)->toBeLessThan(20);

    $snapshotSqls = collect($log)
        ->pluck('query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'MAX(') || str_contains($sql, 'max('));

    expect($snapshotSqls)->not->toBeEmpty();
    foreach ($log as $entry) {
        expect($entry['query'])->not->toContain('not exists');
    }
});

test('it picks highest id on exact moved_at ties and respects chronological moved_at over insertion id', function () {
    $warehouse = Warehouse::factory()->create();
    $category = ProductCategory::factory()->create();
    $product = Product::factory()->create([
        'product_category_id' => $category->id,
        'cost' => 100,
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'moved_at' => '2026-03-10 10:00:00',
        'balance_after' => 50,
        'average_cost_after' => 100,
    ]);

    $tieFirst = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'moved_at' => '2026-03-10 10:00:00',
        'balance_after' => 70,
        'average_cost_after' => 100,
    ]);

    $tieLast = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'moved_at' => '2026-03-10 10:00:00',
        'balance_after' => 90,
        'average_cost_after' => 100,
    ]);

    expect($tieLast->id)->toBeGreaterThan($tieFirst->id);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'moved_at' => '2026-03-08 10:00:00',
        'balance_after' => 111,
        'average_cost_after' => 100,
    ]);

    $user = createTestUserWithPermissions(['stock_monitor']);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/stock-monitor?per_page=25&product_id=' . $product->id)
        ->assertOk()
        ->assertJsonPath('summary.total_items', 1)
        ->assertJsonPath('summary.total_quantity', '90');
});
