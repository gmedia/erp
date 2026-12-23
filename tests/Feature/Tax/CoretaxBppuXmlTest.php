<?php

use App\Actions\Tax\WithholdingTaxSlipAction;
use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\FiscalYear;
use App\Models\SupplierBill;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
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
function bppuSample(): string
{
    return (string) file_get_contents(base_path('tests/Fixtures/Coretax/bppu/bppu.xml'));
}

/**
 * Jalur setiap elemen sesuai urutan dokumen, dengan penanda `xsi:nil`. Sengaja tidak memakai pembanding
 * milik kode produksi.
 *
 * @return list<string>
 */
function bppuOutline(string|DOMElement $xml, string $parent = ''): array
{
    if (is_string($xml)) {
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET);
        $xml = $dom->documentElement;
    }

    $path = $parent . '/' . $xml->nodeName;
    $outline = [$path . ($xml->getAttribute('xsi:nil') === 'true' ? ' (nil)' : '')];

    foreach ($xml->childNodes as $child) {
        if ($child instanceof DOMElement) {
            array_push($outline, ...bppuOutline($child, $path));
        }
    }

    return $outline;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bppuRule(array $overrides = []): TaxRule
{
    return TaxRule::factory()->withholding()->consultantApproved()->create([
        'tax_object_code' => '24-104-03',
        'rate_percent' => '2.0000',
        ...$overrides,
    ]);
}

/**
 * Bukti potong terbit lewat jalur produksi: tagihan pemasok, bukti potong draf, lalu diterbitkan.
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $bill
 */
function bppuSlip(Branch $branch, TaxRule $rule, array $payload = [], array $bill = []): WithholdingTaxSlip
{
    static $sequence = 0;
    $sequence++;

    $fiscalYear = FiscalYear::query()->firstOrCreate(
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
        ['name' => 'FY-2026', 'status' => 'open'],
    );
    $supplierBill = SupplierBill::factory()->confirmed()->create([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'bill_number' => sprintf('BILL-2026-%04d', $sequence),
        'bill_date' => '2026-03-10',
        'supplier_invoice_number' => 'INV/2026/0077',
        'supplier_invoice_date' => '2026-03-05',
        ...$bill,
    ]);
    $action = app(WithholdingTaxSlipAction::class);

    return $action->issue($action->create([
        'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
        'slip_number' => sprintf('BPPU-26-%06d', $sequence),
        'slip_date' => '2026-03-15',
        'tax_rule_id' => $rule->id,
        'supplier_bill_id' => $supplierBill->id,
        'dpp_amount' => '100000000.00',
        'counterparty_name' => 'PT Konsultan Nusantara',
        'counterparty_npwp_16' => '0123456789012345',
        ...$payload,
    ], $branch->id, null));
}

/**
 * Menjalankan job ekspor produksi seperti worker, termasuk failed() bila gagal.
 */
function bppuExport(Branch $branch, bool $simulation = false, int $month = 3): CoretaxExportBatch
{
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML)->firstOrFail();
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

