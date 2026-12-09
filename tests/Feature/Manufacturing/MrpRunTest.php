<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseReorderPoint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('manufacturing');

const MRP_PERMISSIONS = ['mrp_run', 'mrp_run.create', 'mrp_run.generate'];

function mrpActor(?Branch $branch = null, array $permissions = MRP_PERMISSIONS): User
{
    $user = createTestUserWithPermissions($permissions);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $user->employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }

    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @return array{branch: Branch, warehouse: Warehouse}
 */
function mrpSite(): array
{
    $branch = Branch::factory()->create();

    return ['branch' => $branch, 'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id])];
}

function mrpStock(Product $product, Warehouse $warehouse, string $balance): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'adjustment_in',
        'quantity_in' => $balance,
        'quantity_out' => 0,
        'balance_after' => $balance,
        'moved_at' => now()->subDay(),
    ]);
}

function mrpSalesOrderItem(Product $product, Warehouse $warehouse, string $quantity, array $order = [], string $delivered = '0'): SalesOrderItem
{
    $salesOrder = SalesOrder::factory()->create([
        'branch_id' => $warehouse->branch_id,
        'status' => SalesOrder::STATUS_CONFIRMED,
        ...$order,
    ]);

    return SalesOrderItem::factory()->create([
        'sales_order_id' => $salesOrder->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'quantity' => $quantity,
        'delivered_quantity' => $delivered,
    ]);
}

function mrpReservation(SalesOrderItem $item, string $reserved, array $extra = []): StockReservation
{
    return StockReservation::factory()->create([
        'branch_id' => $item->salesOrder->branch_id,
        'warehouse_id' => $item->warehouse_id,
        'product_id' => $item->product_id,
        'sales_order_id' => $item->sales_order_id,
        'sales_order_item_id' => $item->id,
        'reserved_qty' => $reserved,
        ...$extra,
    ]);
}

/**
 * @return array<string, mixed>
 */
function mrpRunLine(MrpRun $run, Product $product, Warehouse $warehouse): array
{
    $response = getJson("/api/mrp-runs/{$run->ulid}")->assertOk()->json('data.lines');

    return collect($response)->first(fn (array $line): bool => $line['product_id'] === $product->id && $line['warehouse_id'] === $warehouse->id)
        ?? [];
}

function mrpExecute(array $site, array $extra = []): MrpRun
{
    $id = postJson('/api/mrp-runs', [
        'horizon_date' => now()->addMonth()->toDateString(),
        'warehouse_id' => $site['warehouse']->id,
        ...$extra,
    ])->assertCreated()->json('data.id');

    return MrpRun::query()->findOrFail($id);
}

function mrpBom(Product $finished, array $components): BomVersion
{
    $header = BomHeader::factory()->create(['finished_product_id' => $finished->id]);
    $version = BomVersion::factory()->create(['bom_header_id' => $header->id, 'version_number' => 1, 'status' => 'active', 'standard_batch_size' => '1']);

    foreach ($components as [$material, $quantity, $waste]) {
        BillOfMaterial::factory()->create([
            'bom_version_id' => $version->id,
            'finished_product_id' => $finished->id,
            'raw_material_id' => $material->id,
            'quantity' => $quantity,
            'waste_percentage' => $waste,
            'unit_id' => $material->unit_id,
        ]);
    }

    return $version;
}

test('kekurangan = permintaan SO - (on hand - reservasi + PO masuk + MO masuk - min)', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpStock($product, $site['warehouse'], '100');
    WarehouseReorderPoint::factory()->create(['warehouse_id' => $site['warehouse']->id, 'product_id' => $product->id, 'branch_id' => $site['branch']->id, 'min_qty' => '10', 'is_active' => true]);
    mrpSalesOrderItem($product, $site['warehouse'], '150');

    $po = PurchaseOrder::factory()->create(['warehouse_id' => $site['warehouse']->id, 'status' => 'confirmed', 'expected_delivery_date' => null]);
    PurchaseOrderItem::factory()->create(['purchase_order_id' => $po->id, 'product_id' => $product->id, 'quantity' => '20', 'quantity_received' => '5']);

    $line = mrpRunLine(mrpExecute($site), $product, $site['warehouse']);

    expect($line['so_gross_demand_qty'])->toBe('150.0000')
        ->and($line['on_hand_qty'])->toBe('100.0000')
        ->and($line['inbound_po_qty'])->toBe('15.0000')
        ->and($line['min_qty'])->toBe('10.0000')
        // 100 - 0 + 15 + 0 - 10 = 105 ; shortage = 150 - 105
        ->and($line['net_available_qty'])->toBe('105.0000')
        ->and($line['net_shortage_qty'])->toBe('45.0000')
        ->and($line['recommended_action'])->toBe('purchase_request');
});

