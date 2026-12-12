<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\SubcontractOrder;
use App\Models\SubcontractOrderItem;
use App\Models\Supplier;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseZone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('manufacturing');

const SUBCONTRACT_RECEIPT_PERMISSIONS = [
    'subcontract_order',
    'subcontract_order.delete',
    'subcontract_goods_receipt',
    'product',
    'product.delete',
    'warehouse',
    'warehouse.delete',
];

/**
 * Dunia uji penerimaan barang jadi subkontrak: COA + WIP setting, perusahaan, cabang, aktor,
 * supplier, produk jadi, dan gudang penerima.
 *
 * @param  array<int, string>  $extraPermissions
 * @return array<string, mixed>
 */
function subcontractReceiptWorld(array $extraPermissions = []): array
{
    createAccountingControlFixture();

    /** @var CoaVersion $coaVersion */
    $coaVersion = CoaVersion::query()->where('status', 'active')->firstOrFail();
    $wip = Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'code' => '11320',
        'name' => 'Work in Process Inventory',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    Setting::set('manufacturing_wip_account_id', (string) $wip->id);

    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = createTestUserWithPermissions([...SUBCONTRACT_RECEIPT_PERMISSIONS, ...$extraPermissions]);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return [
        'company' => $company,
        'branch' => $branch,
        'user' => $user,
        'supplier' => Supplier::factory()->create(['branch_id' => $branch->id]),
        'finished' => Product::factory()->create([
            'type' => 'finished_good',
            'branch_id' => $branch->id,
            'tracking_mode' => Product::TRACKING_NONE,
        ]),
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'wip_account' => $wip,
    ];
}

/**
 * Pesanan subkontrak berstatus berjalan dengan satu baris barang jadi.
 *
 * @param  array<string, mixed>  $world
 */
function subcontractReceiptOrder(
    array $world,
    string $status = SubcontractOrder::STATUS_IN_PROGRESS,
    string $quantitySent = '10.0000',
    string $quantityReturned = '0.0000',
    string $quantityScrap = '0.0000',
): SubcontractOrder {
    $order = SubcontractOrder::query()->create([
        'company_id' => $world['branch']->company_id,
        'branch_id' => $world['branch']->id,
        'supplier_id' => $world['supplier']->id,
        'order_number' => 'SCO-RCV-' . strtoupper(bin2hex(random_bytes(4))),
        'status' => $status,
    ]);

    $order->items()->create([
        'product_id' => $world['finished']->id,
        'quantity_sent' => $quantitySent,
        'quantity_returned' => $quantityReturned,
        'quantity_scrap' => $quantityScrap,
        'unit_cost' => '0.0000',
    ]);

    return $order->refresh()->load('items');
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function subcontractReceiptPayload(array $world, SubcontractOrder $order, array $overrides = []): array
{
    /** @var SubcontractOrderItem $item */
    $item = $order->items->first();

    return [
        'warehouse_id' => $world['warehouse']->id,
        'received_at' => now()->toDateString(),
        'conversion_cost' => '150.00',
        'items' => [
            [
                'subcontract_order_item_id' => $item->id,
                'product_id' => $world['finished']->id,
                'received_qty' => '6.0000',
                'scrap_qty' => '1.0000',
                'unit_cost' => '15.00',
            ],
        ],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function subcontractReceiptForeignWorld(array $world): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [
        ...$world,
        'company' => $company,
        'branch' => $branch,
        'supplier' => Supplier::factory()->create(['branch_id' => $branch->id]),
        'finished' => Product::factory()->create([
            'type' => 'finished_good',
            'branch_id' => $branch->id,
            'tracking_mode' => Product::TRACKING_NONE,
        ]),
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
    ];
}

test('penerimaan penuh membuat goods receipt, stock movement, dan jurnal konversi seimbang', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order))
        ->assertCreated()
        ->assertJsonPath('data.subcontract_order_id', $order->id)
        ->assertJsonPath('data.subcontract_conversion_cost', '150.00')
        ->assertJsonPath('data.items.0.quantity_received', '7.00')
        ->assertJsonPath('data.items.0.quantity_accepted', '6.00')
        ->assertJsonPath('data.items.0.quantity_rejected', '1.00');

    $receipt = GoodsReceipt::query()->where('subcontract_order_id', $order->id)->firstOrFail();
    expect($receipt->status)->toBe('confirmed')
        ->and($receipt->subcontract_conversion_cost)->toBe('150.00')
        ->and($receipt->items()->count())->toBe(1);

    $movement = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $receipt->id)
        ->where('movement_type', 'goods_receipt')
        ->firstOrFail();

    expect($movement->quantity_in)->toBe('6.00')
        ->and($movement->quantity_out)->toBe('0.00')
        ->and($movement->unit_cost)->toBe('15.00')
        ->and($movement->balance_after)->toBe('6.00');

    $journal = JournalEntry::query()
        ->where('source_type', GoodsReceipt::class)
        ->where('source_id', $receipt->id)
        ->firstOrFail();

    $lines = $journal->lines()->with('account')->get();
    $debit = $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
    $credit = $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

    expect($debit)->toBe('150.00')
        ->and($credit)->toBe('150.00')
        ->and($lines->firstWhere('account.code', '11300')->debit)->toBe('150.00')
        ->and($lines->firstWhere('account.code', '11320')->credit)->toBe('150.00');

    $order->refresh();
    expect($order->status)->toBe(SubcontractOrder::STATUS_IN_PROGRESS)
        ->and($order->items->first()->quantity_returned)->toBe('6.0000')
        ->and($order->items->first()->quantity_scrap)->toBe('1.0000');
});

