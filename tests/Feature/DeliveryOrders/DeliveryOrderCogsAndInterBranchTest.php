<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Permission;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InterBranchClearingService;
use App\Services\StockPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('delivery-orders');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tahun fiskal 2026 dan COA aktif dibuat di sini.
 */
function doFiscalYear(string $status = 'open'): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => $status,
    ]);
}

/**
 * COA aktif dengan akun yang dibutuhkan jurnal HPP (51000, 11300) dan kliring (1999-IBC).
 *
 * @return array{coa: CoaVersion, cogs: Account, inventory: Account, clearing: Account}
 */
function doAccounts(FiscalYear $fiscalYear): array
{
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    return [
        'coa' => $coa,
        'cogs' => Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => '51000',
            'type' => 'expense',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]),
        'inventory' => Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => '11300',
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]),
        'clearing' => Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => InterBranchClearingService::CLEARING_CODE,
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]),
    ];
}

function doStockableProduct(): Product
{
    return Product::factory()->create(['type' => 'finished_good']);
}

/**
 * Saldo awal lewat stock_movements (sumber kebenaran saldo & moving average).
 */
function doSeedStock(Product $product, Warehouse $warehouse, string $quantity, string $unitCost): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'balance_after' => $quantity,
        'unit_cost' => $unitCost,
        'average_cost_after' => $unitCost,
        'moved_at' => Carbon::parse('2026-01-05')->startOfDay(),
    ]);
}

/**
 * SO `confirmed` dengan satu baris stockable (dipenuhi dari $warehouse).
 */
function doConfirmedOrder(Branch $branch, Warehouse $warehouse, Product $product, string $quantity, ?FiscalYear $fiscalYear = null): array
{
    $customer = Customer::factory()->create();

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'order_date' => '2026-01-10',
        'status' => SalesOrder::STATUS_CONFIRMED,
    ]);

    $item = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'quantity' => $quantity,
        'delivered_quantity' => 0,
        'unit_price' => '100000.00',
        'line_total' => '100000.00',
    ]);

    return ['order' => $order, 'item' => $item, 'customer' => $customer];
}

/**
 * Reservasi aktif untuk baris SO (dibuat lewat layanan agar sesuai aturan ATP).
 */
function doReservation(SalesOrder $order, SalesOrderItem $item, Warehouse $warehouse, Product $product, string $quantity): StockReservation
{
    return StockReservation::query()->create([
        'company_id' => 1,
        'branch_id' => $order->branch_id,
        'warehouse_id' => $warehouse->id,
        'product_id' => $product->id,
        'sales_order_id' => $order->id,
        'sales_order_item_id' => $item->id,
        'reserved_qty' => $quantity,
        'fulfilled_qty' => 0,
        'released_qty' => 0,
        'status' => StockReservation::STATUS_ACTIVE,
    ]);
}

/**
 * @return array<string, mixed>
 */
function doDraftPayload(Warehouse $warehouse, SalesOrderItem $item, string $quantity, string $deliveryDate = '2026-01-15'): array
{
    return [
        'warehouse_id' => $warehouse->id,
        'delivery_date' => $deliveryDate,
        'items' => [
            [
                'sales_order_item_id' => $item->id,
                'quantity_delivered' => $quantity,
            ],
        ],
    ];
}

/**
 * Pengguna ber-izin delivery_order.* (tanpa view_all_branches bila $branch diberikan; null = tanpa cabang).
 */
function doScopedUser(?Branch $branch, bool $viewAll = false): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $names = [
        'delivery_order', 'delivery_order.create', 'delivery_order.edit',
        'delivery_order.delete', 'delivery_order.dispatch',
    ];

    if ($viewAll) {
        $names[] = 'view_all_branches';
    }

    $ids = [];

    foreach ($names as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

beforeEach(function () {
    Carbon::setTestNow('2026-01-20 09:00:00');
    Sanctum::actingAs(doScopedUser(null, viewAll: true));
});

afterEach(function () {
    Carbon::setTestNow();
});

test('creates a draft delivery order with an auto-generated DO number and public ulid', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');

    $response = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '4.00'),
        'sales_order_id' => $ctx['order']->id,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.delivery_number', fn ($number) => str_starts_with($number, 'DO-2026-'));

    $ulid = $response->json('data.ulid');

    expect($ulid)->toHaveLength(26);
    expect(DeliveryOrder::query()->where('ulid', $ulid)->exists())->toBeTrue();
});

test('rejects a stock item that is service or non-stock with 422', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');
    $ctx['item']->forceFill(['item_type' => SalesOrderItem::ITEM_TYPE_SERVICE])->save();

    postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '1.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertUnprocessable();
});

test('rejects over-delivery beyond the sales order quantity with 422', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '6.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertUnprocessable();
});

