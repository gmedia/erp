<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Product;
use App\Models\PurchaseRequest;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Database\Seeders\WarehouseReorderPointSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 */
const WRP_PERMISSIONS = [
    'warehouse_reorder_point',
    'warehouse_reorder_point.create',
    'warehouse_reorder_point.edit',
    'warehouse_reorder_point.delete',
];

/**
 * @param  list<string>  $extra
 */
function wrpUser(?Branch $branch, array $extra = [], bool $withPurchaseRequest = true): User
{
    $base = WRP_PERMISSIONS;

    if ($withPurchaseRequest) {
        $base[] = 'purchase_request.create';
    }

    return CreatesBranchScopedUser::make($branch?->id, $base, $extra);
}

function wrpBranchWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function wrpProduct(): Product
{
    return Product::factory()->create(['unit_id' => Unit::factory()->create()->id, 'status' => 'active']);
}

function wrpPoint(Branch $branch, Warehouse $warehouse, Product $product, array $overrides = []): WarehouseReorderPoint
{
    return WarehouseReorderPoint::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => '10.0000',
        'max_qty' => '50.0000',
        'reorder_qty' => '20.0000',
        'lead_time_days' => 5,
        'is_active' => true,
    ], $overrides));
}

function wrpMovement(Warehouse $warehouse, Product $product, string $balance, ?Carbon $movedAt = null): StockMovement
{
    return StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $balance,
        'quantity_out' => 0,
        'balance_after' => $balance,
        'moved_at' => $movedAt ?? Carbon::now()->subDay(),
    ]);
}

function wrpHold(Branch $branch, Warehouse $warehouse, Product $product, string $reserved, string $fulfilled = '0.00', string $released = '0.00', string $status = StockReservation::STATUS_ACTIVE, ?Carbon $expiresAt = null): StockReservation
{
    return StockReservation::factory()->create([
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'reserved_qty' => $reserved,
        'fulfilled_qty' => $fulfilled,
        'released_qty' => $released,
        'status' => $status,
        'expires_at' => $expiresAt,
    ]);
}

function wrpMigration(string $file): object
{
    static $cache = [];
    $path = database_path("migrations/{$file}");

    return $cache[$path] ??= app('files')->getRequire($path);
}

// ---------------------------------------------------------------------------
// CRUD & routing via ULID
// ---------------------------------------------------------------------------

it('membuat titik pemesanan ulang dengan ulid kanonik dan cabang diselaraskan dari gudang', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    Sanctum::actingAs(wrpUser($branch));

    $response = $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => 12,
        'max_qty' => 60,
        'reorder_qty' => 25,
        'lead_time_days' => 6,
        'notes' => 'Titik awal gudang utama.',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.warehouse_id', $warehouse->id)
        ->assertJsonPath('data.is_active', true)
        ->assertJsonStructure(['data' => ['id', 'ulid', 'company_id', 'branch_id', 'warehouse_id', 'product_id']]);

    $ulid = $response->json('data.ulid');

    expect($ulid)->toHaveLength(26)
        ->and($ulid)->toBe(strtolower($ulid))
        ->and(WarehouseReorderPoint::query()->where('ulid', $ulid)->exists())->toBeTrue();
});

it('detail, ubah, dan hapus memakai ulid sebagai route key', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $point = wrpPoint($branch, $warehouse, wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson("/api/warehouse-reorder-points/{$point->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $point->ulid)
        ->assertJsonPath('data.id', $point->id);

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'warehouse_id' => $warehouse->id,
        'product_id' => $point->product_id,
        'min_qty' => 15,
        'max_qty' => 70,
        'reorder_qty' => 30,
        'lead_time_days' => 9,
    ])->assertOk()->assertJsonPath('data.min_qty', '15.0000');

    $this->deleteJson("/api/warehouse-reorder-points/{$point->ulid}")->assertNoContent();

    expect(WarehouseReorderPoint::query()->whereKey($point->id)->exists())->toBeFalse();
});

it('rute dengan id numerik ditolak 404 (kunci URL publik ulid)', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson("/api/warehouse-reorder-points/{$point->id}")->assertNotFound();
});

