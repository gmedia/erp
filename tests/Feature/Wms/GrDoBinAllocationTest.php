<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePutawayRule;
use App\Models\WarehouseZone;
use App\Services\InterBranchClearingService;
use App\Services\StockPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{0: Company, 1: Branch}
 */
function grdoBinCompanyBranch(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function grdoBinWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function grdoBinZone(Warehouse $warehouse): WarehouseZone
{
    return WarehouseZone::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-' . Str::upper(Str::random(8)),
        'name' => 'Zona ' . Str::random(6),
        'zone_type' => 'storage',
        'temperature_class' => 'ambient',
        'is_active' => true,
    ]);
}

function grdoBinBin(WarehouseZone $zone, array $overrides = []): WarehouseBin
{
    return WarehouseBin::query()->create(array_merge([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'code' => 'B-' . Str::upper(Str::random(8)),
        'bin_type' => 'storage',
        'pick_sequence' => 100,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ], $overrides));
}

function grdoBinPutawayRule(Warehouse $warehouse, Product $product): WarehousePutawayRule
{
    return WarehousePutawayRule::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'name' => 'Aturan ' . Str::random(6),
        'priority' => 100,
        'product_id' => $product->id,
        'target_bin_type' => 'storage',
        'prefer_same_product_bin' => false,
        'prefer_same_lot_bin' => false,
        'is_active' => true,
    ]);
}

/**
 * @return array{goodsReceipt: GoodsReceipt, purchaseOrderItem: mixed, product: Product, unit: Unit}
 */
function grdoBinGoodsReceiptContext(Warehouse $warehouse): array
{
    $purchaseOrder = PurchaseOrder::factory()->create([
        'status' => 'confirmed',
        'warehouse_id' => $warehouse->id,
    ]);
    $product = Product::factory()->create(['branch_id' => $warehouse->branch_id, 'status' => 'active']);
    $unit = Unit::factory()->create();

    $purchaseOrderItem = $purchaseOrder->items()->create([
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity' => 100,
        'unit_price' => 5000,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => 500000,
    ]);

    $goodsReceipt = GoodsReceipt::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $warehouse->id,
        'receipt_date' => '2026-01-05',
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
    ]);

    return [
        'goodsReceipt' => $goodsReceipt,
        'purchaseOrderItem' => $purchaseOrderItem,
        'product' => $product,
        'unit' => $unit,
    ];
}

/**
 * @param  array{goodsReceipt: GoodsReceipt, purchaseOrderItem: mixed, product: Product, unit: Unit}  $context
 * @param  array<string, mixed>  $itemOverrides
 * @return array<string, mixed>
 */
function grdoBinConfirmPayload(array $context, string $quantity, array $itemOverrides = []): array
{
    return [
        'status' => 'confirmed',
        'items' => [
            array_merge([
                'purchase_order_item_id' => $context['purchaseOrderItem']->id,
                'product_id' => $context['product']->id,
                'unit_id' => $context['unit']->id,
                'quantity_received' => $quantity,
                'quantity_accepted' => $quantity,
                'quantity_rejected' => 0,
                'unit_price' => 5000,
            ], $itemOverrides),
        ],
    ];
}

function grdoBinFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

function grdoBinAccounts(FiscalYear $fiscalYear): void
{
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    foreach ([
        ['51000', 'expense', 'debit'],
        ['11300', 'asset', 'debit'],
        [InterBranchClearingService::CLEARING_CODE, 'asset', 'debit'],
    ] as [$code, $type, $normalBalance]) {
        Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $type,
            'normal_balance' => $normalBalance,
            'is_active' => true,
        ]);
    }
}

/**
 * Saldo awal level bin lewat ledger; `balance_after` mengikuti saldo gudang berjalan.
 */
function grdoBinSeedStock(
    Product $product,
    Warehouse $warehouse,
    WarehouseBin $bin,
    string $quantity,
    string $movedAt,
    string $balanceAfter,
): StockMovement {
    return StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'balance_after' => $balanceAfter,
        'unit_cost' => '5000.00',
        'average_cost_after' => '5000.00',
        'moved_at' => Carbon::parse($movedAt)->startOfDay(),
    ]);
}

/**
 * @return array{order: SalesOrder, item: SalesOrderItem}
 */
function grdoBinConfirmedOrder(Company $company, Branch $branch, Warehouse $warehouse, Product $product, string $quantity): array
{
    $customer = Customer::factory()->create();

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'company_id' => $company->id,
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

    return ['order' => $order, 'item' => $item];
}

/**
 * @param  array<string, mixed>  $itemOverrides
 * @return array<string, mixed>
 */
