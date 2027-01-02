<?php

use App\Actions\Tax\QuotePurchaseNotaReturAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\FiscalYear;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Tax\PurchaseReturnTaxCalculator;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class)->group('tax-invoices');

const PNR_PERMISSIONS = [
    'purchase_order', 'purchase_order.create',
    'goods_receipt', 'goods_receipt.create',
    'supplier_bill', 'supplier_bill.create', 'supplier_bill.edit', 'supplier_bill.delete',
    'supplier_return', 'supplier_return.create', 'supplier_return.edit',
    'tax_report', 'tax_report.create', 'tax_report.edit', 'tax_report.delete',
    'coretax_export', 'coretax_export.create',
];

beforeEach(function (): void {
    travelTo('2026-04-15 09:00:00');

    $coa = createAccountingControlFixture('2026');
    $account = fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
    ]);

    $this->ap = $account('21100', 'liability', 'credit');
    $this->inputVat = $account('11400', 'asset', 'debit');
    $this->variance = $account('51000', 'expense', 'debit');
    $this->grir = Account::query()->where('code', '21150')->firstOrFail();
    $this->branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $this->warehouse = Warehouse::factory()->create(['branch_id' => $this->branch->id]);
    $this->supplier = Supplier::factory()->create(['npwp_16' => '0123456789012345']);

    Sanctum::actingAs(createTestUserWithPermissions(PNR_PERMISSIONS), ['*']);
});

/**
 * Pembelian lengkap lewat API: PO, penerimaan barang, tagihan terkonfirmasi, dan faktur pajak masukan siap ekspor.
 * Rincian pajak tagihan disinkronkan langsung karena belum ada API yang membuatnya.
 *
 * @param  array<string, mixed>  $rule  aturan PPN masukan; null = tagihan tanpa rincian pajak
 * @param  array<string, mixed>  $invoice  isian faktur pajak masukan
 * @return array{receiptItemId: int, productId: int, bill: SupplierBill, original: TaxInvoice}
 */
function pnrPurchase(
    string $received = '10',
    ?string $billed = null,
    string $price = '100000',
    ?array $rule = [],
    array $invoice = [],
    ?Product $product = null,
    ?Unit $unit = null,
    ?TaxRule $snapshotRule = null,
): array {
    $test = test();
    $product ??= Product::factory()->create(['type' => 'finished_good']);
    $unit ??= Unit::factory()->create();

    $order = PurchaseOrder::query()->findOrFail(postJson('/api/purchase-orders', [
        'supplier_id' => $test->supplier->id,
        'warehouse_id' => $test->warehouse->id,
        'order_date' => '2026-03-02',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [['product_id' => $product->id, 'unit_id' => $unit->id, 'quantity' => $received, 'unit_price' => $price, 'tax_percent' => 11]],
    ])->assertCreated()->json('data.id'));
    $order->update(['status' => 'confirmed']);

    $receipt = postJson('/api/goods-receipts', [
        'purchase_order_id' => $order->id,
        'warehouse_id' => $test->warehouse->id,
        'receipt_date' => '2026-03-06',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $order->items()->firstOrFail()->id, 'product_id' => $product->id, 'unit_id' => $unit->id,
            'quantity_received' => $received, 'quantity_accepted' => $received, 'quantity_rejected' => 0, 'unit_price' => $price,
        ]],
    ])->assertCreated()->json('data');

    $billItem = [
        'goods_receipt_item_id' => $receipt['items'][0]['id'], 'purchase_order_item_id' => $order->items()->firstOrFail()->id,
        'product_id' => $product->id, 'account_id' => $test->variance->id,
        'description' => 'Kertas A4 80 gram', 'quantity' => $billed ?? $received, 'unit_price' => $price, 'tax_percent' => 11,
    ];

    if ($snapshotRule instanceof TaxRule) {
        $billItem['tax_rule_id'] = $snapshotRule->id;
    }

    $bill = SupplierBill::query()->findOrFail(postJson('/api/supplier-bills', [
        'supplier_id' => $test->supplier->id,
        'purchase_order_id' => $order->id,
        'goods_receipt_id' => $receipt['id'],
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-10',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [$billItem],
    ])->assertCreated()->json('data.id'));

    if ($rule !== null) {
        $taxRule = TaxRule::factory()->consultantApproved()->create([
            'tax_type' => 'ppn_input', 'rate_percent' => '11', 'account_id' => $test->inputVat->id, 'effective_from' => '2026-01-01', ...$rule,
        ]);
        app(SyncDocumentTaxLinesAction::class)->execute($bill, $taxRule->tax_group_id);
    }

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])->assertOk()->assertJsonPath('data.status', 'confirmed');

    return [
        'receiptItemId' => $receipt['items'][0]['id'],
        'productId' => $product->id,
        'bill' => $bill->refresh(),
        'original' => pnrOriginal($bill, $invoice),
    ];
}

function pnrOriginal(SupplierBill $bill, array $invoice = []): TaxInvoice
{
    static $sequence = 0;

    $ulid = postJson('/api/tax-invoices', [
        'source_type' => SupplierBill::class,
        'source_id' => $bill->id,
        'tax_invoice_number' => sprintf('0400260000000%04d', ++$sequence),
        'tax_date' => '2026-03-10',
        ...$invoice,
    ])->assertCreated()->json('data.ulid');
    postJson("/api/tax-invoices/{$ulid}/ready")->assertOk();

    return TaxInvoice::query()->where('ulid', $ulid)->firstOrFail();
}

/**
 * Tagihan ber-snapshot PMK 131/2024 (tarif 12%, DPP nilai lain 11/12) tanpa tax_document_lines.
 *
 * @return array{0: TaxRule, 1: array{receiptItemId: int, productId: int, bill: SupplierBill, original: TaxInvoice}}
 */