it('daftar memakai pencarian, filter, dan menyertakan id serta ulid', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    $point = wrpPoint($branch, $warehouse, $product);
    wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct(), ['is_active' => false]);
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points?' . http_build_query(['warehouse_id' => $warehouse->id]))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $point->ulid);

    $this->getJson('/api/warehouse-reorder-points?' . http_build_query(['is_active' => 0]))
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/warehouse-reorder-points?' . http_build_query(['search' => $product->name]))
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $point->ulid);
});

// ---------------------------------------------------------------------------
// Isolasi cabang: 404 seragam
// ---------------------------------------------------------------------------

it('show, update, destroy, dan generate menolak ulid cabang lain dengan 404 seragam', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $otherPoint = wrpPoint($other, wrpBranchWarehouse($other), wrpProduct());
    Sanctum::actingAs(wrpUser($own));

    $this->getJson("/api/warehouse-reorder-points/{$otherPoint->ulid}")->assertNotFound();

    $this->putJson("/api/warehouse-reorder-points/{$otherPoint->ulid}", [
        'warehouse_id' => $otherPoint->warehouse_id,
        'product_id' => $otherPoint->product_id,
        'min_qty' => 1,
        'reorder_qty' => 1,
    ])->assertNotFound();

    $this->deleteJson("/api/warehouse-reorder-points/{$otherPoint->ulid}")->assertNotFound();

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $otherPoint->ulid]],
    ])->assertNotFound();

    expect(WarehouseReorderPoint::query()->whereKey($otherPoint->id)->exists())->toBeTrue();
});

it('store menolak gudang cabang lain dengan 404 dan gudang tanpa cabang dengan 422', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $foreignWarehouse = wrpBranchWarehouse($other);
    Sanctum::actingAs(wrpUser($own));

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $foreignWarehouse->id,
        'product_id' => wrpProduct()->id,
        'min_qty' => 1,
        'reorder_qty' => 5,
    ])->assertNotFound();

    $orphan = Warehouse::factory()->create(['branch_id' => null]);

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $orphan->id,
        'product_id' => wrpProduct()->id,
        'min_qty' => 1,
        'reorder_qty' => 5,
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.warehouse_branch_missing');
});

// ---------------------------------------------------------------------------
// Validasi
// ---------------------------------------------------------------------------

it('menolak max_qty lebih kecil dari min_qty, reorder_qty nol, dan pasangan gudang-produk duplikat', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpPoint($branch, $warehouse, $product);
    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $warehouse->id,
        'product_id' => wrpProduct()->id,
        'min_qty' => 20,
        'max_qty' => 10,
        'reorder_qty' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['max_qty']);

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $warehouse->id,
        'product_id' => wrpProduct()->id,
        'min_qty' => 1,
        'reorder_qty' => 0,
    ])->assertUnprocessable()->assertJsonValidationErrors(['reorder_qty']);

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => 1,
        'reorder_qty' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['product_id']);
});

it('update mengabaikan baris dirinya sendiri saat memeriksa duplikat pasangan', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    $point = wrpPoint($branch, $warehouse, $product);
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => 3,
        'reorder_qty' => 9,
    ])->assertOk();
});

// ---------------------------------------------------------------------------
// ATP low-stock alert
// ---------------------------------------------------------------------------

it('ATP memakai balance_after movement terakhir dikurangi reservasi aktif, bukan jumlah mentah', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '100.0000', Carbon::now()->subDays(3));
    wrpMovement($warehouse, $product, '18.0000', Carbon::now()->subDay());
    // ATP = 18 (saldo terakhir) - 5 (ditahan) = 13, di bawah atau sama dengan min 20 -> low-stock.
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '20.0000']);
    wrpHold($branch, $warehouse, $product, '5.0000');
    Sanctum::actingAs(wrpUser($branch));

    $row = collect($this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))->first();

    expect($row)->not->toBeNull()
        ->and($row['on_hand_qty'])->toBe('18.0000')
        ->and($row['reserved_qty'])->toBe('5.0000')
        ->and($row['available_to_promise'])->toBe('13.0000');
});