test('reservasi aktif tidak dihitung ganda sebagai kebutuhan dan kekurangan', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpStock($product, $site['warehouse'], '10');
    $item = mrpSalesOrderItem($product, $site['warehouse'], '10');
    mrpReservation($item, '10');

    $run = mrpExecute($site);

    // Seluruh 10 sudah direservasi: kebutuhan tak terreservasi 0 (tidak dihitung ganda), sehingga tidak ada
    // baris kebutuhan dan tidak ada kekurangan. Bila dihitung ganda, kekurangan akan 10 + 10 - 10 = 10.
    expect(mrpRunLine($run, $product, $site['warehouse']))->toBe([])
        ->and($run->shortage_items_count)->toBe(0)
        ->and(MrpRunLine::query()->where('mrp_run_id', $run->id)->where('net_shortage_qty', '>', 0)->count())->toBe(0);
});

test('reservasi sebagian: hanya sisa tak terreservasi yang menjadi kebutuhan', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpStock($product, $site['warehouse'], '10');
    $item = mrpSalesOrderItem($product, $site['warehouse'], '25');
    mrpReservation($item, '10', ['fulfilled_qty' => '2', 'released_qty' => '1']);
    mrpReservation($item, '99', ['status' => StockReservation::STATUS_RELEASED]);

    $line = mrpRunLine(mrpExecute($site), $product, $site['warehouse']);

    // Reservasi aktif sisa = 10 - 2 - 1 = 7; kebutuhan = 25 - 7 = 18; saldo bersih = 10 - 7 = 3; kekurangan 15.
    expect($line['so_gross_demand_qty'])->toBe('18.0000')
        ->and($line['reserved_qty'])->toBe('7.0000')
        ->and($line['net_available_qty'])->toBe('3.0000')
        ->and($line['net_shortage_qty'])->toBe('15.0000');
});

test('hanya PO confirmed/partially_received yang dihitung sebagai pasokan masuk', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpSalesOrderItem($product, $site['warehouse'], '100');

    foreach ([['confirmed', '10'], ['partially_received', '20'], ['draft', '40'], ['pending_approval', '80'], ['fully_received', '160'], ['cancelled', '320']] as [$status, $quantity]) {
        $po = PurchaseOrder::factory()->create(['warehouse_id' => $site['warehouse']->id, 'status' => $status, 'expected_delivery_date' => null]);
        PurchaseOrderItem::factory()->create(['purchase_order_id' => $po->id, 'product_id' => $product->id, 'quantity' => $quantity, 'quantity_received' => '0']);
    }

    $late = PurchaseOrder::factory()->create(['warehouse_id' => $site['warehouse']->id, 'status' => 'confirmed', 'expected_delivery_date' => now()->addYear()->toDateString()]);
    PurchaseOrderItem::factory()->create(['purchase_order_id' => $late->id, 'product_id' => $product->id, 'quantity' => '500', 'quantity_received' => '0']);

    $line = mrpRunLine(mrpExecute($site), $product, $site['warehouse']);

    expect($line['inbound_po_qty'])->toBe('30.0000')
        ->and($line['net_shortage_qty'])->toBe('70.0000');
});

