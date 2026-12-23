<?php

use App\Actions\Tax\CreateTaxInvoiceAction;
use App\Actions\Tax\ReplaceTaxInvoiceAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Actions\Tax\TransitionTaxInvoiceAction;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\Product;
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
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    $this->seed(CoretaxExportTemplateSeeder::class);
});

/**
 * Berkas contoh resmi DJP dari halaman Template XML pajak.go.id, disimpan tanpa perubahan.
 */
function fakturPkSample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/faktur_pk_v1_4/Sample Faktur PK Template v.1.4.xml'));
}

/**
 * Jalur setiap elemen sesuai urutan dokumen. Dua XML ber-outline sama memiliki nama, urutan, dan
 * tingkatan elemen yang sama persis. Sengaja tidak memakai pembanding milik kode produksi.
 *
 * @return list<string>
 */
function fakturPkOutline(string|DOMElement $xml, string $parent = ''): array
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
            array_push($outline, ...fakturPkOutline($child, $path));
        }
    }

    return $outline;
}

/**
 * @return array<string, string> nama elemen daun => isi
 */
function fakturPkValues(SimpleXMLElement $element): array
{
    $values = [];

    foreach ($element->children() as $name => $child) {
        if ($child->count() === 0) {
            $values[$name] = (string) $child;
        }
    }

    return $values;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fakturPkRule(array $overrides = []): TaxRule
{
    return TaxRule::factory()->consultantApproved()->create([
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_multiplier' => '1.00000000',
        'effective_from' => '2022-04-01',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function fakturPkBranch(array $overrides = []): Branch
{
    return Branch::factory()->create(['npwp_16' => '0999999999999999', ...$overrides]);
}

/**
 * Faktur keluaran siap ekspor lewat jalur produksi: faktur penjualan, rincian pajak, lalu faktur pajak.
 *
 * @param  list<array<string, mixed>>  $items
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $customer
 */
function fakturPkInvoice(Branch $branch, TaxRule $rule, array $items, array $payload = [], array $customer = []): TaxInvoice
{
    static $sequence = 0;
    $sequence++;

    $date = Carbon::parse($payload['tax_date'] ?? '2026-03-15');
    $fiscalYear = FiscalYear::query()->firstOrCreate(
        ['start_date' => "{$date->year}-01-01", 'end_date' => "{$date->year}-12-31"],
        ['name' => "FY-{$date->year}", 'status' => 'open'],
    );

    $source = CustomerInvoice::factory()->sent()->create([
        'invoice_number' => sprintf('INV-2026-%04d', $sequence),
        'customer_id' => Customer::factory()->create([
            'branch_id' => $branch->id,
            'name' => 'PT Mitra Usaha Sejahtera',
            'npwp_16' => '0123456789012345',
            ...$customer,
        ])->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => $date->toDateString(),
        'currency' => $payload['currency'] ?? 'IDR',
    ]);

    foreach ($items as $item) {
        CustomerInvoiceItem::factory()->create([
            'customer_invoice_id' => $source->id,
            'discount_percent' => '0.00',
            'tax_percent' => '11.00',
            ...$item,
        ]);
    }

    app(SyncDocumentTaxLinesAction::class)->execute($source, $rule->tax_group_id, $date->toDateString());

    $invoice = app(CreateTaxInvoiceAction::class)->execute([
        'source_type' => CustomerInvoice::class,
        'source_id' => $source->id,
        'tax_invoice_number' => sprintf('FK-2026-%04d', $sequence),
        'tax_date' => $date->toDateString(),
        ...array_diff_key($payload, ['currency' => true]),
    ]);

    return app(TransitionTaxInvoiceAction::class)->markReady($invoice);
}

/**
 * Menjalankan job ekspor produksi seperti worker, termasuk failed() bila gagal.
 */
function fakturPkExport(Branch $branch, bool $simulation = false, string $period = '2026-03'): CoretaxExportBatch
{
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML)->firstOrFail();
    $template->forceFill(['consultant_approved_at' => now(), 'consultant_license_ref' => 'KONS-000001'])->save();
    [$year, $month] = explode('-', $period);

    $batch = CoretaxExportBatch::factory()->create([
        'branch_id' => $branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => (int) $month,
        'tax_period_year' => (int) $year,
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

function fakturPkXml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function fakturPkValidate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, null);
}

// ---------------------------------------------------------------------------
// Struktur: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML Faktur Keluaran sama persis dengan contoh resmi DJP v1.4: nama, urutan, tingkatan, dan atribut akar', function (): void {
    $branch = fakturPkBranch();
    fakturPkInvoice($branch, fakturPkRule(), [['quantity' => '10.00', 'unit_price' => '1000000.00']]);

    $xml = fakturPkXml(fakturPkExport($branch));
    $outline = fakturPkOutline($xml);

    expect($outline)->toBe(fakturPkOutline(fakturPkSample()))
        ->and($outline)->toHaveCount(36)
        ->and($outline)->toContain('/TaxInvoiceBulk/ListOfTaxInvoice/TaxInvoice/BuyerAdress')
        ->and($outline)->toContain('/TaxInvoiceBulk/ListOfTaxInvoice/TaxInvoice/ListOfGoodService/GoodService/OtherTaxBase')
        ->and($xml)->toContain('<TaxInvoiceBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="TaxInvoice.xsd">')
        ->and(fakturPkSample())->toContain('<TaxInvoiceBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" xsi:noNamespaceSchemaLocation="TaxInvoice.xsd">');
});

test('setiap faktur dan baris barang mengulang susunan elemen contoh resmi', function (): void {
    $branch = fakturPkBranch();
    $rule = fakturPkRule();
    fakturPkInvoice($branch, $rule, [
        ['quantity' => '1.00', 'unit_price' => '1000000.00'],
        ['quantity' => '2.00', 'unit_price' => '250000.00'],
    ]);
    fakturPkInvoice($branch, $rule, [['quantity' => '3.00', 'unit_price' => '100000.00']]);

    $batch = fakturPkExport($branch);
    $names = fn (SimpleXMLElement $element): array => array_map(
        fn (SimpleXMLElement $child): string => $child->getName(),
        iterator_to_array($element->children(), false),
    );
    $official = simplexml_load_string(fakturPkSample())->ListOfTaxInvoice->TaxInvoice;
    $invoices = simplexml_load_string(fakturPkXml($batch))->ListOfTaxInvoice->TaxInvoice;

    expect($invoices)->toHaveCount(2)
        ->and($batch->record_count)->toBe(2)
        ->and($batch->total_tax_idr)->toBe('198000.00')
        ->and($invoices[0]->ListOfGoodService->GoodService)->toHaveCount(2)
        ->and($invoices[1]->ListOfGoodService->GoodService)->toHaveCount(1);

    foreach ($invoices as $invoice) {
        expect($names($invoice))->toBe($names($official));

        foreach ($invoice->ListOfGoodService->GoodService as $line) {
            expect($names($line))->toBe($names($official->ListOfGoodService->GoodService));
        }
    }
});

test('delapan contoh resmi DJP tersimpan utuh dan acuan runtime identik dengan contoh Faktur PK', function (): void {
    $roots = [
        'faktur_pk_v1_4/Sample Faktur PK Template v.1.4.xml' => 'TaxInvoiceBulk',
        'retur_pm_v1_1/Sample Retur Faktur PM Template v.1.1.xml' => 'InputTaxInvoiceReturn',
        'bppu/bppu.xml' => 'BpuBulk',
        'bpnr/bpnr.xml' => 'BPNRBulk',
        'bpmp/bpmp.xml' => 'MmPayrollBulk',
        'bp21/bp21.xml' => 'Bp21Bulk',
        'bpa1/bpa1.xml' => 'A1Bulk',
        'digunggung/SPT PPN DIgunggung.xml' => 'RetailInvoiceBulk',
    ];

    foreach ($roots as $file => $root) {
        expect(fakturPkOutline((string) file_get_contents(base_path('tests/Fixtures/Coretax/' . $file)))[0])->toBe('/' . $root);
    }

    expect(file_get_contents(resource_path('schemas/coretax/faktur_pk_v1_4.xml')))->toBe(fakturPkSample());
});

// ---------------------------------------------------------------------------
// Isi: identitas, kode DJP, dan DPP nilai lain
// ---------------------------------------------------------------------------

test('isi faktur memakai kode DJP, identitas TKU, dan DPP nilai lain 11/12 yang sejalan dengan PPN', function (): void {
    $branch = fakturPkBranch();
    $invoice = fakturPkInvoice(
        $branch,
        fakturPkRule(),
        [[
            'product_id' => Product::factory()->create(['name' => 'Meja & Kursi <Rapat>', 'type' => 'finished_good'])->id,
            'unit_id' => Unit::factory()->create(['name' => 'Kilogram', 'symbol' => 'kg'])->id,
            'quantity' => '2.00',
            'unit_price' => '5000000.00',
            'discount_percent' => '10.00',
        ]],
        customer: ['email' => 'keuangan@example.com', 'tax_address' => "Jl. Merdeka No. 1\nJakarta Pusat"],
    );

    $document = simplexml_load_string(fakturPkXml(fakturPkExport($branch)));
    $exported = $document->ListOfTaxInvoice->TaxInvoice;

    expect((string) $document->TIN)->toBe('0999999999999999')
        ->and(fakturPkValues($exported))->toBe([
            'TaxInvoiceDate' => '2026-03-15',
            'TaxInvoiceOpt' => 'Normal',
            'TrxCode' => '04',
            'AddInfo' => '',
            'CustomDoc' => '',
            'CustomDocMonthYear' => '',
            'RefDesc' => $invoice->source->invoice_number,
            'FacilityStamp' => '',
            'SellerIDTKU' => '0999999999999999000000',
            'BuyerTin' => '0123456789012345',
            'BuyerDocument' => 'TIN',
            'BuyerCountry' => 'IDN',
            'BuyerDocumentNumber' => '',
            'BuyerName' => 'PT Mitra Usaha Sejahtera',
            'BuyerAdress' => 'Jl. Merdeka No. 1 Jakarta Pusat',
            'BuyerEmail' => 'keuangan@example.com',
            'BuyerIDTKU' => '0123456789012345000000',
        ])
        ->and(fakturPkValues($exported->ListOfGoodService->GoodService))->toBe([
            'Opt' => 'A',
            'Code' => '000000',
            'Name' => 'Meja & Kursi <Rapat>',
            'Unit' => 'UM.0003',
            'Price' => '5000000',
            'Qty' => '2',
            'TotalDiscount' => '1000000',
            'TaxBase' => '9000000',
            'OtherTaxBase' => '8250000',
            'VATRate' => '12',
            'VAT' => '990000',
            'STLGRate' => '0',
            'STLG' => '0',
        ]);
});

test('tarif dan DPP nilai lain konsisten dengan PPN yang dicatat untuk setiap bentuk aturan', function (
    array $rule,
    string $date,
    string $unitPrice,
    array $expected,
): void {
    $branch = fakturPkBranch();
    $invoice = fakturPkInvoice(
        $branch,
        fakturPkRule($rule),
        [['quantity' => '10.00', 'unit_price' => $unitPrice]],
        ['tax_date' => $date],
    );

    $exported = simplexml_load_string(fakturPkXml(fakturPkExport($branch, period: substr($date, 0, 7))))->ListOfTaxInvoice->TaxInvoice;
    $line = fakturPkValues($exported->ListOfGoodService->GoodService);

    expect([
        'TrxCode' => (string) $exported->TrxCode,
        ...array_intersect_key($line, array_flip(['Price', 'TaxBase', 'OtherTaxBase', 'VATRate', 'VAT'])),
    ])->toBe($expected);

    // Syarat DJP untuk kode 01, 04, dan 09: PPN = tarif x DPP nilai lain; DPP = harga x jumlah - diskon.
    $calculatedVat = bcdiv(bcmul($line['OtherTaxBase'], $line['VATRate'], 6), '100', 6);
    $calculatedBase = bcsub(bcmul($line['Price'], $line['Qty'], 4), $line['TotalDiscount'], 4);

    expect(abs((float) bcsub($calculatedVat, $line['VAT'], 6)))->toBeLessThan(0.01)
        ->and(abs((float) bcsub($calculatedBase, $line['TaxBase'], 4)))->toBeLessThan(1.0)
        ->and(bccomp($line['VAT'], (string) $invoice->ppn_idr, 2))->toBe(0);
})->with([
    'bawaan 11% tanpa pengali' => [
        [], '2026-03-15', '1000000.00',
        ['TrxCode' => '04', 'Price' => '1000000', 'TaxBase' => '10000000', 'OtherTaxBase' => '9166666.67', 'VATRate' => '12', 'VAT' => '1100000'],
    ],
    '12% dengan pengali 11/12' => [
        ['rate_percent' => '12.0000', 'dpp_multiplier' => '0.91666667'], '2026-03-15', '120000.00',
        ['TrxCode' => '04', 'Price' => '120000', 'TaxBase' => '1200000', 'OtherTaxBase' => '1100000', 'VATRate' => '12', 'VAT' => '132000'],
    ],
    '12% penuh untuk barang mewah' => [
        ['rate_percent' => '12.0000'], '2026-03-15', '100000.00',
        ['TrxCode' => '01', 'Price' => '100000', 'TaxBase' => '1000000', 'OtherTaxBase' => '1000000', 'VATRate' => '12', 'VAT' => '120000'],
    ],
    'harga inklusif PPN 11%' => [
        ['is_inclusive' => true], '2026-03-15', '111000.00',
        ['TrxCode' => '04', 'Price' => '100000', 'TaxBase' => '1000000', 'OtherTaxBase' => '916666.67', 'VATRate' => '12', 'VAT' => '110000'],
    ],
    '11% sebelum PMK 131/2024 berlaku' => [
        [], '2024-12-15', '100000.00',
        ['TrxCode' => '01', 'Price' => '100000', 'TaxBase' => '1000000', 'OtherTaxBase' => '1000000', 'VATRate' => '11', 'VAT' => '110000'],
    ],
]);

test('kode transaksi yang diisi pengguna tidak diubah, kode lama tiga digit dipotong', function (string $stored, string $expected): void {
    $branch = fakturPkBranch();
    fakturPkInvoice($branch, fakturPkRule(), [['quantity' => '1.00', 'unit_price' => '100000.00']], ['transaction_code' => $stored]);

    expect((string) simplexml_load_string(fakturPkXml(fakturPkExport($branch)))->ListOfTaxInvoice->TaxInvoice->TrxCode)->toBe($expected);
})->with([['01', '01'], ['010', '01'], ['040', '04'], ['02', '02'], ['10', '10']]);

test('pembeli ber-NIK memakai National ID dan pengisi resmi DJP, jasa dan satuan tak dikenal memakai kode DJP', function (): void {
    $branch = fakturPkBranch(['nitku_22' => '0999999999999999000001']);
    fakturPkInvoice(
        $branch,
        fakturPkRule(),
        [[
            'product_id' => Product::factory()->create(['name' => 'Jasa Instalasi', 'type' => 'service'])->id,
            'unit_id' => Unit::factory()->create(['name' => 'Rit', 'symbol' => 'rit'])->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
        customer: ['npwp_16' => null, 'nik' => '3174012345678901', 'nitku_22' => null],
    );

    $exported = simplexml_load_string(fakturPkXml(fakturPkExport($branch)))->ListOfTaxInvoice->TaxInvoice;
    $values = fakturPkValues($exported);

    expect($values['SellerIDTKU'])->toBe('0999999999999999000001')
        ->and($values['BuyerTin'])->toBe('0000000000000000')
        ->and($values['BuyerDocument'])->toBe('National ID')
        ->and($values['BuyerDocumentNumber'])->toBe('3174012345678901')
        ->and($values['BuyerIDTKU'])->toBe('000000')
        ->and((string) $exported->ListOfGoodService->GoodService->Opt)->toBe('B')
        ->and((string) $exported->ListOfGoodService->GoodService->Unit)->toBe('UM.0033');
});

test('PPnBM dan mata uang asing ditulis dalam rupiah memakai Kurs Pajak faktur', function (): void {
    $branch = fakturPkBranch();
    $rule = fakturPkRule(['rate_percent' => '12.0000']);
    TaxRule::factory()->consultantApproved()->create([
        'tax_group_id' => $rule->tax_group_id,
        'tax_type' => 'ppnbm',
        'rate_percent' => '20.0000',
        'effective_from' => '2022-04-01',
    ]);
    fakturPkInvoice(
        $branch,
        $rule,
        [['quantity' => '2.00', 'unit_price' => '100.00', 'discount_percent' => '5.00']],
        ['currency' => 'USD', 'tax_exchange_rate' => '16000.000000'],
    );

    $batch = fakturPkExport($branch);
    $line = fakturPkValues(simplexml_load_string(fakturPkXml($batch))->ListOfTaxInvoice->TaxInvoice->ListOfGoodService->GoodService);

    expect(array_slice($line, 4))->toBe([
        'Price' => '1600000',
        'Qty' => '2',
        'TotalDiscount' => '160000',
        'TaxBase' => '3040000',
        'OtherTaxBase' => '3040000',
        'VATRate' => '12',
        'VAT' => '364800',
        'STLGRate' => '20',
        'STLG' => '608000',
    ])->and($batch->total_tax_idr)->toBe('972800.00');
});

test('faktur yang nilainya ditimpa manual ditulis satu baris senilai faktur', function (array $rule, array $amounts, array $expected): void {
    $branch = fakturPkBranch();
    fakturPkInvoice(
        $branch,
        fakturPkRule($rule),
        [
            ['product_id' => Product::factory()->create(['name' => 'Laptop Kerja', 'type' => 'purchased_good'])->id, 'quantity' => '1.00', 'unit_price' => '8000000.00'],
            ['product_id' => Product::factory()->create(['name' => 'Jasa Instalasi', 'type' => 'service'])->id, 'quantity' => '1.00', 'unit_price' => '4000000.00'],
        ],
        $amounts,
    );

    $lines = simplexml_load_string(fakturPkXml(fakturPkExport($branch)))->ListOfTaxInvoice->TaxInvoice->ListOfGoodService->GoodService;

    expect($lines)->toHaveCount(1)
        ->and(fakturPkValues($lines))->toBe([
            'Opt' => 'A',
            'Code' => '000000',
            'Name' => 'Laptop Kerja, Jasa Instalasi',
            'Unit' => 'UM.0033',
            'Price' => $expected['TaxBase'],
            'Qty' => '1',
            'TotalDiscount' => '0',
            ...$expected,
            'STLGRate' => '0',
            'STLG' => '0',
        ]);
})->with([
    'DPP penuh' => [
        [],
        ['dpp_idr' => '6000000.00', 'ppn_idr' => '660000.00'],
        ['TaxBase' => '6000000', 'OtherTaxBase' => '5500000', 'VATRate' => '12', 'VAT' => '660000'],
    ],
    'DPP nilai lain' => [
        ['rate_percent' => '12.0000', 'dpp_multiplier' => '0.75000000'],
        ['dpp_idr' => '4500000.00', 'ppn_idr' => '540000.00'],
        ['TaxBase' => '6000000', 'OtherTaxBase' => '4500000', 'VATRate' => '12', 'VAT' => '540000'],
    ],
]);

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('data wajib yang kosong menggagalkan ekspor dengan pesan jelas dan melepas klaim faktur', function (array $branch, array $customer, bool $withItems, string $expected): void {
    $branch = fakturPkBranch($branch);
    $invoice = fakturPkInvoice($branch, fakturPkRule(), [['quantity' => '1.00', 'unit_price' => '100000.00']], customer: $customer);

    if (! $withItems) {
        $invoice->source->items()->delete();
    }

    $batch = fakturPkExport($branch);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($expected, ['branch' => $branch->name, 'count' => 1, 'numbers' => $invoice->tax_invoice_number]))
        ->and($batch->storage_path)->toBeNull()
        ->and($invoice->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
        ->and($invoice->coretax_export_batch_id)->toBeNull();
})->with([
    'NPWP cabang' => [['npwp_16' => null], [], true, 'coretax_export.vat_output_branch_npwp_missing'],
    'identitas pembeli' => [[], ['npwp_16' => null, 'nik' => null], true, 'coretax_export.vat_output_buyer_identity_missing'],
    'rincian barang' => [[], [], false, 'coretax_export.vat_output_goods_missing'],
]);

test('Faktur Pengganti tidak ikut diekspor karena impor DJP hanya menerima faktur Normal', function (): void {
    $branch = fakturPkBranch();
    $original = fakturPkInvoice($branch, fakturPkRule(), [['quantity' => '1.00', 'unit_price' => '100000.00']]);
    fakturPkExport($branch);

    $replacement = app(ReplaceTaxInvoiceAction::class)->execute($original->refresh(), [
        'tax_invoice_number' => 'FK-2026-0001-P1',
        'tax_date' => '2026-03-20',
        'dpp_idr' => '100000.00',
        'ppn_idr' => '11000.00',
    ]);
    app(TransitionTaxInvoiceAction::class)->markReady($replacement);

    $simulation = fakturPkExport($branch, simulation: true);

    expect($simulation->record_count)->toBe(0)
        ->and(simplexml_load_string(fakturPkXml($simulation))->ListOfTaxInvoice->TaxInvoice)->toHaveCount(0)
        ->and($replacement->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT);
});

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan daftar faktur kosong pada simulasi', function (): void {
    $accepted = ['valid' => true, 'applicable' => true, 'schema' => 'faktur_pk_v1_4.xml', 'errors' => []];
    $withoutInvoices = preg_replace('#<TaxInvoice>.*</TaxInvoice>#s', '', fakturPkSample());

    expect(fakturPkValidate(fakturPkSample()))->toBe($accepted)
        ->and(fakturPkValidate((string) $withoutInvoices))->toBe($accepted);
});

test('validator menolak penyimpangan nama, urutan, tingkatan, dan format dari contoh resmi', function (string $pattern, string $replacement, string $message): void {
    $tampered = (string) preg_replace($pattern, $replacement, fakturPkSample());
    $result = fakturPkValidate($tampered);

    expect($tampered)->not->toBe(fakturPkSample())
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['line'])->toBeInt()
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'ejaan BuyerAddress' => ['#BuyerAdress#', 'BuyerAddress', "expected 'BuyerAdress' at position 15, found 'BuyerAddress'"],
    'urutan VATRate dan VAT tertukar' => ['#(<VATRate>.*</VATRate>)\s*(<VAT>.*</VAT>)#', '$2$1', "expected 'VATRate' at position 10, found 'VAT'"],
    'elemen STLG hilang' => ['#<STLG>.*</STLG>#', '', "expected 'STLG' at position 13, found nothing"],
    'elemen tambahan' => ['#</STLG>#', '</STLG><Note/>', "expected no more elements at position 14, found 'Note'"],
    'GoodService tanpa ListOfGoodService' => ['#</?ListOfGoodService>#', '', "expected 'ListOfGoodService' at position 18, found 'GoodService'"],
    'faktur tanpa barang' => ['#<GoodService>.*</GoodService>#s', '', "ListOfGoodService: expected 'GoodService' at position 1, found nothing"],
    'namespace bawaan' => ['#<TaxInvoiceBulk #', '<TaxInvoiceBulk xmlns="urn:contoh" ', "Root element must be 'TaxInvoiceBulk'"],
    'akar format lama' => ['#TaxInvoiceBulk#', 'DaftarFakturPajakKeluaran', "Root element must be 'TaxInvoiceBulk'"],
    'jenis faktur selain Normal' => ['#>Normal<#', '>Pengganti<', "TaxInvoice[1]/TaxInvoiceOpt: value '[REDACTED]'"],
    'kode transaksi di luar 01-10' => ['#<TrxCode>07<#', '<TrxCode>11<', "TaxInvoice[1]/TrxCode: value '[REDACTED]'"],
    'NPWP 15 digit' => ['#<BuyerTin>1#', '<BuyerTin>', "TaxInvoice[1]/BuyerTin: value '[REDACTED]'"],
    'satuan bukan kode DJP' => ['#UM\.0001#', 'kg', "GoodService[1]/Unit: value '[REDACTED]'"],
    'lebih dari dua desimal' => ['#<VAT>319000<#', '<VAT>319000.123<', "GoodService[1]/VAT: value '[REDACTED]'"],
]);

// ---------------------------------------------------------------------------
// Pohon `document` pada mapping_config
// ---------------------------------------------------------------------------

test('eksportir menolak simpul document yang tidak dikenal atau daftar yang tidak tersedia', function (array $document, string $message): void {
    $template = CoretaxExportTemplate::factory()->make([
        'xml_namespace' => null,
        'mapping_config' => ['root_element' => 'Bulk', 'document' => $document],
    ]);

    expect(fn () => app(CoretaxXmlExporter::class)->render($template, [['name' => 'A']], []))
        ->toThrow(InvalidArgumentException::class, $message);
})->with([
    'simpul tanpa bentuk yang sah' => [['Item' => ['kolom' => 'name']], 'simpul Item harus berupa atribut, value, nil, atau fields'],
    'daftar tidak ada' => [
        ['Item' => ['each' => 'records', 'fields' => ['Detail' => ['each' => 'lines', 'fields' => ['Name' => 'name']]]]],
        'daftar untuk Detail tidak ada pada record',
    ],
]);

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset persetujuan U6, dan tidak menyentuh templat lain', function (): void {
    $migration = require database_path('migrations/2027_05_17_000100_backfill_coretax_vat_output_templates_to_djp_v1_4.php');
    $template = CoretaxExportTemplate::query()->where('code', 'CTX-VAT-OUT-XML-2026')->firstOrFail();
    $official = $template->only(['schema_version', 'xml_namespace', 'mapping_config']);

    // down() memulihkan bentuk lama sehingga up() diuji terhadap templat lama yang sebenarnya.
    $migration->down();
    $legacy = $template->refresh();

    expect($legacy->mapping_config['root_element'])->toBe('DaftarFakturPajakKeluaran')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:faktur-keluaran:2026');

    $legacy->forceFill([
        'consultant_approved_at' => '2026-12-01 09:00:00',
        'consultant_approved_by_name' => 'Rina Wulandari',
        'consultant_license_ref' => 'KIP-004512',
    ])->save();
    $custom = CoretaxExportTemplate::factory()->consultantApproved()->create();
    $untouched = CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray();

    $migration->up();
    $migration->up();
    $template->refresh();

    expect($template->only(['schema_version', 'xml_namespace', 'mapping_config']))->toBe($official)
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->consultant_license_ref)->toBeNull()
        ->and($template->u6_verification_notes)->toContain('Rina Wulandari')
        ->and($template->u6_verification_notes)->toContain('2026-12-01')
        ->and($custom->refresh()->isConsultantApproved())->toBeTrue()
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
