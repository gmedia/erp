<?php

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\Actions\SalesOrders\GenerateInvoiceFromSalesOrderAction;
use App\Actions\SalesReturns\CancelSalesReturnAction;
use App\Actions\SalesReturns\ConfirmSalesReturnAction;
use App\Actions\SalesReturns\SaveSalesReturnDraftAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WithholdingTaxSlip;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-returns');

// Aksi penagihan memakai Carbon::now() untuk tanggal faktur; patok ke 2026 agar
// seluruh dokumen tetap berada di FY 2026 yang dibuat helper tes.
beforeEach(fn () => Carbon::setTestNow('2026-01-16 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

/*
 * Tes O2C berbasis surat jalan + retur penjualan (T1B-PR8).
 *
 * Setiap tes MANDIRI: membuat tahun fiskal, COA, cabang, gudang, produk, SO, dan DO sendiri.
 * Helper diberi awalan `sot` agar tidak bentrok dengan helper tes lain (Pest memuat fungsi global).
 */

/** Tahun fiskal terbuka untuk seluruh tanggal tes (2026). */
function sotFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * COA aktif untuk HPP, persediaan, kliring antar-cabang, kas/bank, AR, dan pendapatan.
 *
 * @return array{revenue: Account, cash: Account, ar: Account}
 */
function sotAccounts(FiscalYear $fiscalYear): array
{
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $make = fn (string $code, string $type, string $balance): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $balance,
        'is_active' => true,
    ]);

    $make('51000', 'expense', 'debit');
    $make('11300', 'asset', 'debit');
    $make(InterBranchClearingService::CLEARING_CODE, 'asset', 'debit');

    return [
        'revenue' => $make('40100', 'revenue', 'credit'),
        'cash' => $make('11100', 'asset', 'debit'),
        'ar' => $make('11200', 'asset', 'debit'),
    ];
}

/**
 * SO confirmed (satu baris stok, qty 10 @ 100.000) + DO dispatched untuk $deliveredQty.
 * Gudang dan cabang bisa dipisah agar kasus lintas cabang bisa diuji.
 *
 * @return array{branch: Branch, warehouse: Warehouse, order: SalesOrder, soItem: SalesOrderItem, do: DeliveryOrder, doItem: DeliveryOrderItem, customer: Customer}
 */
function sotDispatchedDelivery(FiscalYear $fiscalYear, Account $revenue, string $deliveredQty, ?Branch $branch = null, ?Warehouse $warehouse = null): array
{
    $branch ??= Branch::factory()->create();
    $warehouse ??= Warehouse::factory()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create();
    $product = Product::factory()->create(['type' => 'finished_good']);

    // grand_total konsisten dengan baris (10 x 100.000) agar penagihan tidak melampaui total SO.
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
        'subtotal' => '1000000.00',
        'tax_amount' => '0.00',
        'grand_total' => '1000000.00',
        'billed_amount' => '0.00',
    ]);

    $soItem = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'account_id' => $revenue->id,
        'quantity' => '10.00',
        'delivered_quantity' => $deliveredQty,
        'unit_price' => '100000.00',
        'line_total' => '1000000.00',
    ]);

    $do = DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'sales_order_id' => $order->id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'company_id' => 1,
        'fiscal_year_id' => $fiscalYear->id,
        'delivery_date' => '2026-01-15',
        'status' => DeliveryOrder::STATUS_DISPATCHED,
    ]);

    $doItem = DeliveryOrderItem::query()->create([
        'delivery_order_id' => $do->id,
        'sales_order_item_id' => $soItem->id,
        'product_id' => $product->id,
        'quantity_ordered' => '10.00',
        'quantity_delivered' => $deliveredQty,
        'unit_cost' => '50000.00',
        'cogs_amount' => '0.00',
    ]);

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '20.00',
        'quantity_out' => 0,
        'balance_after' => '20.00',
        'unit_cost' => '50000.00',
        'average_cost_after' => '50000.00',
        'moved_at' => Carbon::parse('2026-01-05')->startOfDay(),
    ]);

    return [
        'branch' => $branch,
        'warehouse' => $warehouse,
        'order' => $order,
        'soItem' => $soItem,
        'do' => $do,
        'doItem' => $doItem,
        'customer' => $customer,
    ];
}

/** @return array<string, mixed> */
function sotReturnHeader(): array
{
    return ['return_date' => '2026-01-20', 'reason' => 'damaged'];
}

/** @return list<array{delivery_order_item_id: int, quantity: string}> */
function sotReturnItems(int $doItemId, string $quantity): array
{
    return [['delivery_order_item_id' => $doItemId, 'quantity' => $quantity]];
}

/**
 * Membuat draft retur lalu mengonfirmasinya. Mengembalikan retur yang sudah confirmed.
 */
function sotConfirmedReturn(DeliveryOrder $do, DeliveryOrderItem $doItem, string $quantity): SalesReturn
{
    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, $quantity), null);

    return app(ConfirmSalesReturnAction::class)->execute($draft, null);
}

/**
 * Sumber kebenaran tes O2C: SO dengan satu baris stok, DO, dan faktur dari DO (jalur standar).
 *
 * @return array{invoice: CustomerInvoice, order: SalesOrder, do: DeliveryOrder, doItem: DeliveryOrderItem, soItem: SalesOrderItem}
 */
function sotBilledFromDelivery(FiscalYear $fiscalYear, Account $revenue, string $deliveredQty): array
{
    $base = sotDispatchedDelivery($fiscalYear, $revenue, $deliveredQty);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute(
        $base['order']->refresh(),
        null,
        $base['do'],
    );

    return [
        'invoice' => $invoice,
        'order' => $base['order']->refresh(),
        'do' => $base['do'],
        'doItem' => $base['doItem'],
        'soItem' => $base['soItem']->refresh(),
    ];
}

/*
 |--------------------------------------------------------------------------
 | Penagihan O2C berbasis DeliveryOrder
 |--------------------------------------------------------------------------
 */

test('faktur dari surat jalan mengisi sales_order_id, delivery_order_id, dan delivery_order_item_id', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);

    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '4.00');

    expect($invoice->sales_order_id)->toBe($order->id)
        ->and($invoice->delivery_order_id)->toBe($do->id);

    $line = CustomerInvoiceItem::query()->where('customer_invoice_id', $invoice->id)->firstOrFail();

    expect($line->delivery_order_item_id)->toBe($doItem->id)
        ->and((float) $line->quantity)->toBe(4.0);
});