function pnrSnapshotPurchase(): array
{
    $test = test();
    $rule = TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_input',
        'rate_percent' => '12',
        'dpp_multiplier' => '0.91666667',
        'account_id' => $test->inputVat->id,
        'effective_from' => '2026-01-01',
    ]);

    return [$rule, pnrPurchase(
        rule: null,
        snapshotRule: $rule,
        invoice: ['dpp_idr' => '916666.67', 'ppn_idr' => '110000.00'],
    )];
}

function pnrDraftBill(): SupplierBill
{
    $test = test();
    $bill = SupplierBill::factory()->create([
        'branch_id' => $test->branch->id,
        'supplier_id' => $test->supplier->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-10',
        'currency' => 'IDR',
        'status' => 'draft',
    ]);

    $bill->items()->create([
        'account_id' => $test->variance->id,
        'description' => 'Kertas A4 80 gram',
        'quantity' => 10,
        'unit_price' => 100000,
        'discount_percent' => 0,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]);

    return $bill->refresh();
}

function pnrSyncBillTaxLines(SupplierBill $bill): void
{
    $rule = TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_input',
        'rate_percent' => '11',
        'account_id' => test()->inputVat->id,
        'effective_from' => '2026-01-01',
    ]);
    app(SyncDocumentTaxLinesAction::class)->execute($bill, $rule->tax_group_id);
}

/**
 * @param  array{receiptItemId: int, productId: int}  $purchase
 */
function pnrReturn(array $purchase, string $quantity = '3', string $status = 'confirmed', string $price = '100000'): SupplierReturn
{
    $bill = $purchase['bill'];

    return SupplierReturn::query()->findOrFail(postJson('/api/supplier-returns', [
        'purchase_order_id' => $bill->purchase_order_id,
        'goods_receipt_id' => $bill->goods_receipt_id,
        'supplier_id' => $bill->supplier_id,
        'warehouse_id' => test()->warehouse->id,
        'return_date' => '2026-03-18',
        'reason' => 'defective',
        'status' => $status,
        'items' => [[
            'goods_receipt_item_id' => $purchase['receiptItemId'], 'product_id' => $purchase['productId'],
            'quantity_returned' => $quantity, 'unit_price' => $price,
        ]],
    ])->assertCreated()->json('data.id'));
}

function pnrCreate(SupplierReturn $return, TaxInvoice $original, array $overrides = []): TestResponse
{
    static $sequence = 0;

    return postJson("/api/supplier-returns/{$return->ulid}/nota-retur", [
        'original_tax_invoice_id' => $original->id,
        'tax_invoice_number' => sprintf('NR-2026-%04d', ++$sequence),
        'tax_date' => '2026-03-20',
        ...$overrides,
    ]);
}

/**
 * Baris jurnal sebagai `kode akun => [debit, kredit]`.
 *
 * @return array<string, array{string, string}>
 */
function pnrLines(?int $journalEntryId): array
{
    return JournalEntryLine::query()->with('account')->where('journal_entry_id', $journalEntryId)->orderBy('id')->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [$line->account->code => [(string) $line->debit, (string) $line->credit]])
        ->all();
}

/** Saldo debit bersih akun dari semua jurnal posted. */
function pnrBalance(Account $account): string
{
    $lines = JournalEntryLine::query()->where('account_id', $account->id)->whereRelation('journalEntry', 'status', 'posted');

    return bcsub((string) $lines->sum('debit'), (string) $lines->sum('credit'), 2);
}

// ---------------------------------------------------------------------------
// Alur lengkap
// ---------------------------------------------------------------------------

test('dari pesanan pembelian sampai berkas Retur PM: nota retur, jurnal, dan ekspor memakai angka yang sama', function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_NOTA_RETUR_XML)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    $purchase = pnrPurchase();
    $original = $purchase['original'];
    expect($original->only(['dpp_idr', 'ppn_idr']))->toBe(['dpp_idr' => '1000000.00', 'ppn_idr' => '110000.00'])
        ->and(pnrBalance($this->inputVat))->toBe('110000.00');

    $return = pnrReturn($purchase);
    $payable = pnrBalance($this->ap);

    // Angka dari klien harus diabaikan: nilainya selalu dihitung dari barang yang diretur.
    $data = pnrCreate($return, $original, ['dpp_idr' => '1', 'ppn_idr' => '999999', 'ppnbm_idr' => '5'])->assertCreated()->json('data');
    $note = TaxInvoice::query()->findOrFail($data['id']);
    $entry = JournalEntry::query()->findOrFail($note->journal_entry_id);

    expect($note->only(['direction', 'document_kind', 'source_type', 'source_id', 'replaced_tax_invoice_id', 'status', 'dpp_idr', 'ppn_idr', 'ppnbm_idr', 'tax_period_month', 'counterparty_npwp_16', 'branch_id']))->toBe([
        'direction' => 'input',
        'document_kind' => 'nota_retur',
        'source_type' => SupplierReturn::class,
        'source_id' => $return->id,
        'replaced_tax_invoice_id' => $original->id,
        'status' => 'draft',
        'dpp_idr' => '300000.00',
        'ppn_idr' => '33000.00',
        'ppnbm_idr' => '0.00',
        'tax_period_month' => 3,
        'counterparty_npwp_16' => '0123456789012345',
        'branch_id' => $this->branch->id,
    ])
        ->and(pnrLines($entry->id))->toBe(['21150' => ['33000.00', '0.00'], '11400' => ['0.00', '33000.00']])
        ->and($entry->entry_date->toDateString())->toBe('2026-03-20')
        ->and($entry->status)->toBe('posted')
        ->and($entry->branch_id)->toBe($this->branch->id)
        ->and($entry->description)->not->toContain('purchase_nota_retur.')
        ->and([$entry->source_type, $entry->source_id])->toBe([TaxInvoice::class, $note->id])
        ->and(pnrBalance($this->inputVat))->toBe('77000.00')
        ->and(pnrBalance($this->ap))->toBe($payable)
        ->and($purchase['bill']->refresh()->amount_due)->toBe('1110000.00');

    postJson("/api/tax-invoices/{$note->ulid}/ready")->assertOk();
    postJson('/api/coretax-exports', [
        'branch_id' => $this->branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertAccepted();

    $batch = CoretaxExportBatch::query()->sole();
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    $exported = simplexml_load_string((string) Storage::disk($batch->storage_disk)->get($batch->storage_path))->InputReturnDataList->InputReturnData;
    $document = $exported->TransactionDocumentData;
    $row = $exported->TransactionDetailsData->Rows;

    expect($exported)->toHaveCount(1)
        ->and((string) $document->InvoiceNumber)->toBe($original->tax_invoice_number)
        ->and((string) $document->SellerTIN)->toBe('0123456789012345')
        ->and((string) $document->ReturnDate)->toBe('20-03-2026')
        ->and((string) $document->ReturnTaxBase)->toBe('300000')
        ->and((string) $document->ReturnVAT)->toBe('33000')
        ->and((string) $row->Quantity)->toBe('10')
        ->and((string) $row->ReturnQuantity)->toBe('3')
        ->and((string) $row->ReturnVAT)->toBe('33000')
        ->and($note->refresh()->status)->toBe(TaxInvoice::STATUS_EXPORTED);
});

