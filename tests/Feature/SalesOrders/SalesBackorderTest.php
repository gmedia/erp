<?php

use App\Actions\Manufacturing\CalculateMrpPlanAction;
use App\Actions\SalesOrders\FillSalesBackordersAction;
use App\Http\Resources\SalesOrderResource;
use App\Jobs\SalesOrders\FillSalesBackordersJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosRefund;
use App\Models\PosRefundItem;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\AvailableToPromiseCalculator;
use App\Services\Inventory\SalesOrderShortageReader;
use App\Services\StockPostingService;
use App\Services\StockReservationService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-orders');

beforeEach(function () {
    Carbon::setTestNow('2026-01-20 09:00:00');
    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
        'delivery_order', 'delivery_order.create', 'delivery_order.edit', 'delivery_order.dispatch',
        'sales_return', 'sales_return.create', 'sales_return.edit', 'sales_return.confirm',
        'warehouse_pick_wave', 'warehouse_pick_wave.create', 'admin_setting', 'admin_setting.edit',
    ]), ['*']);
    Setting::set('sales_backorder_enabled', true);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @return array{warehouse: Warehouse, product: Product, customer: Customer, revenue: Account, user: User}
 */
function backorderWorld(string $stock = '10', ?Warehouse $warehouse = null, array $product = []): array
{
    $year = FiscalYear::factory()->create(['name' => '2026', 'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'status' => 'open']);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $year->id, 'status' => 'active']);
    $accounts = [];

    foreach ([['51000', 'expense', 'debit'], ['11300', 'asset', 'debit'], ['11200', 'asset', 'debit'], ['40100', 'revenue', 'credit']] as [$code, $type, $normal]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
    }

    $warehouse ??= Warehouse::factory()->create(['branch_id' => Branch::factory()->create()->id]);
    $world = [
        'warehouse' => $warehouse,
        'product' => Product::factory()->create([
            'name' => 'Air Mineral', 'type' => 'finished_good', 'status' => 'active', 'branch_id' => null,
            'unit_id' => Unit::factory()->create(['name' => 'Botol'])->id, ...$product,
        ]),
        'customer' => Customer::factory()->create(['branch_id' => $warehouse->branch_id]),
        'revenue' => $accounts['40100'],
        'user' => User::factory()->create(),
    ];

    if (bccomp($stock, '0', 2) > 0) {
        backorderReceive($world, $stock);
    }

    return $world;
}

/**
 * Penerimaan barang terkonfirmasi, diposting seperti GoodsReceiptController: transaksi, movement, lalu saldo.
 *
 * @param  array<string, mixed>  $world
 */
function backorderReceive(array $world, string $quantity, ?Warehouse $warehouse = null): GoodsReceipt
{
    $receipt = GoodsReceipt::factory()->create([
        'warehouse_id' => ($warehouse ?? $world['warehouse'])->id, 'receipt_date' => '2026-01-05', 'status' => 'confirmed',
    ]);
    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $receipt->id, 'product_id' => $world['product']->id,
        'quantity_received' => $quantity, 'quantity_accepted' => $quantity, 'quantity_rejected' => 0, 'unit_price' => 1000,
    ]);
    DB::transaction(fn () => app(StockPostingService::class)->postGoodsReceipt($receipt));

    return $receipt;
}

/**
 * @param  array<string, mixed>  $world
 * @param  list<string>  $quantities  satu baris per jumlah
 * @param  array<string, mixed>  $line
 */
function backorderDraft(array $world, array $quantities, array $line = [], array $order = []): SalesOrder
{
    $order = SalesOrder::factory()->create([
        'branch_id' => $world['warehouse']->branch_id, 'customer_id' => $world['customer']->id,
        'default_warehouse_id' => $world['warehouse']->id, 'order_date' => '2026-01-10', 'status' => SalesOrder::STATUS_DRAFT, ...$order,
    ]);

    foreach ($quantities as $index => $quantity) {
        SalesOrderItem::factory()->create([
            'sales_order_id' => $order->id, 'product_id' => $world['product']->id, 'warehouse_id' => null, 'account_id' => $world['revenue']->id,
            'quantity' => $quantity, 'unit_price' => '4000.00', 'line_total' => bcmul($quantity, '4000', 2),
            // Urutan tampil dibalik supaya terbukti pembagian stok memakai id, bukan urutan tampil.
            'sort_order' => count($quantities) - $index, ...$line,
        ]);
    }

    return $order;
}

/**
 * Tiap konfirmasi memajukan jam satu menit, jadi giliran pesanan mengikuti urutan pemanggilan.
 *
 * @param  array<string, mixed>  $world
 * @param  list<string>  $quantities
 */