test('faktur dari surat jalan ditolak 422 bila kuantitas yang ditagih melebihi sisa terkirim', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'order' => $order] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order->refresh(), null, $do);

    // Tagihan kedua tanpa sisa terkirim yang belum ditagih harus ditolak (anti over-billing).
    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order->refresh(), null, $do);
})->throws(ValidationException::class);

test('penagihan tidak boleh melebihi total SO: status SO menjadi partially_billed lalu completed', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'order' => $order, 'soItem' => $soItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    // Tagihan pertama: 4 dari 10 unit terkirim seluruhnya ditagih; SO belum penuh.
    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order->refresh(), null, $do);

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_BILLED);

    // Kirim sisa 6 unit lalu tagih: SO menjadi completed.
    $soItem->refresh()->forceFill(['delivered_quantity' => '10.00'])->save();
    $rest = DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
        'branch_id' => $order->branch_id,
        'warehouse_id' => $do->warehouse_id,
        'company_id' => 1,
        'fiscal_year_id' => $fiscalYear->id,
        'delivery_date' => '2026-01-16',
        'status' => DeliveryOrder::STATUS_DELIVERED,
    ]);
    DeliveryOrderItem::query()->create([
        'delivery_order_id' => $rest->id,
        'sales_order_item_id' => $soItem->id,
        'product_id' => $soItem->product_id,
        'quantity_ordered' => '10.00',
        'quantity_delivered' => '6.00',
        'unit_cost' => '50000.00',
        'cogs_amount' => '0.00',
    ]);

    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order->refresh(), null, $rest);

    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_COMPLETED);
});

test('faktur standalone tetap tanpa tautan SO maupun surat jalan (backward compatibility)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);

    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'sales_order_id' => null,
        'delivery_order_id' => null,
    ]);

    expect($invoice->sales_order_id)->toBeNull()
        ->and($invoice->delivery_order_id)->toBeNull()
        ->and(CustomerInvoiceItem::query()->where('customer_invoice_id', $invoice->id)->whereNotNull('delivery_order_item_id')->exists())->toBeFalse();
});

test('credit note standalone tetap tanpa sales_return_id (backward compatibility)', function () {
    $fiscalYear = sotFiscalYear();
    $creditNote = CreditNote::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'sales_return_id' => null,
    ]);

    expect($creditNote->sales_return_id)->toBeNull();
});

/*
 |--------------------------------------------------------------------------
 | Retur penjualan: CRUD dan konfirmasi
 |--------------------------------------------------------------------------
 */

test('retur draft dibuat dari surat jalan dispatched lalu bisa diubah dan dihapus selama draft', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $save = app(SaveSalesReturnDraftAction::class);
    $draft = $save->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '2.00'), null);

    expect($draft->status)->toBe(SalesReturn::STATUS_DRAFT)
        ->and($draft->sales_order_id)->toBe($do->sales_order_id)
        ->and($draft->delivery_order_id)->toBe($do->id)
        ->and($draft->items)->toHaveCount(1);

    $updated = $save->update($draft, ['reason' => 'wrong_item'], sotReturnItems($doItem->id, '3.00'));

    expect($updated->reason)->toBe('wrong_item')
        ->and((float) $updated->items->first()->quantity)->toBe(3.0);

    $draft->delete();

    expect(SalesReturn::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('retur tidak bisa dibuat dari surat jalan yang belum dikirim (422 sales_return.delivery_not_dispatched)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $do->forceFill(['status' => DeliveryOrder::STATUS_DRAFT])->save();

    try {
        app(SaveSalesReturnDraftAction::class)->create($do->refresh(), sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);
        $this->fail('Retur dari surat jalan draft seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->errorCode)->toBe('sales_return.delivery_not_dispatched');
    }
});

test('konfirmasi retur menghasilkan StockMovement sales_return dengan kuantitas masuk dan biaya HPP', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem, 'warehouse' => $warehouse] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $confirmed = sotConfirmedReturn($do, $doItem, '2.00');

    $movement = StockMovement::query()
        ->where('reference_type', SalesReturn::class)
        ->where('reference_id', $confirmed->id)
        ->where('movement_type', 'sales_return')
        ->firstOrFail();

    expect((float) $movement->quantity_in)->toBe(2.0)
        ->and((float) $movement->unit_cost)->toBe(50000.0)
        ->and((int) $movement->warehouse_id)->toBe($warehouse->id)
        ->and($confirmed->status)->toBe(SalesReturn::STATUS_CONFIRMED);
});

/*
 |--------------------------------------------------------------------------
 | Batas tagih dikurangi retur (#2058)
 |--------------------------------------------------------------------------
 |
 | Yang bisa ditagih = terkirim - retur terkonfirmasi yang nota kreditnya belum diterapkan - yang sudah ditagih.
 | `delivered_quantity` sendiri tidak pernah diturunkan oleh retur.
 */

function sotActAsBiller(): void
{
    Sanctum::actingAs(createTestUserWithPermissions([
        'sales_order', 'sales_order.edit',
        'customer_invoice', 'customer_invoice.edit', 'customer_invoice.delete',
        'credit_note', 'credit_note.edit',
    ]), ['*']);
}

/** Faktur baru dari endpoint create-invoice; tanpa $do mencakup semua surat jalan. */
function sotCreateInvoice(SalesOrder $order, ?DeliveryOrder $do = null): CustomerInvoice
{
    $id = postJson("/api/sales-orders/{$order->ulid}/create-invoice", array_filter(['delivery_order_id' => $do?->ulid]))
        ->assertCreated()
        ->json('data.id');

    return CustomerInvoice::query()->findOrFail($id);
}

function sotSend(CustomerInvoice $invoice): void
{
    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])->assertOk();
}

function sotInvoicedQuantity(CustomerInvoice $invoice): string
{
    return (string) $invoice->items()->sole()->quantity;
}