function bppuXml(CoretaxExportBatch $batch): string
{
    expect($batch->error_message)->toBeNull()
        ->and($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    return (string) Storage::disk($batch->storage_disk)->get($batch->storage_path);
}

/**
 * @return array<string, string> nama elemen => isi, untuk satu-satunya bukti potong di berkas
 */
function bppuValues(CoretaxExportBatch $batch): array
{
    $slips = simplexml_load_string(bppuXml($batch))->ListOfBpu->Bpu;
    expect($slips)->toHaveCount(1);

    return array_map(strval(...), iterator_to_array($slips->children()));
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function bppuValidate(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML, null);
}

// ---------------------------------------------------------------------------
// Struktur: pembanding ketat dengan contoh resmi DJP
// ---------------------------------------------------------------------------

test('XML BPPU sama persis dengan contoh resmi DJP: nama, urutan, tingkatan, xsi:nil, dan akar', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $rule = bppuRule();
    // Contoh resmi memuat empat bukti potong.
    foreach (range(1, 4) as $ignored) {
        bppuSlip($branch, $rule);
    }

    $batch = bppuExport($branch);
    $xml = bppuXml($batch);
    $outline = bppuOutline($xml);

    expect($outline)->toBe(bppuOutline(bppuSample()))
        ->and($outline)->toHaveCount(67)
        ->and($outline)->toContain('/BpuBulk/ListOfBpu/Bpu/SP2DNumber (nil)')
        ->and($xml)->toContain('<BpuBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and(bppuSample())->toContain('<BpuBulk xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">')
        ->and($batch->record_count)->toBe(4)
        ->and($batch->total_tax_idr)->toBe('8000000.00')
        ->and(WithholdingTaxSlip::query()->where('status', WithholdingTaxSlip::STATUS_EXPORTED)->count())->toBe(4);
});

test('acuan runtime BPPU identik byte demi byte dengan contoh resmi DJP', function (): void {
    expect(file_get_contents(resource_path('schemas/coretax/bppu.xml')))->toBe(bppuSample());
});

// ---------------------------------------------------------------------------
// Isi: identitas, kode objek pajak, nilai, dan dokumen dasar
// ---------------------------------------------------------------------------

test('isi bukti potong memakai kode objek pajak aturan, identitas TKU, dan faktur pemasok', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999', 'nitku_22' => null]);
    bppuSlip($branch, bppuRule());

    $batch = bppuExport($branch);

    expect((string) simplexml_load_string(bppuXml($batch))->TIN)->toBe('0999999999999999')
        ->and(bppuValues($batch))->toBe([
            'TaxPeriodMonth' => '3',
            'TaxPeriodYear' => '2026',
            'CounterpartTin' => '0123456789012345',
            'IDPlaceOfBusinessActivityOfIncomeRecipient' => '0123456789012345000000',
            'TaxCertificate' => 'N/A',
            'TaxObjectCode' => '24-104-03',
            'TaxBase' => '100000000',
            'Rate' => '2',
            'Document' => 'CommercialInvoice',
            'DocumentNumber' => 'INV/2026/0077',
            'DocumentDate' => '2026-03-05',
            'IDPlaceOfBusinessActivity' => '0999999999999999000000',
            'GovTreasurerOpt' => 'N/A',
            'SP2DNumber' => '',
            'WithholdingDate' => '2026-03-15',
        ]);
});

test('penerima ber-NIK, NITKU cabang, dan DPP valuta asing ditulis sesuai format DJP', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999', 'nitku_22' => '0999999999999999000002']);
    bppuSlip($branch, bppuRule(['tax_type' => 'pph_4_2', 'tax_object_code' => '28-409-25', 'rate_percent' => '2.6500']), [
        'counterparty_npwp_16' => null,
        'counterparty_nik' => '3174012345678901',
        'counterparty_nitku_22' => '3174012345678901000001',
        'dpp_amount' => '1000.55',
        'currency' => 'USD',
        'tax_exchange_rate' => '16250.500000',
    ]);

    expect(bppuValues(bppuExport($branch)))->toMatchArray([
        'CounterpartTin' => '3174012345678901',
        'IDPlaceOfBusinessActivityOfIncomeRecipient' => '3174012345678901000001',
        'TaxObjectCode' => '28-409-25',
        'TaxBase' => '16259437.78',
        'Rate' => '2.65',
        'IDPlaceOfBusinessActivity' => '0999999999999999000002',
    ]);
});

test('tarif ditulis tanpa nol di belakang dan tanpa pembulatan', function (string $rate, string $expected): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    bppuSlip($branch, bppuRule(['rate_percent' => $rate]));

    expect(bppuValues(bppuExport($branch))['Rate'])->toBe($expected);
})->with([['15.0000', '15'], ['10.0000', '10'], ['0.5000', '0.5'], ['0.2500', '0.25'], ['1.7500', '1.75']]);

test('nomor tagihan ERP dipakai bila faktur pemasok tidak dicatat', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $slip = bppuSlip($branch, bppuRule(), bill: ['supplier_invoice_number' => null]);

    expect(bppuValues(bppuExport($branch)))->toMatchArray([
        'DocumentNumber' => $slip->supplierBill->bill_number,
        'DocumentDate' => '2026-03-10',
    ]);
});

test('bukti potong tanpa tautan memakai tagihan yang dilunasi oleh pembayaran aktifnya', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $slip = bppuSlip($branch, bppuRule());
    $bill = $slip->supplierBill;
    [$draft, $active] = ApPayment::factory()->count(2)->create(['branch_id' => $branch->id, 'fiscal_year_id' => $bill->fiscal_year_id])->all();
    $other = SupplierBill::factory()->create([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $bill->fiscal_year_id,
        'supplier_invoice_number' => 'INV/2026/9999',
    ]);

    foreach ([[$draft, $other], [$active, $bill]] as [$payment, $allocatedBill]) {
        ApPaymentAllocation::factory()->create([
            'ap_payment_id' => $payment->id,
            'supplier_bill_id' => $allocatedBill->id,
            'withholding_tax_slip_id' => $slip->id,
            'withholding_amount' => '2000000.00',
        ]);
    }

    $slip->forceFill([
        'supplier_bill_id' => null,
        'ap_payment_id' => $active->id,
        'status' => WithholdingTaxSlip::STATUS_ALLOCATED,
    ])->save();

    expect(bppuValues(bppuExport($branch))['DocumentNumber'])->toBe('INV/2026/0077');
});