test('over-receipt ditolak 422 tanpa goods receipt, movement, atau jurnal', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order, [
        'items' => [
            [
                'subcontract_order_item_id' => $order->items->first()->id,
                'product_id' => $world['finished']->id,
                'received_qty' => '9.0000',
                'scrap_qty' => '2.0000',
                'unit_cost' => '15.00',
            ],
        ],
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_receipt_quantity_exceeded');

    expect(GoodsReceipt::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('movement_type', 'goods_receipt')->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('status pesanan selain in_progress ditolak 422 dengan kode stabil', function () {
    $world = subcontractReceiptWorld();

    foreach ([SubcontractOrder::STATUS_ISSUED, SubcontractOrder::STATUS_COMPLETED, SubcontractOrder::STATUS_CANCELLED] as $status) {
        $order = subcontractReceiptOrder($world, $status);

        postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_receivable');
    }

    expect(GoodsReceipt::query()->count())->toBe(0);
});

test('scrap dicatat sebagai kuantitas ditolak tanpa menambah stok dan sisa order tetap akurat', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order, [
        'conversion_cost' => '90.00',
        'items' => [
            [
                'subcontract_order_item_id' => $order->items->first()->id,
                'product_id' => $world['finished']->id,
                'received_qty' => '4.0000',
                'scrap_qty' => '2.0000',
                'unit_cost' => '15.00',
            ],
        ],
    ]))->assertCreated();

    $receipt = GoodsReceipt::query()->where('subcontract_order_id', $order->id)->firstOrFail();
    $receiptItem = $receipt->items()->firstOrFail();
    $movement = StockMovement::query()
        ->where('reference_type', GoodsReceipt::class)
        ->where('reference_id', $receipt->id)
        ->firstOrFail();

    expect($receiptItem->quantity_received)->toBe('6.00')
        ->and($receiptItem->quantity_accepted)->toBe('4.00')
        ->and($receiptItem->quantity_rejected)->toBe('2.00')
        ->and($movement->quantity_in)->toBe('4.00')
        ->and($movement->balance_after)->toBe('4.00');

    $order->refresh();
    expect($order->items->first()->quantity_returned)->toBe('4.0000')
        ->and($order->items->first()->quantity_scrap)->toBe('2.0000')
        ->and($order->items->first()->quantityRemaining())->toBe('4.0000');
});

test('penerimaan sisa penuh mentransisikan order ke completed dan menolak penerimaan berikutnya', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order, [
        'items' => [
            [
                'subcontract_order_item_id' => $order->items->first()->id,
                'product_id' => $world['finished']->id,
                'received_qty' => '8.0000',
                'scrap_qty' => '2.0000',
                'unit_cost' => '15.00',
            ],
        ],
    ]))->assertCreated();

    expect($order->refresh()->status)->toBe(SubcontractOrder::STATUS_COMPLETED);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_not_receivable');

    expect(GoodsReceipt::query()->where('subcontract_order_id', $order->id)->count())->toBe(1);
});