/** @return array{delivered: string, billed: string, amount: string, status: string} */
function sotBillingState(SalesOrder $order): array
{
    $order->refresh();
    $line = $order->items()->where('item_type', SalesOrderItem::ITEM_TYPE_STOCKABLE)->sole();

    return [
        'delivered' => (string) $line->delivered_quantity,
        'billed' => (string) $line->billed_quantity,
        'amount' => (string) $order->billed_amount,
        'status' => $order->status,
    ];
}

/** Menyimpan draf faktur satu baris dengan kuantitas lain. */
function sotEditQuantity(CustomerInvoice $invoice, string $quantity): TestResponse
{
    $line = $invoice->items()->sole();

    return putJson("/api/customer-invoices/{$invoice->ulid}", ['items' => [[
        'id' => $line->id,
        'account_id' => $line->account_id,
        'description' => $line->description,
        'quantity' => $quantity,
        'unit_price' => $line->unit_price,
    ]]]);
}

/** Pengiriman susulan untuk baris SO yang sama. */
function sotDeliverMore(DeliveryOrder $first, SalesOrderItem $soItem, string $quantity): DeliveryOrder
{
    $delivery = $first->replicate(['ulid'])->fill([
        'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'delivery_date' => '2026-01-25',
        'status' => DeliveryOrder::STATUS_DISPATCHED,
    ]);
    $delivery->save();
    $delivery->items()->create([
        'sales_order_item_id' => $soItem->id,
        'product_id' => $soItem->product_id,
        'quantity_ordered' => $soItem->quantity,
        'quantity_delivered' => $quantity,
        'unit_cost' => '50000.00',
        'cogs_amount' => '0.00',
    ]);
    $soItem->refresh()->update(['delivered_quantity' => bcadd((string) $soItem->delivered_quantity, $quantity, 2)]);

    return $delivery;
}

test('barang yang sudah diretur tidak bisa ditagih lagi setelah fakturnya batal atau dihapus', function (?string $sentFirst, string $undo, bool $explicitDelivery) {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();

    if ($sentFirst !== null) {
        sotSend($invoice);
        expect($invoice->refresh()->journal_entry_id)->not->toBeNull();
    }

    expect(CreditNote::query()->findOrFail(sotConfirmedReturn($do, $doItem, '4.00')->credit_note_id)->status)->toBe('confirmed');

    $undo === 'delete'
        ? deleteJson("/api/customer-invoices/{$invoice->ulid}")->assertNoContent()
        : putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => $undo])->assertOk();

    expect(sotBillingState($order))->toBe([
        'delivered' => '10.00', 'billed' => '0.00', 'amount' => '0.00', 'status' => SalesOrder::STATUS_DELIVERED,
    ]);

    $replacement = sotCreateInvoice($order, $explicitDelivery ? $do : null);

    expect(sotInvoicedQuantity($replacement))->toBe('6.00')
        ->and((string) $replacement->grand_total)->toBe('600000.00')
        ->and(sotBillingState($order))->toBe([
            'delivered' => '10.00', 'billed' => '6.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_COMPLETED,
        ]);

    postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertUnprocessable();
})->with([
    'terjurnal lalu dibatalkan' => ['sent', 'cancelled'],
    'terjurnal lalu di-void' => ['sent', 'void'],
    'draf dibatalkan' => [null, 'cancelled'],
    'draf dihapus' => [null, 'delete'],
])->with(['semua surat jalan' => false, 'satu surat jalan' => true]);

test('barang yang diretur sebelum difakturkan tidak ikut ditagih dan nota kreditnya bisa dibatalkan', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    $creditNote = CreditNote::query()->findOrFail(sotConfirmedReturn($do, $doItem, '4.00')->credit_note_id);
    $billed = ['delivered' => '10.00', 'billed' => '6.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_COMPLETED];

    expect($creditNote->customer_invoice_id)->toBeNull()
        ->and(sotInvoicedQuantity(sotCreateInvoice($order, $do)))->toBe('6.00')
        ->and(sotBillingState($order))->toBe($billed);

    putJson("/api/credit-notes/{$creditNote->ulid}", ['status' => 'cancelled'])->assertOk();

    expect(sotBillingState($order))->toBe($billed);
    postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertUnprocessable();
});

test('membatalkan satu dari dua faktur hanya membuka kuantitasnya yang tidak diretur', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $first, 'order' => $order, 'do' => $do, 'doItem' => $doItem, 'soItem' => $soItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '6.00');
    sotActAsBiller();
    sotSend($first);
    $secondDelivery = sotDeliverMore($do, $soItem, '4.00');
    sotSend(sotCreateInvoice($order, $secondDelivery));
    sotConfirmedReturn($do, $doItem, '2.00');

    putJson("/api/customer-invoices/{$first->ulid}", ['status' => 'cancelled'])->assertOk();

    expect(sotBillingState($order))->toBe([
        'delivered' => '10.00', 'billed' => '4.00', 'amount' => '400000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED,
    ]);
    postJson("/api/sales-orders/{$order->ulid}/create-invoice", ['delivery_order_id' => $secondDelivery->ulid])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('items');

    expect(sotInvoicedQuantity(sotCreateInvoice($order, $do)))->toBe('4.00')
        ->and(sotBillingState($order))->toBe([
            'delivered' => '10.00', 'billed' => '8.00', 'amount' => '800000.00', 'status' => SalesOrder::STATUS_COMPLETED,
        ]);
});

test('nota kredit yang sudah diterapkan tetap menahan pembatalan faktur dan tidak melepas kuantitasnya', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotSend($invoice);
    $creditNote = CreditNote::query()->findOrFail(sotConfirmedReturn($do, $doItem, '4.00')->credit_note_id);
    postJson("/api/credit-notes/{$creditNote->ulid}/apply")->assertOk();
    $billed = sotBillingState($order);
    $statusBefore = $invoice->refresh()->status;

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'cancelled'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    expect($invoice->refresh()->status)->toBe($statusBefore)
        ->and($billed)->toBe([
            'delivered' => '10.00', 'billed' => '10.00', 'amount' => '1000000.00', 'status' => SalesOrder::STATUS_COMPLETED,
        ])
        ->and(sotBillingState($order))->toBe($billed);

    // Setelah nota kreditnya di-void, faktur bisa dibatalkan dan returnya kembali mengurangi batas tagih.
    putJson("/api/credit-notes/{$creditNote->ulid}", ['status' => 'void'])->assertOk();
    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'cancelled'])->assertOk();

    expect(sotInvoicedQuantity(sotCreateInvoice($order, $do)))->toBe('6.00');
});