test('kredit pajak terbitan pelanggan tidak ikut dilaporkan sebagai BPPU perusahaan', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $rule = bppuRule();
    $withheld = bppuSlip($branch, $rule);
    $credit = bppuSlip($branch, $rule, [
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'supplier_bill_id' => null,
    ]);

    $batch = bppuExport($branch);

    expect($batch->record_count)->toBe(1)
        ->and(simplexml_load_string(bppuXml($batch))->ListOfBpu->Bpu)->toHaveCount(1)
        ->and($withheld->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_EXPORTED)
        ->and($credit->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
        ->and($credit->coretax_export_batch_id)->toBeNull();
});

test('simulasi tanpa bukti potong menghasilkan daftar kosong yang sah', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);

    $xml = bppuXml(bppuExport($branch, simulation: true));

    expect(bppuOutline($xml))->toBe(['/BpuBulk', '/BpuBulk/TIN', '/BpuBulk/ListOfBpu']);
});

// ---------------------------------------------------------------------------
// Data yang tidak boleh ditebak
// ---------------------------------------------------------------------------

test('data wajib yang kosong menggagalkan ekspor dengan pesan jelas dan melepas klaim bukti potong', function (
    string $expected,
    array $branch = [],
    array $rule = [],
    array $slip = [],
    array $bill = [],
): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999', ...$branch]);
    $complete = bppuSlip($branch, bppuRule());
    $incomplete = bppuSlip($branch, bppuRule($rule), $slip, $bill);
    // Bukti potong lengkap di batch yang sama diberi masa pajak yang sama agar keduanya diklaim.
    $complete->forceFill(['tax_period_month' => $incomplete->tax_period_month, 'slip_date' => '2026-04-15'])->save();

    $batch = bppuExport($branch, month: $incomplete->tax_period_month);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->error_message)->toBe(__($expected, ['branch' => $branch->name, 'count' => 1, 'numbers' => $incomplete->slip_number]))
        ->and($batch->error_message)->not->toStartWith('coretax_export.')
        ->and($batch->storage_path)->toBeNull();

    foreach ([$complete, $incomplete] as $record) {
        expect($record->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
            ->and($record->coretax_export_batch_id)->toBeNull();
    }
})->with([
    'NPWP cabang' => ['coretax_export.bppu_branch_npwp_missing', ['npwp_16' => null]],
    'identitas penerima' => ['coretax_export.bppu_recipient_identity_missing', [], [], ['counterparty_npwp_16' => null]],
    'kode objek pajak kosong' => ['coretax_export.bppu_tax_object_code_missing', [], ['tax_object_code' => null]],
    'kode objek pajak salah format' => ['coretax_export.bppu_tax_object_code_invalid', [], ['tax_object_code' => '24104']],
    'kode PPh 21 milik BP21/BPMP' => ['coretax_export.bppu_tax_object_code_invalid', [], ['tax_object_code' => '21-100-35']],
    'kode PPh 26 milik BPNR' => ['coretax_export.bppu_tax_object_code_invalid', [], ['tax_object_code' => '27-101-01']],
    'tanpa tagihan pemasok' => ['coretax_export.bppu_document_missing', [], [], ['supplier_bill_id' => null]],
    'tagihan tanpa nomor' => ['coretax_export.bppu_document_missing', [], [], [], ['bill_number' => null, 'supplier_invoice_number' => null]],
    'tanggal sebelum masa pajak' => ['coretax_export.bppu_date_before_period', [], [], ['tax_period_month' => 4, 'tax_period_year' => 2026]],
]);

// ---------------------------------------------------------------------------
// Validator struktur: acuan = contoh resmi DJP
// ---------------------------------------------------------------------------

