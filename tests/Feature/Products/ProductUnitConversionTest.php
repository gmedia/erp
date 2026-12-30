<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockMovement;
use App\Models\SupplierReturn;
use App\Models\Unit;
use App\Services\Manufacturing\MrpSupplyReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('products');

beforeEach(function () {
    Sanctum::actingAs(createTestUserWithPermissions([
        'product', 'product.create', 'product.edit', 'unit',
        'purchase_order', 'purchase_order.create', 'purchase_order.edit',
        'goods_receipt', 'goods_receipt.create', 'supplier_return', 'supplier_return.create',
    ]), ['*']);
});

/**
 * Produk bersatuan stok buah dengan satuan tambahan dus isi 24.
 *
 * @return array{product: Product, piece: Unit, box: Unit}
 */
function boxedProduct(string $factor = '24'): array
{
    $piece = Unit::factory()->create(['name' => 'Buah']);
    $box = Unit::factory()->create(['name' => 'Dus']);
    $product = Product::factory()->create(['unit_id' => $piece->id]);
    $product->unitConversions()->create(['unit_id' => $box->id, 'factor' => $factor]);

    return ['product' => $product, 'piece' => $piece, 'box' => $box];
}

/** Akun persediaan dan GR/IR pada COA tahun 2026. */
function unitConversionAccounts(): void
{
    FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['status' => 'active']);

    foreach ([['11300', 'asset', 'debit'], ['21150', 'liability', 'credit']] as [$code, $type, $normal]) {
        Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }
}

/**
 * PO terkonfirmasi 10 dus @ 100.000 yang barisnya dibuat lewat API.
 *
 * @param  array{product: Product, piece: Unit, box: Unit}  $fixture
 */
function boxPurchaseOrder(array $fixture): PurchaseOrderItem
{
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    unitConversionOrderUpdate($order, $fixture['product']->id, $fixture['box']->id)->assertOk();
    $order->update(['status' => 'confirmed']);

    return $order->items()->firstOrFail();
}

function unitConversionOrderUpdate(PurchaseOrder $order, int $productId, int $unitId): TestResponse
{
    return putJson("/api/purchase-orders/{$order->ulid}", ['items' => [[
        'product_id' => $productId, 'unit_id' => $unitId, 'quantity' => 10, 'unit_price' => 100000,
    ]]]);
}

function receiveBoxes(PurchaseOrderItem $line, int $unitId, int $quantity = 10): TestResponse
{
    $order = $line->purchaseOrder;

    return postJson('/api/goods-receipts', [
        'purchase_order_id' => $order->id,
        'warehouse_id' => $order->warehouse_id,
        'receipt_date' => '2026-03-06',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $line->id, 'product_id' => $line->product_id, 'unit_id' => $unitId,
            'quantity_received' => $quantity, 'quantity_accepted' => $quantity, 'quantity_rejected' => 0, 'unit_price' => 100000,
        ]],
    ]);
}

it('menerima 10 dus isi 24 sebagai 240 buah dengan nilai persediaan sama dengan jurnal', function () {
    unitConversionAccounts();
    $fixture = boxedProduct();
    $line = boxPurchaseOrder($fixture);

    expect($line->conversion_factor)->toBe('24.0000');

    // Satuan yang dikirim diabaikan: penerimaan selalu mengikuti baris PO.
    $receipt = GoodsReceipt::query()->findOrFail(receiveBoxes($line, $fixture['piece']->id)->assertCreated()->json('data.id'));
    $item = $receipt->items()->firstOrFail();
    $movement = StockMovement::query()->where('reference_type', GoodsReceipt::class)->firstOrFail();
    $journal = $receipt->journalEntry()->firstOrFail();

    expect($item->unit_id)->toBe($fixture['box']->id)
        ->and($item->conversion_factor)->toBe('24.0000')
        ->and($movement->quantity_in)->toEqual('240.00')
        ->and($movement->balance_after)->toEqual('240.00')
        ->and($movement->unit_cost)->toEqual('4166.67')
        ->and(bcadd((string) $journal->lines()->sum('debit'), '0', 2))->toBe('1000000.00')
        ->and($line->fresh()->quantity_received)->toBe('10.00')
        ->and(abs(240 * 4166.67 - 1000000))->toBeLessThan(1);
});

it('meretur dalam dus mengurangi stok dalam buah dan menolak retur melebihi stok', function () {
    unitConversionAccounts();
    $fixture = boxedProduct();
    $line = boxPurchaseOrder($fixture);
    $receipt = GoodsReceipt::query()->findOrFail(receiveBoxes($line, $fixture['box']->id)->assertCreated()->json('data.id'));
    $receiptItem = $receipt->items()->firstOrFail();

    postJson('/api/supplier-returns', [
        'goods_receipt_id' => $receipt->id, 'purchase_order_id' => $receipt->purchase_order_id,
        'warehouse_id' => $receipt->warehouse_id, 'supplier_id' => $line->purchaseOrder->supplier_id,
        'return_date' => '2026-03-07', 'reason' => 'defective', 'status' => 'confirmed',
        'items' => [['goods_receipt_item_id' => $receiptItem->id, 'product_id' => $line->product_id, 'quantity_returned' => 2, 'unit_price' => 100000]],
    ])->assertCreated();

    $movement = StockMovement::query()->where('reference_type', SupplierReturn::class)->firstOrFail();

    expect($movement->quantity_out)->toEqual('48.00')
        ->and($movement->balance_after)->toEqual('192.00');
});