test('returns 404 for a sales order in another branch, regardless of payload validity', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(doScopedUser($ownBranch));

    $warehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($otherBranch, $warehouse, $product, '5.00');

    postJson('/api/delivery-orders', ['sales_order_id' => $ctx['order']->id])
        ->assertNotFound();

    postJson('/api/delivery-orders', [
        'sales_order_id' => $ctx['order']->id,
        'warehouse_id' => 'tidak-valid',
        'items' => 'tidak-valid',
    ])->assertNotFound();
});

test('dispatch within one branch issues stock, fills unit cost and cogs, syncs sales order, and posts balanced cogs', function () {
    $fiscalYear = doFiscalYear();
    $accounts = doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '5000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');
    $reservation = doReservation($ctx['order'], $ctx['item'], $warehouse, $product, '10.00');

    $draft = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '4.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertCreated();
    $ulid = $draft->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")
        ->assertOk()
        ->assertJsonPath('data.status', 'dispatched');

    $movement = StockMovement::query()
        ->where('reference_type', DeliveryOrder::class)
        ->where('movement_type', 'sales')
        ->first();

    expect($movement)->not->toBeNull();
    expect((float) $movement->quantity_out)->toBe(4.0);

    $deliveryItem = DeliveryOrder::query()->where('ulid', $ulid)->firstOrFail()->items()->first();
    expect((float) $deliveryItem->unit_cost)->toBe(5000.0);
    expect((float) $deliveryItem->cogs_amount)->toBe(20000.0);

    expect((float) $reservation->refresh()->fulfilled_qty)->toBe(4.0);
    expect((float) $ctx['item']->refresh()->delivered_quantity)->toBe(4.0);
    expect($ctx['order']->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_DELIVERED);

    $journal = JournalEntry::query()->where('source_type', DeliveryOrder::class)->firstOrFail();
    $lines = JournalEntryLine::query()->where('journal_entry_id', $journal->id)->get();

    expect((float) $lines->where('account_id', $accounts['cogs']->id)->sum('debit'))->toBe(20000.0);
    expect((float) $lines->where('account_id', $accounts['inventory']->id)->sum('credit'))->toBe(20000.0);
    expect((float) $lines->sum('debit'))->toBe((float) $lines->sum('credit'));
});

test('dispatching the full quantity marks the sales order as delivered', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '3.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '3.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();

    expect($ctx['order']->refresh()->status)->toBe(SalesOrder::STATUS_DELIVERED);
});

test('cross-branch dispatch posts stock at the warehouse branch and balances cogs through 1999-IBC per branch', function () {
    $fiscalYear = doFiscalYear();
    $accounts = doAccounts($fiscalYear);
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouseB, '10.00', '2000.00');
    $ctx = doConfirmedOrder($branchA, $warehouseB, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouseB, $ctx['item'], '5.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();

    $movement = StockMovement::query()->where('reference_type', DeliveryOrder::class)->where('movement_type', 'sales')->firstOrFail();
    expect($movement->warehouse_id)->toBe($warehouseB->id);

    $journal = JournalEntry::query()->where('source_type', DeliveryOrder::class)->firstOrFail();
    $lines = JournalEntryLine::query()->where('journal_entry_id', $journal->id)->get();

    $cogsLine = $lines->firstWhere('account_id', $accounts['cogs']->id);
    $inventoryLine = $lines->firstWhere('account_id', $accounts['inventory']->id);
    expect((int) $cogsLine->branch_id)->toBe($branchA->id);
    expect((int) $inventoryLine->branch_id)->toBe($branchB->id);

    $clearingLines = $lines->where('account_id', $accounts['clearing']->id);
    expect($clearingLines)->not->toBeEmpty();

    foreach ([$branchA->id, $branchB->id] as $branchId) {
        $net = $lines->where('branch_id', $branchId)->sum(fn ($line) => (float) $line->debit - (float) $line->credit);
        expect(round($net, 2))->toBe(0.0);
    }

    $consolidated = $lines->sum(fn ($line) => (float) $line->debit - (float) $line->credit);
    expect(round($consolidated, 2))->toBe(0.0);
});

