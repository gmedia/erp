<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('coretax-export');

/**
 * Pengguna dengan izin ekspor Coretax, terikat ke satu cabang (atau tanpa cabang bila $branch null).
 *
 * @param  list<string>  $permissions
 */
function coretaxUser(?Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Izin lengkap untuk ekspor Coretax, termasuk persetujuan U6.
 *
 * @return list<string>
 */
function coretaxFullPermissions(): array
{
    return [
        'coretax_export', 'coretax_export.create',
        'tax_master', 'tax_master.approve_u6',
        'tax_report',
    ];
}

/**
 * Template yang sudah atau belum disetujui U6, dengan tipe tertentu.
 */
function coretaxTemplate(string $type, bool $approved = true): CoretaxExportTemplate
{
    // Memakai templat hasil seeder (pemetaan produksi sebenarnya), bukan default factory.
    (new CoretaxExportTemplateSeeder)->run();

    $template = CoretaxExportTemplate::query()->where('export_type', $type)->firstOrFail();

    $template->forceFill([
        'consultant_approved_at' => $approved ? now() : null,
        'consultant_approved_by_name' => $approved ? 'Konsultan Uji Pajak' : null,
        'consultant_license_ref' => $approved ? 'KONS-000001' : null,
    ])->save();

    return $template->refresh();
}

/**
 * Konteks cabang + satu tahun fiskal + sumber faktur, agar test mandiri.
 *
 * @return array{branch: Branch, source: CustomerInvoice}
 */
function coretaxSource(Branch $branch): array
{
    $fiscalYear = FiscalYear::query()->firstOrCreate(
        ['start_date' => '2026-01-01', 'end_date' => '2026-12-31'],
        ['name' => 'FY-2026', 'status' => 'open'],
    );

    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $invoice = CustomerInvoice::factory()->create([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
    ]);

    return ['branch' => $branch, 'source' => $invoice];
}

/**
 * Faktur keluaran siap ekspor untuk periode Maret 2026.
 */
function coretaxOutputInvoice(Branch $branch, CustomerInvoice $source, array $overrides = []): TaxInvoice
{
    return TaxInvoice::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'source_type' => CustomerInvoice::class,
        'source_id' => $source->id,
        'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
        'tax_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'counterparty_name' => 'PT Mitra Usaha Sejahtera',
        'counterparty_npwp_16' => '0123456789012345',
        'dpp_idr' => '10000000.00',
        'ppn_idr' => '1100000.00',
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ], $overrides));
}

/**
 * Menautkan satu aturan non-withholding ke faktur (rincian pajak per dokumen sumber).
 */
function coretaxAttachRule(TaxInvoice $invoice, TaxRule $rule): void
{
    TaxDocumentLine::query()->create([
        'branch_id' => $invoice->branch_id,
        'taxable_type' => $invoice->source_type,
        'taxable_id' => $invoice->source_id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'tax_type' => $rule->tax_type,
        'is_withholding' => false,
        'is_creditable' => true,
        'base_amount' => '10000000.00',
        'dpp_multiplier_snapshot' => '1.00000000',
        'dpp_amount' => '10000000.00',
        'rate_percent_snapshot' => '11.0000',
        'tax_amount' => '1100000.00',
        'transaction_currency' => 'IDR',
        'tax_exchange_rate' => '1.000000',
        'dpp_idr' => '10000000.00',
        'tax_amount_idr' => '1100000.00',
    ]);
}

/**
 * Membuat batch antre langsung (tanpa lewat endpoint) untuk menguji job.
 */
function coretaxBatch(Branch $branch, CoretaxExportTemplate $template, bool $simulation = false): CoretaxExportBatch
{
    return CoretaxExportBatch::factory()->create([
        'branch_id' => $branch->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => $simulation,
        'storage_disk' => ExportStorage::diskName(),
    ]);
}

beforeEach(function (): void {
    // Job menulis ke disk ekspor (EXPORT_DISK), bukan disk default. Yang difake harus disk yang sama.
    Storage::fake(ExportStorage::diskName());
});

// ---------------------------------------------------------------------------
// Seeder template
// ---------------------------------------------------------------------------

test('seeder template idempoten, membuat lima tipe, dan default belum disetujui U6', function (): void {
    $this->seed(CoretaxExportTemplateSeeder::class);
    $this->seed(CoretaxExportTemplateSeeder::class);

    expect(CoretaxExportTemplate::query()->count())->toBe(5);

    foreach (CoretaxExportTemplate::EXPORT_TYPES as $type) {
        expect(CoretaxExportTemplate::query()->where('export_type', $type)->count())->toBe(1);
    }

    expect(CoretaxExportTemplate::query()->whereNotNull('consultant_approved_at')->count())->toBe(0);
});