test('daftar faktur asal menampilkan nilai hitungan server, lalu nota yang berlaku menggantikannya', function (): void {
    $purchase = pnrPurchase();
    pnrPurchase();
    $return = pnrReturn($purchase);
    $url = "/api/supplier-returns/{$return->ulid}/nota-retur";

    getJson($url)->assertOk()->assertExactJson(['data' => [
        'note' => null,
        'can_create' => true,
        'originals' => [[
            'id' => $purchase['original']->id,
            'tax_invoice_number' => $purchase['original']->tax_invoice_number,
            'tax_date' => '2026-03-10',
            'bill_number' => $purchase['bill']->bill_number,
            'dpp_idr' => '300000.00',
            'ppn_idr' => '33000.00',
        ]],
    ]]);

    $noteId = pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id');

    getJson($url)->assertOk()
        ->assertJsonPath('data.note.id', $noteId)
        ->assertJsonPath('data.can_create', false)
        ->assertJsonPath('data.originals', []);

    getJson('/api/supplier-returns/' . pnrReturn($purchase, '1', 'draft')->ulid . '/nota-retur')->assertOk()
        ->assertJsonPath('data.can_create', false);
});

test('daftar faktur asal beberapa tagihan memakai query nota aktif yang terbatas', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $firstItem = $purchase['bill']->items()->firstOrFail();

    $secondBill = SupplierBill::factory()->confirmed()->create([
        'branch_id' => $this->branch->id,
        'supplier_id' => $this->supplier->id,
        'fiscal_year_id' => $purchase['bill']->fiscal_year_id,
        'purchase_order_id' => $purchase['bill']->purchase_order_id,
        'goods_receipt_id' => $purchase['bill']->goods_receipt_id,
        'bill_date' => '2026-03-11',
        'due_date' => '2026-04-11',
        'currency' => 'IDR',
        'status' => 'confirmed',
    ]);
    $secondBill->items()->create([
        'goods_receipt_item_id' => $firstItem->goods_receipt_item_id,
        'purchase_order_item_id' => $firstItem->purchase_order_item_id,
        'product_id' => $firstItem->product_id,
        'account_id' => $firstItem->account_id,
        'description' => $firstItem->description,
        'quantity' => $firstItem->quantity,
        'unit_price' => $firstItem->unit_price,
        'discount_percent' => $firstItem->discount_percent,
        'tax_percent' => $firstItem->tax_percent,
        'line_total' => $firstItem->line_total,
    ]);
    $secondOriginal = TaxInvoice::factory()->input()->ready()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $purchase['original']->company_id,
        'source_type' => SupplierBill::class,
        'source_id' => $secondBill->id,
        'tax_invoice_number' => '04002600000009999',
        'tax_date' => '2026-03-11',
        'dpp_idr' => '1000000.00',
        'ppn_idr' => '110000.00',
    ]);

    DB::enableQueryLog();
    DB::flushQueryLog();

    try {
        $response = getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertOk();
        $queries = DB::getQueryLog();
    } finally {
        DB::disableQueryLog();
    }

    $ids = collect($response->json('data.originals'))->pluck('id')->sort()->values()->all();
    expect($ids)->toBe(collect([$purchase['original']->id, $secondOriginal->id])->sort()->values()->all());

    $taxInvoiceQueries = collect($queries)
        ->filter(fn (array $query): bool => str_contains($query['query'], 'tax_invoices'))
        ->count();
    expect($taxInvoiceQueries)->toBeLessThanOrEqual(4);
});

// ---------------------------------------------------------------------------
// Nilai
// ---------------------------------------------------------------------------

test('DPP nota mengikuti dasar DPP nilai lain bila faktur asalnya dicatat begitu', function (): void {
    $purchase = pnrPurchase(rule: ['rate_percent' => '12', 'dpp_multiplier' => '0.91666667']);
    expect($purchase['original']->only(['dpp_idr', 'ppn_idr']))->toBe(['dpp_idr' => '916666.67', 'ppn_idr' => '110000.00']);

    pnrCreate(pnrReturn($purchase), $purchase['original'])->assertCreated()
        ->assertJsonPath('data.dpp_idr', '275000.00')
        ->assertJsonPath('data.ppn_idr', '33000.00');
});