test('cancelling a dispatched delivery order writes sales_reversal, reverses cogs, restores delivered quantity and stock', function () {
    $fiscalYear = doFiscalYear();
    $accounts = doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '6.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '6.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();

    postJson("/api/delivery-orders/{$ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect(StockMovement::query()->where('movement_type', 'sales_reversal')->count())->toBe(1);

    $balance = (float) StockMovement::query()
        ->where('product_id', $product->id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')
        ->orderByDesc('id')
        ->value('balance_after');
    expect($balance)->toBe(20.0);

    expect((float) $ctx['item']->refresh()->delivered_quantity)->toBe(0.0);

    $deliveryOrder = DeliveryOrder::query()->where('ulid', $ulid)->firstOrFail();
    $reversalCount = JournalEntry::query()
        ->where('source_type', DeliveryOrder::class)
        ->where('source_id', $deliveryOrder->id)
        ->count();
    expect($reversalCount)->toBe(2);
});

test('delivered and cancelled delivery orders cannot be cancelled', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '2.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();
    postJson("/api/delivery-orders/{$ulid}/deliver")->assertOk()->assertJsonPath('data.status', 'delivered');

    postJson("/api/delivery-orders/{$ulid}/cancel")->assertUnprocessable();
});

/**
 * Pengguna dengan satu izin saja (tanpa create/delete/dispatch/edit lainnya).
 */
function doSingleActionUser(string $permissionName): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
    ]);

    $permission = Permission::firstOrCreate(
        ['name' => $permissionName],
        ['display_name' => ucwords(str_replace(['.', '_'], ' ', $permissionName))],
    );
    $ids = [$permission->id];

    // Induk `delivery_order` (gerbang grup rute) dan `view_all_branches` agar tes hanya menguji izin status-gated.
    foreach (['delivery_order', 'view_all_branches'] as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

test('edit-only user cannot cancel a dispatched delivery order (403) but can cancel a draft', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '4.00');

    $draftUlid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '1.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    $dispatchedUlid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');
    postJson("/api/delivery-orders/{$dispatchedUlid}/dispatch")->assertOk();

    Sanctum::actingAs(doSingleActionUser('delivery_order.edit'));

    postJson("/api/delivery-orders/{$dispatchedUlid}/cancel")->assertForbidden();
    expect(DeliveryOrder::query()->where('ulid', $dispatchedUlid)->value('status'))->toBe('dispatched');

    postJson("/api/delivery-orders/{$draftUlid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

test('dispatch-only user can cancel a dispatched delivery order but cannot cancel a draft (403)', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '4.00');

    $draftUlid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '1.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    $dispatchedUlid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');
    postJson("/api/delivery-orders/{$dispatchedUlid}/dispatch")->assertOk();

    Sanctum::actingAs(doSingleActionUser('delivery_order.dispatch'));

    postJson("/api/delivery-orders/{$draftUlid}/cancel")->assertForbidden();
    expect(DeliveryOrder::query()->where('ulid', $draftUlid)->value('status'))->toBe('draft');

    postJson("/api/delivery-orders/{$dispatchedUlid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

test('dispatch is rejected with 422 when the period is closed', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '2.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    $fiscalYear->forceFill(['status' => 'closed'])->save();

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertUnprocessable();
    expect(StockMovement::query()->where('movement_type', 'sales')->count())->toBe(0);
});

test('dispatch is rejected with 422 when stock would go negative', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '1.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '5.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertUnprocessable();
    expect(StockMovement::query()->where('movement_type', 'sales')->count())->toBe(0);
});

test('a draft delivery order can be updated and then cancelled without any stock or journal effect', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    putJson("/api/delivery-orders/{$ulid}", [
        'driver_name' => 'Budi Santoso',
        'vehicle_number' => 'B 1234 XYZ',
    ])->assertOk()->assertJsonPath('data.driver_name', 'Budi Santoso');

    postJson("/api/delivery-orders/{$ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');

    expect(StockMovement::query()->where('movement_type', 'sales')->count())->toBe(0);
    expect(JournalEntry::query()->where('source_type', DeliveryOrder::class)->count())->toBe(0);
});

test('a draft delivery order can be deleted', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    deleteJson("/api/delivery-orders/{$ulid}")->assertNoContent();
    expect(DeliveryOrder::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

test('options endpoint lists only confirmed or partially delivered sales orders of the caller branch', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    getJson('/api/delivery-orders/sales-order-options')
        ->assertOk()
        ->assertJsonFragment(['id' => $ctx['order']->id]);
});

test('options endpoint filters sales orders by order number or customer name', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');
    $ctx['customer']->forceFill(['name' => 'PT Contoh Pelanggan Uji'])->save();

    getJson('/api/delivery-orders/sales-order-options?search=' . urlencode('Contoh Pelanggan'))
        ->assertOk()
        ->assertJsonFragment(['ulid' => $ctx['order']->ulid]);

    getJson('/api/delivery-orders/sales-order-options?search=' . urlencode($ctx['order']->order_number))
        ->assertOk()
        ->assertJsonFragment(['ulid' => $ctx['order']->ulid]);

    getJson('/api/delivery-orders/sales-order-options?search=tidak-ada-cocok-xyz')
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

test('sales order items endpoint resolves the sales order by ulid and lists its stockable remaining quantities', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    getJson("/api/delivery-orders/sales-order-options/{$ctx['order']->ulid}/items")
        ->assertOk()
        ->assertJsonPath('data.0.id', $ctx['item']->id)
        ->assertJsonPath('data.0.remaining_quantity', '5.00');

    getJson("/api/delivery-orders/sales-order-options/{$ctx['order']->ulid}-tidak-valid/items")
        ->assertNotFound();
});

test('sales order items endpoint returns 404 for a sales order in another branch', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(doScopedUser($ownBranch));

    $warehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $ctx = doConfirmedOrder($otherBranch, $warehouse, doStockableProduct(), '5.00');

    getJson("/api/delivery-orders/sales-order-options/{$ctx['order']->ulid}/items")
        ->assertNotFound();
});

