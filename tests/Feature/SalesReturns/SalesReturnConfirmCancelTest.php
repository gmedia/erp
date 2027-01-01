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
use App\Models\TaxInvoice;
use App\Models\Warehouse;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('sales-returns');

// Pembatalan retur memposting jurnal/movement pada Carbon::now(); patok ke 2026 agar
// tetap berada di FY 2026 yang dibuat helper tes.
beforeEach(fn () => Carbon::setTestNow('2026-01-25 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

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

test('SoD: batal retur confirmed butuh sales_return.confirm (edit saja ditolak 403)', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '1.00'), null);
    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    // Pemegang sales_return.edit saja: TIDAK boleh batal confirmed (403), dan status tetap confirmed.
    try {
        app(CancelSalesReturnAction::class)->execute($confirmed, null, canEdit: true, canConfirm: false);
        $this->fail('Batal confirmed tanpa sales_return.confirm seharusnya ditolak.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)
            ->and($exception->errorCode)->toBe('sales_return.cancel_forbidden');
    }

    expect($confirmed->refresh()->status)->toBe(SalesReturn::STATUS_CONFIRMED);

    // Dengan sales_return.confirm, pembatalan confirmed berhasil.
    app(CancelSalesReturnAction::class)->execute($confirmed, null, canEdit: false, canConfirm: true);

    expect($confirmed->refresh()->status)->toBe(SalesReturn::STATUS_CANCELLED);
});

test('batal retur confirmed ikut membatalkan Nota Retur draft/ready_to_export (tidak yatim)', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '1.00'), null);
    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    // Nota Retur yang tertaut dibuat langsung (draft) agar uji tidak bergantung pada faktur keluaran terbit.
    $nota = TaxInvoice::query()->create([
        'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'source_type' => CreditNote::class,
        'source_id' => $confirmed->credit_note_id,
        'branch_id' => $confirmed->branch_id,
        'company_id' => $confirmed->company_id,
        'tax_invoice_number' => 'NR-TEST-' . Str::random(6),
        'tax_date' => '2026-01-20',
        'tax_period_month' => 1,
        'tax_period_year' => 2026,
        'counterparty_name' => 'Pelanggan Contoh',
        'dpp_idr' => '0.00',
        'ppn_idr' => '0.00',
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        'replacement_sequence' => 0,
    ]);
    $confirmed->forceFill(['tax_invoice_id' => $nota->id])->save();

    app(CancelSalesReturnAction::class)->execute($confirmed->refresh(), null);

    expect($nota->refresh()->status)->toBe(TaxInvoice::STATUS_CANCELLED);
});

test('fallback moving-average: unit_cost 0 di DO memakai avg, menulis cogs_amount baris retur dan jurnal COGS', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem, 'warehouse' => $warehouse] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    // Hilangkan HPP baris DO agar resolusi jatuh ke moving average produk+gudang (50.000 dari movement).
    $doItem->forceFill(['unit_cost' => '0.00'])->save();

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '2.00'), null);
    $confirmed = app(ConfirmSalesReturnAction::class)->execute($draft, null);

    $item = $confirmed->items()->firstOrFail();

    expect((float) $item->unit_cost)->toBe(50000.0)
        ->and((float) $item->cogs_amount)->toBe(100000.0)
        ->and($confirmed->cogs_journal_entry_id)->not->toBeNull();

    $movement = StockMovement::query()
        ->where('reference_type', SalesReturn::class)
        ->where('reference_id', $confirmed->id)
        ->where('movement_type', 'sales_return')
        ->firstOrFail();

    expect((float) $movement->unit_cost)->toBe((float) $item->unit_cost)
        ->and((int) $movement->warehouse_id)->toBe($warehouse->id);
});

test('POST /api/sales-returns menerima delivery_order_id (ULID) dan menolak DO cabang lain 404 sebelum validasi', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    Sanctum::actingAs(CreatesBranchScopedUser::make((int) $do->branch_id, ['sales_return'], ['sales_return.create']));

    postJson('/api/sales-returns', [
        'delivery_order_id' => $do->ulid,
        'return_date' => '2026-01-20',
        'reason' => 'damaged',
        'items' => srItems($doItem->id, '1.00'),
    ])->assertCreated()
        ->assertJsonPath('data.status', SalesReturn::STATUS_DRAFT);

    // DO milik cabang lain: 404 seragam walau payload tidak valid (tanpa oracle 422).
    $otherDo = srDispatchedDelivery($fiscalYear, $revenue, '4.00')['do'];

    postJson('/api/sales-returns', ['delivery_order_id' => $otherDo->ulid, 'items' => 'bukan-array'])
        ->assertNotFound();
});

test('filter ?search= mencocokkan nomor retur, alasan, dan nama pelanggan (escape wildcard)', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '4.00');

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, ['return_date' => '2026-01-20', 'reason' => 'barang rusak total'], srItems($doItem->id, '1.00'), null);

    Sanctum::actingAs(CreatesBranchScopedUser::make((int) $do->branch_id, ['sales_return'], ['sales_return.edit']));

    $byReason = collect(getJson('/api/sales-returns?search=rusak%20total')->assertOk()->json('data'))->pluck('ulid');
    expect($byReason)->toContain($draft->ulid);

    $byNumber = collect(getJson('/api/sales-returns?search=' . urlencode($draft->return_number))->assertOk()->json('data'))->pluck('ulid');
    expect($byNumber)->toContain($draft->ulid);

    // Wildcard `%` dan `_` harus di-escape: pola literal tidak boleh cocok dengan semuanya.
    $wildcard = collect(getJson('/api/sales-returns?search=%25')->assertOk()->json('data'))->pluck('ulid');
    expect($wildcard)->not->toContain($draft->ulid);
});

test('confirm retur tidak 409 saat nomor CN tahun berjalan sudah ada (seed CN-YYYY-000001..000003)', function () {
    $fiscalYear = srFiscalYear();
    $revenue = srAccounts($fiscalYear);
    ['do' => $do, 'doItem' => $doItem] = srDispatchedDelivery($fiscalYear, $revenue, '10.00');

    // Data CN sudah ada sebelum retur di-confirm (pola seed ArSampleDataSeeder). Counter
    // document_sequences belum tersinkron: tanpa sinkron, nomor berikutnya bentrok 1062 -> 409.
    $year = $fiscalYear->start_date->format('Y');
    foreach (['000001', '000002', '000003'] as $sequence) {
        CreditNote::factory()->create([
            'credit_note_number' => "CN-{$year}-{$sequence}",
            'customer_id' => $do->customer_id,
            'branch_id' => $do->branch_id,
            'fiscal_year_id' => $fiscalYear->id,
        ]);
    }

    $draft = app(SaveSalesReturnDraftAction::class)->create($do, srHeader(), srItems($doItem->id, '1.00'), null);

    Sanctum::actingAs(CreatesBranchScopedUser::make((int) $do->branch_id, ['sales_return'], ['sales_return.confirm']));

    postJson("/api/sales-returns/{$draft->ulid}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', SalesReturn::STATUS_CONFIRMED);

    $creditNote = CreditNote::query()->where('sales_return_id', $draft->id)->firstOrFail();

    expect($creditNote->credit_note_number)->toBe("CN-{$year}-000004");
});