it('reservasi released, fulfilled, expired, dan kedaluwarsa tidak dihitung sebagai penahan ATP', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '12.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '5.0000']);

    wrpHold($branch, $warehouse, $product, '4.0000', status: StockReservation::STATUS_RELEASED, released: '4.0000');
    wrpHold($branch, $warehouse, $product, '4.0000', status: StockReservation::STATUS_FULFILLED, fulfilled: '4.0000');
    wrpHold($branch, $warehouse, $product, '4.0000', status: StockReservation::STATUS_EXPIRED);
    wrpHold($branch, $warehouse, $product, '4.0000', expiresAt: Carbon::now()->subMinute());
    Sanctum::actingAs(wrpUser($branch));

    $row = collect($this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))->first();

    // Tidak ada yang ditahan, ATP = saldo 12, di atas min 5 sehingga bukan low-stock.
    expect($row)->toBeNull();
});

it('reorder point nonaktif tidak muncul di peringatan low-stock', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    wrpPoint($branch, $warehouse, wrpProduct(), ['is_active' => false]);
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points/low-stock')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('menghitung shortfall dan saran qty untuk max_qty terisi dan null', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);

    $withMax = wrpProduct();
    wrpMovement($warehouse, $withMax, '4.0000');
    wrpPoint($branch, $warehouse, $withMax, ['min_qty' => '10.0000', 'max_qty' => '50.0000', 'reorder_qty' => '20.0000']);

    $withoutMax = wrpProduct();
    wrpMovement($warehouse, $withoutMax, '2.0000');
    wrpPoint($branch, $warehouse, $withoutMax, ['min_qty' => '10.0000', 'max_qty' => null, 'reorder_qty' => '20.0000']);

    Sanctum::actingAs(wrpUser($branch));

    $rows = collect($this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))
        ->keyBy('product_id');

    // max 50 - ATP 4 = 46 > reorder 20 -> saran 46.
    expect($rows[$withMax->id]['shortfall_qty'])->toBe('6.0000')
        ->and($rows[$withMax->id]['suggested_reorder_qty'])->toBe('46.0000');

    // max null -> saran = reorder_qty.
    expect($rows[$withoutMax->id]['shortfall_qty'])->toBe('8.0000')
        ->and($rows[$withoutMax->id]['suggested_reorder_qty'])->toBe('20.0000');
});

it('daftar low-stock dibaca dalam jumlah query yang konstan (tanpa N+1)', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    Sanctum::actingAs(wrpUser($branch));

    $seed = function (int $count) use ($branch, $warehouse): void {
        for ($i = 0; $i < $count; $i++) {
            $product = wrpProduct();
            wrpMovement($warehouse, $product, '1.0000');
            wrpPoint($branch, $warehouse, $product, ['min_qty' => '10.0000']);
        }
    };

    $countQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    $seed(2);
    // Pemanasan: memuat sesi, izin, dan cache pengguna agar hitungan berikutnya hanya mencerminkan data.
    $countQueries();
    $small = $countQueries();

    $seed(6);
    $large = $countQueries();

    expect($large)->toBe($small);
});

// ---------------------------------------------------------------------------
// 1-klik draft PurchaseRequest
// ---------------------------------------------------------------------------

it('generate membuat PurchaseRequest draf dengan nomor PR, item, dan required_date dari lead time terbesar', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);

    $productA = wrpProduct();
    $productB = wrpProduct();
    $pointA = wrpPoint($branch, $warehouse, $productA, ['lead_time_days' => 4, 'preferred_supplier_id' => $supplier->id]);
    $pointB = wrpPoint($branch, $warehouse, $productB, ['lead_time_days' => 10]);

    Sanctum::actingAs(wrpUser($branch));

    $response = $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [
            ['reorder_point_ulid' => $pointA->ulid],
            ['reorder_point_ulid' => $pointB->ulid, 'quantity' => 7],
        ],
        'priority' => 'high',
        'notes' => 'Pengisian ulang stok rutin.',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', PurchaseRequest::STATUS_DRAFT)
        ->assertJsonPath('data.branch.id', $branch->id)
        ->assertJsonPath('data.priority', 'high')
        ->assertJsonCount(2, 'data.items');

    $purchaseRequest = PurchaseRequest::query()->findOrFail($response->json('data.id'));

    expect($purchaseRequest->pr_number)->toMatch('/^PR-\d{4}-\d{6}$/')
        ->and($purchaseRequest->required_date->toDateString())->toBe(Carbon::today()->addDays(10)->toDateString())
        ->and($purchaseRequest->request_date->toDateString())->toBe(Carbon::today()->toDateString());

    $items = $purchaseRequest->items()->get()->keyBy('product_id');

    expect((float) $items[$productB->id]->quantity)->toBe(7.0)
        ->and((float) $items[$productA->id]->quantity)->toBeGreaterThan(0.0)
        ->and($items[$productA->id]->notes)->toContain($warehouse->name)
        ->and($items[$productA->id]->notes)->toContain($supplier->name);
});

