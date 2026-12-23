<?php

use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\Product;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
});

/**
 * Berkas contoh resmi DJP dari halaman Template XML pajak.go.id, disimpan tanpa perubahan.
 */
function returPmSample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/retur_pm_v1_1/Sample Retur Faktur PM Template v.1.1.xml'));
}

/**
 * Jalur setiap elemen sesuai urutan dokumen. Sengaja tidak memakai pembanding milik kode produksi.
 *
 * @return list<string>
 */
function returPmOutline(string|DOMElement $xml, string $parent = ''): array
{
    if (is_string($xml)) {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xml = $dom->documentElement;
    }

    $path = $parent . '/' . $xml->nodeName;
    $outline = [$path];

    foreach ($xml->childNodes as $child) {
        if ($child instanceof DOMElement) {
            array_push($outline, ...returPmOutline($child, $path));
        }
    }

    return $outline;
}

function returPmTemplate(): CoretaxExportTemplate
{
    return CoretaxExportTemplate::query()->where('code', 'CTX-NOTA-RETUR-XML-2026')->firstOrFail();
}

function returPmBranch(array $overrides = []): Branch
{
    return Branch::factory()->create(['npwp_16' => '0999999999999999', ...$overrides]);
}

/**
 * Nota retur pembelian siap ekspor beserta tagihan, penerimaan barang, dan retur pemasok di baliknya.
 *
 * ERP belum punya jalur untuk mencatat nota retur masukan maupun rincian pajak tagihan pemasok, jadi
 * keduanya dibuat langsung di sini.
 *
 * @param  list<array<string, mixed>>  $goods  baris tagihan; `returned` = jumlah diretur, null = tidak ada di retur
 * @param  array<string, mixed>  $note
 * @param  array<string, mixed>  $original
 * @param  array<string, mixed>  $return
 */