it('menyimpan faktor di dokumen sehingga perubahan isi di produk tidak mengubah dokumen lama', function () {
    unitConversionAccounts();
    $fixture = boxedProduct();
    $line = boxPurchaseOrder($fixture);

    $fixture['product']->unitConversions()->update(['factor' => '12']);
    receiveBoxes($line, $fixture['box']->id)->assertCreated();

    expect(GoodsReceiptItem::query()->firstOrFail()->conversion_factor)->toBe('24.0000')
        ->and(StockMovement::query()->firstOrFail()->quantity_in)->toEqual('240.00');
});

it('menolak satuan tak terdaftar hanya untuk produk yang punya satuan tambahan', function () {
    $fixture = boxedProduct();
    $other = Unit::factory()->create();
    $order = PurchaseOrder::factory()->create(['status' => 'draft']);

    unitConversionOrderUpdate($order, $fixture['product']->id, $other->id)
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.unit_id');

    unitConversionOrderUpdate($order, Product::factory()->create()->id, $other->id)->assertOk();
    expect($order->items()->firstOrFail()->conversion_factor)->toBe('1.0000');
});

it('membaca sisa PO dalam satuan stok untuk MRP', function () {
    $line = boxPurchaseOrder(boxedProduct());
    $pair = ['warehouse_id' => (int) $line->purchaseOrder->warehouse_id, 'product_id' => (int) $line->product_id];

    $snapshot = app(MrpSupplyReader::class)->snapshot([$pair], '2099-12-31');

    expect($snapshot[MrpSupplyReader::key(...array_values($pair))]['inbound_po'])->toBe('240.0000');
});

it('mengelola satuan tambahan lewat API produk', function () {
    ['piece' => $piece, 'box' => $box] = boxedProduct();
    $payload = [
        'code' => 'BRG-001', 'name' => 'Air Mineral 600 ml', 'type' => 'purchased_good',
        'product_category_id' => ProductCategory::factory()->create()->id, 'unit_id' => $piece->id,
        'cost' => 2500, 'selling_price' => 4000, 'billing_model' => 'one_time', 'status' => 'active',
    ];

    $ulid = postJson('/api/products', [...$payload, 'unit_conversions' => [['unit_id' => $box->id, 'factor' => '24']]])
        ->assertCreated()
        ->assertJsonPath('data.unit_conversions.0.unit_name', 'Dus')
        ->assertJsonPath('data.unit_conversions.0.factor', '24.0000')
        ->json('data.ulid');

    // Formulir Ubah memakai baris dari daftar: tanpa satuan tambahan di sini, menyimpan formulir akan menghapusnya.
    getJson('/api/products?search=BRG-001')->assertOk()->assertJsonPath('data.0.unit_conversions.0.unit_id', $box->id);

    // Tanpa kunci `unit_conversions`, satuan tambahan yang ada tidak berubah.
    putJson("/api/products/{$ulid}", ['name' => 'Air Mineral 600 ml Baru'])->assertOk()->assertJsonCount(1, 'data.unit_conversions');
    putJson("/api/products/{$ulid}", ['unit_conversions' => []])->assertOk()->assertJsonCount(0, 'data.unit_conversions');

    foreach ([
        'unit_conversions.0.unit_id' => [['unit_id' => $piece->id, 'factor' => 24]],
        'unit_conversions.0.factor' => [['unit_id' => $box->id, 'factor' => 0]],
        'unit_conversions.1.unit_id' => [['unit_id' => $box->id, 'factor' => 12], ['unit_id' => $box->id, 'factor' => 24]],
    ] as $field => $rows) {
        putJson("/api/products/{$ulid}", ['unit_conversions' => $rows])->assertStatus(422)->assertJsonValidationErrors($field);
    }
});

it('hanya menawarkan satuan milik produk pada pemilih satuan', function () {
    ['product' => $product, 'piece' => $piece, 'box' => $box] = boxedProduct();
    Unit::factory()->count(3)->create();

    $rows = collect(getJson("/api/units?product_id={$product->id}")->assertOk()->json('data'))->pluck('conversion_factor', 'id');
    expect($rows->all())->toEqualCanonicalizing([$piece->id => '1.0000', $box->id => '24.0000']);

    getJson("/api/units?product_id={$product->id}&stock_unit_only=1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $piece->id);
    getJson('/api/units')->assertOk()->assertJsonMissingPath('data.0.conversion_factor');
});