test('retur penuh tagihan ber-snapshot PMK 131/2024 memakai DPP nilai lain dan PPN efektif 11%', function (): void {
    [$rule, $purchase] = pnrSnapshotPurchase();
    $item = $purchase['bill']->items()->sole();

    expect($item->only(['tax_rule_id', 'tax_percent', 'dpp_multiplier_snapshot', 'dpp_amount', 'tax_amount']))->toBe([
        'tax_rule_id' => $rule->id,
        'tax_percent' => '12.00',
        'dpp_multiplier_snapshot' => '0.91666667',
        'dpp_amount' => '916666.67',
        'tax_amount' => '110000.00',
    ])
        ->and($purchase['original']->only(['dpp_idr', 'ppn_idr']))->toBe(['dpp_idr' => '916666.67', 'ppn_idr' => '110000.00'])
        ->and(pnrBalance($this->inputVat))->toBe('110000.00');

    $return = pnrReturn($purchase, '10');
    $quote = app(QuotePurchaseNotaReturAction::class)->execute($purchase['original'], $return);

    expect($quote)->toBe([
        'dpp' => '916666.67',
        'ppn' => '110000.00',
        'vat_by_item' => [$item->id => '110000.00'],
    ]);

    $note = TaxInvoice::query()->findOrFail(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id'));
    $entry = JournalEntry::query()->findOrFail($note->journal_entry_id);

    expect($note->only(['dpp_idr', 'ppn_idr']))->toBe(['dpp_idr' => '916666.67', 'ppn_idr' => '110000.00'])
        ->and(pnrLines($entry->id))->toBe(['21150' => ['110000.00', '0.00'], '11400' => ['0.00', '110000.00']])
        ->and(pnrBalance($this->inputVat))->toBe('0.00');
});

test('retur sebagian tagihan ber-snapshot PMK 131/2024 menghitung PPN efektif 11% per barang', function (): void {
    [, $purchase] = pnrSnapshotPurchase();
    $item = $purchase['bill']->items()->sole();
    $return = pnrReturn($purchase, '3');

    expect(app(QuotePurchaseNotaReturAction::class)->execute($purchase['original'], $return))->toBe([
        'dpp' => '275000.00',
        'ppn' => '33000.00',
        'vat_by_item' => [$item->id => '33000.00'],
    ]);

    $note = TaxInvoice::query()->findOrFail(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id'));
    $entry = JournalEntry::query()->findOrFail($note->journal_entry_id);

    expect($note->only(['dpp_idr', 'ppn_idr']))->toBe(['dpp_idr' => '275000.00', 'ppn_idr' => '33000.00'])
        ->and(pnrLines($entry->id))->toBe(['21150' => ['33000.00', '0.00'], '11400' => ['0.00', '33000.00']])
        ->and(pnrBalance($this->inputVat))->toBe('77000.00');
});

test('ekspor Retur PM tagihan ber-snapshot PMK 131/2024 memakai DPP nilai lain dan lolos gerbang U6', function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_NOTA_RETUR_XML)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    [, $purchase] = pnrSnapshotPurchase();
    $return = pnrReturn($purchase, '3');
    $note = TaxInvoice::query()->findOrFail(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id'));
    postJson("/api/tax-invoices/{$note->ulid}/ready")->assertOk();

    postJson('/api/coretax-exports', [
        'branch_id' => $this->branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertAccepted();

    $batch = CoretaxExportBatch::query()->sole();
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    $exported = simplexml_load_string((string) Storage::disk($batch->storage_disk)->get($batch->storage_path))->InputReturnDataList->InputReturnData;
    $document = $exported->TransactionDocumentData;
    $row = $exported->TransactionDetailsData->Rows;

    expect((string) $document->ReturnTaxBase)->toBe('300000')
        ->and((string) $document->ReturnOtherTaxBase)->toBe('275000')
        ->and((string) $document->ReturnVAT)->toBe('33000')
        ->and((string) $row->ReturnOtherTaxBaseCheck)->toBe('true')
        ->and((string) $row->ReturnVAT)->toBe('33000');
});

test('ekspor Retur PM tagihan ber-snapshot tetap ditolak bila aturan pajaknya belum disetujui U6', function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_NOTA_RETUR_XML)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    $rule = TaxRule::factory()->create([
        'tax_type' => 'ppn_input',
        'rate_percent' => '12',
        'dpp_multiplier' => '0.91666667',
        'account_id' => $this->inputVat->id,
        'effective_from' => '2026-01-01',
        'consultant_approved_at' => null,
    ]);
    $purchase = pnrPurchase(
        rule: null,
        snapshotRule: $rule,
        invoice: ['dpp_idr' => '916666.67', 'ppn_idr' => '110000.00'],
    );
    $return = pnrReturn($purchase, '3');
    $note = TaxInvoice::query()->findOrFail(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id'));
    postJson("/api/tax-invoices/{$note->ulid}/ready")->assertOk();

    postJson('/api/coretax-exports', [
        'branch_id' => $this->branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.tax_rule_u6_required');
});

test('baris tagihan lama tanpa snapshot tetap memakai konversi vat_rate_conversion', function (): void {
    $purchase = pnrPurchase(rule: ['rate_percent' => '12', 'dpp_multiplier' => '0.91666667']);
    $item = $purchase['bill']->items()->sole();

    expect($item->only(['tax_rule_id', 'dpp_multiplier_snapshot']))->toBe([
        'tax_rule_id' => null,
        'dpp_multiplier_snapshot' => null,
    ]);

    $return = pnrReturn($purchase, '3');
    expect(app(QuotePurchaseNotaReturAction::class)->execute($purchase['original'], $return))->toBe([
        'dpp' => '275000.00',
        'ppn' => '33000.00',
        'vat_by_item' => [$item->id => '33000.00'],
    ]);
});

test('baris snapshot tarif nol dilewati sehingga hanya barang ber-PPN yang diretur', function (): void {
    $taxedRule = TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_input', 'rate_percent' => '12', 'dpp_multiplier' => '0.91666667',
        'account_id' => $this->inputVat->id, 'effective_from' => '2026-01-01',
    ]);
    $zeroRule = TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_input', 'rate_percent' => '0', 'dpp_multiplier' => '1',
        'account_id' => $this->inputVat->id, 'effective_from' => '2026-01-01',
    ]);
    $bill = SupplierBill::factory()->confirmed()->create([
        'branch_id' => $this->branch->id,
        'supplier_id' => $this->supplier->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'bill_date' => '2026-03-10',
        'due_date' => '2026-04-10',
        'currency' => 'IDR',
    ]);
    $taxedReceiptItem = GoodsReceiptItem::factory()->create();
    $zeroReceiptItem = GoodsReceiptItem::factory()->create();
    $taxedItem = $bill->items()->create([
        'goods_receipt_item_id' => $taxedReceiptItem->id,
        'product_id' => $taxedReceiptItem->product_id,
        'account_id' => $this->variance->id,
        'description' => 'Kertas A4 80 gram',
        'quantity' => 10,
        'unit_price' => 100000,
        'discount_percent' => 0,
        'tax_percent' => 12,
        'tax_rule_id' => $taxedRule->id,
        'dpp_multiplier_snapshot' => '0.91666667',
        'dpp_amount' => '916666.67',
        'tax_amount' => '110000.00',
        'line_total' => '1110000.00',
    ]);
    $zeroItem = $bill->items()->create([
        'goods_receipt_item_id' => $zeroReceiptItem->id,
        'product_id' => $zeroReceiptItem->product_id,
        'account_id' => $this->variance->id,
        'description' => 'Barang bebas PPN',
        'quantity' => 2,
        'unit_price' => 50000,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'tax_rule_id' => $zeroRule->id,
        'dpp_multiplier_snapshot' => '1.00000000',
        'dpp_amount' => '100000.00',
        'tax_amount' => '0.00',
        'line_total' => '100000.00',
    ]);
    $original = TaxInvoice::factory()->input()->ready()->create([
        'branch_id' => $this->branch->id,
        'company_id' => $bill->company_id,
        'source_type' => SupplierBill::class,
        'source_id' => $bill->id,
        'tax_date' => '2026-03-10',
        'dpp_idr' => '916666.67',
        'ppn_idr' => '110000.00',
    ]);
    $return = SupplierReturn::factory()->create([
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouse->id,
        'return_date' => '2026-03-18',
        'status' => 'confirmed',
    ]);
    SupplierReturnItem::factory()->create([
        'supplier_return_id' => $return->id,
        'goods_receipt_item_id' => $taxedReceiptItem->id,
        'product_id' => $taxedReceiptItem->product_id,
        'quantity_returned' => 3,
        'unit_price' => 100000,
    ]);
    SupplierReturnItem::factory()->create([
        'supplier_return_id' => $return->id,
        'goods_receipt_item_id' => $zeroReceiptItem->id,
        'product_id' => $zeroReceiptItem->product_id,
        'quantity_returned' => 1,
        'unit_price' => 50000,
    ]);

    $calculator = app(PurchaseReturnTaxCalculator::class);

    expect($calculator->isTaxed($zeroItem))->toBeFalse()
        ->and($calculator->returnedQuantities($bill, $return))->toBe([$taxedItem->id => '3.00'])
        ->and(app(QuotePurchaseNotaReturAction::class)->execute($original, $return))->toBe([
            'dpp' => '275000.00',
            'ppn' => '33000.00',
            'vat_by_item' => [$taxedItem->id => '33000.00'],
        ]);
});