test('min_qty titik pemesanan ulang menjadi lantai persediaan pengaman', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpStock($product, $site['warehouse'], '50');
    WarehouseReorderPoint::factory()->create(['warehouse_id' => $site['warehouse']->id, 'product_id' => $product->id, 'branch_id' => $site['branch']->id, 'min_qty' => '30', 'is_active' => true]);
    mrpSalesOrderItem($product, $site['warehouse'], '40');

    $line = mrpRunLine(mrpExecute($site), $product, $site['warehouse']);

    // 50 - 30 = 20 tersedia; permintaan 40; kekurangan 20.
    expect($line['min_qty'])->toBe('30.0000')
        ->and($line['net_available_qty'])->toBe('20.0000')
        ->and($line['net_shortage_qty'])->toBe('20.0000');
});

test('SO di luar horizon dan berstatus tidak terbuka diabaikan', function () {
    $site = mrpSite();
    mrpActor();
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpSalesOrderItem($product, $site['warehouse'], '10', ['expected_delivery_date' => now()->addYear()->toDateString()]);
    mrpSalesOrderItem($product, $site['warehouse'], '20', ['status' => SalesOrder::STATUS_DRAFT]);
    mrpSalesOrderItem($product, $site['warehouse'], '40', ['status' => SalesOrder::STATUS_PARTIALLY_DELIVERED], '15');

    $line = mrpRunLine(mrpExecute($site), $product, $site['warehouse']);

    expect($line['so_gross_demand_qty'])->toBe('25.0000');
});

test('ledakan BOM rekursif memakai waste dan hanya dari kekurangan produk jadi', function () {
    $site = mrpSite();
    mrpActor();
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $sub = Product::factory()->create(['type' => 'finished_good']);
    $raw = Product::factory()->create(['type' => 'raw_material']);
    $subVersion = mrpBom($sub, [[$raw, '3', '0']]);
    $finishedVersion = mrpBom($finished, [[$sub, '2', '10']]);
    mrpSalesOrderItem($finished, $site['warehouse'], '10');
    mrpStock($sub, $site['warehouse'], '5');

    $run = mrpExecute($site);

    $finishedLine = mrpRunLine($run, $finished, $site['warehouse']);
    $subLine = mrpRunLine($run, $sub, $site['warehouse']);
    $rawLine = mrpRunLine($run, $raw, $site['warehouse']);

    // 10 x 2 x 1.10 = 22 sub; stok 5 -> kekurangan 17; bahan baku 17 x 3 = 51.
    expect($finishedLine['recommended_action'])->toBe('production_order')
        ->and($finishedLine['bom_version_id'])->toBe($finishedVersion->id)
        ->and($finishedLine['net_shortage_qty'])->toBe('10.0000')
        ->and($subLine['mo_gross_demand_qty'])->toBe('22.0000')
        ->and($subLine['net_shortage_qty'])->toBe('17.0000')
        ->and($subLine['bom_version_id'])->toBe($subVersion->id)
        ->and($rawLine['mo_gross_demand_qty'])->toBe('51.0000')
        ->and($rawLine['net_shortage_qty'])->toBe('51.0000')
        ->and($rawLine['recommended_action'])->toBe('purchase_request');
});

test('Perintah Produksi terbuka tidak dihitung ganda: output masuk mengurangi, komponen jadi kebutuhan', function () {
    $site = mrpSite();
    mrpActor();
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $raw = Product::factory()->create(['type' => 'raw_material']);
    mrpBom($finished, [[$raw, '2', '0']]);
    mrpSalesOrderItem($finished, $site['warehouse'], '10');

    $order = ProductionOrder::factory()->create([
        'product_id' => $finished->id,
        'branch_id' => $site['branch']->id,
        'source_warehouse_id' => $site['warehouse']->id,
        'target_warehouse_id' => $site['warehouse']->id,
        'quantity' => '10',
        'quantity_completed' => '0',
        'quantity_scrapped' => '0',
        'status' => 'released',
        'planned_start_date' => now()->toDateString(),
        'planned_end_date' => now()->addDays(5)->toDateString(),
    ]);
    $order->items()->create(['product_id' => $raw->id, 'unit_id' => $raw->unit_id, 'quantity_planned' => '20', 'quantity_used' => '5', 'unit_cost' => 0, 'cost' => 0, 'warehouse_id' => $site['warehouse']->id]);

    $run = mrpExecute($site);
    $finishedLine = mrpRunLine($run, $finished, $site['warehouse']);
    $rawLine = mrpRunLine($run, $raw, $site['warehouse']);

    // MO sudah menutup 10 unit; tidak ada MO baru, jadi tidak ada ledakan ulang dari kebutuhan SO.
    expect($finishedLine['inbound_mo_qty'])->toBe('10.0000')
        ->and($finishedLine['net_shortage_qty'])->toBe('0.0000')
        ->and($rawLine['mo_gross_demand_qty'])->toBe('15.0000')
        ->and($rawLine['net_shortage_qty'])->toBe('15.0000');
});