function returPmNote(Branch $branch, array $goods, array $note = [], array $original = [], array $return = []): TaxInvoice
{
    static $sequence = 0;
    $sequence++;

    $fiscalYear = FiscalYear::query()->firstOrCreate(
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
        ['name' => 'FY-2026', 'status' => 'open'],
    );
    $bill = SupplierBill::factory()->confirmed()->create(['branch_id' => $branch->id, 'fiscal_year_id' => $fiscalYear->id]);
    $receipt = GoodsReceipt::factory()->create();
    $supplierReturn = SupplierReturn::factory()->create([
        'return_number' => sprintf('SR-2026-%04d', $sequence),
        'purchase_order_id' => $receipt->purchase_order_id,
        'goods_receipt_id' => $receipt->id,
        'status' => 'confirmed',
        ...$return,
    ]);

    foreach ($goods as $item) {
        $product = Product::factory()->create(['type' => $item['type'] ?? 'finished_good']);
        $receiptItem = GoodsReceiptItem::factory()->create([
            'goods_receipt_id' => $receipt->id,
            'product_id' => $product->id,
            'unit_id' => Unit::query()->firstOrCreate(['name' => $item['unit'] ?? 'Pcs'], ['symbol' => null])->id,
        ]);
        SupplierBillItem::factory()->create([
            'supplier_bill_id' => $bill->id,
            'product_id' => $product->id,
            'goods_receipt_item_id' => $receiptItem->id,
            'discount_percent' => '0.00',
            'tax_percent' => '11.00',
            ...array_diff_key($item, array_flip(['type', 'unit', 'returned', 'billed_from_po'])),
            ...($item['billed_from_po'] ?? false)
                ? ['goods_receipt_item_id' => null, 'purchase_order_item_id' => $receiptItem->purchase_order_item_id]
                : [],
        ]);

        if (isset($item['returned'])) {
            SupplierReturnItem::factory()->create([
                'supplier_return_id' => $supplierReturn->id,
                'goods_receipt_item_id' => $receiptItem->id,
                'product_id' => $product->id,
                'quantity_returned' => $item['returned'],
            ]);
        }
    }

    $rule = TaxRule::factory()->consultantApproved()->create(['tax_type' => 'ppn_input', 'rate_percent' => '11.0000']);
    app(SyncDocumentTaxLinesAction::class)->execute($bill, $rule->tax_group_id, '2026-03-10');

    $originalInvoice = TaxInvoice::factory()->input()->ready()->create([
        'branch_id' => $branch->id,
        'source_id' => $bill->id,
        'tax_invoice_number' => sprintf('0400260000000%04d', $sequence),
        'tax_date' => '2026-03-10',
        ...$original,
    ]);

    return TaxInvoice::factory()->input()->ready()->create([
        'branch_id' => $branch->id,
        'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
        'source_type' => SupplierReturn::class,
        'source_id' => $supplierReturn->id,
        'replaced_tax_invoice_id' => $originalInvoice->id,
        'tax_invoice_number' => sprintf('NR-2026-%04d', $sequence),
        'tax_date' => '2026-03-20',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'counterparty_name' => 'PT Sumber Bahan Nusantara',
        'counterparty_npwp_16' => '0123456789012345',
        'dpp_idr' => '10000.00',
        'ppn_idr' => '1100.00',
        ...$note,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function returPmGoods(array $overrides = []): array
{
    return ['description' => 'Barang', 'quantity' => '1.00', 'unit_price' => '10000.00', 'returned' => '1.00', ...$overrides];
}

/**
 * Menjalankan job ekspor produksi seperti worker, termasuk failed() bila gagal.
 */
function returPmExport(Branch $branch, bool $simulation = false, int $month = 3): CoretaxExportBatch
{
    $template = returPmTemplate();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KIP-004512'])->save();

    $batch = CoretaxExportBatch::factory()->create([
        'branch_id' => $branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => $month,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
    ]);
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(app(CoretaxBatchDatasetResolver::class), app(CoretaxXmlExporter::class), app(CoretaxCsvExporter::class));
    } catch (Throwable $exception) {
        $job->failed($exception);
    }

    return $batch->refresh();
}

function returPmXml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * Isi satu-satunya retur di berkas, per kelompok elemen.
 *
 * @return array{document: array<string, string>, rows: list<array<string, string>>, footer: array<string, string>}
 */
function returPmValues(CoretaxExportBatch $batch): array
{
    $returns = simplexml_load_string(returPmXml($batch))->InputReturnDataList->InputReturnData;
    expect($returns)->toHaveCount(1);

    $values = fn (SimpleXMLElement $element): array => array_map(strval(...), iterator_to_array($element->children()));
    $rows = [];

    foreach ($returns->TransactionDetailsData->Rows as $row) {
        $rows[] = $values($row);
    }

    return [
        'document' => $values($returns->TransactionDocumentData),
        'rows' => $rows,
        'footer' => $values($returns->TransactionDetailsData->FooterRow),
    ];
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function returPmValidate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_NOTA_RETUR_XML, null);
}

// ---------------------------------------------------------------------------
// Struktur: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML Retur PM sama persis dengan contoh resmi DJP: nama, urutan, tingkatan, dan akar', function (): void {
    $branch = returPmBranch();
    // Contoh resmi memuat satu retur berisi dua barang.
    $note = returPmNote($branch, [returPmGoods(), returPmGoods()], ['dpp_idr' => '20000.00', 'ppn_idr' => '2200.00']);

    $batch = returPmExport($branch);
    $xml = returPmXml($batch);
    $outline = returPmOutline($xml);

    expect($outline)->toBe(returPmOutline(returPmSample()))
        ->and($outline)->toHaveCount(48)
        ->and(end($outline))->toBe('/InputTaxInvoiceReturn/InputReturnDataList/InputReturnData/TransactionDetailsData/FooterRow/ReturnSTLGTotal')
        ->and($xml)->toContain('<InputTaxInvoiceReturn><TIN>0999999999999999</TIN>')
        ->and(returPmSample())->toContain('<InputTaxInvoiceReturn>')
        ->and(returPmValidate($xml)['valid'])->toBeTrue()
        ->and($batch->record_count)->toBe(1)
        ->and($batch->total_tax_idr)->toBe('2200.00')
        ->and($note->refresh()->status)->toBe(TaxInvoice::STATUS_EXPORTED)
        ->and($note->coretax_export_batch_id)->toBe($batch->id);
});