function grdoBinDraftPayload(Warehouse $warehouse, SalesOrderItem $item, string $quantity, array $itemOverrides = []): array
{
    return [
        'warehouse_id' => $warehouse->id,
        'delivery_date' => '2026-01-15',
        'items' => [
            array_merge([
                'sales_order_item_id' => $item->id,
                'quantity_delivered' => $quantity,
            ], $itemOverrides),
        ],
    ];
}

function grdoBinNet(int $productId, int $warehouseId, int $binId): string
{
    $net = '0.00';

    $movements = StockMovement::query()
        ->where('product_id', $productId)
        ->where('warehouse_id', $warehouseId)
        ->where('warehouse_bin_id', $binId)
        ->get(['quantity_in', 'quantity_out']);

    foreach ($movements as $movement) {
        $net = bcadd($net, (string) $movement->quantity_in, 2);
        $net = bcsub($net, (string) $movement->quantity_out, 2);
    }

    return $net;
}

const GRDO_BIN_PERMISSIONS = [
    'goods_receipt',
    'goods_receipt.create',
    'goods_receipt.edit',
    'goods_receipt.delete',
    'delivery_order',
    'delivery_order.create',
    'delivery_order.edit',
    'delivery_order.delete',
    'delivery_order.dispatch',
];

/**
 * Pengguna cabang uji; perusahaan employment mengikuti cabang (company scope request = perusahaan uji).
 */
function grdoBinActingUser(Branch $branch): void
{
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, GRDO_BIN_PERMISSIONS));
}

beforeEach(function () {
    Carbon::setTestNow('2026-01-20 09:00:00');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('adds nullable warehouse_bin_id to goods receipt and delivery order item tables', function () {
    foreach (['goods_receipt_items', 'delivery_order_items'] as $table) {
        $column = collect(Schema::getColumns($table))->firstWhere('name', 'warehouse_bin_id');

        expect($column)->not->toBeNull()
            ->and($column['nullable'])->toBeTrue();
    }
});

it('keeps warehouse-level goods receipt posting when the line has no bin', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $context = grdoBinGoodsReceiptContext($warehouse);

    putJson('/api/goods-receipts/' . $context['goodsReceipt']->ulid, grdoBinConfirmPayload($context, '5'))
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.items.0.warehouse_bin_id', null);

    $movement = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $context['goodsReceipt']->id)
        ->where('movement_type', 'goods_receipt')
        ->firstOrFail();

    expect($movement->warehouse_bin_id)->toBeNull()
        ->and((float) $movement->quantity_in)->toBe(5.0);
});

it('posts goods receipt into the explicit putaway bin and records it on the item and movement', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse));
    $context = grdoBinGoodsReceiptContext($warehouse);

    putJson(
        '/api/goods-receipts/' . $context['goodsReceipt']->ulid,
        grdoBinConfirmPayload($context, '7', ['warehouse_bin_id' => $bin->id]),
    )
        ->assertOk()
        ->assertJsonPath('data.items.0.warehouse_bin_id', $bin->id);

    $this->assertDatabaseHas('goods_receipt_items', [
        'goods_receipt_id' => $context['goodsReceipt']->id,
        'warehouse_bin_id' => $bin->id,
    ]);

    $movement = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $context['goodsReceipt']->id)
        ->where('movement_type', 'goods_receipt')
        ->firstOrFail();

    expect($movement->warehouse_bin_id)->toBe($bin->id)
        ->and(grdoBinNet($context['product']->id, $warehouse->id, $bin->id))->toBe('7.00');
});

it('rejects a goods receipt bin from another warehouse with bin_scope_mismatch', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $otherWarehouse = grdoBinWarehouse($branch);
    $foreignBin = grdoBinBin(grdoBinZone($otherWarehouse));
    $context = grdoBinGoodsReceiptContext($warehouse);

    putJson(
        '/api/goods-receipts/' . $context['goodsReceipt']->ulid,
        grdoBinConfirmPayload($context, '5', ['warehouse_bin_id' => $foreignBin->id]),
    )
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_scope_mismatch');

    expect(StockMovement::query()->where('reference_type', GoodsReceipt::class)->exists())->toBeFalse();
});

it('rejects a goods receipt bin that is not putaway allowed', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse), ['is_putaway_allowed' => false]);
    $context = grdoBinGoodsReceiptContext($warehouse);

    putJson(
        '/api/goods-receipts/' . $context['goodsReceipt']->ulid,
        grdoBinConfirmPayload($context, '5', ['warehouse_bin_id' => $bin->id]),
    )
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_putaway_forbidden');
});