test('anti-IDOR lintas perusahaan dan cabang selalu 404 sebelum validasi payload', function () {
    $world = subcontractReceiptWorld();

    $foreignWorld = subcontractReceiptForeignWorld($world);
    $foreignOrder = subcontractReceiptOrder($foreignWorld);
    postJson("/api/subcontract-orders/{$foreignOrder->ulid}/receive", subcontractReceiptPayload($foreignWorld, $foreignOrder))
        ->assertNotFound();
    postJson("/api/subcontract-orders/{$foreignOrder->ulid}/receive", ['bukan' => 'valid'])
        ->assertNotFound();

    $siblingBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $siblingWorld = [
        ...$world,
        'branch' => $siblingBranch,
        'supplier' => Supplier::factory()->create(['branch_id' => $siblingBranch->id]),
        'finished' => Product::factory()->create([
            'type' => 'finished_good',
            'branch_id' => $siblingBranch->id,
            'tracking_mode' => Product::TRACKING_NONE,
        ]),
        'warehouse' => Warehouse::factory()->create(['branch_id' => $siblingBranch->id]),
    ];
    $siblingOrder = subcontractReceiptOrder($siblingWorld);
    postJson("/api/subcontract-orders/{$siblingOrder->ulid}/receive", subcontractReceiptPayload($siblingWorld, $siblingOrder))
        ->assertNotFound();

    expect(GoodsReceipt::query()->count())->toBe(0);
});

test('produk, gudang, lot, dan bin di luar cakupan ditolak 422 seragam', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);
    $foreign = subcontractReceiptForeignWorld($world);

    $foreignZone = WarehouseZone::query()->create([
        'company_id' => $foreign['company']->id,
        'warehouse_id' => $foreign['warehouse']->id,
        'code' => 'ZON-EXT',
        'name' => 'Zona Luar',
        'zone_type' => 'storage',
        'is_active' => true,
    ]);
    $foreignBin = WarehouseBin::query()->create([
        'company_id' => $foreign['company']->id,
        'warehouse_id' => $foreign['warehouse']->id,
        'warehouse_zone_id' => $foreignZone->id,
        'code' => 'BIN-EXT',
        'bin_type' => 'storage',
        'pick_sequence' => 1,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ]);
    $foreignLot = ProductLot::query()->create([
        'branch_id' => $foreign['branch']->id,
        'company_id' => $foreign['company']->id,
        'product_id' => $foreign['finished']->id,
        'warehouse_id' => $foreign['warehouse']->id,
        'lot_number' => 'LOT-EXT-001',
        'qty_on_hand' => '10.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '1.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    $base = subcontractReceiptPayload($world, $order);
    $line = $base['items'][0];

    $cases = [
        ['warehouse_id' => $foreign['warehouse']->id],
        ['warehouse_bin_id' => $foreignBin->id],
        ['items' => [[...$line, 'product_id' => $foreign['finished']->id]]],
        ['items' => [[...$line, 'product_lot_id' => $foreignLot->id]]],
    ];

    foreach ($cases as $override) {
        postJson("/api/subcontract-orders/{$order->ulid}/receive", [...$base, ...$override])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'manufacturing.subcontract_receipt_item_invalid');
    }

    expect(GoodsReceipt::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('movement_type', 'goods_receipt')->count())->toBe(0);
});

test('status dan company pada payload ditolak validasi 422', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order, [
        'status' => 'completed',
        'company_id' => $world['company']->id + 999,
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status', 'company_id']);

    expect(GoodsReceipt::query()->count())->toBe(0);
});

test('delete guard order dan gudang yang sudah menerima barang menjadi 422 terlokalisasi', function () {
    $world = subcontractReceiptWorld();
    $order = subcontractReceiptOrder($world);

    postJson("/api/subcontract-orders/{$order->ulid}/receive", subcontractReceiptPayload($world, $order))
        ->assertCreated();

    deleteJson("/api/subcontract-orders/{$order->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.subcontract_order_has_goods_receipts');

    deleteJson("/api/warehouses/{$world['warehouse']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.warehouse_has_goods_receipts');

    deleteJson("/api/products/{$world['finished']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.product_in_use');
});