test('retur yang belum dikonfirmasi atau sudah dibatalkan tidak mengurangi batas tagih', function (bool $confirm, bool $cancel) {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotSend($invoice);

    $return = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '4.00'), null);

    if ($confirm) {
        app(ConfirmSalesReturnAction::class)->execute($return, null);
    }

    if ($cancel) {
        app(CancelSalesReturnAction::class)->execute($return->refresh(), null);
    }

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'cancelled'])->assertOk();

    expect(sotInvoicedQuantity(sotCreateInvoice($order, $do)))->toBe('10.00')
        ->and(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_COMPLETED);
})->with([
    'draf' => [false, false],
    'draf dibatalkan' => [false, true],
    'terkonfirmasi lalu dibatalkan' => [true, true],
]);

test('status pesanan mengikuti retur: selesai saat sisanya diretur, terbuka lagi saat returnya batal', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotEditQuantity($invoice, '6.00')->assertOk();
    $partial = ['delivered' => '10.00', 'billed' => '6.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_PARTIALLY_BILLED];

    expect(sotBillingState($order))->toBe($partial);

    $return = sotConfirmedReturn($do, $doItem, '4.00');
    expect(sotBillingState($order))->toBe([...$partial, 'status' => SalesOrder::STATUS_COMPLETED]);

    app(CancelSalesReturnAction::class)->execute($return, null);
    expect(sotBillingState($order))->toBe($partial)
        ->and(sotInvoicedQuantity(sotCreateInvoice($order)))->toBe('4.00')
        ->and(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_COMPLETED);
});

test('retur sebagian yang belum menghabiskan sisa tagih tidak menandai pesanan selesai', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotEditQuantity($invoice, '6.00')->assertOk();

    sotConfirmedReturn($do, $doItem, '3.00');

    expect(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_PARTIALLY_BILLED)
        ->and(sotInvoicedQuantity(sotCreateInvoice($order)))->toBe('1.00')
        ->and(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_COMPLETED);
});

test('draf yang diturunkan setelah retur tidak bisa dinaikkan melewati barang yang masih di pelanggan', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $invoice, 'order' => $order, 'do' => $do, 'doItem' => $doItem, 'soItem' => $soItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotConfirmedReturn($do, $doItem, '4.00');

    sotEditQuantity($invoice, '5.00')->assertOk();
    sotEditQuantity($invoice, '7.00')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['items' => __('customer_invoices.line_quantity_exceeds_billable', [
            'item' => $soItem->description, 'max' => '6.00',
        ])]);
    expect(sotInvoicedQuantity($invoice))->toBe('5.00');

    sotEditQuantity($invoice, '6.00')->assertOk();
    expect(sotBillingState($order))->toBe([
        'delivered' => '10.00', 'billed' => '6.00', 'amount' => '600000.00', 'status' => SalesOrder::STATUS_COMPLETED,
    ]);
    postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertUnprocessable();
});

test('retur yang nota kreditnya sudah diterapkan tidak dikurangkan dua kali dari pengiriman susulan', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $first, 'order' => $order, 'do' => $do, 'doItem' => $doItem, 'soItem' => $soItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '6.00');
    sotActAsBiller();
    sotSend($first);
    $creditNote = CreditNote::query()->findOrFail(sotConfirmedReturn($do, $doItem, '2.00')->credit_note_id);
    postJson("/api/credit-notes/{$creditNote->ulid}/apply")->assertOk();

    $second = sotCreateInvoice($order, sotDeliverMore($do, $soItem, '4.00'));

    // Ditagih 6 + 4, dikreditkan 2: pelanggan membayar 8 barang yang masih dipegangnya.
    expect(sotInvoicedQuantity($second))->toBe('4.00')
        ->and((string) $first->refresh()->amount_due)->toBe('400000.00')
        ->and(sotBillingState($order))->toBe([
            'delivered' => '10.00', 'billed' => '10.00', 'amount' => '1000000.00', 'status' => SalesOrder::STATUS_COMPLETED,
        ]);
});

test('menerapkan nota kredit setelah tagihan dikurangi retur membuka lagi kuantitas yang sama', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['invoice' => $first, 'order' => $order, 'do' => $do, 'doItem' => $doItem, 'soItem' => $soItem] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '6.00');
    sotActAsBiller();
    sotSend($first);
    $creditNote = CreditNote::query()->findOrFail(sotConfirmedReturn($do, $doItem, '2.00')->credit_note_id);
    $secondDelivery = sotDeliverMore($do, $soItem, '4.00');

    // Selagi nota kreditnya belum diterapkan, returnya mengurangi tagihan berikutnya.
    expect(sotInvoicedQuantity(sotCreateInvoice($order, $secondDelivery)))->toBe('2.00')
        ->and(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_COMPLETED);

    postJson("/api/credit-notes/{$creditNote->ulid}/apply")->assertOk();
    expect(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_PARTIALLY_BILLED);

    putJson("/api/credit-notes/{$creditNote->ulid}", ['status' => 'void'])->assertOk();
    expect(sotBillingState($order)['status'])->toBe(SalesOrder::STATUS_COMPLETED);
});

test('retur dari surat jalan yang dibatalkan tidak mengurangi tagihan pengiriman penggantinya', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'do' => $do, 'doItem' => $doItem, 'soItem' => $soItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '10.00');
    sotActAsBiller();
    sotConfirmedReturn($do, $doItem, '4.00');

    // Hasil DeliverAndCancelDeliveryOrderAction::cancel(): seluruh isi surat jalan keluar dari `delivered_quantity`.
    $do->update(['status' => DeliveryOrder::STATUS_CANCELLED]);
    $soItem->update(['delivered_quantity' => '0.00']);
    sotDeliverMore($do, $soItem, '10.00');

    expect(sotInvoicedQuantity(sotCreateInvoice($order)))->toBe('10.00');
});