function backorderConfirmed(array $world, array $quantities, array $line = [], array $order = []): SalesOrder
{
    $draft = backorderDraft($world, $quantities, $line, $order);
    Carbon::setTestNow(Carbon::now()->addMinute());
    postJson("/api/sales-orders/{$draft->ulid}/confirm")->assertOk();

    return $draft->refresh();
}

/** @return list<array{0: string, 1: string}> [dipesankan bersih, kurang] per baris, urut id, dibaca dari API */
function backorderState(SalesOrder $order): array
{
    $items = collect(getJson("/api/sales-orders/{$order->ulid}")->assertOk()->json('data.items'))->sortBy('id');

    return $items->map(fn (array $item): array => [
        bcadd((string) StockReservation::query()->where('sales_order_item_id', $item['id'])->sum(DB::raw('reserved_qty - released_qty')), '0', 2),
        $item['shortage_stock_quantity'],
    ])->values()->all();
}

/** @param  array<string, mixed>  $world */
function backorderAtp(array $world, ?Warehouse $warehouse = null): string
{
    return app(StockReservationService::class)->availableToPromise($world['product']->id, ($warehouse ?? $world['warehouse'])->id);
}

/** @param  array<string, mixed>  $world */
function backorderDelivery(array $world, SalesOrder $order, string $quantity, ?Warehouse $warehouse = null, int $line = 0): string
{
    return postJson('/api/delivery-orders', [
        'sales_order_id' => $order->id, 'warehouse_id' => ($warehouse ?? $world['warehouse'])->id, 'delivery_date' => Carbon::now()->toDateString(),
        'items' => [['sales_order_item_id' => SalesOrderItem::query()->where('sales_order_id', $order->id)->orderBy('id')->pluck('id')[$line], 'quantity_delivered' => $quantity]],
    ])->assertCreated()->json('data.ulid');
}

/** @param  array<string, mixed>  $world */
function backorderDispatch(array $world, SalesOrder $order, string $quantity, ?Warehouse $warehouse = null, int $line = 0): TestResponse
{
    return postJson('/api/delivery-orders/' . backorderDelivery($world, $order, $quantity, $warehouse, $line) . '/dispatch');
}

test('nonaktif sejak instalasi: pesanan melebihi stok tetap ditolak tanpa reservasi', function () {
    Setting::query()->where('key', 'sales_backorder_enabled')->delete();
    (require database_path('migrations/2027_06_13_000100_add_sales_backorder_enabled_setting.php'))->up();
    expect(Setting::get('sales_backorder_enabled'))->toBeFalse();

    $world = backorderWorld();
    $order = backorderDraft($world, ['25']);

    postJson("/api/sales-orders/{$order->ulid}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('errors.items.0', __('sales_orders.insufficient_stock'));
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_DRAFT)
        ->and(StockReservation::query()->count())->toBe(0);
});

test('stok 10 dan pesanan 25: terisi bertahap dan sisanya tersedia untuk pesanan lain', function () {
    $world = backorderWorld();
    $order = backorderConfirmed($world, ['25']);
    expect(backorderState($order))->toBe([['10.00', '15.00']])->and(backorderAtp($world))->toBe('0.00');

    backorderReceive($world, '8');
    expect(backorderState($order))->toBe([['18.00', '7.00']])->and(backorderAtp($world))->toBe('0.00');

    backorderReceive($world, '20');
    expect(backorderState($order))->toBe([['25.00', '0.00']])
        ->and(backorderAtp($world))->toBe('13.00')
        ->and(StockReservation::query()->where('sales_order_id', $order->id)->count())->toBe(1);

    // Sapuan berikutnya tidak menambah apa pun.
    artisan('sales-backorders:fill')->assertSuccessful();
    expect(backorderState($order))->toBe([['25.00', '0.00']])->and(backorderAtp($world))->toBe('13.00');
});

test('tanpa stok sama sekali pesanan tetap terkonfirmasi dan reservasi baru dibuat saat barang masuk', function () {
    $world = backorderWorld('0');
    $order = backorderConfirmed($world, ['5']);
    expect(StockReservation::query()->count())->toBe(0)->and(backorderState($order))->toBe([['0.00', '5.00']]);

    backorderReceive($world, '3');
    $reservation = StockReservation::query()->firstOrFail();
    expect(backorderState($order))->toBe([['3.00', '2.00']])
        ->and($reservation->only(['company_id', 'branch_id', 'warehouse_id', 'status']))->toBe([
            'company_id' => $order->company_id, 'branch_id' => $order->branch_id, 'warehouse_id' => $world['warehouse']->id, 'status' => 'active',
        ]);
});

