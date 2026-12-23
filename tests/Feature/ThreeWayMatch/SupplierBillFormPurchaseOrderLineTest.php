<?php

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('three-way-match');

/**
 * PO + GR confirmed (10 x 100) untuk satu produk stok, jurnal GR sudah mengkredit 21150.
 *
 * @return array{po: PurchaseOrder, line: PurchaseOrderItem, receipt: GoodsReceipt, branch: Branch, fiscal_year: FiscalYear, expense: Account, grir: Account}
 */
function sbfplFixture(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true, 'is_active' => true]);
    $coaVersion = createAccountingControlFixture('2026');
    $account = static fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);
    $account('21100', 'liability', 'credit');
    $account('51000', 'expense', 'debit');

    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $purchaseOrder = PurchaseOrder::factory()->create([
        'supplier_id' => Supplier::factory()->create(['branch_id' => $branch->id])->id,
        'warehouse_id' => $warehouse->id,
        'status' => 'fully_received',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'company_id' => $company->id,
        'order_date' => '2026-03-01',
    ]);
    $line = $purchaseOrder->items()->create([
        'product_id' => Product::factory()->create(['type' => 'raw_material'])->id,
        'unit_id' => Unit::factory()->create()->id,
        'quantity' => '10',
        'quantity_received' => '10',
        'unit_price' => '100',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '1000.00',
    ]);
    $receipt = GoodsReceipt::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $warehouse->id,
        'receipt_date' => '2026-03-15',
        'status' => 'confirmed',
        'journal_entry_id' => null,
        'confirmed_by' => null,
        'confirmed_at' => now(),
    ]);
    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $receipt->id,
        'purchase_order_item_id' => $line->id,
        'product_id' => $line->product_id,
        'unit_id' => $line->unit_id,
        'quantity_received' => '10',
        'quantity_accepted' => '10',
        'quantity_rejected' => 0,
        'unit_price' => '100',
    ]);
    app(PostGoodsReceiptJournalAction::class)->execute($receipt->fresh(['items']));

    return [
        'po' => $purchaseOrder,
        'line' => $line,
        'receipt' => $receipt->fresh(['items']),
        'branch' => $branch,
        'fiscal_year' => FiscalYear::query()->where('name', '2026')->firstOrFail(),
        'expense' => $account('52000', 'expense', 'debit'),
        'grir' => Account::query()->where('coa_version_id', $coaVersion->id)->where('code', '21150')->firstOrFail(),
    ];
}

/**
 * Payload berbentuk sama dengan yang dikirim form layar: FK berupa string, field kosong berupa ''.
 *
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $itemOverrides
 * @return array<string, mixed>
 */
function sbfplFormPayload(array $fixture, array $itemOverrides = [], string $status = 'confirmed'): array
{
    return [
        'bill_number' => '',
        'supplier_id' => (string) $fixture['po']->supplier_id,
        'branch_id' => (string) $fixture['branch']->id,
        'department_id' => '',
        'fiscal_year_id' => (string) $fixture['fiscal_year']->id,
        'purchase_order_id' => (string) $fixture['po']->id,
        'goods_receipt_id' => '',
        'supplier_invoice_number' => '',
        'supplier_invoice_date' => null,
        'bill_date' => '2026-03-20',
        'due_date' => '2026-04-20',
        'payment_terms' => '',
        'currency' => 'IDR',
        'status' => $status,
        'notes' => '',
        'items' => [array_merge([
            'product_id' => (string) $fixture['line']->product_id,
            'account_id' => (string) $fixture['expense']->id,
            'account_label' => 'Beban',
            'description' => 'Bahan baku',
            'quantity' => 10,
            'unit_price' => 100,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'purchase_order_item_id' => (string) $fixture['line']->id,
            'goods_receipt_item_id' => '',
            'notes' => '',
        ], $itemOverrides)],
    ];
}

function sbfplNetCredit(int $accountId): string
{
    $total = '0.00';

    foreach (JournalEntryLine::query()->where('account_id', $accountId)->get(['debit', 'credit']) as $line) {
        $total = bcadd($total, bcsub((string) $line->credit, (string) $line->debit, 2), 2);
    }

    return $total;
}

test('tagihan dari form dengan baris PO yang cocok langsung dikonfirmasi dan mengosongkan 21150', function () {
    $fixture = sbfplFixture();
    Sanctum::actingAs(createTestUserWithPermissions(['supplier_bill', 'supplier_bill.create']), ['*']);

    expect(sbfplNetCredit($fixture['grir']->id))->toBe('1000.00');

    $response = postJson('/api/supplier-bills', sbfplFormPayload($fixture))
        ->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.items.0.purchase_order_item_id', $fixture['line']->id);

    $item = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail()->items()->firstOrFail();

    expect($item->match_status)->toBe('matched')
        ->and($item->goods_receipt_item_id)->toBe($fixture['receipt']->items->first()->id)
        ->and(sbfplNetCredit($fixture['grir']->id))->toBe('0.00');
});