test('barang stok yang diretur seluruhnya tidak menghalangi penagihan jasa di pesanan yang sama', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '10.00');
    $order->update(['subtotal' => '1250000.00', 'grand_total' => '1250000.00']);
    $service = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => Product::factory()->service()->create()->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_SERVICE,
        'account_id' => $accounts['revenue']->id,
        'quantity' => '1.00',
        'unit_price' => '250000.00',
        'line_total' => '250000.00',
    ]);
    sotActAsBiller();
    sotConfirmedReturn($do, $doItem, '10.00');

    $invoice = sotCreateInvoice($order);

    expect($invoice->items()->sole()->sales_order_item_id)->toBe($service->id)
        ->and((string) $invoice->grand_total)->toBe('250000.00')
        ->and(sotBillingState($order))->toBe([
            'delivered' => '10.00', 'billed' => '0.00', 'amount' => '250000.00', 'status' => SalesOrder::STATUS_COMPLETED,
        ]);
});

test('konfirmasi retur membuat CreditNote tertaut (sales_return_id) dan retur mencatat credit_note_id', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $confirmed = sotConfirmedReturn($do, $doItem, '2.00');

    $creditNote = CreditNote::query()->findOrFail($confirmed->credit_note_id);

    expect($creditNote->sales_return_id)->toBe($confirmed->id)
        ->and($creditNote->status)->toBe('confirmed')
        ->and($creditNote->customer_id)->toBe($do->customer_id);
});

test('jurnal reversal COGS same-branch: Dr Persediaan 11300 / Cr HPP 51000 tanpa penyeimbang 1999-IBC', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $confirmed = sotConfirmedReturn($do, $doItem, '2.00');

    $journal = JournalEntry::query()->findOrFail($confirmed->cogs_journal_entry_id);
    $lines = $journal->lines()->with('account')->get();

    $codes = $lines->map(fn ($line) => $line->account->code)->sort()->values()->all();

    expect($codes)->toBe(['11300', '51000'])
        ->and((float) $lines->where('account.code', '11300')->sum('debit'))->toBe(100000.0)
        ->and((float) $lines->where('account.code', '51000')->sum('credit'))->toBe(100000.0);
});

test('jurnal reversal COGS lintas cabang menyisipkan penyeimbang 1999-IBC per cabang', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);

    $salesBranch = Branch::factory()->create();
    $warehouseBranch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $warehouseBranch->id]);

    // Cabang penjualan (SO/DO) berbeda dari cabang gudang penerima stok retur.
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00', $salesBranch, $warehouse);

    $confirmed = sotConfirmedReturn($do, $doItem, '2.00');

    $journal = JournalEntry::query()->findOrFail($confirmed->cogs_journal_entry_id);
    $codes = $journal->lines()->with('account')->get()->map(fn ($line) => $line->account->code)->unique()->sort()->values()->all();

    expect($codes)->toContain(InterBranchClearingService::CLEARING_CODE)
        ->and($codes)->toContain('11300')
        ->and($codes)->toContain('51000');
});

test('konfirmasi retur membuat Nota Retur (document_kind nota_retur) bila faktur keluaran asal sudah terbit', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem, 'customer' => $customer] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute(
        SalesOrder::query()->whereKey($do->sales_order_id)->firstOrFail(),
        null,
        $do,
    );

    // Faktur pajak keluaran terbit (ready_to_export) atas faktur penjualan asal.
    TaxInvoice::factory()->create([
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        'branch_id' => $do->branch_id,
    ]);

    // customer_invoice_id diresolusi otomatis oleh SaveSalesReturnDraftAction (tanpa manipulasi DB).
    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);
    expect($draft->customer_invoice_id)->toBe($invoice->id);

    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft->refresh(), null);

    expect($confirmed->tax_invoice_id)->not->toBeNull();

    $nota = TaxInvoice::query()->findOrFail($confirmed->tax_invoice_id);

    // Nota Retur bersumber dari CreditNote retur (source_type = CreditNote), bukan dari faktur asal.
    expect($nota->document_kind)->toBe('nota_retur')
        ->and($nota->direction)->toBe(TaxInvoice::DIRECTION_OUTPUT)
        ->and($nota->source_type)->toBe(CreditNote::class)
        ->and((int) $nota->source_id)->toBe((int) $confirmed->credit_note_id);
});

test('konfirmasi retur tanpa faktur pajak keluaran terbit tidak membuat Nota Retur', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $confirmed = sotConfirmedReturn($do, $doItem, '1.00');

    expect($confirmed->tax_invoice_id)->toBeNull();
});

/*
 |--------------------------------------------------------------------------
 | Penolakan over-return dan pembatalan
 |--------------------------------------------------------------------------
 */

test('over-return dari surat jalan yang sama ditolak setelah retur sebelumnya dikonfirmasi', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    sotConfirmedReturn($do, $doItem, '3.00');

    try {
        app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '2.00'), null);
        $this->fail('Over-return seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('sales_return.over_return');
    }
});

test('pembatalan retur confirmed membalik stok (sales_return_reversal) dan jurnal HPP', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $confirmed = sotConfirmedReturn($do, $doItem, '2.00');
    $originalJournalId = $confirmed->cogs_journal_entry_id;

    $cancelled = app(CancelSalesReturnAction::class)->execute($confirmed, null);

    expect($cancelled->status)->toBe(SalesReturn::STATUS_CANCELLED)
        ->and(StockMovement::query()
            ->where('reference_type', SalesReturn::class)
            ->where('reference_id', $confirmed->id)
            ->where('movement_type', 'sales_return_reversal')
            ->exists())->toBeTrue();

    $reversal = JournalEntry::query()
        ->where('source_type', SalesReturn::class)
        ->where('source_id', $confirmed->id)
        ->where('id', '!=', $originalJournalId)
        ->exists();

    expect($reversal)->toBeTrue()
        ->and(CreditNote::query()->whereKey($confirmed->credit_note_id)->value('status'))->toBe('void');
});

test('pembatalan retur draft cukup mengubah status tanpa membalik stok', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);

    $cancelled = app(CancelSalesReturnAction::class)->execute($draft, null);

    expect($cancelled->status)->toBe(SalesReturn::STATUS_CANCELLED)
        ->and(StockMovement::query()->where('reference_id', $draft->id)->where('reference_type', SalesReturn::class)->exists())->toBeFalse();
});

test('retur yang sudah dibatalkan tidak bisa dibatalkan lagi (422 sales_return.not_cancellable)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);
    app(CancelSalesReturnAction::class)->execute($draft, null);

    try {
        app(CancelSalesReturnAction::class)->execute($draft->refresh(), null);
        $this->fail('Pembatalan ganda seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->errorCode)->toBe('sales_return.not_cancellable');
    }
});