test('acuan runtime Retur PM identik byte demi byte dengan contoh resmi DJP', function (): void {
    expect(file_get_contents(resource_path('schemas/coretax/retur_pm_v1_1.xml')))->toBe(returPmSample())
        ->and(resource_path('schemas/coretax/nota_retur_xml.xsd'))->not->toBeFile();
});

test('templat yang elemennya diganti nama, ditukar urutannya, atau dihapus menggagalkan ekspor', function (Closure $change, string $message): void {
    $branch = returPmBranch();
    $note = returPmNote($branch, [returPmGoods()]);
    $template = returPmTemplate();
    $config = $template->mapping_config;
    $fields = &$config['document']['InputReturnDataList']['fields']['InputReturnData']['fields'];
    $fields = $change($fields);
    $template->forceFill(['mapping_config' => $config])->save();

    $batch = returPmExport($branch);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toContain($message)
        ->and($note->refresh()->coretax_export_batch_id)->toBeNull();
})->with([
    'diganti nama' => [function (array $fields): array {
        $fields['TransactionDocumentData']['fields'] = ['NomorFaktur' => 'invoice_number', ...array_slice($fields['TransactionDocumentData']['fields'], 1)];

        return $fields;
    }, "expected 'InvoiceNumber' at position 1, found 'NomorFaktur'"],
    'ditukar urutannya' => [function (array $fields): array {
        $fields['TransactionDetailsData']['fields'] = array_reverse($fields['TransactionDetailsData']['fields']);

        return $fields;
    }, "expected 'Rows' at position 1, found 'FooterRow'"],
    'dihapus' => [function (array $fields): array {
        unset($fields['TransactionDetailsData']['fields']['FooterRow']);

        return $fields;
    }, "expected 'FooterRow' at position 2, found nothing"],
]);

// ---------------------------------------------------------------------------
// Isi: faktur asal, barang, dan nilai retur
// ---------------------------------------------------------------------------

test('retur sebagian menulis semua barang di faktur asal, dan yang tidak diretur berjumlah 0', function (): void {
    $branch = returPmBranch();
    returPmNote($branch, [
        returPmGoods(['description' => 'Kertas  A4 80 gram', 'unit' => 'Box', 'quantity' => '10.00', 'unit_price' => '150000.00', 'discount_percent' => '10.00', 'returned' => '4.00']),
        returPmGoods(['description' => 'Jasa instalasi', 'type' => 'service', 'unit' => 'Paket', 'quantity' => '2.50', 'unit_price' => '14500.50', 'returned' => null]),
        returPmGoods(['description' => 'Barang bebas PPN', 'tax_percent' => '0.00', 'returned' => '1.00']),
    ], ['dpp_idr' => '540000.00', 'ppn_idr' => '59400.00'], ['tax_invoice_number' => '040.026-00.000034892']);

    expect(returPmValues(returPmExport($branch)))->toBe([
        'document' => [
            'InvoiceNumber' => '04002600000034892',
            'SellerTIN' => '0123456789012345',
            'ReturnDate' => '20-03-2026',
            'ReturnTaxBase' => '540000',
            'ReturnOtherTaxBase' => '495000',
            'ReturnVAT' => '59400',
            'ReturnSTLG' => '0',
        ],
        'rows' => [
            [
                'Type' => 'A',
                'Name' => 'Kertas A4 80 gram',
                'Code' => '000000',
                'Quantity' => '10',
                'Unit' => 'UM.0022',
                'UnitPrice' => '150000',
                'STLGRate' => '0',
                'ReturnQuantity' => '4',
                'ReturnDiscount' => '60000',
                'ReturnTaxBase' => '540000',
                'ReturnOtherTaxBase' => '495000',
                'ReturnOtherTaxBaseCheck' => 'true',
                'ReturnVAT' => '59400',
                'ReturnSTLG' => '0',
            ],
            [
                'Type' => 'B',
                'Name' => 'Jasa instalasi',
                'Code' => '000000',
                'Quantity' => '2.5',
                'Unit' => 'UM.0033',
                'UnitPrice' => '14500.5',
                'STLGRate' => '0',
                'ReturnQuantity' => '0',
                'ReturnDiscount' => '0',
                'ReturnTaxBase' => '0',
                'ReturnOtherTaxBase' => '0',
                'ReturnOtherTaxBaseCheck' => 'true',
                'ReturnVAT' => '0',
                'ReturnSTLG' => '0',
            ],
        ],
        'footer' => [
            'ReturnTaxBaseTotal' => '540000',
            'ReturnOtherTaxBaseTotal' => '495000',
            'ReturnVATTotal' => '59400',
            'ReturnSTLGTotal' => '0',
        ],
    ]);
});