test('memperbarui draf tagihan yang mengganti item menghapus tax_document_lines lama', function (): void {
    $bill = pnrDraftBill();
    pnrSyncBillTaxLines($bill);
    $oldItemId = $bill->items()->sole()->id;

    expect(TaxDocumentLine::query()->where('taxable_type', SupplierBill::class)->where('taxable_id', $bill->id)->count())->toBeGreaterThan(0);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'items' => [[
            'account_id' => $this->variance->id,
            'description' => 'Kertas A4 80 gram pengganti',
            'quantity' => 5,
            'unit_price' => 120000,
            'discount_percent' => 0,
            'tax_percent' => 11,
        ]],
    ])->assertOk();

    expect(TaxDocumentLine::query()->where('taxable_type', SupplierBill::class)->where('taxable_id', $bill->id)->count())->toBe(0)
        ->and(TaxDocumentLine::query()->where('taxable_item_id', $oldItemId)->count())->toBe(0)
        ->and($bill->refresh()->items()->count())->toBe(1);
});

test('menghapus draf tagihan ikut menghapus tax_document_lines', function (): void {
    $bill = pnrDraftBill();
    pnrSyncBillTaxLines($bill);
    $oldItemId = $bill->items()->sole()->id;

    expect(TaxDocumentLine::query()->where('taxable_type', SupplierBill::class)->where('taxable_id', $bill->id)->count())->toBeGreaterThan(0);

    deleteJson("/api/supplier-bills/{$bill->ulid}")->assertNoContent();

    expect(TaxDocumentLine::query()->where('taxable_type', SupplierBill::class)->where('taxable_id', $bill->id)->count())->toBe(0)
        ->and(TaxDocumentLine::query()->where('taxable_item_id', $oldItemId)->count())->toBe(0)
        ->and(SupplierBill::query()->whereKey($bill->id)->exists())->toBeFalse();
});

test('tagihan terposting tidak bisa dihapus dan tax_document_lines-nya tidak disentuh', function (): void {
    $purchase = pnrPurchase();
    $bill = $purchase['bill'];
    $taxLineIds = TaxDocumentLine::query()
        ->where('taxable_type', SupplierBill::class)
        ->where('taxable_id', $bill->id)
        ->pluck('id')
        ->all();

    expect($taxLineIds)->not->toBeEmpty();

    deleteJson("/api/supplier-bills/{$bill->ulid}")->assertStatus(422);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'items' => [[
            'account_id' => $this->variance->id,
            'description' => 'Kertas A4 80 gram pengganti',
            'quantity' => 5,
            'unit_price' => 120000,
            'discount_percent' => 0,
            'tax_percent' => 11,
        ]],
    ])->assertStatus(422);

    expect(TaxDocumentLine::query()->whereKey($taxLineIds)->count())->toBe(count($taxLineIds))
        ->and(SupplierBill::query()->whereKey($bill->id)->exists())->toBeTrue();
});