test('generate membuat PR dan MO draf saja dan idempoten saat dijalankan dua kali', function () {
    $site = mrpSite();
    mrpActor($site['branch']);
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $raw = Product::factory()->create(['type' => 'raw_material', 'cost' => '100.00']);
    $bought = Product::factory()->create(['type' => 'purchased_good', 'cost' => '50.00']);
    mrpBom($finished, [[$raw, '2', '10']]);
    mrpSalesOrderItem($finished, $site['warehouse'], '10');
    mrpSalesOrderItem($bought, $site['warehouse'], '4');

    $run = mrpExecute($site);

    postJson("/api/mrp-runs/{$run->ulid}/generate")->assertOk()
        ->assertJsonPath('data.status', 'recommendations_generated');
    postJson("/api/mrp-runs/{$run->ulid}/generate")->assertOk();

    $run->refresh();
    $purchaseRequests = PurchaseRequest::query()->get();
    $orders = ProductionOrder::query()->get();

    // PR: produk beli (4) + bahan baku hasil ledakan 10 x 2 x 1.10 = 22 dalam satu PR cabang.
    expect($run->generated_pr_count)->toBe(1)
        ->and($run->generated_mo_count)->toBe(1)
        ->and($purchaseRequests)->toHaveCount(1)
        ->and($purchaseRequests->first()->status)->toBe('draft')
        ->and($purchaseRequests->first()->items()->count())->toBe(2)
        ->and((string) $purchaseRequests->first()->items()->where('product_id', $raw->id)->value('quantity'))->toBe('22.00')
        ->and($orders)->toHaveCount(1)
        ->and($orders->first()->status)->toBe('draft')
        ->and($orders->first()->order_number)->toStartWith('PRD-')
        ->and((string) $orders->first()->quantity)->toBe('10.00')
        ->and($orders->first()->items()->count())->toBe(1)
        ->and(MrpRunLine::query()->where('mrp_run_id', $run->id)->whereNotNull('generated_purchase_request_id')->count())->toBe(2)
        ->and(MrpRunLine::query()->where('mrp_run_id', $run->id)->whereNotNull('generated_production_order_id')->count())->toBe(1);
});

test('generate dengan line_ids hanya memproses baris terpilih dan menolak baris run lain', function () {
    $site = mrpSite();
    mrpActor($site['branch']);
    $first = Product::factory()->create(['type' => 'purchased_good']);
    $second = Product::factory()->create(['type' => 'purchased_good']);
    mrpSalesOrderItem($first, $site['warehouse'], '3');
    mrpSalesOrderItem($second, $site['warehouse'], '5');

    $run = mrpExecute($site);
    $other = mrpExecute($site);
    $otherLine = MrpRunLine::query()->where('mrp_run_id', $other->id)->firstOrFail();
    $line = MrpRunLine::query()->where('mrp_run_id', $run->id)->where('product_id', $first->id)->firstOrFail();

    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => [$otherLine->id]])->assertUnprocessable()->assertJsonValidationErrors('line_ids');
    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => 'x'])->assertUnprocessable();
    expect(PurchaseRequest::query()->count())->toBe(0);

    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => [$line->id]])->assertOk();

    expect(PurchaseRequest::query()->count())->toBe(1)
        ->and($line->refresh()->generated_purchase_request_id)->not->toBeNull()
        ->and(MrpRunLine::query()->where('mrp_run_id', $run->id)->where('product_id', $second->id)->value('generated_purchase_request_id'))->toBeNull();
});