test('nilai per barang memakai dua desimal, sedangkan total dokumen dan FooterRow rupiah utuh', function (): void {
    $branch = returPmBranch();
    returPmNote($branch, [
        returPmGoods(['quantity' => '10.00', 'unit_price' => '137500.00', 'returned' => '4.00']),
        returPmGoods(['quantity' => '10.50', 'unit_price' => '14500.50', 'tax_percent' => '12.00', 'returned' => '2.50']),
    ], ['dpp_idr' => '586251.25', 'ppn_idr' => '64850.15']);

    $values = returPmValues(returPmExport($branch));

    expect($values['rows'][0])->toMatchArray(['ReturnTaxBase' => '550000', 'ReturnOtherTaxBase' => '504166.67', 'ReturnOtherTaxBaseCheck' => 'true', 'ReturnVAT' => '60500'])
        ->and($values['rows'][1])->toMatchArray(['ReturnTaxBase' => '36251.25', 'ReturnOtherTaxBase' => '36251.25', 'ReturnOtherTaxBaseCheck' => 'false', 'ReturnVAT' => '4350.15'])
        ->and($values['document'])->toMatchArray(['ReturnTaxBase' => '586251', 'ReturnOtherTaxBase' => '540418', 'ReturnVAT' => '64850'])
        ->and(array_values($values['footer']))->toBe(['586251', '540418', '64850', '0']);
});

test('total tepat lima puluh sen dibulatkan ke rupiah genap seperti konverter DJP', function (string $price, string $expected): void {
    $branch = returPmBranch();
    returPmNote($branch, [returPmGoods(['unit_price' => $price, 'tax_percent' => '12.00'])], [
        'dpp_idr' => $price,
        'ppn_idr' => bcadd(bcmul($price, '0.12', 4), '0.005', 2),
    ]);

    expect(returPmValues(returPmExport($branch))['document']['ReturnTaxBase'])->toBe($expected);
})->with([['100.50', '100'], ['101.50', '102'], ['100.51', '101'], ['101.49', '101']]);

test('tagihan dari pesanan pembelian, penjual ber-NIK, dan DPP nilai lain di nota retur tetap dikenali', function (): void {
    $branch = returPmBranch();
    returPmNote($branch, [returPmGoods(['billed_from_po' => true, 'quantity' => '3.00', 'unit_price' => '12000.00', 'returned' => '2.00'])], [
        'counterparty_npwp_16' => null,
        'counterparty_nik' => '3174012345678901',
        'dpp_idr' => '22000.00',
        'ppn_idr' => '2640.00',
    ]);

    $values = returPmValues(returPmExport($branch));

    expect($values['document'])->toMatchArray(['SellerTIN' => '3174012345678901', 'ReturnTaxBase' => '24000', 'ReturnOtherTaxBase' => '22000', 'ReturnVAT' => '2640'])
        ->and($values['rows'][0]['ReturnQuantity'])->toBe('2');
});

test('tagihan valuta asing ditulis dalam rupiah memakai Kurs Pajak KMK faktur asal', function (): void {
    $branch = returPmBranch();
    returPmNote($branch, [returPmGoods(['quantity' => '5.00', 'unit_price' => '10.25', 'returned' => '2.00'])], [
        'dpp_idr' => '333135.26',
        'ppn_idr' => '36644.88',
    ], ['currency' => 'USD', 'tax_exchange_rate' => '16250.500000']);

    expect(returPmValues(returPmExport($branch))['rows'][0])->toMatchArray([
        'UnitPrice' => '166567.63',
        'ReturnTaxBase' => '333135.26',
        'ReturnVAT' => '36644.88',
    ]);
});