it('auto-allocates a goods receipt bin from directed putaway recommendations', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse), ['pick_sequence' => 5]);
    $context = grdoBinGoodsReceiptContext($warehouse);
    grdoBinPutawayRule($warehouse, $context['product']);

    putJson(
        '/api/goods-receipts/' . $context['goodsReceipt']->ulid,
        grdoBinConfirmPayload($context, '6', ['auto_allocate_bin' => true]),
    )
        ->assertOk()
        ->assertJsonPath('data.items.0.warehouse_bin_id', $bin->id);

    $movement = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $context['goodsReceipt']->id)
        ->where('movement_type', 'goods_receipt')
        ->firstOrFail();

    expect($movement->warehouse_bin_id)->toBe($bin->id);
});

it('copies the bin to the goods receipt reversal when the document is cancelled', function () {
    createAccountingControlFixture();
    [, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse));
    $context = grdoBinGoodsReceiptContext($warehouse);

    putJson(
        '/api/goods-receipts/' . $context['goodsReceipt']->ulid,
        grdoBinConfirmPayload($context, '4', ['warehouse_bin_id' => $bin->id]),
    )->assertOk();

    putJson('/api/goods-receipts/' . $context['goodsReceipt']->ulid, ['status' => 'cancelled'])
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $reversal = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $context['goodsReceipt']->id)
        ->where('movement_type', 'goods_receipt_reversal')
        ->firstOrFail();

    expect($reversal->warehouse_bin_id)->toBe($bin->id)
        ->and(grdoBinNet($context['product']->id, $warehouse->id, $bin->id))->toBe('0.00');
});

it('keeps warehouse-level delivery order posting when the line has no bin', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $product = Product::factory()->create(['type' => 'finished_good']);
    grdoBinSeedStock($product, $warehouse, grdoBinBin(grdoBinZone($warehouse)), '10.00', '2026-01-05', '10.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '2.00'),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', null);

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')
        ->assertOk()
        ->assertJsonPath('data.status', 'dispatched');

    $movement = StockMovement::query()
        ->where('reference_type', DeliveryOrder::class)
        ->where('movement_type', 'sales')
        ->firstOrFail();

    expect($movement->warehouse_bin_id)->toBeNull();
});

it('dispatches a delivery order from the explicit pickable bin and records it on the item and movement', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse));
    $product = Product::factory()->create(['type' => 'finished_good']);
    grdoBinSeedStock($product, $warehouse, $bin, '10.00', '2026-01-05', '10.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '4.00', ['warehouse_bin_id' => $bin->id]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $bin->id);

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')
        ->assertOk()
        ->assertJsonPath('data.status', 'dispatched');

    $movement = StockMovement::query()
        ->where('reference_type', DeliveryOrder::class)
        ->where('movement_type', 'sales')
        ->firstOrFail();

    expect($movement->warehouse_bin_id)->toBe($bin->id)
        ->and(grdoBinNet($product->id, $warehouse->id, $bin->id))->toBe('6.00');
});

it('rejects a delivery order bin that is not pickable', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse), ['is_pickable' => false]);
    $product = Product::factory()->create(['type' => 'finished_good']);
    grdoBinSeedStock($product, $warehouse, $bin, '10.00', '2026-01-05', '10.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '2.00', ['warehouse_bin_id' => $bin->id]),
        'sales_order_id' => $context['order']->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_pick_forbidden');
});

it('rejects dispatch when the bin balance is insufficient', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $zone = grdoBinZone($warehouse);
    $bin = grdoBinBin($zone);
    $otherBin = grdoBinBin($zone);
    $product = Product::factory()->create(['type' => 'finished_good']);
    grdoBinSeedStock($product, $warehouse, $bin, '1.00', '2026-01-05', '1.00');
    grdoBinSeedStock($product, $warehouse, $otherBin, '4.00', '2026-01-06', '5.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '5.00', ['warehouse_bin_id' => $bin->id]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated();

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_insufficient');

    expect(DeliveryOrder::query()->where('ulid', $draft->json('data.ulid'))->value('status'))->toBe(DeliveryOrder::STATUS_DRAFT);
    expect(StockMovement::query()->where('movement_type', 'sales')->exists())->toBeFalse();
});