test('pengguna cabang lain mendapat 404 pada show dan generate, dan daftar hanya cabangnya', function () {
    $site = mrpSite();
    $actor = mrpActor($site['branch']);
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpSalesOrderItem($product, $site['warehouse'], '3');
    $run = mrpExecute($site);

    $otherBranch = Branch::factory()->create();
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $foreignRun = MrpRun::query()->create([
        'run_number' => 'MRP-X-1', 'branch_id' => $otherBranch->id, 'warehouse_id' => $otherWarehouse->id,
        'horizon_date' => now()->toDateString(), 'created_by' => $actor->id,
    ]);

    getJson("/api/mrp-runs/{$foreignRun->ulid}")->assertNotFound();
    postJson("/api/mrp-runs/{$foreignRun->ulid}/generate")->assertNotFound();
    postJson('/api/mrp-runs', ['horizon_date' => now()->toDateString(), 'warehouse_id' => $otherWarehouse->id])->assertForbidden();
    postJson('/api/mrp-runs', ['horizon_date' => now()->toDateString(), 'branch_id' => $otherBranch->id])->assertForbidden();
    getJson('/api/mrp-runs')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $run->ulid);
});

/**
 * Dua perusahaan: pengguna A (view_all_branches, tanpa view_all_companies) dan situs perusahaan B.
 *
 * @return array{a: array{branch: Branch, warehouse: Warehouse}, b: array{branch: Branch, warehouse: Warehouse, company: Company}, user: User}
 */
function mrpTwoCompanies(array $permissions = [...MRP_PERMISSIONS, 'view_all_branches']): array
{
    $a = mrpSite();
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $b = ['branch' => $branch, 'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]), 'company' => $company];

    return ['a' => $a, 'b' => $b, 'user' => mrpActor($a['branch'], $permissions)];
}

function mrpForeignRun(Branch $branch, ?Warehouse $warehouse, User $creator, bool $withBranch = true): MrpRun
{
    return MrpRun::query()->create([
        'run_number' => 'MRP-' . fake()->unique()->numerify('######'),
        'company_id' => $branch->company_id,
        'branch_id' => $withBranch ? $branch->id : null,
        'warehouse_id' => $warehouse?->id,
        'horizon_date' => now()->toDateString(),
        'created_by' => $creator->id,
    ]);
}

describe('Isolasi perusahaan (view_all_branches tanpa view_all_companies)', function () {
    test('index/show/generate/store perusahaan lain ditolak seragam, run tanpa cabang ikut terisolasi', function () {
        $world = mrpTwoCompanies();
        $own = mrpExecute($world['a']);
        $foreign = mrpForeignRun($world['b']['branch'], $world['b']['warehouse'], $world['user']);
        $foreignUnscoped = mrpForeignRun($world['b']['branch'], null, $world['user'], withBranch: false);
        $ownUnscoped = mrpForeignRun($world['a']['branch'], null, $world['user'], withBranch: false);

        $listed = collect(getJson('/api/mrp-runs')->assertOk()->json('data'))->pluck('ulid');
        expect($listed)->toContain($own->ulid)->toContain($ownUnscoped->ulid)
            ->not->toContain($foreign->ulid)->not->toContain($foreignUnscoped->ulid);

        // Cabang perusahaan lain pada filter ditolak 403 (bukan daftar kosong): tidak ada oracle lintas tenant (#1178).
        getJson('/api/mrp-runs?branch_id=' . $world['b']['branch']->id)->assertForbidden();

        foreach ([$foreign, $foreignUnscoped] as $run) {
            getJson("/api/mrp-runs/{$run->ulid}")->assertNotFound();
            postJson("/api/mrp-runs/{$run->ulid}/generate")->assertNotFound();
            // Anti-oracle: payload tidak valid tetap 404, bukan 422.
            postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => [999999]])->assertNotFound();
            postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => 'x'])->assertNotFound();
        }

        getJson("/api/mrp-runs/{$ownUnscoped->ulid}")->assertOk();

        $today = now()->toDateString();
        postJson('/api/mrp-runs', ['horizon_date' => $today, 'branch_id' => $world['b']['branch']->id])->assertForbidden();
        postJson('/api/mrp-runs', ['horizon_date' => $today, 'warehouse_id' => $world['b']['warehouse']->id])->assertForbidden();
        postJson('/api/mrp-runs', ['horizon_date' => $today, 'branch_id' => $world['b']['branch']->id, 'warehouse_id' => $world['a']['warehouse']->id])->assertForbidden();
        expect(MrpRun::query()->count())->toBe(4);
    });

    test('run tanpa gudang hanya menghitung gudang perusahaan aktif dan menyimpan company_id', function () {
        $world = mrpTwoCompanies();
        $product = Product::factory()->create(['type' => 'purchased_good']);
        mrpSalesOrderItem($product, $world['a']['warehouse'], '7');
        mrpSalesOrderItem($product, $world['b']['warehouse'], '900');

        $id = postJson('/api/mrp-runs', ['horizon_date' => now()->addMonth()->toDateString()])->assertCreated()
            ->assertJsonPath('data.company_id', $world['a']['branch']->company_id)->json('data.id');
        $lines = MrpRunLine::query()->where('mrp_run_id', $id)->get();

        expect($lines)->toHaveCount(1)
            ->and($lines->first()->warehouse_id)->toBe($world['a']['warehouse']->id)
            ->and((string) $lines->first()->net_shortage_qty)->toBe('7.0000');
    });

    test('pengguna terbatas cabang menolak gudang tanpa cabang (403) dan perusahaan B menghasilkan PR berperusahaan B', function () {
        $site = mrpSite();
        mrpActor($site['branch']);
        $unassigned = Warehouse::factory()->create(['branch_id' => null]);

        postJson('/api/mrp-runs', ['horizon_date' => now()->toDateString(), 'warehouse_id' => $unassigned->id])->assertForbidden();
        expect(MrpRun::query()->count())->toBe(0);

        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $foreign = ['branch' => $branch, 'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id])];
        mrpActor($branch);
        $product = Product::factory()->create(['type' => 'purchased_good', 'cost' => '0']);
        mrpSalesOrderItem($product, $foreign['warehouse'], '3');
        $run = mrpExecute($foreign);

        postJson("/api/mrp-runs/{$run->ulid}/generate")->assertOk();

        $request = PurchaseRequest::query()->firstOrFail();
        expect($run->refresh()->company_id)->toBe($company->id)
            ->and($request->company_id)->toBe($company->id)
            ->and((string) $request->items()->firstOrFail()->estimated_unit_price)->toBe('0.00');
    });
});