// ---------------------------------------------------------------------------
// Hanya retur pembelian: Retur PM dibuat oleh pembeli
// ---------------------------------------------------------------------------

test('nota retur penjualan tidak pernah ditulis sebagai Retur PM perusahaan', function (): void {
    $branch = returPmBranch();
    $sales = TaxInvoice::factory()->ready()->create([
        'branch_id' => $branch->id,
        'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
        'tax_date' => '2026-03-18',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);

    $onlySales = returPmExport($branch);

    expect($onlySales->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($onlySales->error_message)->toBe(__('coretax_export.retur_pm_no_purchase_returns'))
        ->and($onlySales->error_message)->not->toStartWith('coretax_export.');

    $purchase = returPmNote($branch, [returPmGoods()]);
    $batch = returPmExport($branch);

    expect($batch->record_count)->toBe(1)
        ->and(simplexml_load_string(returPmXml($batch))->InputReturnDataList->InputReturnData)->toHaveCount(1)
        ->and($purchase->refresh()->status)->toBe(TaxInvoice::STATUS_EXPORTED)
        ->and($sales->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
        ->and($sales->coretax_export_batch_id)->toBeNull();
});

test('simulasi tanpa nota retur menghasilkan daftar kosong yang sah', function (): void {
    $xml = returPmXml(returPmExport(returPmBranch(), simulation: true));

    expect(returPmOutline($xml))->toBe([
        '/InputTaxInvoiceReturn',
        '/InputTaxInvoiceReturn/TIN',
        '/InputTaxInvoiceReturn/InputReturnDataList',
    ]);
});

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('data wajib yang kosong menggagalkan ekspor dengan pesan jelas dan melepas klaim nota retur', function (
    string $expected,
    array $branch = [],
    array $goods = [],
    array $note = [],
    array $original = [],
    array $return = [],
): void {
    $branch = returPmBranch($branch);
    $complete = returPmNote($branch, [returPmGoods()]);
    $incomplete = returPmNote($branch, [returPmGoods($goods)], $note, $original, $return);

    $batch = returPmExport($branch);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($expected, ['branch' => $branch->name, 'count' => 1, 'numbers' => $incomplete->tax_invoice_number]))
        ->and($batch->error_message)->not->toStartWith('coretax_export.')
        ->and($batch->storage_path)->toBeNull();

    foreach ([$complete, $incomplete] as $record) {
        expect($record->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
            ->and($record->coretax_export_batch_id)->toBeNull();
    }
})->with([
    'NPWP cabang' => ['coretax_export.retur_pm_branch_npwp_missing', ['npwp_16' => null]],
    'nomor faktur 16 digit e-Faktur Desktop' => ['coretax_export.retur_pm_invoice_number_invalid', [], [], [], ['tax_invoice_number' => '010.004-26.00031542']],
    'identitas penjual' => ['coretax_export.retur_pm_seller_identity_missing', [], [], ['counterparty_npwp_16' => null]],
    'tanggal di luar masa pajak' => ['coretax_export.retur_pm_date_invalid', [], [], ['tax_date' => '2026-04-02']],
    'tanggal sebelum faktur asal' => ['coretax_export.retur_pm_date_invalid', [], [], ['tax_date' => '2026-03-09']],
    'faktur asal ber-PPnBM' => ['coretax_export.retur_pm_luxury_tax_unsupported', [], [], [], ['ppnbm_idr' => '2000.00']],
    'nota retur ber-PPnBM' => ['coretax_export.retur_pm_luxury_tax_unsupported', [], [], ['ppnbm_idr' => '2000.00']],
    'retur pemasok belum dikonfirmasi' => ['coretax_export.retur_pm_goods_missing', [], [], [], [], ['status' => 'draft']],
    'retur pemasok tanpa barang' => ['coretax_export.retur_pm_goods_missing', [], ['returned' => null]],
    'barang tidak tertaut ke tagihan' => ['coretax_export.retur_pm_goods_missing', [], ['goods_receipt_item_id' => null]],
    'jumlah retur melebihi tagihan' => ['coretax_export.retur_pm_goods_missing', [], ['returned' => '1.01']],
    'PPN berbeda dari nilai barang' => ['coretax_export.retur_pm_amount_mismatch', [], [], ['ppn_idr' => '1101.00']],
    'DPP berbeda dari nilai barang' => ['coretax_export.retur_pm_amount_mismatch', [], [], ['dpp_idr' => '9500.00']],
]);

test('nota retur tanpa faktur asal, retur pemasok, atau barang ber-PPN ditolak juga pada simulasi', function (string $expected, array $note = [], array $goods = []): void {
    $branch = returPmBranch();
    returPmNote($branch, [returPmGoods($goods)], $note);

    // Simulasi melewati gerbang U6, sehingga pemeriksaan data menjadi satu-satunya penahan.
    expect(returPmExport($branch, simulation: true)->error_message)
        ->toBe(__($expected, ['count' => 1, 'numbers' => TaxInvoice::query()->where('document_kind', TaxInvoice::KIND_NOTA_RETUR)->value('tax_invoice_number')]));
})->with([
    'tanpa faktur asal' => ['coretax_export.retur_pm_invoice_number_invalid', ['replaced_tax_invoice_id' => null]],
    'bersumber dari tagihan' => ['coretax_export.retur_pm_goods_missing', fn (): array => ['source_type' => SupplierBill::class, 'source_id' => SupplierBill::factory()->create()->id]],
    'hanya barang tanpa PPN' => ['coretax_export.retur_pm_goods_missing', [], ['tax_percent' => '0.00']],
]);

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan menolak penyimpangan nama, urutan, tingkatan, dan format', function (string $pattern, string $replacement, string $message): void {
    $tampered = (string) preg_replace($pattern, $replacement, returPmSample(), 1);
    $result = returPmValidate($tampered);

    expect(returPmValidate(returPmSample()))->toBe(['valid' => true, 'applicable' => true, 'schema' => 'retur_pm_v1_1.xml', 'errors' => []])
        ->and($tampered)->not->toBe(returPmSample())
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'nama elemen berubah' => ['#<SellerTIN>(.*?)</SellerTIN>#', '<SellerTin>$1</SellerTin>', "InputReturnData[1]/TransactionDocumentData: expected 'SellerTIN' at position 2, found 'SellerTin'"],
    'urutan DPP dan DPP nilai lain tertukar' => ['#(<ReturnTaxBase>.*?</ReturnTaxBase>)\s*(<ReturnOtherTaxBase>.*?</ReturnOtherTaxBase>)#', '$2$1', "expected 'ReturnTaxBase' at position 4, found 'ReturnOtherTaxBase'"],
    'elemen barang hilang' => ['#<ReturnOtherTaxBaseCheck>.*?</ReturnOtherTaxBaseCheck>#', '', "TransactionDetailsData/Rows[1]: expected 'ReturnOtherTaxBaseCheck' at position 12, found 'ReturnVAT'"],
    'elemen tambahan' => ['#</ReturnSTLGTotal>#', '</ReturnSTLGTotal><Note/>', "FooterRow: expected no more elements at position 5, found 'Note'"],
    'FooterRow hilang' => ['#<FooterRow>.*?</FooterRow>#s', '', "TransactionDetailsData: expected 'FooterRow' at position 2, found 'Rows'"],
    'FooterRow sebelum Rows' => ['#(<Rows>.*</Rows>)\s*(<FooterRow>.*?</FooterRow>)#s', '$2$1', "TransactionDetailsData: expected 'Rows' at position 1, found 'FooterRow'"],
    'FooterRow ganda' => ['#(<FooterRow>.*?</FooterRow>)#s', '$1$1', "TransactionDetailsData: expected 'Rows' at position 3, found 'FooterRow'"],
    'tanpa barang' => ['#<Rows>.*</Rows>#s', '', "TransactionDetailsData: expected 'Rows' at position 1, found 'FooterRow'"],
    'InputReturnData tanpa InputReturnDataList' => ['#<InputReturnDataList>(.*)</InputReturnDataList>#s', '$1', "expected 'InputReturnDataList' at position 2, found 'InputReturnData'"],
    'akar format lama' => ['#InputTaxInvoiceReturn(.*)InputTaxInvoiceReturn#s', 'DaftarNotaRetur$1DaftarNotaRetur', "Root element must be 'InputTaxInvoiceReturn'"],
    'nomor faktur 16 digit' => ['#<InvoiceNumber>0#', '<InvoiceNumber>', "InvoiceNumber: value '[REDACTED]'"],
    'NPWP penjual 15 digit' => ['#<SellerTIN>1#', '<SellerTIN>', "SellerTIN: value '[REDACTED]'"],
    'tanggal ISO' => ['#27-02-2025#', '2025-02-27', "ReturnDate: value '[REDACTED]'"],
    'jenis barang tidak dikenal' => ['#<Type>A<#', '<Type>C<', "Rows[1]/Type: value '[REDACTED]'"],
    'flag DPP nilai lain bukan true/false' => ['#<ReturnOtherTaxBaseCheck>false<#', '<ReturnOtherTaxBaseCheck>No<', "Rows[1]/ReturnOtherTaxBaseCheck: value '[REDACTED]'"],
    'nominal berkoma' => ['#<ReturnVATTotal>2200<#', '<ReturnVATTotal>2200,5<', "FooterRow/ReturnVATTotal: value '[REDACTED]'"],
]);

test('muatan DOCTYPE dan ENTITY pada berkas Retur PM ditolak sebelum parsing', function (): void {
    $payload = str_replace(
        ['<InputTaxInvoiceReturn>', 'Barang'],
        ['<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><InputTaxInvoiceReturn>', '&xxe;'],
        returPmSample(),
    );
    $result = returPmValidate($payload);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toBe('XML contains a disallowed construct.');
});

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset U6 tanpa menghapus catatan, dan dapat di-rollback', function (): void {
    $migration = require database_path('migrations/2027_05_25_000100_backfill_coretax_nota_retur_templates_to_djp_retur_pm.php');
    $template = returPmTemplate();
    $official = $template->only(['schema_version', 'xml_namespace', 'mapping_config']);
    $approval = [
        'consultant_approved_at' => '2026-12-01 09:00:00',
        'consultant_approved_by_name' => 'Rina Wulandari',
        'consultant_license_ref' => 'KIP-004512',
        'u6_verification_notes' => 'Diperiksa terhadap SPT Masa November 2026.',
    ];

    // down() memulihkan bentuk lama sehingga up() diuji terhadap templat lama yang sebenarnya.
    $migration->down();
    $legacy = $template->refresh();

    expect($legacy->mapping_config['root_element'])->toBe('DaftarNotaRetur')
        ->and($legacy->mapping_config['fields']['NomorFakturAsal'])->toBe('replacedTaxInvoice.tax_invoice_number')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:nota-retur:2026')
        ->and($legacy->schema_version)->toBe('2026.1');

    $legacy->forceFill($approval)->save();
    $custom = CoretaxExportTemplate::factory()
        ->forType(CoretaxExportTemplate::TYPE_NOTA_RETUR_XML)
        ->consultantApproved()
        ->create();
    $untouched = CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray();

    $migration->up();
    $migration->up();
    $template->refresh();

    expect($template->only(['schema_version', 'xml_namespace', 'mapping_config']))->toBe($official)
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->consultant_approved_by_name)->toBeNull()
        ->and($template->consultant_license_ref)->toBeNull()
        ->and($template->u6_verification_notes)->toBe(
            "Diperiksa terhadap SPT Masa November 2026.\n"
            . 'Persetujuan U6 sebelumnya oleh Rina Wulandari (KIP-004512) pada 2026-12-01 berlaku untuk struktur templat versi 2026.1.',
        )
        ->and($custom->refresh()->isConsultantApproved())->toBeTrue()
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);

    // Persetujuan struktur resmi juga tidak boleh terbawa ke struktur lama saat rollback.
    $template->forceFill([...$approval, 'u6_verification_notes' => $template->u6_verification_notes])->save();
    $migration->down();
    $template->refresh();

    expect($template->mapping_config['root_element'])->toBe('DaftarNotaRetur')
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->u6_verification_notes)->toContain('versi 2026.1.')
        ->and($template->u6_verification_notes)->toContain('versi 1.1.')
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