it('auto-allocates the oldest inbound bin for FIFO picking', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $zone = grdoBinZone($warehouse);
    $olderBin = grdoBinBin($zone, ['pick_sequence' => 100]);
    $newerBin = grdoBinBin($zone, ['pick_sequence' => 10]);
    $product = Product::factory()->create(['type' => 'finished_good', 'picking_strategy' => Product::PICKING_FIFO]);
    grdoBinSeedStock($product, $warehouse, $olderBin, '10.00', '2026-01-05', '10.00');
    grdoBinSeedStock($product, $warehouse, $newerBin, '10.00', '2026-01-10', '20.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '3.00', ['auto_allocate_bin' => true]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $olderBin->id);

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')->assertOk();

    expect(grdoBinNet($product->id, $warehouse->id, $olderBin->id))->toBe('7.00');
});

it('auto-allocates the nearest expiry bin for FEFO picking', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $zone = grdoBinZone($warehouse);
    $farExpiryBin = grdoBinBin($zone, ['pick_sequence' => 10]);
    $nearExpiryBin = grdoBinBin($zone, ['pick_sequence' => 100]);
    $product = Product::factory()->create([
        'type' => 'finished_good',
        'tracking_mode' => Product::TRACKING_LOT,
        'picking_strategy' => Product::PICKING_FEFO,
    ]);

    $farLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-FAR',
        'expiry_date' => '2027-06-01',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);
    $nearLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-NEAR',
        'expiry_date' => '2026-06-01',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    $farMovement = grdoBinSeedStock($product, $warehouse, $farExpiryBin, '10.00', '2026-01-05', '10.00');
    $nearMovement = grdoBinSeedStock($product, $warehouse, $nearExpiryBin, '10.00', '2026-01-10', '20.00');

    StockMovementLot::query()->create([
        'stock_movement_id' => $farMovement->id,
        'product_lot_id' => $farLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $nearMovement->id,
        'product_lot_id' => $nearLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);

    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '4.00', ['auto_allocate_bin' => true]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $nearExpiryBin->id);

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')->assertOk();

    expect(grdoBinNet($product->id, $warehouse->id, $nearExpiryBin->id))->toBe('6.00');
});

it('copies the bin to the sales reversal when the delivery order is reversed', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $bin = grdoBinBin(grdoBinZone($warehouse));
    $product = Product::factory()->create(['type' => 'finished_good']);
    grdoBinSeedStock($product, $warehouse, $bin, '10.00', '2026-01-05', '10.00');
    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    $draft = postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '4.00', ['warehouse_bin_id' => $bin->id]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated();

    postJson('/api/delivery-orders/' . $draft->json('data.ulid') . '/dispatch')->assertOk();

    $delivery = DeliveryOrder::query()->where('ulid', $draft->json('data.ulid'))->firstOrFail();
    app(StockPostingService::class)->reverseDeliveryOrder($delivery);

    $reversal = StockMovement::query()
        ->where('reference_type', DeliveryOrder::class)
        ->where('reference_id', $delivery->id)
        ->where('movement_type', 'sales_reversal')
        ->firstOrFail();

    expect($reversal->warehouse_bin_id)->toBe($bin->id)
        ->and(grdoBinNet($product->id, $warehouse->id, $bin->id))->toBe('10.00');
});

it('prefers a dated active lot over a non-expiring lot in FEFO', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $zone = grdoBinZone($warehouse);
    // Bin non-expiring sengaja pick_sequence lebih kecil agar kegagalan FEFO terasa (bukan tie-break).
    $nonExpiringBin = grdoBinBin($zone, ['pick_sequence' => 10]);
    $datedBin = grdoBinBin($zone, ['pick_sequence' => 100]);
    $product = Product::factory()->create([
        'type' => 'finished_good',
        'tracking_mode' => Product::TRACKING_LOT,
        'picking_strategy' => Product::PICKING_FEFO,
    ]);

    $nonExpiringLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-NO-EXPIRY',
        'expiry_date' => null,
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);
    $datedLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-DATED',
        'expiry_date' => '2027-06-01',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    $nonExpiringMovement = grdoBinSeedStock($product, $warehouse, $nonExpiringBin, '10.00', '2026-01-05', '10.00');
    $datedMovement = grdoBinSeedStock($product, $warehouse, $datedBin, '10.00', '2026-01-10', '20.00');

    StockMovementLot::query()->create([
        'stock_movement_id' => $nonExpiringMovement->id,
        'product_lot_id' => $nonExpiringLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $datedMovement->id,
        'product_lot_id' => $datedLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);

    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    // Lot bertanggal harus menang FEFO walau lot non-expiring ada di bin dengan pick_sequence lebih kecil.
    postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '4.00', ['auto_allocate_bin' => true]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $datedBin->id);
});

