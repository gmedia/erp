<?php

use App\Actions\SalesReturns\CancelSalesReturnAction;
use App\Actions\SalesReturns\ConfirmSalesReturnAction;
use App\Actions\SalesReturns\SaveSalesReturnDraftAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\SalesReturn;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class)->group('sales-returns');

/**
 * Setiap tes membuat datanya sendiri (mandiri): tahun fiskal, COA, produk, gudang, SO, dan DO.
 * Nama helper diberi awalan `sr` agar tidak bentrok dengan helper tes modul lain (Pest memuat global).
 */
function srFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * COA aktif untuk jurnal HPP, persediaan, kliring, AR, dan pendapatan penjualan (4-1000).
 *
 * @return Account akun pendapatan penjualan (dipakai sebagai account_id baris SO)
 */
function srAccounts(FiscalYear $fiscalYear): Account
{
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    foreach ([
        ['51000', 'expense', 'debit'],
        ['11300', 'asset', 'debit'],
        [InterBranchClearingService::CLEARING_CODE, 'asset', 'debit'],
        ['11200', 'asset', 'debit'],
    ] as [$code, $type, $balance]) {
        Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $type,
            'normal_balance' => $balance,
            'is_active' => true,
        ]);
    }

    return Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => '40100',
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);
}

/**
 * SO confirmed dengan satu baris stok, lalu DO dispatched untuk $deliveredQty unit.
 *
 * @return array{do: DeliveryOrder, doItem: DeliveryOrderItem, warehouse: Warehouse}
 */
function srDispatchedDelivery(FiscalYear $fiscalYear, Account $revenueAccount, string $deliveredQty): array
{
    $branch = Branch::factory()->create();
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['type' => 'finished_good']);

    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create()->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
    ]);

    $soItem = SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
        'account_id' => $revenueAccount->id,
        'quantity' => '10.00',
        'delivered_quantity' => $deliveredQty,
        'unit_price' => '100000.00',
        'line_total' => '1000000.00',
    ]);

    $do = DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-2026-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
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

    return ['do' => $do, 'doItem' => $doItem, 'warehouse' => $warehouse];
}

/**
 * Header retur (tanggal + alasan) sesuai kontrak SaveSalesReturnDraftAction.
 *
 * @return array<string, mixed>
 */
function srHeader(): array
{
    return ['return_date' => '2026-01-20', 'reason' => 'damaged'];
}

/**
 * Satu baris retur untuk delivery_order_item tertentu.
 *
 * @return list<array{delivery_order_item_id: int, quantity: string}>
 */
function srItems(int $doItemId, string $quantity): array
{
    return [['delivery_order_item_id' => $doItemId, 'quantity' => $quantity]];
}

test('retur melebihi qty terkirim ditolak 422 sales_return.over_return', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    try {
        app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '5.00'), null);
        $this->fail('Retur melebihi qty terkirim seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('sales_return.over_return');
    }
});

test('retur yang sudah dikonfirmasi mengurangi batas retur berikutnya (anti over-return)', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $save = app(SaveSalesReturnDraftAction::class);
    $first = $save->create($do, srHeader(), srItems($doItem->id, '3.00'), null);
    app(ConfirmSalesReturnAction::class)->execute($first, null);

    // Setelah retur 3.00 terkonfirmasi, sisa retur tinggal 1.00: 1.50 harus ditolak.
    try {
        $save->create($do, srHeader(), srItems($doItem->id, '1.50'), null);
        $this->fail('Retur melewati sisa batas seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->errorCode)->toBe('sales_return.over_return');
    }

    // Tepat sisa 1.00 masih diterima.
    $second = $save->create($do, srHeader(), srItems($doItem->id, '1.00'), null);
    expect($second->status)->toBe(SalesReturn::STATUS_DRAFT);
});

test('konfirmasi retur memposting stok masuk, membuat credit note tertaut, dan mengisi COGS', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem, 'warehouse' => $warehouse] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '2.00'), null);

    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    expect($confirmed->status)->toBe(SalesReturn::STATUS_CONFIRMED)
        ->and($confirmed->credit_note_id)->not->toBeNull()
        ->and($confirmed->cogs_journal_entry_id)->not->toBeNull();

    $movement = StockMovement::query()
        ->where('reference_type', SalesReturn::class)
        ->where('reference_id', $confirmed->id)
        ->where('movement_type', 'sales_return')
        ->firstOrFail();

    expect((float) $movement->quantity_in)->toBe(2.0)
        ->and((float) $movement->unit_cost)->toBe(50000.0)
        ->and((int) $movement->warehouse_id)->toBe($warehouse->id);

    $creditNote = CreditNote::query()->findOrFail($confirmed->credit_note_id);

    expect($creditNote->sales_return_id)->toBe($confirmed->id)
        ->and($creditNote->status)->toBe('confirmed');
});

test('batal retur ditolak 422 bila credit note sudah diaplikasikan', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '1.00'), null);
    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    CreditNote::query()->whereKey($confirmed->credit_note_id)->update(['status' => 'applied']);

    try {
        app(CancelSalesReturnAction::class)->execute($confirmed->refresh(), null);
        $this->fail('Pembatalan retur dengan CN teraplikasi seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('sales_return.credit_note_applied');
    }

    expect($confirmed->refresh()->status)->toBe(SalesReturn::STATUS_CONFIRMED);
});