test('re-seed mempertahankan persetujuan U6 yang sudah diberikan', function (): void {
    $this->seed(CoretaxExportTemplateSeeder::class);

    $template = CoretaxExportTemplate::query()->where('code', 'CTX-VAT-OUT-XML-2026')->firstOrFail();
    $template->forceFill([
        'consultant_approved_at' => now(),
        'consultant_approved_by_name' => 'Konsultan Uji Pajak',
        'consultant_license_ref' => 'KONS-000777',
    ])->save();

    $this->seed(CoretaxExportTemplateSeeder::class);

    $template->refresh();
    expect($template->isConsultantApproved())->toBeTrue()
        ->and($template->consultant_license_ref)->toBe('KONS-000777');
});

// ---------------------------------------------------------------------------
// Gerbang U6 produksi (is_simulation = false)
// ---------------------------------------------------------------------------

test('produksi ditolak 422 bila template belum disetujui U6', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);
    coretaxOutputInvoice($branch, $ctx['source']);
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: false);

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.template_u6_required');

    expect(CoretaxExportBatch::query()->count())->toBe(0);
});

test('produksi ditolak 422 bila salah satu TaxRule pada faktur belum disetujui U6', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);
    $invoice = coretaxOutputInvoice($branch, $ctx['source']);
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);

    coretaxAttachRule($invoice, TaxRule::factory()->create(['consultant_approved_at' => null]));

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.tax_rule_u6_required');
});

test('produksi ditolak 422 bila tidak ada record eligible pada periode', function (): void {
    $branch = Branch::factory()->create();
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(422)->assertJsonPath('error_code', 'coretax_export.no_eligible_records');
});

test('produksi sukses: job menulis XML valid, menandai faktur exported, dan unduhan membawa checksum', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);
    $invoice = coretaxOutputInvoice($branch, $ctx['source']);
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);

    coretaxAttachRule($invoice, TaxRule::factory()->create(['consultant_approved_at' => now()]));

    $user = coretaxUser($branch, coretaxFullPermissions());
    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(202);

    $batch = CoretaxExportBatch::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    (new GenerateCoretaxExportBatchJob($batch->id))->handle(
        app(CoretaxBatchDatasetResolver::class),
        app(CoretaxXmlExporter::class),
        app(CoretaxCsvExporter::class),
    );

    $batch->refresh();
    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($batch->record_count)->toBe(1)
        ->and($batch->checksum_sha256)->toHaveLength(64);

    Storage::disk(ExportStorage::diskName())->assertExists($batch->storage_path);
    $content = Storage::disk(ExportStorage::diskName())->get($batch->storage_path);

    expect(hash('sha256', $content))->toBe($batch->checksum_sha256);

    $dom = new DOMDocument;
    expect($dom->loadXML($content))->toBeTrue()
        ->and($dom->documentElement->localName)->toBe('DaftarFakturPajakKeluaran')
        ->and($dom->documentElement->namespaceURI)->toBe('urn:djp:coretax:faktur-keluaran:2026')
        ->and($dom->getElementsByTagName('NomorFaktur')->length)->toBe(1);

    expect($invoice->refresh()->status)->toBe(TaxInvoice::STATUS_EXPORTED)
        ->and($invoice->coretax_export_batch_id)->toBe($batch->id);

    $download = getJson("/api/coretax-exports/{$batch->ulid}/download")
        ->assertOk()
        ->assertHeader('X-Checksum-SHA256', $batch->checksum_sha256);

    expect($download->streamedContent())->toBe($content);
});

// ---------------------------------------------------------------------------
// Mode simulasi
// ---------------------------------------------------------------------------

test('simulasi diizinkan walau template dan TaxRule belum U6, dan tidak mengubah status faktur', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);
    $invoice = coretaxOutputInvoice($branch, $ctx['source']);
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: false);

    coretaxAttachRule($invoice, TaxRule::factory()->create(['consultant_approved_at' => null]));

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    $response = postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => true,
    ])->assertStatus(202);

    $batch = CoretaxExportBatch::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    (new GenerateCoretaxExportBatchJob($batch->id))->handle(
        app(CoretaxBatchDatasetResolver::class),
        app(CoretaxXmlExporter::class),
        app(CoretaxCsvExporter::class),
    );

    expect($batch->refresh()->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);
    Storage::disk(ExportStorage::diskName())->assertExists($batch->storage_path);

    expect($invoice->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
        ->and($invoice->coretax_export_batch_id)->toBeNull();
});