test('retur dalam satuan pembelian tidak dikalikan isi kemasan', function (): void {
    $piece = Unit::factory()->create(['name' => 'Buah']);
    $box = Unit::factory()->create(['name' => 'Dus']);
    $product = Product::factory()->create(['type' => 'finished_good', 'unit_id' => $piece->id]);
    $product->unitConversions()->create(['unit_id' => $box->id, 'factor' => '24']);
    $purchase = pnrPurchase(product: $product, unit: $box);
    $return = pnrReturn($purchase, '2');

    expect($return->items()->firstOrFail()->conversion_factor)->toBe('24.0000');
    pnrCreate($return, $purchase['original'])->assertCreated()
        ->assertJsonPath('data.dpp_idr', '200000.00')
        ->assertJsonPath('data.ppn_idr', '22000.00');
});

test('dua retur sebagian atas satu faktur dijumlahkan, dan yang melebihi jumlah ditagih ditolak', function (): void {
    // Diterima 10, baru ditagih 5: batasnya faktur, bukan penerimaan barang.
    $purchase = pnrPurchase('10', '5');

    pnrCreate(pnrReturn($purchase, '3'), $purchase['original'])->assertCreated()->assertJsonPath('data.ppn_idr', '33000.00');
    pnrCreate(pnrReturn($purchase, '2'), $purchase['original'])->assertCreated()->assertJsonPath('data.dpp_idr', '200000.00');
    expect(pnrBalance($this->inputVat))->toBe('0.00');

    $excess = pnrReturn($purchase, '1');
    pnrCreate($excess, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.exceeds_original');

    expect($excess->activeNotaRetur()->exists())->toBeFalse()
        ->and(pnrBalance($this->inputVat))->toBe('0.00');
});

test('satu retur yang melebihi jumlah ditagih ditolak', function (): void {
    $purchase = pnrPurchase('10', '5');

    pnrCreate(pnrReturn($purchase, '6'), $purchase['original'])
        ->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.goods_mismatch');
});

test('pembulatan retur bertahap tidak pernah melewati PPN faktur asal', function (): void {
    // 1 unit: PPN 11,01 (dibulatkan ke atas); 3 unit di faktur: 33,02.
    $purchase = pnrPurchase('3', price: '100.05');
    expect($purchase['original']->ppn_idr)->toBe('33.02');

    $amounts = array_map(
        fn (): string => pnrCreate(pnrReturn($purchase, '1', price: '100.05'), $purchase['original'])->assertCreated()->json('data.ppn_idr'),
        range(1, 3),
    );

    expect($amounts)->toBe(['11.01', '11.01', '11.00'])
        ->and(pnrBalance($this->inputVat))->toBe('0.00');
});

test('faktur asal yang PPN-nya lebih kecil dari tagihan ditolak, bukan dihitung dengan dasar yang salah', function (): void {
    // Harga tagihan sudah termasuk PPN: PPN sebenarnya 99.099,10 sedangkan hitungan dari tagihan 110.000.
    $purchase = pnrPurchase(rule: ['is_inclusive' => true]);
    expect($purchase['original']->ppn_idr)->toBe('99099.10');

    pnrCreate(pnrReturn($purchase), $purchase['original'])
        ->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.original_amount_mismatch');
});

// ---------------------------------------------------------------------------
// Jurnal
// ---------------------------------------------------------------------------

test('PPN yang tidak masuk PPN masukan tidak dibuatkan jurnal', function (?array $rule): void {
    $purchase = pnrPurchase(rule: $rule, invoice: ['dpp_idr' => '1000000', 'ppn_idr' => '110000']);
    $return = pnrReturn($purchase);
    $entries = JournalEntry::query()->count();

    $note = pnrCreate($return, $purchase['original'])->assertCreated()
        ->assertJsonPath('data.ppn_idr', '33000.00')
        ->assertJsonPath('data.journal_entry_id', null)
        ->json('data');

    postJson("/api/tax-invoices/{$note['ulid']}/cancel")->assertOk();
    expect(JournalEntry::query()->count())->toBe($entries)
        ->and(pnrBalance($this->inputVat))->toBe('0.00');
})->with([
    'tidak dapat dikreditkan' => [['is_creditable' => false]],
    'tagihan tanpa rincian pajak' => [null],
]);

test('beberapa akun debit retur dibagi menurut nilainya dan jurnal tetap seimbang sampai sen', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $other = Account::factory()->create([
        'coa_version_id' => $this->grir->coa_version_id, 'code' => '21160', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true,
    ]);
    $debit = JournalEntryLine::query()->where('journal_entry_id', $return->journal_entry_id)->where('debit', '>', 0)->sole();
    $debit->update(['debit' => '100001.00']);
    $debit->replicate()->fill(['account_id' => $other->id, 'debit' => '199999.00'])->save();

    expect(pnrLines(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.journal_entry_id')))->toBe([
        '21150' => ['11000.11', '0.00'],
        '21160' => ['21999.89', '0.00'],
        '11400' => ['0.00', '33000.00'],
    ]);
});

test('retur lama yang jurnalnya mendebit utang atau tidak ada ditolak, bukan ditebak akunnya', function (Closure $change): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $change($return, $this->ap);
    $entries = JournalEntry::query()->count();

    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.return_journal_unsupported');
    expect($return->activeNotaRetur()->exists())->toBeFalse()
        ->and(JournalEntry::query()->count())->toBe($entries);
})->with([
    'mendebit 21100' => [fn (SupplierReturn $return, Account $ap) => JournalEntryLine::query()
        ->where('journal_entry_id', $return->journal_entry_id)->where('debit', '>', 0)->update(['account_id' => $ap->id])],
    'tanpa jurnal' => [fn (SupplierReturn $return) => $return->update(['journal_entry_id' => null])],
]);

test('nota ditolak bila jurnal tagihan ternyata tidak mendebit PPN masukan', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    JournalEntryLine::query()->where('journal_entry_id', $purchase['bill']->journal_entry_id)
        ->where('account_id', $this->inputVat->id)->update(['account_id' => $this->variance->id]);

    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.input_vat_not_posted');
    expect($return->activeNotaRetur()->exists())->toBeFalse();
});

