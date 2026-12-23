<?php

use App\Exports\InventoryStocktakeExport;
use App\Models\Branch;
use App\Models\Company;
use App\Models\InventoryStocktake;
use App\Models\InventoryStocktakeItem;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('inventory-stocktakes');

/**
 * @param  array<int, string>  $extraPermissions
 */
function inventoryStocktakeScopeUser(Company $company, array $extraPermissions = []): User
{
    return createCompanyUser($company, [
        'inventory_stocktake', 'inventory_stocktake.create', 'inventory_stocktake.edit', 'inventory_stocktake.delete', ...$extraPermissions,
    ]);
}

/**
 * @param  array<string, string>  $headers
 */
function inventoryStocktakeScopeListedIds(string $query = '', array $headers = []): Collection
{
    return collect(getJson('/api/inventory-stocktakes?per_page=100' . $query, $headers)->assertOk()->json('data'))->pluck('id');
}

/**
 * Baris hitungan yang selalu berselisih, sehingga stocktake yang selesai membuat draft penyesuaian.
 *
 * @return array<string, mixed>
 */
function inventoryStocktakeScopeLine(mixed $productId, Unit $unit): array
{
    return ['product_id' => $productId, 'unit_id' => $unit->id, 'system_quantity' => 10, 'counted_quantity' => 7];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->warehouseA = Warehouse::factory()->create(['branch_id' => Branch::factory()->create(['company_id' => $this->companyA->id])->id]);
    $this->warehouseB = Warehouse::factory()->create(['branch_id' => Branch::factory()->create(['company_id' => $this->companyB->id])->id]);
    $this->productA = Product::factory()->create(['company_id' => $this->companyA->id, 'branch_id' => null]);
    $this->productB = Product::factory()->create(['company_id' => $this->companyB->id, 'branch_id' => null]);
    $this->unit = Unit::factory()->create();

    [$this->stocktakeA, $this->stocktakeB] = collect([
        ['STO-2026-000001', $this->warehouseA, $this->productA],
        ['STO-2026-000002', $this->warehouseB, $this->productB],
    ])->map(function (array $row): InventoryStocktake {
        [$number, $warehouse, $product] = $row;
        $stocktake = InventoryStocktake::factory()->create([
            'stocktake_number' => $number, 'warehouse_id' => $warehouse->id, 'status' => 'in_progress', 'notes' => 'Opname akhir bulan',
        ]);
        InventoryStocktakeItem::factory()->create([
            'inventory_stocktake_id' => $stocktake->id, 'product_id' => $product->id, 'unit_id' => $this->unit->id,
            'system_quantity' => 10, 'counted_quantity' => 8, 'variance' => -2, 'result' => 'deficit',
        ]);

        return $stocktake;
    })->all();
});

/**
 * Isi stocktake beserta barisnya, untuk memastikan permintaan yang ditolak tidak mengubah apa pun.
 *
 * @return array<string, mixed>
 */
function inventoryStocktakeScopeSnapshot(InventoryStocktake $stocktake): array
{
    $fresh = $stocktake->fresh(['items']);

    return ['header' => $fresh->getAttributes(), 'items' => $fresh->items->map->getAttributes()->all()];
}

test('daftar, pencarian, dan urutan hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));

    foreach (['', '&search=Opname', '&sort_by=warehouse_id', '&warehouse_id=' . $this->warehouseA->id] as $query) {
        expect(inventoryStocktakeScopeListedIds($query)->all())->toBe([$this->stocktakeA->id]);
    }

    foreach (['&search=STO-2026-000002', '&warehouse_id=' . $this->warehouseB->id, '&id=' . $this->stocktakeB->id] as $query) {
        expect(inventoryStocktakeScopeListedIds($query))->toBeEmpty();
    }
});

test('ekspor hanya memuat perusahaan aktif, juga saat mencari', function () {
    Excel::fake();
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));

    foreach ([[], ['search' => 'Opname']] as $filters) {
        $filename = postJson('/api/inventory-stocktakes/export', $filters)->assertOk()->json('filename');
        Excel::assertStored(
            'exports/' . $filename,
            'public',
            fn (InventoryStocktakeExport $export): bool => $export->query()->pluck('id')->all() === [$this->stocktakeA->id],
        );
    }
});

test('pemegang view_all_companies melihat perusahaan yang dipilih saja', function () {
    $headers = ['X-Company-Id' => (string) $this->companyB->id];

    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));
    getJson('/api/inventory-stocktakes', $headers)->assertForbidden();

    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA, ['view_all_companies']));
    expect(inventoryStocktakeScopeListedIds()->all())->toBe([$this->stocktakeA->id])
        ->and(inventoryStocktakeScopeListedIds(headers: $headers)->all())->toBe([$this->stocktakeB->id]);

    $path = "/api/inventory-stocktakes/{$this->stocktakeB->ulid}/items";
    $payload = ['items' => [inventoryStocktakeScopeLine($this->productB->id, $this->unit)]];
    postJson($path, $payload)->assertForbidden();
    postJson($path, $payload, $headers)->assertOk();
});

test('stocktake perusahaan lain tidak bisa dibaca, diubah, diselesaikan, atau dibatalkan', function () {
    $before = inventoryStocktakeScopeSnapshot($this->stocktakeB);
    $path = "/api/inventory-stocktakes/{$this->stocktakeB->ulid}";
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));

    foreach ([
        getJson($path),
        getJson("{$path}/items"),
        putJson($path, ['notes' => 'Diubah']),
        putJson($path, ['status' => 'completed']),
        putJson($path, ['status' => 'tidak-dikenal']),
        postJson("{$path}/items", ['items' => [inventoryStocktakeScopeLine($this->productA->id, $this->unit)]]),
        postJson("{$path}/items", ['items' => []]),
        deleteJson($path),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(inventoryStocktakeScopeSnapshot($this->stocktakeB))->toBe($before)
        ->and(StockAdjustment::query()->count())->toBe(0);
});

