<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Customer;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductPrice;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WarehousePickTask;
use App\Services\Manufacturing\MrpDemandReader;
use App\Services\StockReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-orders');

beforeEach(function () {
    Carbon::setTestNow('2026-01-20 09:00:00');
    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_quotation', 'sales_quotation.create', 'sales_quotation.edit', 'sales_quotation.convert',
        'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
        'delivery_order', 'delivery_order.create', 'delivery_order.edit', 'delivery_order.dispatch',
        'sales_return', 'sales_return.create', 'sales_return.edit', 'sales_return.confirm',
        'product_price', 'warehouse_pick_wave', 'warehouse_pick_wave.create', 'warehouse_pick_wave.release', 'warehouse_pick_wave.confirm_pick',
    ]), ['*']);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * Produk bersatuan stok Botol (harga pokok 2.500, harga jual 4.000) dengan satuan tambahan Dus, saldo awal, dan COA.
 *
 * @param  array<string, mixed>  $productAttributes
 * @return array{branch: Branch, warehouse: Warehouse, customer: Customer, product: Product, bottle: Unit, box: Unit, revenue: Account}
 */
function uomSellFixture(string $factor = '24', string $stock = '240', array $productAttributes = [], ?int $binId = null, ?Warehouse $warehouse = null): array
{
    $fiscalYear = FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = [];

    foreach ([['51000', 'expense', 'debit'], ['11300', 'asset', 'debit'], ['11200', 'asset', 'debit'], ['40100', 'revenue', 'credit']] as [$code, $type, $normal]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }

    $warehouse ??= Warehouse::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $bottle = Unit::factory()->create(['name' => 'Botol']);
    $box = Unit::factory()->create(['name' => 'Dus']);
    $product = Product::factory()->create([
        'type' => 'finished_good', 'status' => 'active', 'branch_id' => null, 'unit_id' => $bottle->id, 'cost' => 2500, 'selling_price' => 4000,
        ...$productAttributes,
    ]);
    $product->unitConversions()->create(['unit_id' => $box->id, 'factor' => $factor]);

    StockMovement::factory()->create([
        'product_id' => $product->id, 'warehouse_id' => $warehouse->id, 'warehouse_bin_id' => $binId, 'movement_type' => 'goods_receipt',
        'quantity_in' => $stock, 'quantity_out' => 0, 'balance_after' => $stock,
        'unit_cost' => '2500.00', 'average_cost_after' => '2500.00', 'moved_at' => Carbon::parse('2026-01-05'),
    ]);

    return [
        'branch' => $warehouse->branch, 'warehouse' => $warehouse, 'product' => $product, 'bottle' => $bottle, 'box' => $box, 'revenue' => $accounts['40100'],
        'customer' => Customer::factory()->create(['branch_id' => $warehouse->branch_id]),
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $line
 * @return array<string, mixed>
 */
function uomSellPayload(array $fixture, string $quantity, ?int $unitId = null, array $line = []): array
{
    return [
        'customer_id' => $fixture['customer']->id,
        'branch_id' => $fixture['branch']->id,
        'items' => [[
            'item_type' => 'stockable', 'product_id' => $fixture['product']->id, 'unit_id' => $unitId ?? $fixture['box']->id,
            'account_id' => $fixture['revenue']->id, 'quantity' => $quantity, ...$line,
        ]],
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $line
 */
function uomSellOrder(array $fixture, string $quantity, ?int $unitId = null, array $line = []): TestResponse
{
    return postJson('/api/sales-orders', [
        ...uomSellPayload($fixture, $quantity, $unitId, $line),
        'order_date' => '2026-01-10',
        'default_warehouse_id' => $fixture['warehouse']->id,
    ]);
}

/** @param  array<string, mixed>  $fixture */
function uomSellConfirmed(array $fixture, string $quantity, ?int $unitId = null): SalesOrderItem
{
    $ulid = uomSellOrder($fixture, $quantity, $unitId)->assertCreated()->json('data.ulid');
    postJson("/api/sales-orders/{$ulid}/confirm")->assertOk();

    return SalesOrder::query()->where('ulid', $ulid)->firstOrFail()->items()->firstOrFail();
}

/** @param  array<string, mixed>  $line */
function uomSellDraftDelivery(SalesOrderItem $item, int $warehouseId, string $quantity, array $line = [], string $date = '2026-01-15'): TestResponse
{
    return postJson('/api/delivery-orders', [
        'sales_order_id' => $item->sales_order_id, 'warehouse_id' => $warehouseId, 'delivery_date' => $date,
        'items' => [['sales_order_item_id' => $item->id, 'quantity_delivered' => $quantity, ...$line]],
    ]);
}

/** @param  array<string, mixed>  $fixture */
function uomSellDispatch(array $fixture, SalesOrderItem $item, string $quantity, string $date = '2026-01-15'): DeliveryOrderItem
{
    $ulid = uomSellDraftDelivery($item, $fixture['warehouse']->id, $quantity, date: $date)->assertCreated()->json('data.ulid');
    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();

    return DeliveryOrder::query()->where('ulid', $ulid)->firstOrFail()->items()->firstOrFail();
}

function uomSellReturn(DeliveryOrderItem $line, string $quantity): SalesReturn
{
    $ulid = postJson("/api/delivery-orders/{$line->deliveryOrder->ulid}/sales-returns", [
        'return_date' => '2026-01-18', 'reason' => 'Kemasan rusak',
        'items' => [['delivery_order_item_id' => $line->id, 'quantity' => $quantity]],
    ])->assertCreated()->json('data.ulid');
    postJson("/api/sales-returns/{$ulid}/confirm")->assertOk();

    return SalesReturn::query()->where('ulid', $ulid)->firstOrFail();
}

/** @param  array<string, mixed>  $fixture */
function uomSellBalance(array $fixture): string
{
    return (string) StockMovement::query()
        ->where('product_id', $fixture['product']->id)
        ->where('warehouse_id', $fixture['warehouse']->id)
        ->orderByDesc('moved_at')->orderByDesc('id')
        ->firstOrFail()->balance_after;
}

/** @param  array<string, mixed>  $fixture */
function uomSellAtp(array $fixture): string
{
    return app(StockReservationService::class)->availableToPromise($fixture['product']->id, $fixture['warehouse']->id);
}

/** Total debit jurnal terakhir milik satu dokumen. */
function uomSellJournalDebit(string $sourceType, int $sourceId): string
{
    $journal = JournalEntry::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->orderByDesc('id')->firstOrFail();

    return bcadd((string) $journal->lines()->sum('debit'), '0', 2);
}

it('menjual 3 dus isi 24: stok bergerak dalam botol, dokumen dan nilainya tetap dalam dus', function () {
    $fixture = uomSellFixture();
    $item = uomSellConfirmed($fixture, '3');
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    expect($item->conversion_factor)->toBe('24.0000')
        ->and($item->unit_price)->toBe('96000.00')
        ->and($item->line_total)->toBe('288000.00')
        ->and($reservation->reserved_qty)->toBe('72.00')
        ->and(uomSellAtp($fixture))->toBe('168.00');

    $line = uomSellDispatch($fixture, $item, '3');
    $movement = StockMovement::query()->where('movement_type', 'sales')->firstOrFail();

    expect($movement->quantity_out)->toEqual('72.00')
        ->and(uomSellBalance($fixture))->toEqual('168.00')
        ->and($line->unit_id)->toBe($fixture['box']->id)
        ->and($line->quantity_delivered)->toBe('3.00')
        ->and($line->unit_cost)->toBe('2500.00')
        ->and($line->cogs_amount)->toBe('180000.00')
        ->and(uomSellJournalDebit(DeliveryOrder::class, $line->delivery_order_id))->toBe('180000.00')
        ->and($item->refresh()->delivered_quantity)->toBe('3.00')
        ->and($item->salesOrder->status)->toBe(SalesOrder::STATUS_DELIVERED)
        ->and($reservation->refresh()->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and(uomSellAtp($fixture))->toBe('168.00');

    postJson("/api/sales-orders/{$item->salesOrder->ulid}/create-invoice")->assertSuccessful();
    $invoiceLine = CustomerInvoiceItem::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    expect((string) $invoiceLine->quantity)->toBe('3.00')
        ->and($invoiceLine->unit_id)->toBe($fixture['box']->id)
        ->and((string) $invoiceLine->unit_price)->toBe('96000.00')
        ->and((string) $invoiceLine->line_total)->toBe('288000.00');

    $return = uomSellReturn($line, '1');
    $returnLine = $return->items()->firstOrFail();
    $inbound = StockMovement::query()->where('movement_type', 'sales_return')->firstOrFail();

    expect($returnLine->unit_id)->toBe($fixture['box']->id)
        ->and($returnLine->conversion_factor)->toBe('24.0000')
        ->and($returnLine->unit_cost)->toBe('2500.00')
        ->and($returnLine->cogs_amount)->toBe('60000.00')
        ->and($returnLine->line_total)->toBe('96000.00')
        ->and($inbound->quantity_in)->toEqual('24.00')
        ->and($inbound->unit_cost)->toEqual('2500.00')
        ->and(uomSellJournalDebit(SalesReturn::class, $return->id))->toBe('60000.00')
        ->and(uomSellBalance($fixture))->toEqual('192.00');

    // Batas retur tetap dalam dus: 3 terkirim, 1 sudah kembali.
    postJson("/api/delivery-orders/{$line->deliveryOrder->ulid}/sales-returns", [
        'return_date' => '2026-01-18', 'reason' => 'Kemasan rusak', 'items' => [['delivery_order_item_id' => $line->id, 'quantity' => 3]],
    ])->assertUnprocessable();

    postJson("/api/sales-returns/{$return->ulid}/cancel")->assertOk();
    expect(uomSellBalance($fixture))->toEqual('168.00');
});

it('membatalkan surat jalan terkirim mengembalikan 72 botol beserta reservasinya', function () {
    $fixture = uomSellFixture();
    $item = uomSellConfirmed($fixture, '3');
    $line = uomSellDispatch($fixture, $item, '3');

    postJson("/api/delivery-orders/{$line->deliveryOrder->ulid}/cancel")->assertOk();
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    expect(uomSellBalance($fixture))->toEqual('240.00')
        ->and($reservation->fulfilled_qty)->toBe('0.00')
        ->and($reservation->remainingQty())->toBe('72.00')
        ->and($reservation->status)->toBe(StockReservation::STATUS_ACTIVE)
        ->and(uomSellAtp($fixture))->toBe('168.00')
        ->and($item->refresh()->delivered_quantity)->toBe('0.00');
});

it('memenuhi reservasi dari dua pengiriman parsial', function () {
    $fixture = uomSellFixture();
    $item = uomSellConfirmed($fixture, '3');
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    uomSellDispatch($fixture, $item, '1');
    expect($reservation->refresh()->remainingQty())->toBe('48.00')
        ->and($item->salesOrder->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_DELIVERED);

    uomSellDraftDelivery($item, $fixture['warehouse']->id, '3')->assertUnprocessable();

    uomSellDispatch($fixture, $item, '2');
    expect($reservation->refresh()->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and(uomSellBalance($fixture))->toEqual('168.00');
});

it('tidak menyisakan reservasi dan tidak gagal kirim karena pembulatan isi pecahan', function () {
    // 1 dus = 2,5 botol dan stok pas 2,5. Bila tiap pengiriman dibulatkan sendiri: 0,83 + 0,83 + 0,85 = 2,51 > stok.
    $fixture = uomSellFixture('2.5', '2.50');
    $item = uomSellConfirmed($fixture, '1');
    $lines = array_map(fn (string $quantity): DeliveryOrderItem => uomSellDispatch($fixture, $item, $quantity), ['0.33', '0.33', '0.34']);
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();
    $moved = StockMovement::query()->where('movement_type', 'sales')->orderBy('id')->pluck('quantity_out')->map(fn ($quantity): string => (string) $quantity)->all();

    expect($moved)->toEqual(['0.83', '0.82', '0.85'])
        ->and($reservation->remainingQty())->toBe('0.00')
        ->and($reservation->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and($item->refresh()->delivered_quantity)->toBe('1.00')
        ->and(uomSellBalance($fixture))->toEqual('0.00');

    // Retur penuh mengembalikan persis yang keluar (0,82), bukan 0,33 x 2,5 = 0,83.
    $return = uomSellReturn($lines[1], '0.33');

    expect(uomSellBalance($fixture))->toEqual('0.82')
        ->and($return->items()->firstOrFail()->cogs_amount)->toBe($lines[1]->cogs_amount)
        ->and($lines[1]->cogs_amount)->toBe('2050.00');
});

it('mengembalikan reservasi sebesar yang benar-benar keluar saat pengiriman pecahan dibatalkan', function () {
    $fixture = uomSellFixture('2.5', '2.50');
    $item = uomSellConfirmed($fixture, '1');
    $first = uomSellDispatch($fixture, $item, '0.33');
    uomSellDispatch($fixture, $item, '0.33');

    postJson("/api/delivery-orders/{$first->deliveryOrder->ulid}/cancel")->assertOk();
    // Pembalik stok bertanggal hari ini (20 Januari), jadi pengiriman pengganti harus sesudahnya.
    uomSellDispatch($fixture, $item, '0.67', '2026-01-21');
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    expect($reservation->remainingQty())->toBe('0.00')
        ->and($item->refresh()->delivered_quantity)->toBe('1.00')
        ->and(uomSellBalance($fixture))->toEqual('0.00');
});

it('menilai kecukupan stok dalam satuan stok', function () {
    $fixture = uomSellFixture();
    $ulid = uomSellOrder($fixture, '11')->assertCreated()->json('data.ulid');

    postJson("/api/sales-orders/{$ulid}/confirm")->assertUnprocessable()->assertJsonValidationErrors('items');
    expect(StockReservation::query()->count())->toBe(0);

    uomSellConfirmed($fixture, '10');
    expect(uomSellAtp($fixture))->toBe('0.00');
});

it('memilih tier daftar harga dari jumlah stok lalu mengalikan harganya dengan isi satuan', function () {
    $fixture = uomSellFixture();
    ProductPrice::factory()->create([
        'product_id' => $fixture['product']->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '3800.00', 'min_qty' => 50,
        'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);

    // 3 dus = 72 botol memenuhi minimal 50; 2 dus = 48 botol belum.
    uomSellOrder($fixture, '3')->assertCreated()->assertJsonPath('data.items.0.unit_price', '91200.00')->assertJsonPath('data.items.0.price_source', 'price_list');
    uomSellOrder($fixture, '2')->assertCreated()->assertJsonPath('data.items.0.unit_price', '96000.00');
    uomSellOrder($fixture, '3', $fixture['bottle']->id)->assertCreated()->assertJsonPath('data.items.0.unit_price', '4000.00');

    $query = ['product_id' => $fixture['product']->id, 'branch_id' => $fixture['branch']->id, 'transaction_date' => '2026-01-10', 'quantity' => 3];

    getJson('/api/product-prices/resolve?' . http_build_query([...$query, 'unit_id' => $fixture['box']->id]))->assertOk()->assertJsonPath('data.unit_price', '91200.00');
    getJson('/api/product-prices/resolve?' . http_build_query($query))->assertOk()->assertJsonPath('data.unit_price', '4000.00');
});

it('membulatkan harga satuan tambahan ke dua desimal', function () {
    $fixture = uomSellFixture('2.5', '100', ['selling_price' => '3333.33']);

    uomSellOrder($fixture, '1')->assertCreated()->assertJsonPath('data.items.0.unit_price', '8333.33');
});

it('tidak mengubah harga yang diketik pengguna', function () {
    uomSellOrder(uomSellFixture(), '3', null, ['unit_price' => 95000])
        ->assertCreated()
        ->assertJsonPath('data.items.0.unit_price', '95000.00')
        ->assertJsonPath('data.items.0.price_source', 'manual_override')
        ->assertJsonPath('data.items.0.conversion_factor', '24.0000')
        ->assertJsonPath('data.grand_total', '285000.00');
});

it('membaca tanda termasuk pajak dari tier jumlah stok untuk harga dari daftar harga', function () {
    $fixture = uomSellFixture();
    $group = TaxGroup::factory()->create();
    TaxRule::factory()->create([
        'tax_group_id' => $group->id, 'tax_type' => 'ppn_output', 'rate_percent' => 11, 'dpp_multiplier' => 1, 'is_inclusive' => false,
        'is_withholding' => false, 'effective_from' => '2025-01-01', 'effective_to' => null, 'is_active' => true,
    ]);
    ProductPrice::factory()->create([
        'product_id' => $fixture['product']->id, 'customer_category_id' => null, 'branch_id' => null, 'price' => '3800.00', 'min_qty' => 50,
        'is_tax_inclusive' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);

    // 3 dus = 72 botol masuk tier termasuk pajak, jadi PPN tidak ditambahkan lagi ke 273.600.
    uomSellOrder($fixture, '3', null, ['unit_price' => 91200, 'price_source' => 'price_list', 'tax_group_id' => $group->id])
        ->assertCreated()
        ->assertJsonPath('data.items.0.is_tax_inclusive', true)
        ->assertJsonPath('data.grand_total', '273600.00');
});

it('menyalin satuan dan isinya dari penawaran sampai surat jalan walau isi di produk berubah', function () {
    $fixture = uomSellFixture();
    $quotation = postJson('/api/sales-quotations', [...uomSellPayload($fixture, '3'), 'quotation_date' => '2026-01-10'])
        ->assertCreated()
        ->assertJsonPath('data.items.0.conversion_factor', '24.0000')
        ->assertJsonPath('data.items.0.unit_price', '96000.00')
        ->json('data.ulid');

    SalesQuotation::query()->where('ulid', $quotation)->update(['status' => SalesQuotation::STATUS_APPROVED]);
    $fixture['product']->unitConversions()->update(['factor' => '12']);

    postJson("/api/sales-quotations/{$quotation}/convert-to-order")->assertSuccessful();
    $order = SalesOrder::query()->whereNotNull('sales_quotation_id')->firstOrFail();
    $order->update(['default_warehouse_id' => $fixture['warehouse']->id]);
    postJson("/api/sales-orders/{$order->ulid}/confirm")->assertOk();
    $item = $order->items()->firstOrFail();

    expect($item->conversion_factor)->toBe('24.0000')
        ->and(StockReservation::query()->firstOrFail()->reserved_qty)->toBe('72.00');

    // Satuan lain dari klien diabaikan: baris surat jalan selalu mengikuti baris pesanan.
    $ulid = uomSellDraftDelivery($item, $fixture['warehouse']->id, '1', ['unit_id' => $fixture['bottle']->id])
        ->assertCreated()
        ->assertJsonPath('data.items.0.unit.id', $fixture['box']->id)
        ->assertJsonPath('data.items.0.conversion_factor', '24.0000')
        ->json('data.ulid');
    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();

    expect(uomSellBalance($fixture))->toEqual('216.00');
});

it('mempertahankan isi satuan saat draf disimpan ulang, dan memakai isi terbaru bila harganya berubah', function () {
    $fixture = uomSellFixture();
    $order = uomSellOrder($fixture, '3')->assertCreated()->json('data.ulid');
    $quotation = postJson('/api/sales-quotations', [...uomSellPayload($fixture, '3'), 'quotation_date' => '2026-01-10'])->assertCreated()->json('data.ulid');
    $fixture['product']->unitConversions()->update(['factor' => '12']);

    // Formulir mengirim ulang semua baris walau yang diubah hanya kepala dokumen.
    foreach (["/api/sales-orders/{$order}", "/api/sales-quotations/{$quotation}"] as $url) {
        putJson($url, uomSellPayload($fixture, '3', null, ['unit_price' => 96000]))
            ->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertJsonPath('data.items.0.conversion_factor', '24.0000');
        putJson($url, uomSellPayload($fixture, '3', null, ['unit_price' => 48000]))
            ->assertOk()
            ->assertJsonPath('data.items.0.conversion_factor', '12.0000');
    }

    // Satuan yang sudah dihapus dari produk tidak mengunci draf lama.
    $fixture['product']->unitConversions()->delete();
    $fixture['product']->unitConversions()->create(['unit_id' => Unit::factory()->create()->id, 'factor' => '6']);
    putJson("/api/sales-orders/{$order}", uomSellPayload($fixture, '3', null, ['unit_price' => 48000]))
        ->assertOk()
        ->assertJsonPath('data.items.0.conversion_factor', '12.0000');
});

it('menolak satuan yang tidak terdaftar untuk produk', function () {
    $fixture = uomSellFixture();
    $other = Unit::factory()->create();

    uomSellOrder($fixture, '1', $other->id)->assertUnprocessable()->assertJsonValidationErrors('items.0.unit_id');
    postJson('/api/sales-quotations', [...uomSellPayload($fixture, '1', $other->id), 'quotation_date' => '2026-01-10'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items.0.unit_id');

    expect(SalesOrder::query()->count())->toBe(0)->and(SalesQuotation::query()->count())->toBe(0);
});

it('tidak mengubah angka dokumen yang memakai satuan stok', function () {
    $fixture = uomSellFixture();
    $item = uomSellConfirmed($fixture, '3', $fixture['bottle']->id);
    $reservation = StockReservation::query()->where('sales_order_item_id', $item->id)->firstOrFail();

    expect($item->conversion_factor)->toBe('1.0000')
        ->and($item->unit_price)->toBe('4000.00')
        ->and($reservation->reserved_qty)->toBe('3.00');

    $line = uomSellDispatch($fixture, $item, '3');
    uomSellReturn($line, '1');

    expect($line->cogs_amount)->toBe('7500.00')
        ->and($reservation->refresh()->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and(uomSellBalance($fixture))->toEqual('238.00');
});

it('menolak pengiriman produk berserial yang tidak bulat dalam satuan stok', function () {
    $fixture = uomSellFixture('2.5', '10', ['tracking_mode' => Product::TRACKING_SERIAL]);
    $item = uomSellConfirmed($fixture, '1');
    $ulid = uomSellDraftDelivery($item, $fixture['warehouse']->id, '1')->assertCreated()->json('data.ulid');

    postJson("/api/delivery-orders/{$ulid}/dispatch")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'wms.serial_quantity_must_be_integer');
    expect(uomSellBalance($fixture))->toEqual('10.00');
});

it('merencanakan bin dan tugas picking dalam satuan stok tanpa mengubah jumlah di surat jalan', function () {
    [, , , $warehouse, $bin] = wmsPickFixture();
    $fixture = uomSellFixture('24', '72', [], $bin->id, $warehouse);
    $item = uomSellConfirmed($fixture, '3');

    $ulid = uomSellDraftDelivery($item, $warehouse->id, '3', ['warehouse_bin_id' => $bin->id])->assertCreated()->json('data.ulid');
    $delivery = DeliveryOrder::query()->where('ulid', $ulid)->firstOrFail();

    $wave = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id, 'picking_mode' => 'wave', 'delivery_order_ids' => [$delivery->id],
    ])->assertCreated()->json('data.ulid');
    $task = WarehousePickTask::query()->firstOrFail();

    expect($task->requested_qty)->toBe('72.0000');

    postJson("/api/warehouse-pick-waves/{$wave}/release")->assertOk();
    postJson("/api/warehouse-pick-waves/{$wave}/tasks/{$task->ulid}/confirm-pick", ['picked_qty' => '72'])->assertOk();
    expect($delivery->items()->firstOrFail()->quantity_delivered)->toBe('3.00');

    postJson("/api/delivery-orders/{$ulid}/dispatch")->assertOk();
    expect(StockMovement::query()->where('movement_type', 'sales')->firstOrFail()->quantity_out)->toEqual('72.00');
});

it('menilai saldo bin dalam satuan stok', function () {
    [, , , $warehouse, $bin] = wmsPickFixture();
    $fixture = uomSellFixture('24', '240', [], null, $warehouse);
    StockMovement::query()->where('product_id', $fixture['product']->id)->update(['warehouse_bin_id' => $bin->id, 'quantity_in' => 48]);
    $item = uomSellConfirmed($fixture, '3');

    // Bin berisi 48 botol: cukup untuk 2 dus, tidak cukup untuk 3 dus.
    uomSellDraftDelivery($item, $warehouse->id, '3', ['auto_allocate_bin' => true])->assertUnprocessable();
    uomSellDraftDelivery($item, $warehouse->id, '2', ['auto_allocate_bin' => true])
        ->assertCreated()
        ->assertJsonPath('data.items.0.warehouse_bin_id', $bin->id);
});

it('membaca kebutuhan pesanan untuk MRP dalam satuan stok', function () {
    $fixture = uomSellFixture();
    $order = SalesOrder::factory()->create(['branch_id' => $fixture['branch']->id, 'status' => SalesOrder::STATUS_PARTIALLY_DELIVERED, 'expected_delivery_date' => null]);
    $item = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id, 'product_id' => $fixture['product']->id, 'warehouse_id' => $fixture['warehouse']->id,
        'unit_id' => $fixture['box']->id, 'conversion_factor' => '24', 'quantity' => '5', 'delivered_quantity' => '1',
    ]);
    StockReservation::factory()->create([
        'sales_order_id' => $order->id, 'sales_order_item_id' => $item->id, 'product_id' => $item->product_id, 'warehouse_id' => $item->warehouse_id,
        'reserved_qty' => '48',
    ]);

    // (5 - 1) dus x 24 = 96 botol, dikurangi 48 yang sudah dipesan dari stok.
    expect(app(MrpDemandReader::class)->unreservedSalesOrderDemand('2026-12-31', [$fixture['warehouse']->id]))
        ->toBe([['warehouse_id' => $fixture['warehouse']->id, 'product_id' => $fixture['product']->id, 'quantity' => '48.0000']]);
});