// ---------------------------------------------------------------------------
// CSV: formula injection & kolom dari template
// ---------------------------------------------------------------------------

test('CSV menetralkan formula injection tetapi membiarkan angka negatif murni', function (): void {
    $template = CoretaxExportTemplate::factory()->forType(CoretaxExportTemplate::TYPE_VAT_INPUT_CSV)->make([
        'mapping_config' => [
            'delimiter' => ',',
            'include_bom' => false,
            'columns' => [
                ['header' => 'Nama', 'field' => 'counterparty_name'],
                ['header' => 'DPP', 'field' => 'dpp_idr'],
            ],
        ],
    ]);

    $rows = collect([
        new TaxInvoice(['counterparty_name' => '=HYPERLINK("http://contoh.invalid")', 'dpp_idr' => '-123.45']),
        new TaxInvoice(['counterparty_name' => '+SUM(A1)', 'dpp_idr' => '100.00']),
    ]);

    $csv = app(CoretaxCsvExporter::class)->render($template, $rows);

    // Diurai dengan parser CSV agar yang diperiksa adalah nilai sel, bukan detail quoting fputcsv.
    $parsed = array_map(
        fn (string $line): array => str_getcsv($line, ',', '"', '\\'),
        array_values(array_filter(explode("\n", $csv))),
    );

    expect($parsed[0])->toBe(['Nama', 'DPP'])
        ->and($parsed[1][0])->toBe('\'=HYPERLINK("http://contoh.invalid")')
        ->and($parsed[1][1])->toBe('-123.45')
        ->and($parsed[2][0])->toBe("'+SUM(A1)")
        ->and($parsed[2][1])->toBe('100.00');
});

// ---------------------------------------------------------------------------
// Keamanan & multi-cabang
// ---------------------------------------------------------------------------

test('user cabang A mendapat 404 pada batch cabang B', function (): void {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);
    $batchB = coretaxBatch($branchB, $template);

    Sanctum::actingAs(coretaxUser($branchA, coretaxFullPermissions()), ['*']);

    getJson("/api/coretax-exports/{$batchB->ulid}")->assertNotFound();
    getJson("/api/coretax-exports/{$batchB->ulid}/download")->assertNotFound();
});

test('approve-u6 menolak user tanpa tax_master.approve_u6 dengan 403', function (): void {
    $branch = Branch::factory()->create();
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: false);

    Sanctum::actingAs(coretaxUser($branch, ['tax_master', 'coretax_export']), ['*']);

    postJson("/api/coretax-export-templates/{$template->ulid}/approve-u6", [
        'consultant_approved_by_name' => 'Konsultan Uji Pajak',
        'consultant_license_ref' => 'KONS-000002',
    ])->assertForbidden();

    expect($template->refresh()->isConsultantApproved())->toBeFalse();
});

test('POST batch menolak user tanpa coretax_export.create dengan 403', function (): void {
    $branch = Branch::factory()->create();
    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);

    Sanctum::actingAs(coretaxUser($branch, ['coretax_export']), ['*']);

    postJson('/api/coretax-exports', [
        'branch_id' => $branch->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ])->assertForbidden();
});

test('filter array pada daftar batch aman tidak menyebabkan 500', function (): void {
    $branch = Branch::factory()->create();

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    getJson('/api/coretax-exports?export_type[]=a&status[]=b&tax_period_year[]=2026')
        ->assertOk();
});

// ---------------------------------------------------------------------------
// Laporan rekonsiliasi SPT Masa
// ---------------------------------------------------------------------------