it('excludes expired and quarantined lots from FEFO ranking', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    grdoBinActingUser($branch);
    $warehouse = grdoBinWarehouse($branch);
    $zone = grdoBinZone($warehouse);
    $expiredBin = grdoBinBin($zone, ['pick_sequence' => 1]);
    $quarantinedBin = grdoBinBin($zone, ['pick_sequence' => 2]);
    $activeBin = grdoBinBin($zone, ['pick_sequence' => 100]);
    $product = Product::factory()->create([
        'type' => 'finished_good',
        'tracking_mode' => Product::TRACKING_LOT,
        'picking_strategy' => Product::PICKING_FEFO,
    ]);

    $expiredLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-EXPIRED',
        'expiry_date' => '2025-12-31',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);
    $quarantinedLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-QUARANTINE',
        'expiry_date' => '2026-06-01',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => 'quarantine',
    ]);
    $activeLot = ProductLot::query()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-ACTIVE',
        'expiry_date' => '2027-06-01',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    $expiredMovement = grdoBinSeedStock($product, $warehouse, $expiredBin, '10.00', '2026-01-05', '10.00');
    $quarantinedMovement = grdoBinSeedStock($product, $warehouse, $quarantinedBin, '10.00', '2026-01-06', '20.00');
    $activeMovement = grdoBinSeedStock($product, $warehouse, $activeBin, '10.00', '2026-01-10', '30.00');

    StockMovementLot::query()->create([
        'stock_movement_id' => $expiredMovement->id,
        'product_lot_id' => $expiredLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $quarantinedMovement->id,
        'product_lot_id' => $quarantinedLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);
    StockMovementLot::query()->create([
        'stock_movement_id' => $activeMovement->id,
        'product_lot_id' => $activeLot->id,
        'quantity' => '10.00',
        'unit_cost' => '5000.00',
    ]);

    $context = grdoBinConfirmedOrder($company, $branch, $warehouse, $product, '5.00');

    // Lot kedaluwarsa & karantina dipangkas walau expiry/pick_sequence-nya lebih dulu.
    postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouse, $context['item'], '4.00', ['auto_allocate_bin' => true]),
        'sales_order_id' => $context['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $activeBin->id);
});

it('blocks bin reparenting when referenced by a draft goods receipt or delivery order item', function () {
    $fiscalYear = grdoBinFiscalYear();
    grdoBinAccounts($fiscalYear);
    [$company, $branch] = grdoBinCompanyBranch();
    $warehouseA = grdoBinWarehouse($branch);
    $warehouseB = grdoBinWarehouse($branch);
    $zoneB = grdoBinZone($warehouseB);
    grdoBinActingUser($branch);

    // Draft goods receipt item referencing its bin.
    $goodsReceiptBin = grdoBinBin(grdoBinZone($warehouseA));
    $goodsReceiptContext = grdoBinGoodsReceiptContext($warehouseA);
    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $goodsReceiptContext['goodsReceipt']->id,
        'purchase_order_item_id' => $goodsReceiptContext['purchaseOrderItem']->id,
        'product_id' => $goodsReceiptContext['product']->id,
        'unit_id' => $goodsReceiptContext['unit']->id,
        'warehouse_bin_id' => $goodsReceiptBin->id,
    ]);

    // Draft delivery order item referencing its bin.
    $deliveryOrderBin = grdoBinBin(grdoBinZone($warehouseA));
    $product = Product::factory()->create(['type' => 'finished_good']);
    $orderContext = grdoBinConfirmedOrder($company, $branch, $warehouseA, $product, '5.00');
    postJson('/api/delivery-orders', [
        ...grdoBinDraftPayload($warehouseA, $orderContext['item'], '2.00', ['warehouse_bin_id' => $deliveryOrderBin->id]),
        'sales_order_id' => $orderContext['order']->id,
    ])->assertCreated()->assertJsonPath('data.items.0.warehouse_bin_id', $deliveryOrderBin->id);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['warehouse_location', 'warehouse_location.edit']));

    putJson("/api/warehouse-bins/{$goodsReceiptBin->ulid}", [
        'warehouse_id' => $warehouseB->id,
        'warehouse_zone_id' => $zoneB->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_has_stock_documents');

    putJson("/api/warehouse-bins/{$deliveryOrderBin->ulid}", [
        'warehouse_id' => $warehouseB->id,
        'warehouse_zone_id' => $zoneB->id,
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.bin_has_stock_documents');

    expect((int) WarehouseBin::query()->whereKey($goodsReceiptBin->id)->value('warehouse_id'))->toBe($warehouseA->id)
        ->and((int) WarehouseBin::query()->whereKey($deliveryOrderBin->id)->value('warehouse_id'))->toBe($warehouseA->id);
});