/*
 |--------------------------------------------------------------------------
 | Isolasi cabang: 404 seragam
 |--------------------------------------------------------------------------
 */

/*
 |--------------------------------------------------------------------------
 | API: isolasi cabang 404 seragam, opsi baca-saja, dan ULID
 |--------------------------------------------------------------------------
 */

/** Permission penuh modul retur + surat jalan untuk user ber-cakupan cabang. */
function sotUser(?Branch $branch, array $extra = []): User
{
    return CreatesBranchScopedUser::make(
        $branch?->id,
        ['sales_return', 'delivery_order'],
        [
            'sales_return.create',
            'sales_return.edit',
            'sales_return.delete',
            'sales_return.confirm',
            'delivery_order.edit',
            ...$extra,
        ],
    );
}

test('detail retur memakai ULID: URL dengan id numerik ditolak 404', function () {
    // Kontrak ULID ketat untuk entitas baru (fallback numerik transisi dimatikan untuk tes ini).
    config(['ulid.numeric_route_fallback' => false]);

    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['branch' => $branch, 'do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);

    Sanctum::actingAs(sotUser($branch));

    getJson("/api/sales-returns/{$draft->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $draft->ulid);

    getJson("/api/sales-returns/{$draft->id}")->assertNotFound();
});

test('retur cabang lain: show, update, confirm, dan cancel seluruhnya 404 seragam', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');
    $draft = app(SaveSalesReturnDraftAction::class)->create($do, sotReturnHeader(), sotReturnItems($doItem->id, '1.00'), null);

    // User di cabang lain (bukan cabang retur).
    $otherBranch = Branch::factory()->create();
    Sanctum::actingAs(sotUser($otherBranch));

    getJson("/api/sales-returns/{$draft->ulid}")->assertNotFound();
    putJson("/api/sales-returns/{$draft->ulid}", ['reason' => 'x', 'return_date' => '2026-01-20'])->assertNotFound();
    postJson("/api/sales-returns/{$draft->ulid}/confirm")->assertNotFound();
    postJson("/api/sales-returns/{$draft->ulid}/cancel")->assertNotFound();
});

test('cabang lain tidak bisa membuat retur dari surat jalan cabang asal: 404 sebelum validasi (tanpa oracle 422)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    Sanctum::actingAs(sotUser(Branch::factory()->create()));

    // Payload sengaja TIDAK valid. Bila validasi berjalan dulu akan 422; harus 404 seragam.
    postJson("/api/delivery-orders/{$do->ulid}/sales-returns", ['items' => 'bukan-array'])
        ->assertNotFound();
});

test('opsi surat jalan hanya menampilkan DO terkirim pada cabang user', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['branch' => $branch, 'do' => $dispatched] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    // DO draft pada cabang yang sama tidak boleh muncul sebagai opsi retur.
    $draftDo = DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'sales_order_id' => $dispatched->sales_order_id,
        'customer_id' => $dispatched->customer_id,
        'branch_id' => $branch->id,
        'warehouse_id' => $dispatched->warehouse_id,
        'company_id' => 1,
        'fiscal_year_id' => $fiscalYear->id,
        'delivery_date' => '2026-01-15',
        'status' => DeliveryOrder::STATUS_DRAFT,
    ]);

    Sanctum::actingAs(sotUser($branch));

    $ids = collect(getJson('/api/sales-returns/delivery-order-options')->assertOk()->json('data'))->pluck('ulid');

    expect($ids)->toContain($dispatched->ulid)
        ->and($ids)->not->toContain($draftDo->ulid);
});

test('opsi baris surat jalan menghitung sisa retur dari retur draft/confirmed', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['branch' => $branch, 'do' => $do, 'doItem' => $doItem] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    sotConfirmedReturn($do, $doItem, '1.50');

    Sanctum::actingAs(sotUser($branch));

    $row = collect(getJson("/api/sales-returns/delivery-order-options/{$do->ulid}/items")->assertOk()->json('data'))
        ->firstWhere('id', $doItem->id);

    expect($row['quantity_delivered'])->toBe('4.00')
        ->and($row['returnable_quantity'])->toBe('2.50');
});

/**
 * SO tunggal (10 x 100.000, PPN 11% tax-exclusive bila $taxGroup diberikan) dengan dua surat jalan
 * terpisah pada SO yang sama: 1/3 dan 2/3 dari kuantitas (sisa-eksak diuji lewat total 10 unit).
 *
 * @return array{order: SalesOrder, first: DeliveryOrder, second: DeliveryOrder, firstItem: DeliveryOrderItem, secondItem: DeliveryOrderItem, soItem: SalesOrderItem}
 */
function sotSplitDeliveries(FiscalYear $fiscalYear, Account $revenue, ?int $taxGroupId = null): array
{
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $customer = Customer::factory()->create();
    $product = Product::factory()->create(['type' => 'finished_good']);

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
        'subtotal' => '1000000.00',
        'tax_amount' => '0.00',
        'grand_total' => '1000000.00',
        'billed_amount' => '0.00',
    ]);

    $soItem = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'account_id' => $revenue->id,
        'quantity' => '10.00',
        'delivered_quantity' => '0.00',
        'unit_price' => '100000.00',
        'line_total' => '1000000.00',
        'tax_amount' => '0.00',
        'tax_group_id' => $taxGroupId,
        'tax_percent' => $taxGroupId !== null ? '11.0000' : '0.0000',
    ]);

    $makeDo = function (string $quantity) use ($fiscalYear, $order, $customer, $branch, $warehouse, $soItem, $product): array {
        $do = DeliveryOrder::query()->create([
            'ulid' => (string) Str::ulid(),
            'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
            'sales_order_id' => $order->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'company_id' => 1,
            'fiscal_year_id' => $fiscalYear->id,
            'delivery_date' => '2026-01-15',
            'status' => DeliveryOrder::STATUS_DISPATCHED,
        ]);

        $doItem = DeliveryOrderItem::query()->create([
            'delivery_order_id' => $do->id,
            'sales_order_item_id' => $soItem->id,
            'product_id' => $product->id,
            'quantity_ordered' => '10.00',
            'quantity_delivered' => $quantity,
            'unit_cost' => '50000.00',
            'cogs_amount' => '0.00',
        ]);

        return [$do, $doItem];
    };

    [$first, $firstItem] = $makeDo('3.33');
    [$second, $secondItem] = $makeDo('6.67');

    $soItem->forceFill(['delivered_quantity' => '10.00'])->save();

    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '20.00',
        'quantity_out' => 0,
        'balance_after' => '20.00',
        'unit_cost' => '50000.00',
        'average_cost_after' => '50000.00',
        'moved_at' => Carbon::parse('2026-01-05')->startOfDay(),
    ]);

    return [
        'order' => $order->refresh(),
        'first' => $first,
        'second' => $second,
        'firstItem' => $firstItem,
        'secondItem' => $secondItem,
        'soItem' => $soItem->refresh(),
    ];
}