it('generate menolak titik lintas cabang dengan 422 wms.reorder_mixed_branches', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $pointA = wrpPoint($branchA, wrpBranchWarehouse($branchA), wrpProduct());
    $pointB = wrpPoint($branchB, wrpBranchWarehouse($branchB), wrpProduct());

    // Pengguna `view_all_branches` boleh melihat kedua cabang, sehingga pemeriksaan lintas cabang tercapai.
    Sanctum::actingAs(wrpUser($branchA, ['view_all_branches']));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [
            ['reorder_point_ulid' => $pointA->ulid],
            ['reorder_point_ulid' => $pointB->ulid],
        ],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.reorder_mixed_branches');

    expect(PurchaseRequest::query()->count())->toBe(0);
});

it('generate menolak titik nonaktif dengan 422 wms.reorder_point_inactive', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct(), ['is_active' => false]);
    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $point->ulid]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.reorder_point_inactive');
});

it('generate ditolak 403 bila pengguna tidak punya purchase_request.create', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch, [], false));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $point->ulid]],
    ])->assertForbidden();
});

// ---------------------------------------------------------------------------
// Seeder & migrasi
// ---------------------------------------------------------------------------

it('seeder titik pemesanan ulang idempoten dan memakai company FK-safe', function () {
    if (! Company::query()->exists()) {
        Company::factory()->create();
    }

    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    wrpProduct();
    wrpProduct();

    $this->seed(WarehouseReorderPointSeeder::class);
    $first = WarehouseReorderPoint::query()->count();

    $this->seed(WarehouseReorderPointSeeder::class);
    $second = WarehouseReorderPoint::query()->count();

    $companyId = Company::query()->orderBy('id')->value('id');

    expect($first)->toBeGreaterThan(0)
        ->and($second)->toBe($first)
        ->and(WarehouseReorderPoint::query()->where('warehouse_id', $warehouse->id)->exists())->toBeTrue()
        ->and(WarehouseReorderPoint::query()->where('company_id', '!=', $companyId)->exists())->toBeFalse();
});

it('down() migrasi reorder point menghapus tabel lalu up() memulihkannya', function () {
    $migration = wrpMigration('2026_12_20_000025_create_warehouse_reorder_points_table.php');

    try {
        $migration->down();

        expect(Schema::hasTable('warehouse_reorder_points'))->toBeFalse();
    } finally {
        if (! Schema::hasTable('warehouse_reorder_points')) {
            $migration->up();
        }
    }

    expect(Schema::hasTable('warehouse_reorder_points'))->toBeTrue()
        ->and(Schema::hasColumns('warehouse_reorder_points', ['ulid', 'min_qty', 'max_qty', 'reorder_qty', 'lead_time_days', 'is_active']))
        ->toBeTrue();
});

it('izin warehouse_reorder_point terdaftar tanpa migrasi permission baru', function () {
    expect(Permission::query()->where('name', 'warehouse_reorder_point.create')->exists())->toBeTrue();
});

// ---------------------------------------------------------------------------
// Blocker review PR #1001 (#1000)
// ---------------------------------------------------------------------------

it('dua titik produk sama di dua gudang cabang sama menjadi satu item PR dengan kuantitas dijumlahkan', function () {
    $branch = Branch::factory()->create();
    $product = wrpProduct();
    $warehouseA = wrpBranchWarehouse($branch);
    $warehouseB = wrpBranchWarehouse($branch);
    $pointA = wrpPoint($branch, $warehouseA, $product, ['reorder_qty' => '4.0000']);
    $pointB = wrpPoint($branch, $warehouseB, $product, ['reorder_qty' => '6.0000']);
    Sanctum::actingAs(wrpUser($branch));

    $response = $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [
            ['reorder_point_ulid' => $pointA->ulid, 'quantity' => 100],
            ['reorder_point_ulid' => $pointB->ulid, 'quantity' => 101],
        ],
    ]);

    $response->assertCreated()->assertJsonCount(1, 'data.items');

    $purchaseRequest = PurchaseRequest::query()->findOrFail($response->json('data.id'));
    $item = $purchaseRequest->items()->sole();

    expect($item->product_id)->toBe($product->id)
        ->and((float) $item->quantity)->toBe(201.0)
        ->and($item->notes)->toContain($warehouseA->name)
        ->and($item->notes)->toContain($warehouseB->name);
});