test('beberapa baris produk yang sama dibagi menurut id baris dan tidak melebihi stok', function () {
    $world = backorderWorld();
    $order = backorderConfirmed($world, ['6', '6', '3']);
    expect(backorderState($order))->toBe([['6.00', '0.00'], ['4.00', '2.00'], ['0.00', '3.00']])->and(backorderAtp($world))->toBe('0.00');

    backorderReceive($world, '4');
    expect(backorderState($order))->toBe([['6.00', '0.00'], ['6.00', '0.00'], ['2.00', '1.00']])->and(backorderAtp($world))->toBe('0.00');
});

test('stok masuk mengisi pesanan yang paling lama dikonfirmasi, lalu id terkecil', function () {
    $world = backorderWorld('0');
    $lateDraft = backorderDraft($world, ['5']);
    $first = backorderConfirmed($world, ['5']);
    $sameTimeB = backorderDraft($world, ['5']);
    $sameTimeC = backorderDraft($world, ['5']);
    Carbon::setTestNow(Carbon::now()->addMinute());
    postJson("/api/sales-orders/{$sameTimeC->ulid}/confirm")->assertOk();
    postJson("/api/sales-orders/{$sameTimeB->ulid}/confirm")->assertOk();
    Carbon::setTestNow(Carbon::now()->addMinute());
    postJson("/api/sales-orders/{$lateDraft->ulid}/confirm")->assertOk();

    backorderReceive($world, '12');

    expect(backorderState($first))->toBe([['5.00', '0.00']])
        ->and(backorderState($sameTimeB))->toBe([['5.00', '0.00']])
        ->and(backorderState($sameTimeC))->toBe([['2.00', '3.00']])
        ->and(backorderState($lateDraft))->toBe([['0.00', '5.00']]);
});

test('pesanan baru tidak mendahului kekurangan lama yang belum sempat diisi', function () {
    $world = backorderWorld('0');
    $old = backorderConfirmed($world, ['8']);

    Queue::fake();
    backorderReceive($world, '10');
    $new = backorderConfirmed($world, ['10']);
    expect(backorderState($new))->toBe([['2.00', '8.00']]);

    app(FillSalesBackordersAction::class)->execute($world['product']->id, $world['warehouse']->id);
    expect(backorderState($old))->toBe([['8.00', '0.00']])->and(backorderState($new))->toBe([['2.00', '8.00']]);
});

test('setiap jalur stok masuk mengisi kekurangan', function (Closure $stockIn) {
    $world = backorderWorld('0');
    $order = backorderConfirmed($world, ['10']);

    DB::transaction(fn () => $stockIn($world, app(StockPostingService::class)));

    expect(backorderState($order))->toBe([['4.00', '6.00']]);
})->with([
    'penerimaan subkontrak' => [function (array $world, StockPostingService $stock): void {
        $receipt = GoodsReceipt::factory()->create(['warehouse_id' => $world['warehouse']->id, 'receipt_date' => '2026-01-15', 'status' => 'confirmed']);
        GoodsReceiptItem::factory()->create(['goods_receipt_id' => $receipt->id, 'product_id' => $world['product']->id, 'quantity_accepted' => 4, 'unit_price' => 1000]);
        $stock->postSubcontractFinishedGoodsReceipt($receipt);
    }],
    'penyesuaian masuk' => [function (array $world, StockPostingService $stock): void {
        $adjustment = StockAdjustment::factory()->create(['warehouse_id' => $world['warehouse']->id, 'adjustment_date' => '2026-01-15', 'status' => 'approved', 'inventory_stocktake_id' => null]);
        StockAdjustmentItem::factory()->create(['stock_adjustment_id' => $adjustment->id, 'product_id' => $world['product']->id, 'quantity_adjusted' => 4, 'unit_cost' => 1000]);
        $stock->postStockAdjustment($adjustment);
    }],
    'saldo awal' => [function (array $world, StockPostingService $stock): void {
        $stock->postOpeningBalance($world['product'], $world['warehouse']->id, null, '4', '1000', Carbon::parse('2026-01-15'), 'opening', 1, 'SA-0001', 1, 'opening_items');
    }],
    'terima transfer' => [function (array $world, StockPostingService $stock): void {
        $transfer = StockTransfer::factory()->create(['to_warehouse_id' => $world['warehouse']->id, 'transfer_date' => '2026-01-14', 'received_at' => '2026-01-15', 'status' => 'received']);
        StockTransferItem::factory()->create(['stock_transfer_id' => $transfer->id, 'product_id' => $world['product']->id, 'quantity' => 4, 'quantity_received' => 4]);
        $stock->postStockTransferReceive($transfer);
    }],
    'hasil produksi' => [function (array $world, StockPostingService $stock): void {
        $order = ProductionOrder::factory()->create([
            'product_id' => $world['product']->id, 'branch_id' => $world['warehouse']->branch_id, 'company_id' => $world['warehouse']->branch->company_id,
            'target_warehouse_id' => $world['warehouse']->id, 'status' => 'in_progress', 'material_cost' => 4000,
        ]);
        $stock->postProductionOutput($order, '2026-01-15', '4');
    }],
    'pembatalan transaksi kasir' => [function (array $world, StockPostingService $stock): void {
        $line = (new PosOrderItem)->forceFill(['id' => 1, 'product_id' => $world['product']->id, 'allocated_quantity' => '4', 'unit_cost_snapshot' => '1000']);
        $order = (new PosOrder)->forceFill(['id' => 1, 'order_number' => 'POS-0001', 'warehouse_id' => $world['warehouse']->id]);
        $order->setRelation('items', new EloquentCollection([$line->setRelation('product', $world['product'])]));
        $stock->postPosVoidReturn($order, $world['user']->id, '2026-01-20');
    }],
    'retur kasir' => [function (array $world, StockPostingService $stock): void {
        $orderLine = (new PosOrderItem)->forceFill(['id' => 1, 'product_id' => $world['product']->id, 'unit_cost_snapshot' => '1000']);
        $line = (new PosRefundItem)->forceFill(['id' => 1, 'product_id' => $world['product']->id, 'quantity' => '4']);
        $line->setRelation('orderItem', $orderLine->setRelation('product', $world['product']));
        $refund = (new PosRefund)->forceFill([
            'id' => 1, 'refund_number' => 'RF-0001', 'warehouse_id' => $world['warehouse']->id, 'effective_posting_date' => '2026-01-20', 'created_by' => $world['user']->id,
        ]);
        $stock->postPosRefundReturn($refund->setRelation('items', new EloquentCollection([$line])), [1 => '4']);
    }],
]);