describe('Isolasi BOM dan ledakan multi-level', function () {
    test('BOM milik cabang/perusahaan lain diabaikan; BOM cabang sendiri diprioritaskan atas BOM umum', function () {
        $world = mrpTwoCompanies();
        $rawA = Product::factory()->create(['type' => 'raw_material']);
        $rawB = Product::factory()->create(['type' => 'raw_material']);
        $otherBranch = Branch::factory()->create(['company_id' => $world['a']['branch']->company_id]);

        $foreignCompanyOnly = Product::factory()->create(['type' => 'finished_good']);
        mrpBom($foreignCompanyOnly, [[$rawB, '1', '0']])->header->update(['company_id' => $world['b']['company']->id]);
        $otherBranchOnly = Product::factory()->create(['type' => 'finished_good']);
        mrpBom($otherBranchOnly, [[$rawB, '1', '0']])->header->update(['company_id' => $world['a']['branch']->company_id, 'branch_id' => $otherBranch->id]);
        $generic = Product::factory()->create(['type' => 'finished_good']);
        $genericVersion = mrpBom($generic, [[$rawA, '1', '0']]);
        $specific = mrpBom($generic, [[$rawA, '2', '0']]);
        $specific->header->update(['branch_id' => $world['a']['branch']->id, 'company_id' => $world['a']['branch']->company_id]);

        foreach ([$foreignCompanyOnly, $otherBranchOnly, $generic] as $product) {
            mrpSalesOrderItem($product, $world['a']['warehouse'], '10');
        }

        $run = mrpExecute($world['a']);

        // Tanpa BOM yang sah -> pembelian (bukan MO yang akan gagal 422 saat generate).
        expect(mrpRunLine($run, $foreignCompanyOnly, $world['a']['warehouse'])['recommended_action'])->toBe('purchase_request')
            ->and(mrpRunLine($run, $otherBranchOnly, $world['a']['warehouse'])['recommended_action'])->toBe('purchase_request')
            ->and(mrpRunLine($run, $rawB, $world['a']['warehouse']))->toBe([])
            ->and(mrpRunLine($run, $generic, $world['a']['warehouse'])['bom_version_id'])->toBe($specific->id)
            ->and($specific->id)->not->toBe($genericVersion->id)
            ->and(mrpRunLine($run, $rawA, $world['a']['warehouse'])['mo_gross_demand_qty'])->toBe('20.0000');

        postJson("/api/mrp-runs/{$run->ulid}/generate")->assertOk();
        expect(ProductionOrder::query()->where('product_id', $generic->id)->value('bom_version_id'))->toBe($specific->id);
    });

    test('BOM 2 tingkat: MO induk memakai sub-assembly (bukan bahan baku daun) dan tidak ada penggandaan setelah MRP ulang', function () {
        $site = mrpSite();
        mrpActor($site['branch']);
        $finished = Product::factory()->create(['type' => 'finished_good']);
        $sub = Product::factory()->create(['type' => 'finished_good']);
        $raw = Product::factory()->create(['type' => 'raw_material', 'cost' => '10.00']);
        mrpBom($sub, [[$raw, '3', '0']]);
        mrpBom($finished, [[$sub, '2', '10']]);
        mrpSalesOrderItem($finished, $site['warehouse'], '10');
        mrpStock($sub, $site['warehouse'], '5');

        $run = mrpExecute($site);
        postJson("/api/mrp-runs/{$run->ulid}/generate")->assertOk();

        $finishedOrder = ProductionOrder::query()->where('product_id', $finished->id)->firstOrFail();
        $subOrder = ProductionOrder::query()->where('product_id', $sub->id)->firstOrFail();

        // 10 x 2 x 1.10 = 22 sub (induk); sub kurang 17 -> 51 bahan baku (hanya pada MO sub).
        expect($finishedOrder->items->pluck('product_id')->all())->toBe([$sub->id])
            ->and((string) $finishedOrder->items->first()->quantity_planned)->toBe('22.0000')
            ->and($subOrder->items->pluck('product_id')->all())->toBe([$raw->id])
            ->and((string) $subOrder->items->first()->quantity_planned)->toBe('51.0000')
            ->and(ProductionOrder::query()->count())->toBe(2)
            ->and((string) $finishedOrder->items->where('product_id', $raw->id)->sum('quantity_planned'))->toBe('0');

        $second = mrpExecute($site);
        $rawLine = mrpRunLine($second, $raw, $site['warehouse']);
        $subLine = mrpRunLine($second, $sub, $site['warehouse']);

        // Total bahan baku tetap 51 (bukan 66 + 51 = 117), dan sub tertutup oleh MO yang sudah ada.
        expect($rawLine['mo_gross_demand_qty'])->toBe('51.0000')
            ->and($subLine['mo_gross_demand_qty'])->toBe('22.0000')
            ->and($subLine['net_shortage_qty'])->toBe('0.0000')
            ->and(mrpRunLine($second, $finished, $site['warehouse'])['net_shortage_qty'])->toBe('0.0000')
            ->and(DB::table('production_order_items')->where('product_id', $raw->id)->sum('quantity_planned'))->toEqual(51);
    });
});