test('split delivery 1/3 + 2/3 (DO terpisah, explicit) mencapai completed dan tidak macet partially_billed', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'first' => $first, 'second' => $second] = sotSplitDeliveries($fiscalYear, $accounts['revenue']);

    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $first);
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_BILLED);

    app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $second);

    $order->refresh();
    expect((string) $order->billed_amount)->toBe('1000000.00')
        ->and($order->status)->toBe(SalesOrder::STATUS_COMPLETED);

    // Setiap baris faktur menautkan DO-nya sendiri (tidak lintas DO).
    expect(CustomerInvoiceItem::query()->whereHas('customerInvoice', fn ($q) => $q->where('delivery_order_id', $first->id))
        ->pluck('delivery_order_item_id')->unique()->all())->each->toBeInt();
});

test('tanpa surat jalan eksplisit (null): penagihan mencakup sisa terkirim lintas kedua DO hingga completed', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'first' => $first, 'second' => $second] = sotSplitDeliveries($fiscalYear, $accounts['revenue']);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, null);

    $order->refresh();
    expect((string) $order->billed_amount)->toBe('1000000.00')
        ->and($order->status)->toBe(SalesOrder::STATUS_COMPLETED)
        ->and((string) $invoice->refresh()->grand_total)->toBe('1000000.00')
        ->and($invoice->delivery_order_id)->toBe($second->id);

    // Tidak ada DO yang dikorbankan: qty kedua DO tertagih penuh (10 = 3.33 + 6.67).
    expect((string) SalesOrderItem::query()->where('sales_order_id', $order->id)->value('billed_quantity'))->toBe('10.00');
});

test('faktur dari DO eksplisit membatasi kuantitas ke DO itu (cegah over-billing lintas DO)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'first' => $first, 'firstItem' => $firstItem] = sotSplitDeliveries($fiscalYear, $accounts['revenue']);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $first);

    $line = CustomerInvoiceItem::query()->where('customer_invoice_id', $invoice->id)->firstOrFail();

    expect((string) $line->quantity)->toBe('3.33')
        ->and((int) $line->delivery_order_item_id)->toBe($firstItem->id);
});

test('SO yang dibatalkan ditolak 422 saat menagih surat jalan', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['order' => $order, 'first' => $first] = sotSplitDeliveries($fiscalYear, $accounts['revenue']);

    $order->forceFill(['status' => SalesOrder::STATUS_CANCELLED])->save();

    expect(fn () => app(GenerateInvoiceFromSalesOrderAction::class)->execute($order->refresh(), null, $first))
        ->toThrow(ValidationException::class);

    expect(CustomerInvoice::query()->where('sales_order_id', $order->id)->count())->toBe(0);
});

test('pajak nyata (TaxGroup + TaxRule aktif, tax-exclusive): faktur menulis tax_document_lines', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    $group = TaxGroup::factory()->create(['is_active' => true]);
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.0000',
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    ['order' => $order, 'first' => $first] = sotSplitDeliveries($fiscalYear, $accounts['revenue'], $group->id);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $first);

    // Basis PPN = 3.33 x 100.000 = 333.000; PPN 11% = 36.630 (tax-exclusive).
    expect(TaxDocumentLine::query()
        ->where('taxable_type', CustomerInvoice::class)
        ->where('taxable_id', $invoice->id)
        ->count())->toBeGreaterThan(0)
        ->and((float) $invoice->refresh()->tax_amount)->toBe(36630.0);
});

test('pajak nyata tax-inclusive: Nota Retur mendapat ppn_idr > 0 dari TaxDocumentLine (tanpa manipulasi DB)', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    $group = TaxGroup::factory()->create(['is_active' => true]);
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.0000',
        'is_inclusive' => true,
        'is_withholding' => false,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    ['order' => $order, 'first' => $first, 'firstItem' => $firstItem] = sotSplitDeliveries($fiscalYear, $accounts['revenue'], $group->id);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $first);

    // Faktur keluaran asal sudah terbit dengan DPP/PPN yang menampung retur.
    TaxInvoice::factory()->create([
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        'branch_id' => $first->branch_id,
        'dpp_idr' => '300000.00',
        'ppn_idr' => '33000.00',
    ]);

    $draft = app(SaveSalesReturnDraftAction::class)->create($first, sotReturnHeader(), [
        ['delivery_order_item_id' => $firstItem->id, 'quantity' => '1.00'],
    ], null);

    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    $nota = TaxInvoice::query()->findOrFail($confirmed->tax_invoice_id);

    // Tax-inclusive: harga 100.000 sudah memuat PPN 11% -> DPP ~90.090,09, PPN ~9.909,91 (> 0).
    expect((float) $nota->ppn_idr)->toBeGreaterThan(0.0)
        ->and((float) $nota->dpp_idr)->toBe((float) $confirmed->subtotal)
        ->and((float) $nota->ppn_idr)->toBe((float) $confirmed->tax_amount)
        ->and(TaxDocumentLine::query()->where('taxable_type', CreditNote::class)->count())->toBeGreaterThan(0);

    // Header Nota Retur (credit_notes) konsisten: subtotal bersih + PPN = grand total, dan cocok dengan retur.
    $creditNote = CreditNote::query()->where('sales_return_id', $confirmed->id)->firstOrFail();

    expect((string) $creditNote->subtotal)->toBe((string) $confirmed->subtotal)
        ->and(round((float) $creditNote->subtotal + (float) $creditNote->tax_amount, 2))->toBe(round((float) $creditNote->grand_total, 2));
});