test('gudang dan produk perusahaan lain ditolak tanpa membuat stocktake atau draft penyesuaian', function () {
    $count = InventoryStocktake::query()->count();
    $before = inventoryStocktakeScopeSnapshot($this->stocktakeA);
    $path = "/api/inventory-stocktakes/{$this->stocktakeA->ulid}";
    $lineA = inventoryStocktakeScopeLine($this->productA->id, $this->unit);
    $lineB = inventoryStocktakeScopeLine($this->productB->id, $this->unit);
    $payload = ['warehouse_id' => $this->warehouseA->id, 'stocktake_date' => '2026-02-28', 'status' => 'completed', 'items' => [$lineA]];
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));

    foreach ([
        postJson('/api/inventory-stocktakes', [...$payload, 'warehouse_id' => $this->warehouseB->id]),
        postJson('/api/inventory-stocktakes', [...$payload, 'items' => [$lineA, $lineB]]),
        putJson($path, ['warehouse_id' => $this->warehouseB->id, 'status' => 'completed']),
        putJson($path, ['items' => [$lineA, $lineB]]),
        postJson("{$path}/items", ['items' => [$lineA, $lineB]]),
        // Payload tidak lengkap: penolakan perusahaan harus mendahului validasi.
        postJson('/api/inventory-stocktakes', ['items' => [['product_id' => $this->productB->id]]]),
        postJson("{$path}/items", ['items' => [['product_id' => $this->productB->id]]]),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(InventoryStocktake::query()->count())->toBe($count)
        ->and(inventoryStocktakeScopeSnapshot($this->stocktakeA))->toBe($before)
        ->and(StockAdjustment::query()->count())->toBe(0);
});

test('id perusahaan lain yang berbentuk tidak wajar ditolak, id yang tidak ada dijawab validasi', function () {
    $count = InventoryStocktake::query()->count();
    $before = inventoryStocktakeScopeSnapshot($this->stocktakeA);
    $path = "/api/inventory-stocktakes/{$this->stocktakeA->ulid}";
    $payload = ['warehouse_id' => $this->warehouseA->id, 'stocktake_date' => '2026-02-28', 'status' => 'completed'];
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));

    $withWarehouse = fn (mixed $id): array => [
        postJson('/api/inventory-stocktakes', [...$payload, 'warehouse_id' => $id]),
        putJson($path, ['warehouse_id' => $id, 'status' => 'completed']),
    ];
    $withProduct = function (mixed $id) use ($path, $payload): array {
        $items = [inventoryStocktakeScopeLine($id, $this->unit)];

        return [
            postJson('/api/inventory-stocktakes', [...$payload, 'items' => $items]),
            putJson($path, ['items' => $items]),
            postJson("{$path}/items", ['items' => $items]),
        ];
    };

    // MariaDB membaca "05" dan "5.0" sebagai 5, jadi bentuk ini tidak boleh melewati pemeriksaan perusahaan.
    foreach (['0%d', '%d.0'] as $format) {
        foreach ([
            ...$withWarehouse(sprintf($format, $this->warehouseB->id)),
            ...$withProduct(sprintf($format, $this->productB->id)),
        ] as $response) {
            $response->assertForbidden();
        }
    }

    foreach ($withWarehouse(999999) as $response) {
        $response->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id']);
    }

    foreach ($withProduct(999999) as $response) {
        $response->assertUnprocessable()->assertJsonValidationErrors(['items.0.product_id']);
    }

    expect(InventoryStocktake::query()->count())->toBe($count)
        ->and(inventoryStocktakeScopeSnapshot($this->stocktakeA))->toBe($before)
        ->and(StockAdjustment::query()->count())->toBe(0);
});

test('produk baris diperiksa dengan jumlah query tetap', function () {
    $path = "/api/inventory-stocktakes/{$this->stocktakeA->ulid}/items";
    $productIds = Product::factory()->count(12)->create(['company_id' => $this->companyA->id, 'branch_id' => null])->pluck('id');
    $refusedQueries = function (int $rows) use ($path, $productIds): int {
        $items = $productIds->take($rows)->push($this->productB->id)
            ->map(fn (int $productId): array => inventoryStocktakeScopeLine($productId, $this->unit))->all();
        DB::flushQueryLog();
        postJson($path, ['items' => $items])->assertForbidden();

        return count(DB::getQueryLog());
    };
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyA));
    DB::enableQueryLog();
    $refusedQueries(1);

    expect($refusedQueries(12))->toBe($refusedQueries(2));
});

test('stocktake perusahaan kedua membuat draft penyesuaian milik perusahaan itu', function () {
    Sanctum::actingAs(inventoryStocktakeScopeUser($this->companyB));

    postJson('/api/inventory-stocktakes', [
        'warehouse_id' => $this->warehouseB->id,
        'stocktake_date' => '2026-02-28',
        'status' => 'completed',
        'items' => [inventoryStocktakeScopeLine($this->productB->id, $this->unit)],
    ])->assertCreated();
    putJson("/api/inventory-stocktakes/{$this->stocktakeB->ulid}", ['status' => 'completed'])->assertOk();

    expect(StockAdjustment::query()->pluck('company_id')->all())->toBe([$this->companyB->id, $this->companyB->id])
        ->and(StockAdjustment::query()->pluck('warehouse_id')->unique()->all())->toBe([$this->warehouseB->id]);
});