it('nomor PR baru melewati PR-YYYY-* tertinggi yang sudah ada (tidak 409)', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    $year = Carbon::today()->format('Y');

    PurchaseRequest::factory()->create([
        'branch_id' => $branch->id,
        'pr_number' => "PR-{$year}-000001",
    ]);

    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $point->ulid]],
    ])->assertCreated()->assertJsonPath('data.pr_number', "PR-{$year}-000002");
});

it('PUT dengan lead_time_days null ditolak 422 dan tidak menyentuh kolom NOT NULL', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    $point = wrpPoint($branch, $warehouse, $product);
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'lead_time_days' => null,
    ])->assertUnprocessable()->assertJsonValidationErrors(['lead_time_days']);

    expect($point->fresh()->lead_time_days)->toBe(5);
});

it('PUT yang menaikkan min_qty di atas max_qty tersimpan tanpa mengirim max_qty ditolak 422', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct(), ['min_qty' => '10.0000', 'max_qty' => '50.0000']);
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'min_qty' => 60,
    ])->assertUnprocessable()->assertJsonValidationErrors(['max_qty']);

    expect($point->fresh()->min_qty)->toBe('10.0000');
});

it('PUT ke ulid cabang lain dengan payload kosong mengembalikan 404, bukan 422', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $otherPoint = wrpPoint($other, wrpBranchWarehouse($other), wrpProduct());
    Sanctum::actingAs(wrpUser($own));

    $this->putJson("/api/warehouse-reorder-points/{$otherPoint->ulid}", [])->assertNotFound();
});

it('POST (gudang cabang lain, produk sudah ada) mengembalikan 404 seragam, bukan 422 duplicate', function () {
    $own = Branch::factory()->create();
    $other = Branch::factory()->create();
    $foreignWarehouse = wrpBranchWarehouse($other);
    $product = wrpProduct();
    wrpPoint($other, $foreignWarehouse, $product);
    Sanctum::actingAs(wrpUser($own));

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $foreignWarehouse->id,
        'product_id' => $product->id,
        'min_qty' => 1,
        'reorder_qty' => 5,
    ])->assertNotFound();
});

it('reorder_point_ulid yang berbeda hanya huruf besar-kecil ditolak 422 (distinct ignore_case)', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [
            ['reorder_point_ulid' => $point->ulid],
            ['reorder_point_ulid' => strtoupper($point->ulid)],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors(['items.1.reorder_point_ulid']);
});

it('search dan sort berparameter array tidak menghasilkan 500', function () {
    $branch = Branch::factory()->create();
    wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points?search[]=x&sort[]=id&direction[]=asc')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('generate PR: reorder_qty 0.0010 tersimpan minimum 0.01, bukan 0.00', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct(), ['reorder_qty' => '0.0010']);
    Sanctum::actingAs(wrpUser($branch));

    $response = $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $point->ulid]],
    ])->assertCreated();

    $item = PurchaseRequest::query()->findOrFail($response->json('data.id'))->items()->firstOrFail();

    expect((float) $item->quantity)->toBeGreaterThanOrEqual(0.01);
});

it('generate PR: quantity berbentuk notasi ilmiah ditolak 422 sebelum bcmath', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points/generate-purchase-request', [
        'items' => [['reorder_point_ulid' => $point->ulid, 'quantity' => '1e3']],
    ])->assertUnprocessable()->assertJsonValidationErrors(['items.0.quantity']);
});

it('low-stock dengan search berparameter array mengembalikan 200, bukan 500', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '1.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '10.0000']);
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points/low-stock?search[]=x')
        ->assertOk()
        ->assertJsonCount(1, 'data');
});