test('Perintah Produksi terbuka di luar horizon_date tidak dihitung sebagai pasokan maupun kebutuhan', function () {
    $site = mrpSite();
    mrpActor();
    $finished = Product::factory()->create(['type' => 'finished_good']);
    $raw = Product::factory()->create(['type' => 'raw_material']);
    mrpBom($finished, [[$raw, '2', '0']]);
    mrpSalesOrderItem($finished, $site['warehouse'], '10');
    $late = now()->addYear()->toDateString();

    $order = ProductionOrder::factory()->create([
        'product_id' => $finished->id,
        'branch_id' => $site['branch']->id,
        'source_warehouse_id' => $site['warehouse']->id,
        'target_warehouse_id' => $site['warehouse']->id,
        'quantity' => '10',
        'quantity_completed' => '0',
        'quantity_scrapped' => '0',
        'status' => 'released',
        'planned_start_date' => $late,
        'planned_end_date' => $late,
    ]);
    $order->items()->create(['product_id' => $raw->id, 'unit_id' => $raw->unit_id, 'quantity_planned' => '20', 'quantity_used' => '0', 'unit_cost' => 0, 'cost' => 0, 'warehouse_id' => $site['warehouse']->id]);

    $run = mrpExecute($site);
    $finishedLine = mrpRunLine($run, $finished, $site['warehouse']);

    // MO tahun depan: output tidak menutup kebutuhan SO sekarang dan komponennya belum jadi kebutuhan.
    expect($finishedLine['inbound_mo_qty'])->toBe('0.0000')
        ->and($finishedLine['net_shortage_qty'])->toBe('10.0000')
        ->and(mrpRunLine($run, $raw, $site['warehouse'])['mo_gross_demand_qty'])->toBe('20.0000');

    $order->update(['planned_start_date' => now()->toDateString(), 'planned_end_date' => now()->addDay()->toDateString()]);
    $again = mrpRunLine(mrpExecute($site), $finished, $site['warehouse']);

    expect($again['inbound_mo_qty'])->toBe('10.0000')->and($again['net_shortage_qty'])->toBe('0.0000');
});