test('retur penjualan mengisi pesanan berikutnya tanpa membuat pesanan asalnya tampak kurang', function () {
    $world = backorderWorld('4');
    $delivered = backorderConfirmed($world, ['4']);
    $waiting = backorderConfirmed($world, ['3']);
    $deliveryUlid = backorderDispatch($world, $delivered, '4')->assertOk()->json('data.ulid');
    $line = DeliveryOrder::query()->where('ulid', $deliveryUlid)->firstOrFail()->items()->firstOrFail();

    $return = postJson("/api/delivery-orders/{$deliveryUlid}/sales-returns", [
        'return_date' => '2026-01-20', 'reason' => 'Kemasan rusak', 'items' => [['delivery_order_item_id' => $line->id, 'quantity' => 2]],
    ])->assertCreated()->json('data.ulid');
    postJson("/api/sales-returns/{$return}/confirm")->assertOk();

    expect(SalesReturn::query()->firstOrFail()->status)->toBe(SalesReturn::STATUS_CONFIRMED)
        ->and(backorderState($waiting))->toBe([['2.00', '1.00']])
        ->and(backorderState($delivered))->toBe([['4.00', '0.00']]);
});

test('membatalkan pesanan atau reservasi kedaluwarsa memberikan stoknya ke pesanan berikutnya', function (string $release) {
    $world = backorderWorld();
    $holder = backorderConfirmed($world, ['10']);
    $waiting = backorderConfirmed($world, ['7']);
    expect(backorderState($waiting))->toBe([['0.00', '7.00']]);

    if ($release === 'batal') {
        postJson("/api/sales-orders/{$holder->ulid}/cancel")->assertOk();
    } else {
        StockReservation::query()->where('sales_order_id', $holder->id)->update(['expires_at' => Carbon::now()->subMinute()]);
        $release === 'ditandai' ? app(StockReservationService::class)->expireStale() : artisan('sales-backorders:fill')->assertSuccessful();
    }

    // Pesanan yang melepas tidak ikut antre lagi, jadi stoknya tidak kembali kepadanya.
    expect(backorderState($waiting))->toBe([['7.00', '0.00']])
        ->and(backorderAtp($world))->toBe('3.00')
        ->and(backorderState($holder)[0][1])->toBe('0.00');
})->with(['batal', 'ditandai', 'hanya lewat waktu']);