test('form edit menerima ulid PO dan baris PO tersimpan, lalu konfirmasi tidak tertahan', function () {
    $fixture = sbfplFixture();
    Sanctum::actingAs(createTestUserWithPermissions(['supplier_bill', 'supplier_bill.create', 'supplier_bill.edit']), ['*']);

    $ulid = postJson('/api/supplier-bills', sbfplFormPayload($fixture, status: 'draft'))->assertCreated()->json('data.ulid');
    $saved = getJson("/api/supplier-bills/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.purchase_order.ulid', $fixture['po']->ulid)
        ->json('data');

    $payload = sbfplFormPayload($fixture, [
        'purchase_order_item_id' => (string) $saved['items'][0]['purchase_order_item_id'],
    ]);
    $payload['bill_number'] = $saved['bill_number'];

    putJson("/api/supplier-bills/{$ulid}", $payload)
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.items.0.purchase_order_item_id', $fixture['line']->id);
});

test('opsi baris PO untuk tagihan menawarkan baris yang sudah diterima penuh', function () {
    $fixture = sbfplFixture();
    $fixture['line']->update(['discount_percent' => 5, 'tax_percent' => 11]);
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order']), ['*']);
    $url = "/api/purchase-orders/{$fixture['po']->ulid}/item-options";

    // Mode penerimaan barang tidak berubah: baris yang diterima penuh tetap disembunyikan.
    getJson($url)->assertOk()->assertJsonCount(0, 'data');

    getJson("{$url}?for=supplier_bill")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $fixture['line']->id)
        ->assertJsonPath('data.0.product_id', $fixture['line']->product_id)
        ->assertJsonPath('data.0.unit_price', '100.00')
        ->assertJsonPath('data.0.discount_percent', '5.00')
        ->assertJsonPath('data.0.tax_percent', '11.00')
        ->assertJsonPath('data.0.remaining_quantity', '10');
});

test('sisa tagih dikurangi tagihan aktif lain dan mengabaikan tagihan yang sedang diedit atau dibatalkan', function () {
    $fixture = sbfplFixture();
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order', 'supplier_bill', 'supplier_bill.create']), ['*']);
    $url = "/api/purchase-orders/{$fixture['po']->ulid}/item-options?for=supplier_bill";

    $billId = postJson('/api/supplier-bills', sbfplFormPayload($fixture, ['quantity' => 4], 'draft'))->assertCreated()->json('data.id');

    getJson($url)->assertOk()->assertJsonPath('data.0.remaining_quantity', '6');
    getJson("{$url}&supplier_bill_id={$billId}")->assertOk()->assertJsonPath('data.0.remaining_quantity', '10');

    SupplierBill::query()->findOrFail($billId)->update(['status' => 'cancelled']);
    getJson($url)->assertOk()->assertJsonPath('data.0.remaining_quantity', '10');
});

test('baris yang sudah ditagih penuh hanya tampil untuk item yang sedang diedit', function () {
    $fixture = sbfplFixture();
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order', 'supplier_bill', 'supplier_bill.create']), ['*']);
    $url = "/api/purchase-orders/{$fixture['po']->ulid}/item-options?for=supplier_bill";

    postJson('/api/supplier-bills', sbfplFormPayload($fixture))->assertCreated();

    getJson($url)->assertOk()->assertJsonCount(0, 'data');
    getJson("{$url}&current_line_id={$fixture['line']->id}")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.remaining_quantity', '0');
});

test('sisa tagih barang stok mengikuti penerimaan bersih setelah retur, sedangkan jasa mengikuti pesanan', function () {
    $stock = sbfplFixture();
    Sanctum::actingAs(createTestUserWithPermissions(['purchase_order']), ['*']);
    $url = "/api/purchase-orders/{$stock['po']->ulid}/item-options?for=supplier_bill";

    $return = SupplierReturn::factory()->create([
        'purchase_order_id' => $stock['po']->id,
        'goods_receipt_id' => $stock['receipt']->id,
        'supplier_id' => $stock['po']->supplier_id,
        'warehouse_id' => $stock['po']->warehouse_id,
        'status' => 'confirmed',
    ]);
    SupplierReturnItem::factory()->create([
        'supplier_return_id' => $return->id,
        'goods_receipt_item_id' => $stock['receipt']->items->first()->id,
        'product_id' => $stock['line']->product_id,
        'quantity_returned' => 3,
    ]);
    getJson($url)->assertOk()->assertJsonPath('data.0.remaining_quantity', '7');

    // Belum diterima sama sekali: barang stok tampil dengan sisa 0, jasa tetap bisa ditagih penuh.
    $return->update(['status' => 'cancelled']);
    $stock['line']->update(['quantity_received' => 0]);
    getJson($url)->assertOk()->assertJsonPath('data.0.remaining_quantity', '0');

    $stock['line']->product->update(['type' => 'service']);
    getJson($url)->assertOk()->assertJsonPath('data.0.remaining_quantity', '10');
});