it('POST dengan min_qty/max_qty tidak valid (abc, array, notasi ilmiah) mengembalikan 422, bukan 500', function (mixed $value) {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    Sanctum::actingAs(wrpUser($branch));

    $this->postJson('/api/warehouse-reorder-points', [
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'min_qty' => $value,
        'max_qty' => $value,
        'reorder_qty' => 5,
    ])->assertUnprocessable()->assertJsonValidationErrors(['min_qty']);
})->with([
    'teks' => ['abc'],
    'array' => [[[10]]],
    'notasi ilmiah' => ['1e3'],
]);

it('PUT dengan min_qty/max_qty tidak valid (abc, array, notasi ilmiah) mengembalikan 422, bukan 500', function (mixed $value) {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'min_qty' => $value,
        'max_qty' => $value,
    ])->assertUnprocessable()->assertJsonValidationErrors(['min_qty']);
})->with([
    'teks' => ['abc'],
    'array' => [[[10]]],
    'notasi ilmiah' => ['1e3'],
]);

it('PUT parsial warehouse_id tanpa product_id yang bentrok dengan titik lain mengembalikan 422, bukan 500', function () {
    $branch = Branch::factory()->create();
    $warehouseA = wrpBranchWarehouse($branch);
    $warehouseB = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpPoint($branch, $warehouseB, $product);
    $point = wrpPoint($branch, $warehouseA, $product);
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'warehouse_id' => $warehouseB->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['product_id']);
});

it('warehouse_id berbentuk array ditolak 422 (bukan 404)', function () {
    $branch = Branch::factory()->create();
    $point = wrpPoint($branch, wrpBranchWarehouse($branch), wrpProduct());
    Sanctum::actingAs(wrpUser($branch));

    $this->putJson("/api/warehouse-reorder-points/{$point->ulid}", [
        'warehouse_id' => [1],
    ])->assertUnprocessable()->assertJsonValidationErrors(['warehouse_id']);
});

it('ATP negatif (reservasi melebihi saldo) dihitung apa adanya dan tetap low-stock', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '3.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '2.0000']);
    wrpHold($branch, $warehouse, $product, '5.0000');
    Sanctum::actingAs(wrpUser($branch));

    $row = collect($this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))->first();

    // max_qty default 50, ATP efektif 0 -> headroom 50 > reorder 20 -> saran 50.
    expect($row['available_to_promise'])->toBe('-2.0000')
        ->and($row['shortfall_qty'])->toBe('4.0000')
        ->and($row['suggested_reorder_qty'])->toBe('50.0000');
});

it('ATP tepat sama dengan min_qty dianggap low-stock (batas inklusif)', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '10.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '10.0000']);
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points/low-stock')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.available_to_promise', '10.0000');
});

it('reservasi partially_fulfilled tetap menahan ATP dengan sisa bersih', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '10.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '1.0000']);
    wrpHold($branch, $warehouse, $product, '6.0000', fulfilled: '2.0000', status: StockReservation::STATUS_PARTIALLY_FULFILLED);
    Sanctum::actingAs(wrpUser($branch));

    $row = collect($this->getJson('/api/warehouse-reorder-points/low-stock')->assertOk()->json('data'))->first();

    // Sisa tahan = 6 - 2 = 4, ATP = 10 - 4 = 6 (di atas min 1 -> bukan low-stock).
    expect($row)->toBeNull();
});

it('movement dengan moved_at sama memakai id terbesar sebagai saldo terakhir', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    $at = Carbon::now()->subDay()->startOfSecond();
    wrpMovement($warehouse, $product, '40.0000', $at);
    wrpMovement($warehouse, $product, '7.0000', $at);
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '20.0000']);
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points/low-stock')
        ->assertOk()
        ->assertJsonPath('data.0.on_hand_qty', '7.0000');
});

it('daftar low-stock dengan reservasi aktif tetap konsisten dan menghitung jumlah data', function () {
    $branch = Branch::factory()->create();
    $warehouse = wrpBranchWarehouse($branch);
    $product = wrpProduct();
    wrpMovement($warehouse, $product, '5.0000');
    wrpPoint($branch, $warehouse, $product, ['min_qty' => '10.0000']);
    wrpHold($branch, $warehouse, $product, '1.0000');
    Sanctum::actingAs(wrpUser($branch));

    $this->getJson('/api/warehouse-reorder-points/low-stock')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.reserved_qty', '1.0000');
});