test('hanya bagian yang dipesankan yang bisa dikirim, dan reservasi yang sudah habis terkirim bisa diisi lagi', function () {
    $world = backorderWorld();
    $order = backorderConfirmed($world, ['25']);

    backorderDispatch($world, $order, '11')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'sales_backorder.delivery_exceeds_available')
        ->assertJsonPath('message', __('sales_backorder.delivery_exceeds_available', ['product' => 'Air Mineral', 'available' => '10 Botol']));
    DeliveryOrder::query()->update(['status' => DeliveryOrder::STATUS_CANCELLED]);

    $first = backorderDispatch($world, $order, '10')->assertOk()->json('data.ulid');
    $reservation = StockReservation::query()->firstOrFail();
    expect($reservation->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and(backorderState($order))->toBe([['10.00', '15.00']])
        ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_DELIVERED);

    backorderReceive($world, '8');
    expect(backorderState($order))->toBe([['18.00', '7.00']])
        ->and($reservation->refresh()->status)->toBe(StockReservation::STATUS_PARTIALLY_FULFILLED)
        ->and($reservation->remainingQty())->toBe('8.00')
        ->and(StockReservation::query()->count())->toBe(1);

    // Barang yang batal dikirim kembali ditahan untuk pesanan yang sama.
    postJson("/api/delivery-orders/{$first}/cancel")->assertOk();
    expect($reservation->refresh()->remainingQty())->toBe('18.00')
        ->and(backorderState($order))->toBe([['18.00', '7.00']])
        ->and(backorderAtp($world))->toBe('0.00');

    backorderReceive($world, '7');
    // Pembalik stok bertanggal hari ini, jadi pengiriman penggantinya harus sesudahnya.
    Carbon::setTestNow('2026-01-21 09:00:00');
    backorderDispatch($world, $order, '25')->assertOk();
    expect($reservation->refresh()->status)->toBe(StockReservation::STATUS_FULFILLED)
        ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_DELIVERED)
        ->and(backorderState($order))->toBe([['25.00', '0.00']]);
});

test('pengiriman tidak bisa mengambil stok yang dipesan pesanan lain', function () {
    $world = backorderWorld();
    $holder = backorderConfirmed($world, ['6']);
    $short = backorderConfirmed($world, ['8']);
    expect(backorderState($short))->toBe([['4.00', '4.00']]);

    backorderDispatch($world, $short, '5')->assertUnprocessable()->assertJsonPath('error_code', 'sales_backorder.delivery_exceeds_available');
    expect(StockMovement::query()->where('movement_type', 'sales')->count())->toBe(0)
        ->and(DeliveryOrder::query()->firstOrFail()->status)->toBe(DeliveryOrder::STATUS_DRAFT);

    backorderDispatch($world, $holder, '6')->assertOk();
    backorderDispatch($world, $short, '3')->assertOk();
    expect(backorderState($short))->toBe([['4.00', '4.00']]);
});

test('guard menolak pengiriman lintas gudang yang mengambil stok dipesan pesanan lain walau shortage baris nol', function () {
    $world = backorderWorld('10');
    $other = Warehouse::factory()->create(['branch_id' => $world['warehouse']->branch_id]);
    backorderReceive($world, '10', $other);

    $holderW1 = backorderConfirmed($world, ['10']);
    $holderW2 = backorderConfirmed($world, ['10'], ['warehouse_id' => $other->id]);
    expect(backorderState($holderW1))->toBe([['10.00', '0.00']])
        ->and(backorderAtp($world))->toBe('0.00')
        ->and(backorderAtp($world, $other))->toBe('0.00');

    backorderDispatch($world, $holderW1, '10', $other)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'sales_backorder.delivery_exceeds_available');
    DeliveryOrder::query()->where('status', DeliveryOrder::STATUS_DRAFT)->update(['status' => DeliveryOrder::STATUS_CANCELLED]);

    backorderDispatch($world, $holderW1, '10')->assertOk();
    backorderDispatch($world, $holderW2, '10', $other)->assertOk();
});

test('guard menolak pengiriman dari reservasi kedaluwarsa yang stoknya sudah dipegang pesanan lain', function () {
    $world = backorderWorld('10');
    $holder = backorderConfirmed($world, ['10']);

    StockReservation::query()->where('sales_order_id', $holder->id)->update(['expires_at' => Carbon::now()->subMinute()]);
    expect(app(StockReservationService::class)->expireStale())->toBe(1);

    $lapsed = StockReservation::query()->where('sales_order_id', $holder->id)->firstOrFail();
    expect($lapsed->status)->toBe(StockReservation::STATUS_EXPIRED)
        ->and((string) $lapsed->released_qty)->toBe('0.00')
        ->and(backorderState($holder)[0][1])->toBe('0.00');

    $taker = backorderConfirmed($world, ['10']);
    expect(backorderAtp($world))->toBe('0.00');

    backorderDispatch($world, $holder, '10')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'sales_backorder.delivery_exceeds_available');
    DeliveryOrder::query()->where('status', DeliveryOrder::STATUS_DRAFT)->update(['status' => DeliveryOrder::STATUS_CANCELLED]);

    backorderDispatch($world, $taker, '10')->assertOk();
});