test('laporan rekonsiliasi menghitung PPN bersih, mengecualikan replaced/cancelled, dan menentukan posisi', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);

    coretaxOutputInvoice($branch, $ctx['source'], ['ppn_idr' => '1100000.00', 'dpp_idr' => '10000000.00']);
    coretaxOutputInvoice($branch, $ctx['source'], ['ppn_idr' => '550000.00', 'dpp_idr' => '5000000.00']);
    coretaxOutputInvoice($branch, $ctx['source'], [
        'ppn_idr' => '999999.00',
        'dpp_idr' => '999999.00',
        'status' => TaxInvoice::STATUS_REPLACED,
    ]);
    coretaxOutputInvoice($branch, $ctx['source'], [
        'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
        'ppn_idr' => '110000.00',
        'dpp_idr' => '1000000.00',
    ]);

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    $data = getJson("/api/reports/tax-reconciliation?branch_id={$branch->id}&tax_period_year=2026&tax_period_month=3")
        ->assertOk()
        ->json('data');

    // Keluaran bersih: 1.100.000 + 550.000 - 110.000 = 1.540.000 (faktur replaced dikecualikan).
    expect($data['vat_output']['ppn'])->toBe('1540000.00')
        ->and($data['vat_output']['dpp'])->toBe('14000000.00')
        ->and($data['vat_input']['ppn'])->toBe('0.00')
        ->and($data['vat_summary']['net_ppn_payable_idr'])->toBe('1540000.00')
        ->and($data['vat_summary']['position'])->toBe('kurang_bayar');
});

test('laporan rekonsiliasi merekap Bukti Potong per arah dan jenis pajak tanpa slip void', function (): void {
    $branch = Branch::factory()->create();
    $rule = TaxRule::factory()->withholding()->create();

    WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $branch->id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'dpp_amount' => '1000000.00',
        'withholding_amount' => '20000.00',
        'withholding_amount_idr' => '20000.00',
    ]);
    WithholdingTaxSlip::factory()->create([
        'branch_id' => $branch->id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'status' => WithholdingTaxSlip::STATUS_VOID,
        'dpp_amount' => '9000000.00',
        'withholding_amount' => '90000.00',
        'withholding_amount_idr' => '90000.00',
    ]);

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    $summary = getJson("/api/reports/tax-reconciliation?branch_id={$branch->id}&tax_period_year=2026&tax_period_month=3")
        ->assertOk()
        ->json('data.withholding_summary');

    expect($summary)->toHaveCount(1)
        ->and($summary[0]['slip_count'])->toBe(1)
        ->and($summary[0]['total_dpp_amount'])->toBe('1000000.00')
        ->and($summary[0]['total_withholding_idr'])->toBe('20000.00');
});

test('laporan rekonsiliasi memisahkan posisi nihil dan lebih bayar', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);

    coretaxOutputInvoice($branch, $ctx['source'], ['ppn_idr' => '500000.00']);

    TaxInvoice::factory()->input()->create([
        'branch_id' => $branch->id,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'tax_date' => '2026-03-10',
        'ppn_idr' => '800000.00',
        'dpp_idr' => '7272727.00',
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ]);

    Sanctum::actingAs(coretaxUser($branch, coretaxFullPermissions()), ['*']);

    $summary = getJson("/api/reports/tax-reconciliation?branch_id={$branch->id}&tax_period_year=2026&tax_period_month=3")
        ->assertOk()
        ->json('data.vat_summary');

    expect($summary['net_ppn_payable_idr'])->toBe('-300000.00')
        ->and($summary['position'])->toBe('lebih_bayar');
});

test('laporan rekonsiliasi tidak membocorkan data cabang lain', function (): void {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $ctxB = coretaxSource($branchB);
    coretaxOutputInvoice($branchB, $ctxB['source'], ['ppn_idr' => '777000.00']);

    Sanctum::actingAs(coretaxUser($branchA, coretaxFullPermissions()), ['*']);

    $data = getJson('/api/reports/tax-reconciliation?tax_period_year=2026&tax_period_month=3')
        ->assertOk()
        ->json('data');

    expect($data['vat_output']['ppn'])->toBe('0.00');
});

test('tautan batch: faktur ter-assign ke batch lain tidak ditimpa job', function (): void {
    $branch = Branch::factory()->create();
    $ctx = coretaxSource($branch);
    $other = coretaxBatch($branch, coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true));
    $invoice = coretaxOutputInvoice($branch, $ctx['source'], ['coretax_export_batch_id' => $other->id]);

    $template = coretaxTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, approved: true);
    $batch = coretaxBatch($branch, $template);

    // Faktur sudah ter-assign, jadi resolver tetap memilihnya, tetapi UPDATE tidak menimpa batch lain.
    (new GenerateCoretaxExportBatchJob($batch->id))->handle(
        app(CoretaxBatchDatasetResolver::class),
        app(CoretaxXmlExporter::class),
        app(CoretaxCsvExporter::class),
    );

    expect($invoice->refresh()->coretax_export_batch_id)->toBe($other->id);
});