test('validator menerima contoh resmi DJP dan menolak penyimpangan nama, urutan, tingkatan, dan format', function (string $pattern, string $replacement, string $message): void {
    $tampered = (string) preg_replace($pattern, $replacement, bppuSample(), 1);
    $result = bppuValidate($tampered);

    expect(bppuValidate(bppuSample()))->toBe(['valid' => true, 'applicable' => true, 'schema' => 'bppu.xml', 'errors' => []])
        ->and($tampered)->not->toBe(bppuSample())
        ->and($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain($message);
})->with([
    'nama elemen berubah' => ['#<TaxObjectCode>(.*?)</TaxObjectCode>#', '<ObjectCode>$1</ObjectCode>', "Bpu[1]: expected 'TaxObjectCode' at position 6, found 'ObjectCode'"],
    'urutan TaxBase dan Rate tertukar' => ['#(<TaxBase>.*?</TaxBase>)\s*(<Rate>.*?</Rate>)#', '$2$1', "expected 'TaxBase' at position 7, found 'Rate'"],
    'elemen WithholdingDate hilang' => ['#<WithholdingDate>.*?</WithholdingDate>#', '', "expected 'WithholdingDate' at position 15, found nothing"],
    'elemen tambahan' => ['#</WithholdingDate>#', '</WithholdingDate><Note/>', "expected no more elements at position 16, found 'Note'"],
    'Bpu tanpa ListOfBpu' => ['#<ListOfBpu>(.*)</ListOfBpu>#s', '$1', "expected 'ListOfBpu' at position 2, found 'Bpu'"],
    'akar BPNR' => ['#BpuBulk(.*)BpuBulk#s', 'BPNRBulk$1BPNRBulk', "Root element must be 'BpuBulk'"],
    'SP2DNumber kosong tanpa xsi:nil' => ['#<SP2DNumber xsi:nil="true"/>#', '<SP2DNumber/>', 'Bpu[1]/SP2DNumber: xsi:nil does not match'],
    'xsi:nil pada elemen wajib' => ['#<Rate>15</Rate>#', '<Rate xsi:nil="true"/>', 'Bpu[1]/Rate: xsi:nil does not match'],
    'NPWP 15 digit' => ['#<CounterpartTin>1#', '<CounterpartTin>', "Bpu[1]/CounterpartTin: value '[REDACTED]'"],
    'kode objek pajak salah format' => ['#24-101-01#', '24101', "Bpu[1]/TaxObjectCode: value '[REDACTED]'"],
    'bulan dengan nol di depan' => ['#<TaxPeriodMonth>1<#', '<TaxPeriodMonth>01<', "Bpu[1]/TaxPeriodMonth: value '[REDACTED]'"],
    'tanggal bukan ISO' => ['#2024-01-21#', '21-01-2024', "Bpu[1]/WithholdingDate: value '[REDACTED]'"],
    'tarif berkoma' => ['#<Rate>15<#', '<Rate>1,5<', "Bpu[1]/Rate: value '[REDACTED]'"],
]);

test('SP2DNumber yang terisi tidak boleh bertanda xsi:nil', function (): void {
    $filled = str_replace('<SP2DNumber xsi:nil="true"/>', '<SP2DNumber>240011122233344</SP2DNumber>', bppuSample());
    $contradictory = str_replace('<SP2DNumber>', '<SP2DNumber xsi:nil="true">', $filled);

    expect(bppuValidate($filled)['valid'])->toBeTrue()
        ->and(bppuValidate($contradictory)['valid'])->toBeFalse();
});

test('muatan DOCTYPE dan ENTITY pada berkas BPPU ditolak sebelum parsing', function (): void {
    $payload = str_replace(
        ['<BpuBulk ', 'ABC123'],
        ['<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><BpuBulk ', '&xxe;'],
        bppuSample(),
    );
    $result = bppuValidate($payload);

    expect($result['valid'])->toBeFalse()
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toBe('XML contains a disallowed construct.');
});

// ---------------------------------------------------------------------------
// Migrasi templat tersimpan
// ---------------------------------------------------------------------------

test('migrasi memperbarui templat lama, mereset U6 tanpa menghapus catatan, dan dapat di-rollback', function (): void {
    $migration = require database_path('migrations/2027_05_20_000100_backfill_coretax_withholding_templates_to_djp_bppu.php');
    $template = CoretaxExportTemplate::query()->where('code', 'CTX-BUPOT-PPH-XML-2026')->firstOrFail();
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

    expect($legacy->mapping_config['root_element'])->toBe('DaftarBuktiPotongPph')
        ->and($legacy->mapping_config['fields']['JenisPajak'])->toBe('taxRule.tax_type')
        ->and($legacy->xml_namespace)->toBe('urn:djp:coretax:bupot-pph:2026')
        ->and($legacy->schema_version)->toBe('2026.1');

    $legacy->forceFill($approval)->save();
    $custom = CoretaxExportTemplate::factory()
        ->forType(CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML)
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

    expect($template->mapping_config['root_element'])->toBe('DaftarBuktiPotongPph')
        ->and($template->isConsultantApproved())->toBeFalse()
        ->and($template->u6_verification_notes)->toContain('versi 2026.1.')
        ->and($template->u6_verification_notes)->toContain('versi 2026.2.')
        ->and(CoretaxExportTemplate::query()->whereKeyNot($template->id)->orderBy('id')->get()->toArray())->toBe($untouched);
});