test('trigger afterCommit, sapuan, dan guard tidak menjalankan openLines tanpa kandidat backorder terbuka', function () {
    Setting::set('sales_backorder_enabled', false);
    $world = backorderWorld('10');
    $draft = backorderDraft($world, ['4']);

    $openLineQueries = 0;
    DB::listen(function ($query) use (&$openLineQueries): void {
        if (str_contains($query->sql, 'lapsed') && str_contains($query->sql, 'shortage')) {
            $openLineQueries++;
        }
    });

    // Backorder mati dan tidak ada pesanan terbuka: penerimaan stok, sapuan, dan pelepasan reservasi tidak boleh join berat.
    backorderReceive($world, '5');
    artisan('sales-backorders:fill')->assertSuccessful();
    postJson("/api/sales-orders/{$draft->ulid}/confirm")->assertOk();
    postJson("/api/sales-orders/{$draft->ulid}/cancel")->assertOk();
    expect($openLineQueries)->toBe(0);

    // Guard ikut berjalan pada dispatch penuh pesanan tanpa kekurangan, tetap tanpa openLines.
    $full = backorderDraft($world, ['5']);
    postJson("/api/sales-orders/{$full->ulid}/confirm")->assertOk();
    backorderDispatch($world, $full->refresh(), '5')->assertOk();
    expect($openLineQueries)->toBe(0);

    // Kontrol positif: begitu ada kekurangan terbuka, stok masuk memang memicu openLines.
    Setting::set('sales_backorder_enabled', true);
    $backorder = backorderConfirmed($world, ['50']);
    $openLineQueries = 0;
    backorderReceive($world, '5');
    expect($openLineQueries)->toBeGreaterThan(0)
        ->and(backorderState($backorder))->toBe([['15.00', '35.00']]);
});

test('barang yang dikirim dari gudang lain tidak dihitung kurang', function () {
    $world = backorderWorld();
    $other = Warehouse::factory()->create(['branch_id' => $world['warehouse']->branch_id]);
    $order = backorderConfirmed($world, ['25']);
    backorderReceive($world, '15', $other);
    expect(backorderState($order))->toBe([['10.00', '15.00']]);

    backorderDispatch($world, $order, '15', $other)->assertOk();
    expect(backorderState($order))->toBe([['10.00', '0.00']]);

    backorderReceive($world, '5');
    expect(backorderAtp($world))->toBe('5.00');
});

test('pesanan lama yang terkirim tanpa reservasi tidak dihitung kurang dan tidak diisi', function () {
    $world = backorderWorld('0');
    $order = backorderDraft($world, ['5'], ['delivered_quantity' => '5'], ['status' => SalesOrder::STATUS_DELIVERED, 'confirmed_at' => now()]);
    $partial = backorderDraft($world, ['5'], ['delivered_quantity' => '2'], ['status' => SalesOrder::STATUS_PARTIALLY_DELIVERED, 'confirmed_at' => now()]);

    backorderReceive($world, '10');

    expect(backorderState($order))->toBe([['0.00', '0.00']])
        ->and(backorderState($partial))->toBe([['3.00', '0.00']])
        ->and(backorderAtp($world))->toBe('7.00');
});

test('satuan tambahan: reservasi dalam botol, kekurangan ditampilkan dalam dus dan dibulatkan ke atas', function () {
    $world = backorderWorld('30');
    $box = Unit::factory()->create(['name' => 'Dus']);
    $order = backorderConfirmed($world, ['3'], ['unit_id' => $box->id, 'conversion_factor' => '24']);

    getJson("/api/sales-orders/{$order->ulid}")
        ->assertJsonPath('data.items.0.shortage_stock_quantity', '42.00')
        ->assertJsonPath('data.items.0.shortage_quantity', '1.75')
        ->assertJsonPath('data.items.0.unit_label', 'Dus');

    // 1 dus keluar 24 botol dari 30 yang dipesankan; 2 dus berikutnya butuh 48, sedangkan yang ada tinggal 6 botol.
    backorderDispatch($world, $order, '1')->assertOk();
    backorderDispatch($world, $order, '2')->assertUnprocessable();
    backorderReceive($world, '41');
    getJson("/api/sales-orders/{$order->ulid}")->assertJsonPath('data.items.0.shortage_stock_quantity', '1.00')->assertJsonPath('data.items.0.shortage_quantity', '0.05');
});