test('a delivery order outside the caller branch returns 404 on show, update, delete, dispatch, deliver and cancel', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $otherBranch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($otherBranch, $warehouse, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertCreated()->json('data.ulid');

    Sanctum::actingAs(doScopedUser(Branch::factory()->create()));

    getJson("/api/delivery-orders/{$ulid}")->assertNotFound();
    putJson("/api/delivery-orders/{$ulid}", ['driver_name' => 'X'])->assertNotFound();
    deleteJson("/api/delivery-orders/{$ulid}")->assertNotFound();
    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertNotFound();
    postJson("/api/delivery-orders/{$ulid}/deliver")->assertNotFound();
    postJson("/api/delivery-orders/{$ulid}/cancel")->assertNotFound();
});

test('duplicate sales order item in one payload is rejected so two rows cannot exceed the sales order quantity', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '50.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');

    postJson('/api/delivery-orders', [
        'sales_order_id' => $ctx['order']->id,
        'warehouse_id' => $warehouse->id,
        'delivery_date' => '2026-01-15',
        'items' => [
            ['sales_order_item_id' => $ctx['item']->id, 'quantity_delivered' => '8.00'],
            ['sales_order_item_id' => $ctx['item']->id, 'quantity_delivered' => '8.00'],
        ],
    ])->assertUnprocessable();

    expect(DeliveryOrder::query()->count())->toBe(0);
});

test('a second delivery order cannot push a sales order item beyond its quantity across documents', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '50.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');

    $first = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '8.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertCreated()->json('data.ulid');

    postJson("/api/delivery-orders/{$first}/dispatch")->assertOk();

    postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '8.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertUnprocessable();
});

test('a scalar exponent quantity is rejected with 422 instead of a server error', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $ctx = doConfirmedOrder($branch, $warehouse, doStockableProduct(), '10.00');

    postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '1e3'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertUnprocessable();
});

test('an item that belongs to another sales order is rejected with 422, not 404', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '10.00');
    $foreign = doConfirmedOrder($branch, $warehouse, $product, '10.00');

    postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $foreign['item'], '1.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->assertUnprocessable();
});

test('dispatch is rejected with 422 when the sales order was cancelled after the draft was created', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '5.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '2.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    $ctx['order']->forceFill(['status' => SalesOrder::STATUS_CANCELLED])->save();

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertUnprocessable();
    expect(StockMovement::query()->where('movement_type', 'sales')->count())->toBe(0);
});

test('cancelling a dispatched delivery order never reverses its own sales_reversal movement twice', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '6.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '6.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();
    postJson("/api/delivery-orders/{$ulid}/cancel")->assertOk();

    $deliveryOrder = DeliveryOrder::query()->where('ulid', $ulid)->firstOrFail();

    app(StockPostingService::class)->reverseDocument(
        DeliveryOrder::class,
        $deliveryOrder->id,
        'sales',
    );

    expect(StockMovement::query()->where('movement_type', 'sales_reversal')->count())->toBe(1);
});

test('cancelling a dispatched delivery order restores the fulfilled stock reservation so ATP is protected again', function () {
    $fiscalYear = doFiscalYear();
    doAccounts($fiscalYear);
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = doStockableProduct();
    doSeedStock($product, $warehouse, '20.00', '1000.00');
    $ctx = doConfirmedOrder($branch, $warehouse, $product, '6.00');
    $reservation = doReservation($ctx['order'], $ctx['item'], $warehouse, $product, '6.00');

    $ulid = postJson('/api/delivery-orders', [
        ...doDraftPayload($warehouse, $ctx['item'], '4.00'),
        'sales_order_id' => $ctx['order']->id,
    ])->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();
    expect((float) $reservation->refresh()->fulfilled_qty)->toBe(4.0);

    postJson("/api/delivery-orders/{$ulid}/cancel")->assertOk();

    $reservation->refresh();
    expect((float) $reservation->fulfilled_qty)->toBe(0.0)
        ->and($reservation->status)->toBe(StockReservation::STATUS_ACTIVE);
});