test('pajak nyata tax-exclusive: Nota Retur menulis TaxDocumentLine dengan dpp_idr dan ppn_idr eksak', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    $group = TaxGroup::factory()->create(['is_active' => true]);
    TaxRule::factory()->create([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.0000',
        'is_inclusive' => false,
        'is_withholding' => false,
        'effective_from' => '2025-01-01',
        'is_active' => true,
    ]);

    ['order' => $order, 'first' => $first, 'firstItem' => $firstItem] = sotSplitDeliveries($fiscalYear, $accounts['revenue'], $group->id);

    $invoice = app(GenerateInvoiceFromSalesOrderAction::class)->execute($order, null, $first);

    TaxInvoice::factory()->create([
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        'branch_id' => $first->branch_id,
        'dpp_idr' => '333000.00',
        'ppn_idr' => '36630.00',
    ]);

    // Retur 1 unit @ 100.000 (tax-exclusive): DPP = 100.000, PPN 11% = 11.000.
    $draft = app(SaveSalesReturnDraftAction::class)->create($first, sotReturnHeader(), [
        ['delivery_order_item_id' => $firstItem->id, 'quantity' => '1.00'],
    ], null);

    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    $creditNote = CreditNote::query()->where('sales_return_id', $confirmed->id)->firstOrFail();
    $nota = TaxInvoice::query()->findOrFail($confirmed->tax_invoice_id);

    expect((float) $nota->dpp_idr)->toBe(100000.0)
        ->and((float) $nota->ppn_idr)->toBe(11000.0)
        ->and((float) $nota->ppn_idr)->toBeGreaterThan(0.0)
        ->and((string) $creditNote->subtotal)->toBe('100000.00')
        ->and((string) $creditNote->tax_amount)->toBe('11000.00')
        ->and((string) $creditNote->grand_total)->toBe('111000.00');

    // Baris pajak CN: satu baris PPN per item, base = nilai baris (tax-exclusive).
    $cnLines = TaxDocumentLine::query()->where('taxable_type', CreditNote::class)->where('taxable_id', $creditNote->id)->get();
    expect($cnLines)->toHaveCount(1)
        ->and((float) $cnLines->first()->base_amount)->toBe(100000.0)
        ->and((float) $cnLines->first()->tax_amount)->toBe(11000.0);
});

test('create-invoice menerima delivery_order_id (ULID) dan menolak surat jalan milik SO lain dengan 404', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);
    ['branch' => $branch, 'order' => $order, 'do' => $do] = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00');

    // Surat jalan dari SO lain pada cabang yang sama.
    $other = sotDispatchedDelivery($fiscalYear, $accounts['revenue'], '4.00', $branch);

    // Izin modul sales_order diberikan agar 404 berasal dari cakupan cabang, bukan dari izin (403).
    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['sales_order', 'sales_return'], ['sales_order.edit']));

    postJson("/api/sales-orders/{$order->ulid}/create-invoice", ['delivery_order_id' => $other['do']->ulid])
        ->assertNotFound();

    postJson("/api/sales-orders/{$order->ulid}/create-invoice", ['delivery_order_id' => $do->ulid])
        ->assertCreated()
        ->assertJsonPath('data.sales_order_id', $order->id);

    // Surat jalan yang dipilih tertaut ke faktur (dicek di database; respons tidak memuat delivery_order_id).
    expect(CustomerInvoice::query()->where('sales_order_id', $order->id)->value('delivery_order_id'))
        ->toBe($do->id);
});

/*
 |--------------------------------------------------------------------------
 | End-to-end: pelunasan faktur O2C dengan kas + bukti potong PPh 23
 |--------------------------------------------------------------------------
 */

test('pelunasan faktur O2C dari surat jalan dengan kas dan PPh 23 menutup faktur dan menyeimbangkan jurnal', function () {
    $fiscalYear = sotFiscalYear();
    $accounts = sotAccounts($fiscalYear);

    // Akun kas, PPh 23 dibayar dimuka, dan default PPh untuk slip (sesuai Track 1A).
    $coaVersionId = $accounts['revenue']->coa_version_id;
    $bank = Account::factory()->create([
        'coa_version_id' => $coaVersionId,
        'code' => '11110',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    $prepaidPph = Account::factory()->create([
        'coa_version_id' => $coaVersionId,
        'code' => '11500',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
    Setting::set('tax_pph_prepaid_default_account_id', (string) $prepaidPph->id);

    // Faktur O2C dari surat jalan: 4 unit x 100.000 = 400.000 (belum termasuk PPN, tanpa grup pajak).
    ['invoice' => $invoice, 'do' => $do] = sotBilledFromDelivery($fiscalYear, $accounts['revenue'], '4.00');

    $invoice->forceFill(['status' => 'sent', 'amount_due' => $invoice->grand_total])->save();

    // Bukti potong PPh 23 atas faktur (2%) sebagai piutang PPh dibayar dimuka.
    $withheld = round((float) $invoice->grand_total * 0.02, 2);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $do->branch_id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $invoice->id,
        'account_id' => $prepaidPph->id,
        'withholding_amount' => $withheld,
        'withholding_amount_idr' => $withheld,
        'dpp_amount' => $invoice->grand_total,
    ]);

    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $do->branch_id,
        'customer_id' => $do->customer_id,
        'fiscal_year_id' => $fiscalYear->id,
        'receipt_date' => '2026-02-10',
        'bank_account_id' => $bank->id,
        'total_amount' => (float) $invoice->grand_total - $withheld,
    ]);

    app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => (float) $invoice->grand_total - $withheld,
        'withholding_amount' => $withheld,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    expect((float) $invoice->refresh()->amount_due)->toBe(0.0)
        ->and($invoice->status)->toBe('paid')
        ->and($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    $debit = round((float) $journal->lines()->sum('debit'), 2);
    $credit = round((float) $journal->lines()->sum('credit'), 2);

    expect($debit)->toBe($credit)
        ->and((float) $journal->lines()->where('account_id', $bank->id)->sum('debit'))->toBe((float) $receipt->total_amount)
        ->and((float) $journal->lines()->where('account_id', $prepaidPph->id)->sum('debit'))->toBe($withheld);
});