test('membatalkan atau menghapus nota membalik jurnalnya, lalu nota baru bisa dibuat', function (Closure $undo): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $note = TaxInvoice::query()->findOrFail(pnrCreate($return, $purchase['original'])->assertCreated()->json('data.id'));
    expect(pnrBalance($this->inputVat))->toBe('77000.00');
    $grir = pnrBalance($this->grir);

    $undo($note);

    $reversal = JournalEntry::query()->where('source_type', TaxInvoice::class)->where('source_id', $note->id)
        ->whereKeyNot($note->journal_entry_id)->sole();

    expect(pnrLines($reversal->id))->toBe(['21150' => ['0.00', '33000.00'], '11400' => ['33000.00', '0.00']])
        ->and($reversal->entry_date->toDateString())->toBe('2026-04-15')
        ->and(JournalEntry::query()->findOrFail($note->journal_entry_id)->status)->toBe('posted')
        ->and(pnrBalance($this->inputVat))->toBe('110000.00')
        ->and(bcsub($grir, pnrBalance($this->grir), 2))->toBe('33000.00')
        ->and($return->activeNotaRetur()->exists())->toBeFalse();

    pnrCreate($return, $purchase['original'])->assertCreated()->assertJsonPath('data.ppn_idr', '33000.00');
})->with([
    'batal saat siap ekspor' => [function (TaxInvoice $note): void {
        postJson("/api/tax-invoices/{$note->ulid}/ready")->assertOk();
        postJson("/api/tax-invoices/{$note->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
        postJson("/api/tax-invoices/{$note->ulid}/cancel")->assertStatus(422);
    }],
    'hapus draft' => [fn (TaxInvoice $note) => deleteJson("/api/tax-invoices/{$note->ulid}")->assertNoContent()],
]);

test('membatalkan faktur pajak lain tidak pernah membalik jurnal dokumen sumbernya', function (): void {
    $purchase = pnrPurchase();
    // Data demo menautkan faktur pajak ke jurnal tagihannya.
    $purchase['original']->forceFill(['journal_entry_id' => $purchase['bill']->journal_entry_id])->save();
    $entries = JournalEntry::query()->count();

    postJson("/api/tax-invoices/{$purchase['original']->ulid}/cancel")->assertOk();

    expect(JournalEntry::query()->count())->toBe($entries);
});

// ---------------------------------------------------------------------------
// Penguncian dokumen
// ---------------------------------------------------------------------------

test('satu retur hanya punya satu nota yang berlaku', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    pnrCreate($return, $purchase['original'])->assertCreated();

    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.already_exists');
    expect(TaxInvoice::query()->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)->count())->toBe(1)
        ->and(pnrBalance($this->inputVat))->toBe('77000.00');
});

test('nilai dan tanggal nota draft terkunci, sedangkan nomornya bisa diperbaiki', function (): void {
    $purchase = pnrPurchase();
    $note = pnrCreate(pnrReturn($purchase), $purchase['original'])->assertCreated()->json('data');
    $url = "/api/tax-invoices/{$note['ulid']}";

    foreach ([['ppn_idr' => '1'], ['dpp_idr' => '299999'], ['tax_date' => '2026-03-25'], ['tax_exchange_rate' => '2']] as $change) {
        putJson($url, $change)->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.values_locked');
    }

    putJson($url, ['tax_invoice_number' => 'NR-2026-0999', 'ppn_idr' => '33000', 'tax_date' => '2026-03-20'])->assertOk()
        ->assertJsonPath('data.tax_invoice_number', 'NR-2026-0999')
        ->assertJsonPath('data.ppn_idr', '33000.00');
});

test('retur pemasok tidak bisa dibatalkan selama notanya masih berlaku', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $note = pnrCreate($return, $purchase['original'])->assertCreated()->json('data');
    $entries = JournalEntry::query()->count();

    $response = putJson("/api/supplier-returns/{$return->ulid}", ['status' => 'cancelled', 'notes' => 'Salah pilih barang'])
        ->assertStatus(422)->assertJsonPath('error_code', 'supplier_return.has_active_nota_retur');
    expect($response->json('message'))->toContain($note['tax_invoice_number'])
        ->and($return->refresh()->status)->toBe('confirmed')
        ->and(JournalEntry::query()->count())->toBe($entries);

    postJson("/api/tax-invoices/{$note['ulid']}/cancel")->assertOk();
    putJson("/api/supplier-returns/{$return->ulid}", ['status' => 'cancelled', 'notes' => 'Salah pilih barang'])->assertOk();
    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.return_not_confirmed');
});

test('tagihan tidak bisa dibatalkan selama ada nota, supaya PPN masukan tidak dibalik dua kali', function (): void {
    $purchase = pnrPurchase();
    $note = pnrCreate(pnrReturn($purchase), $purchase['original'])->assertCreated()->json('data');
    $url = "/api/supplier-bills/{$purchase['bill']->ulid}";

    putJson($url, ['status' => 'cancelled'])->assertStatus(422)
        ->assertJsonPath('errors.status.0', __('purchase_nota_retur.bill_has_active_note'));
    expect($purchase['bill']->refresh()->status)->toBe('confirmed')
        ->and(pnrBalance($this->inputVat))->toBe('77000.00');

    postJson("/api/tax-invoices/{$note['ulid']}/cancel")->assertOk();
    putJson($url, ['status' => 'cancelled'])->assertOk();
    expect(pnrBalance($this->inputVat))->toBe('0.00');
});

// ---------------------------------------------------------------------------
// Tanggal dan periode
// ---------------------------------------------------------------------------