test('isi pecahan mengikuti pembulatan kumulatif sampai pesanan terkirim penuh', function () {
    $world = backorderWorld('1.65');
    $order = backorderConfirmed($world, ['1'], ['conversion_factor' => '2.5']);
    expect(backorderState($order))->toBe([['1.65', '0.85']]);

    // 0,33 lalu 0,33 mengeluarkan 0,83 dan 0,82, tepat sebesar reservasinya.
    backorderDispatch($world, $order, '0.33')->assertOk();
    backorderDispatch($world, $order, '0.33')->assertOk();
    expect(backorderState($order))->toBe([['1.65', '0.85']]);

    backorderReceive($world, '0.85');
    backorderDispatch($world, $order, '0.34')->assertOk();
    expect(backorderState($order))->toBe([['2.50', '0.00']])
        ->and($order->refresh()->status)->toBe(SalesOrder::STATUS_DELIVERED)
        ->and(backorderAtp($world))->toBe('0.00');
});

test('rumus SQL dan PHP selalu memberi kekurangan yang sama', function (array $line, ?array $reservation, string $expected) {
    $world = backorderWorld('0');
    $order = backorderDraft($world, [$line['quantity']], $line, ['status' => SalesOrder::STATUS_PARTIALLY_DELIVERED]);
    $item = $order->items()->firstOrFail();

    if ($reservation !== null) {
        StockReservation::factory()->create([
            'sales_order_id' => $order->id, 'sales_order_item_id' => $item->id, 'product_id' => $item->product_id, 'warehouse_id' => $world['warehouse']->id, ...$reservation,
        ]);
    }

    $reader = app(SalesOrderShortageReader::class);
    expect($reader->forItem($order->status, $item, $item->stockReservations))->toBe($expected)
        ->and($reader->openLines()->pluck('shortage')->all())->toBe($expected === '0.00' ? [] : [$expected]);
})->with([
    'tanpa reservasi' => [['quantity' => '7'], null, '7.00'],
    'sebagian dipesan' => [['quantity' => '7'], ['reserved_qty' => '3'], '4.00'],
    'sebagian dilepas' => [['quantity' => '7'], ['reserved_qty' => '7', 'released_qty' => '2'], '2.00'],
    'terkirim di atas reservasi' => [['quantity' => '7', 'delivered_quantity' => '5'], ['reserved_qty' => '3', 'fulfilled_qty' => '3', 'status' => 'fulfilled'], '2.00'],
    'isi pecahan dibulatkan' => [['quantity' => '0.33', 'conversion_factor' => '2.5'], ['reserved_qty' => '0.5'], '0.33'],
    'terisi penuh' => [['quantity' => '7'], ['reserved_qty' => '7'], '0.00'],
    'reservasi berstatus kedaluwarsa tidak dihitung' => [['quantity' => '7'], ['reserved_qty' => '7', 'status' => 'expired'], '0.00'],
    'reservasi lewat waktu walau belum ditandai' => [['quantity' => '7'], ['reserved_qty' => '7', 'expires_at' => '2026-01-01 00:00:00'], '0.00'],
]);

test('kekurangan hanya diisi untuk perusahaan dan gudang yang sama', function () {
    $world = backorderWorld('0');
    $order = backorderConfirmed($world, ['5']);
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $world['warehouse']->branch_id]);
    $foreignCompany = Company::factory()->create();
    $foreign = backorderDraft($world, ['5'], [], ['status' => SalesOrder::STATUS_CONFIRMED, 'confirmed_at' => now()->subYear(), 'company_id' => $foreignCompany->id]);

    backorderReceive($world, '5', $otherWarehouse);
    expect(StockReservation::query()->count())->toBe(0);

    backorderReceive($world, '8');
    expect(backorderState($order))->toBe([['5.00', '0.00']])
        ->and(StockReservation::query()->where('sales_order_id', $foreign->id)->count())->toBe(0)
        ->and(backorderAtp($world))->toBe('3.00');
});

test('tanpa kekurangan terbuka tidak ada pekerjaan antrean, dan pekerjaan unik per produk dan gudang', function () {
    Queue::fake([FillSalesBackordersJob::class]);
    $world = backorderWorld();
    backorderConfirmed($world, ['4']);
    backorderReceive($world, '5');
    Queue::assertNotPushed(FillSalesBackordersJob::class);

    $order = backorderConfirmed($world, ['20']);
    DB::transaction(function () use ($world): void {
        backorderReceive($world, '1');
        backorderReceive($world, '1');
        Queue::assertPushed(FillSalesBackordersJob::class, 1);
    });

    Queue::assertPushed(FillSalesBackordersJob::class, 1);
    Queue::assertPushed(FillSalesBackordersJob::class, fn (FillSalesBackordersJob $job): bool => $job->uniqueId() === $world['product']->id . ':' . $world['warehouse']->id);
    expect(backorderState($order))->toBe([['11.00', '9.00']]);

    // Sapuan terjadwal menutup pekerjaan yang tidak pernah berjalan.
    artisan('sales-backorders:fill')->assertSuccessful();
    expect(backorderState($order))->toBe([['13.00', '7.00']]);
});