test('generate: line_ids berformat aneh (1e2, array bersarang) -> 422, bukan 500', function () {
    $site = mrpSite();
    mrpActor($site['branch']);
    $product = Product::factory()->create(['type' => 'purchased_good']);
    mrpSalesOrderItem($product, $site['warehouse'], '3');
    $run = mrpExecute($site);

    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => ['1e2']])->assertUnprocessable();
    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => [[1]]])->assertUnprocessable();
    postJson("/api/mrp-runs/{$run->ulid}/generate", ['line_ids' => [[1], [1]]])->assertUnprocessable();
    expect(PurchaseRequest::query()->count())->toBe(0);
});

test('izin: tanpa mrp_run.create / generate ditolak 403 dan validasi menolak input aneh', function () {
    $site = mrpSite();
    mrpActor(null, ['mrp_run']);

    postJson('/api/mrp-runs', ['horizon_date' => '2026-12-31'])->assertForbidden();
    getJson('/api/mrp-runs')->assertOk();

    mrpActor(null, MRP_PERMISSIONS);
    postJson('/api/mrp-runs', [])->assertUnprocessable()->assertJsonValidationErrors('horizon_date');
    postJson('/api/mrp-runs', ['horizon_date' => '2026-13-45'])->assertUnprocessable();
    postJson('/api/mrp-runs', ['horizon_date' => ['x'], 'warehouse_id' => [1]])->assertUnprocessable();
    postJson('/api/mrp-runs', ['horizon_date' => '2026-12-31', 'warehouse_id' => 999999])->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
    postJson('/api/mrp-runs', ['horizon_date' => '2026-12-31', 'branch_id' => Branch::factory()->create()->id, 'warehouse_id' => $site['warehouse']->id])
        ->assertUnprocessable()->assertJsonValidationErrors('warehouse_id');
});

test('migrasi 000045: up idempoten, down menghapus kedua tabel dan up kembali', function () {
    $migration = require database_path('migrations/2026_12_30_000045_create_mrp_runs_tables.php');

    try {
        $migration->up();
        expect(Schema::hasTable('mrp_runs'))->toBeTrue()
            ->and(Schema::hasIndex('mrp_run_lines', 'mrp_run_lines_run_product_warehouse_unique'))->toBeTrue();

        $migration->down();
        expect(Schema::hasTable('mrp_runs'))->toBeFalse()
            ->and(Schema::hasTable('mrp_run_lines'))->toBeFalse();

        $migration->up();
        expect(Schema::hasTable('mrp_run_lines'))->toBeTrue();
    } finally {
        if (! Schema::hasTable('mrp_runs')) {
            $migration->up();
        }

        RefreshDatabaseState::$migrated = false;
    }
});