test('tanggal nota sebelum faktur asal atau sebelum retur ditolak', function (string $date, string $message): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);

    pnrCreate($return, $purchase['original'], ['tax_date' => $date])
        ->assertStatus(422)->assertJsonPath('errors.tax_date.0', __($message, ['date' => $message === 'purchase_nota_retur.date_before_original' ? '10/03/2026' : '18/03/2026']));
    expect($return->activeNotaRetur()->exists())->toBeFalse();

    pnrCreate($return, $purchase['original'], ['tax_date' => '2026-03-18'])->assertCreated();
})->with([
    'sebelum faktur' => ['2026-03-09', 'purchase_nota_retur.date_before_original'],
    'sebelum retur' => ['2026-03-17', 'purchase_nota_retur.date_before_return'],
]);

test('periode tertutup menolak pembuatan nota, dan menolak pembatalan tanpa mengubah apa pun', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $close = fn (int $month): PeriodClosing => PeriodClosing::factory()->create([
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'period_month' => $month, 'period_year' => 2026, 'closing_type' => 'monthly', 'status' => 'closed',
    ]);

    $march = $close(3);
    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonValidationErrors('entry_date');
    expect($return->activeNotaRetur()->exists())->toBeFalse();

    $march->delete();
    $note = pnrCreate($return, $purchase['original'])->assertCreated()->json('data');

    // Jurnal pembalik bertanggal hari pembatalan (April).
    $close(4);
    postJson("/api/tax-invoices/{$note['ulid']}/cancel")->assertStatus(422)->assertJsonValidationErrors('entry_date');
    expect($return->activeNotaRetur()->exists())->toBeTrue()
        ->and(pnrBalance($this->inputVat))->toBe('77000.00');
});

// ---------------------------------------------------------------------------
// Faktur asal dan hak akses
// ---------------------------------------------------------------------------

test('faktur asal yang tidak memenuhi syarat ditolak dan tidak ditawarkan', function (Closure $change, string $code): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $change($purchase['original'], $purchase['bill']);

    pnrCreate($return, $purchase['original'])->assertStatus(422)->assertJsonPath('error_code', $code);
    getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertOk()->assertJsonPath('data.originals', []);
})->with([
    'masih draft' => [fn (TaxInvoice $original) => $original->update(['status' => 'draft']), 'purchase_nota_retur.original_not_eligible'],
    'sudah dibatalkan' => [fn (TaxInvoice $original) => $original->update(['status' => 'cancelled']), 'purchase_nota_retur.original_not_eligible'],
    'faktur keluaran' => [fn (TaxInvoice $original) => $original->update(['direction' => 'output']), 'purchase_nota_retur.original_not_eligible'],
    'pemasok lain' => [fn (TaxInvoice $original, SupplierBill $bill) => $bill->update(['supplier_id' => Supplier::factory()->create()->id]), 'purchase_nota_retur.original_not_eligible'],
    'tagihan batal' => [fn (TaxInvoice $original, SupplierBill $bill) => $bill->update(['status' => 'cancelled']), 'purchase_nota_retur.original_not_eligible'],
    'ber-PPnBM' => [fn (TaxInvoice $original) => $original->update(['ppnbm_idr' => '2000']), 'purchase_nota_retur.luxury_tax_unsupported'],
]);

test('faktur atas barang lain dari pemasok yang sama ditolak', function (): void {
    $return = pnrReturn(pnrPurchase());

    pnrCreate($return, pnrPurchase()['original'])->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.goods_mismatch');
});

test('retur draft belum bisa dibuatkan nota', function (): void {
    $purchase = pnrPurchase();

    pnrCreate(pnrReturn($purchase, '3', 'draft'), $purchase['original'])
        ->assertStatus(422)->assertJsonPath('error_code', 'purchase_nota_retur.return_not_confirmed');
});

test('nomor nota wajib unik dan isian wajib diperiksa', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);

    pnrCreate($return, $purchase['original'], ['tax_invoice_number' => $purchase['original']->tax_invoice_number])
        ->assertStatus(422)->assertJsonValidationErrors('tax_invoice_number');
    postJson("/api/supplier-returns/{$return->ulid}/nota-retur")
        ->assertStatus(422)->assertJsonValidationErrors(['original_tax_invoice_id', 'tax_invoice_number', 'tax_date']);
    pnrCreate($return, $purchase['original'], ['original_tax_invoice_id' => 999999])->assertNotFound();
});

test('perusahaan dan cabang lain tidak bisa membuat nota', function (): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);
    $otherCompany = Company::factory()->create();

    Sanctum::actingAs(createCompanyUser($otherCompany, PNR_PERMISSIONS), ['*']);
    getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertForbidden();
    pnrCreate($return, $purchase['original'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    // Retur milik sendiri dengan faktur milik perusahaan lain.
    $foreign = SupplierReturn::factory()->create(['status' => 'confirmed']);
    $foreign->forceFill(['company_id' => $otherCompany->id])->save();
    pnrCreate($foreign, $purchase['original'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

    Sanctum::actingAs(CreatesBranchScopedUser::make(Branch::factory()->create()->id, PNR_PERMISSIONS), ['*']);
    // Retur milik gudang cabang lain tidak boleh dibuka (404, konsisten dengan record cabang lain).
    getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertNotFound();
    pnrCreate($return, $purchase['original'])->assertNotFound();

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branch->id, PNR_PERMISSIONS), ['*']);
    getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertOk()->assertJsonPath('data.can_create', true);

    expect($return->activeNotaRetur()->exists())->toBeFalse();
});

test('izin membuat faktur pajak dan melihat retur pemasok sama-sama diperlukan', function (array $permissions, int $view): void {
    $purchase = pnrPurchase();
    $return = pnrReturn($purchase);

    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);
    getJson("/api/supplier-returns/{$return->ulid}/nota-retur")->assertStatus($view);
    pnrCreate($return, $purchase['original'])->assertForbidden();

    expect($return->activeNotaRetur()->exists())->toBeFalse();
})->with([
    'tanpa izin membuat' => [['supplier_return', 'tax_report'], 200],
    'tanpa izin pajak' => [['supplier_return', 'supplier_return.edit'], 403],
    'tanpa izin retur' => [['tax_report', 'tax_report.create'], 403],
]);