test('dokumen stok yang dibatalkan transaksinya tidak mengisi apa pun', function () {
    $world = backorderWorld('0');
    $order = backorderConfirmed($world, ['5']);

    expect(fn () => DB::transaction(function () use ($world): void {
        backorderReceive($world, '5');

        throw new RuntimeException('batal');
    }))->toThrow(RuntimeException::class);

    expect(backorderState($order))->toBe([['0.00', '5.00']]);
});

test('mematikan pengaturan menolak kekurangan baru tetapi tetap mengisi yang sudah ada', function () {
    $world = backorderWorld();
    $order = backorderConfirmed($world, ['12']);
    $next = backorderDraft($world, ['3']);
    Setting::set('sales_backorder_enabled', false);

    postJson("/api/sales-orders/{$next->ulid}/confirm")->assertUnprocessable();
    backorderReceive($world, '2');
    expect(backorderState($order))->toBe([['12.00', '0.00']]);
});

test('MRP menghitung pesanan yang baru dipesankan sebagian tepat satu kali', function () {
    $world = backorderWorld();
    backorderConfirmed($world, ['25'], [], ['expected_delivery_date' => null]);

    $run = app(CalculateMrpPlanAction::class)->execute(['horizon_date' => '2026-02-20', 'warehouse_id' => $world['warehouse']->id], null);
    $line = $run->lines()->where('product_id', $world['product']->id)->firstOrFail();

    // Stok 10 seluruhnya sudah dipesankan, jadi yang perlu dibeli 15, bukan 25 atau 5.
    expect((string) $line->so_gross_demand_qty)->toBe('15.0000')
        ->and((string) $line->on_hand_qty)->toBe('10.0000')
        ->and((string) $line->reserved_qty)->toBe('10.0000')
        ->and((string) $line->net_shortage_qty)->toBe('15.0000');
});

test('wave picking tidak mengambil stok milik pesanan lain, dan stok marketplace tetap nol selama ada kekurangan', function () {
    [, , , $warehouse, $bin] = wmsPickFixture();
    $world = backorderWorld('0', $warehouse);
    $holder = backorderConfirmed($world, ['6']);
    $short = backorderConfirmed($world, ['8']);
    backorderReceive($world, '10');
    expect(backorderState($holder))->toBe([['6.00', '0.00']])->and(backorderState($short))->toBe([['4.00', '4.00']]);

    $wave = fn (string $deliveryUlid): TestResponse => postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id, 'picking_mode' => 'wave',
        'delivery_order_ids' => [DeliveryOrder::query()->where('ulid', $deliveryUlid)->firstOrFail()->id],
    ]);
    $tooMuch = backorderDelivery($world, $short, '8');
    $wave($tooMuch)->assertUnprocessable()->assertJsonPath('error_code', 'sales_backorder.delivery_exceeds_available');
    postJson("/api/delivery-orders/{$tooMuch}/cancel")->assertOk();

    $wave(backorderDelivery($world, $short, '4'))->assertCreated();
    $wave(backorderDelivery($world, $holder, '6'))->assertCreated();

    expect(app(AvailableToPromiseCalculator::class)->availableToPromise($warehouse->branch->company_id, $warehouse->id, $world['product']->id))->toBe(0.0);
});

test('kekurangan hanya dihitung untuk pesanan terbuka dan hanya bila reservasinya dimuat', function () {
    $world = backorderWorld('0');
    $draft = backorderDraft($world, ['5']);
    expect(backorderState($draft))->toBe([['0.00', '0.00']]);

    $order = $draft->load(['items.product', 'items.unit', 'items.taxGroup', 'customer', 'branch']);
    expect((new SalesOrderResource($order))->resolve()['items'][0])->toMatchArray(['shortage_quantity' => null, 'shortage_stock_quantity' => null]);
});

test('admin menyalakan pengaturan dan sapuan terjadwal tanpa tumpang tindih', function () {
    putJson('/api/admin-settings', ['sales_backorder_enabled' => false])->assertOk();
    getJson('/api/admin-settings')->assertJsonPath('settings.sales.sales_backorder_enabled', false);
    putJson('/api/admin-settings', ['sales_backorder_enabled' => 'mungkin'])->assertUnprocessable()->assertJsonValidationErrors('sales_backorder_enabled');

    $event = collect(app(Schedule::class)->events())->first(fn ($event): bool => str_contains((string) $event->command, 'sales-backorders:fill'));
    expect($event?->expression)->toBe('*/15 * * * *')->and($event?->withoutOverlapping)->toBeTrue();
});
