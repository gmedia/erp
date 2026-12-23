<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
});

/**
 * @param  list<string>  $permissions
 */
function schemaEndpointUser(?Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $employee->permissions()->sync(array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id,
        $permissions,
    ));

    return $user;
}

function schemaEndpointTemplate(string $type, bool $approved = true): CoretaxExportTemplate
{
    (new CoretaxExportTemplateSeeder)->run();

    $template = CoretaxExportTemplate::query()->where('export_type', $type)->firstOrFail();
    $template->forceFill([
        'consultant_approved_at' => $approved ? now() : null,
        'consultant_approved_by_name' => $approved ? 'Konsultan Uji Pajak' : null,
        'consultant_license_ref' => $approved ? 'KONS-000001' : null,
    ])->save();

    return $template->refresh();
}

function schemaEndpointSource(Branch $branch): CustomerInvoice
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
    CustomerInvoiceItem::factory()->create(['customer_invoice_id' => $invoice->id]);

    return $invoice;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function schemaEndpointInvoice(Branch $branch, CustomerInvoice $source, array $overrides = []): TaxInvoice
{
    return TaxInvoice::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'source_type' => CustomerInvoice::class,
        'source_id' => $source->id,
        'tax_invoice_number' => '010-26.' . fake()->unique()->numerify('########'),
        'transaction_code' => '010',
        'tax_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'counterparty_name' => 'PT Mitra Usaha Sejahtera',
        'counterparty_npwp_16' => '0123456789012345',
        'counterparty_nitku_22' => null,
        'dpp_idr' => '10000000.00',
        'ppn_idr' => '1100000.00',
        'ppnbm_idr' => '0.00',
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ], $overrides));
}

function schemaEndpointAttachRule(TaxInvoice $invoice, TaxRule $rule): void
{
    TaxDocumentLine::query()->create([
        'branch_id' => $invoice->branch_id,
        'taxable_type' => $invoice->source_type,
        'taxable_id' => $invoice->source_id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'tax_type' => $invoice->direction === TaxInvoice::DIRECTION_OUTPUT ? 'ppn_output' : 'ppn_input',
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
 * @param  array<string, mixed>  $overrides
 */
function schemaEndpointBatch(Branch $branch, CoretaxExportTemplate $template, array $overrides = []): CoretaxExportBatch
{
    return CoretaxExportBatch::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
        'storage_disk' => ExportStorage::privateDiskName(),
    ], $overrides));
}

function schemaEndpointRunJob(CoretaxExportBatch $batch): void
{
    $job = new GenerateCoretaxExportBatchJob($batch->id);

    try {
        $job->handle(
            app(CoretaxBatchDatasetResolver::class),
            app(CoretaxXmlExporter::class),
            app(CoretaxCsvExporter::class),
        );
    } catch (Throwable $exception) {
        $job->failed($exception);
    }
}

function schemaEndpointCompletedVatBatch(Branch $branch): CoretaxExportBatch
{
    $template = schemaEndpointTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);
    $source = schemaEndpointSource($branch);
    $invoice = schemaEndpointInvoice($branch, $source);
    schemaEndpointAttachRule($invoice, TaxRule::factory()->consultantApproved()->create());

    $batch = schemaEndpointBatch($branch, $template);
    schemaEndpointRunJob($batch);

    return $batch->refresh();
}

test('user berwenang memvalidasi batch vat_output_xml selesai dan mendapat hasil skema valid 200', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $batch = schemaEndpointCompletedVatBatch($branch);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED);

    Sanctum::actingAs(schemaEndpointUser($branch, ['coretax_export']), ['*']);

    postJson("/api/coretax-exports/{$batch->ulid}/validate")
        ->assertOk()
        ->assertExactJson([
            'data' => [
                'valid' => true,
                'applicable' => true,
                'schema' => 'faktur_pk_v1_4.xml',
                'error_count' => 0,
                'errors' => [],
            ],
        ]);
});

test('artefak XML yang dimodifikasi gagal validasi 200 dengan pesan error tersamarkan', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $batch = schemaEndpointCompletedVatBatch($branch);
    $path = (string) $batch->storage_path;
    $disk = Storage::disk(ExportStorage::privateDiskName());
    $validXml = (string) $disk->get($path);
    $sensitive = '3174012345678901';

    $tampered = preg_replace('#<BuyerTin>[^<]*</BuyerTin>#', "<BuyerTin>{$sensitive}X</BuyerTin>", $validXml, 1);
    expect($tampered)->toBeString();
    $disk->put($path, (string) $tampered);

    Sanctum::actingAs(schemaEndpointUser($branch, ['coretax_export']), ['*']);

    $data = postJson("/api/coretax-exports/{$batch->ulid}/validate")
        ->assertOk()
        ->assertJsonPath('data.valid', false)
        ->assertJsonPath('data.applicable', true)
        ->assertJsonPath('data.schema', 'faktur_pk_v1_4.xml')
        ->json('data');

    expect($data['error_count'])->toBeGreaterThan(0)
        ->and($data['error_count'])->toBe(count($data['errors']));

    foreach ($data['errors'] as $error) {
        expect($error)->toHaveKeys(['line', 'code', 'message'])
            ->and($error['line'])->toBeInt()
            ->and($error['code'])->toBeInt()
            ->and($error['message'])->toBeString();
    }

    $messages = implode(' ', array_column($data['errors'], 'message'));

    expect($messages)->toContain('[REDACTED]')
        ->and($messages)->not->toContain($sensitive);
});

test('batch CSV ditolak 422 xml_validation_only', function (): void {
    $branch = Branch::factory()->create();
    $template = CoretaxExportTemplate::factory()->create([
        'export_type' => 'vat_output_csv',
        'xml_namespace' => null,
    ]);
    $batch = schemaEndpointBatch($branch, $template);

    Sanctum::actingAs(schemaEndpointUser($branch, ['coretax_export']), ['*']);

    postJson("/api/coretax-exports/{$batch->ulid}/validate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'coretax_export.xml_validation_only');
});

test('batch antre, gagal, atau artefak hilang ditolak 422 artifact_not_ready', function (): void {
    $branch = Branch::factory()->create();
    $template = schemaEndpointTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);

    Sanctum::actingAs(schemaEndpointUser($branch, ['coretax_export']), ['*']);

    foreach ([CoretaxExportBatch::STATUS_QUEUED, CoretaxExportBatch::STATUS_FAILED] as $status) {
        $batch = schemaEndpointBatch($branch, $template, ['status' => $status]);

        postJson("/api/coretax-exports/{$batch->ulid}/validate")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'coretax_export.artifact_not_ready');
    }

    $missing = schemaEndpointBatch($branch, $template, [
        'status' => CoretaxExportBatch::STATUS_COMPLETED,
        'storage_path' => 'coretax-exports/2026/03/missing.xml',
        'completed_at' => now(),
    ]);

    postJson("/api/coretax-exports/{$missing->ulid}/validate")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'coretax_export.artifact_not_ready');
});

test('validasi lintas cabang dan lintas perusahaan fail-closed 404', function (): void {
    $companyA = Company::factory()->create(['is_default' => true]);
    $companyB = Company::factory()->create();
    $branchA = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $template = schemaEndpointTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);
    $batchA2 = schemaEndpointBatch($branchA2, $template);
    $batchB = schemaEndpointBatch($branchB, $template);

    // Cabang sama-perusahaan berbeda: 404 dari cakupan cabang.
    Sanctum::actingAs(schemaEndpointUser($branchA, ['coretax_export']), ['*']);
    postJson("/api/coretax-exports/{$batchA2->ulid}/validate")->assertNotFound();

    // view_all_branches tetapi perusahaan aktif A: batch perusahaan B tetap 404.
    Sanctum::actingAs(schemaEndpointUser($branchA, ['coretax_export', 'view_all_branches']), ['*']);
    postJson("/api/coretax-exports/{$batchB->ulid}/validate")->assertNotFound();
});

test('user tanpa izin payroll sensitif ditolak 403 saat memvalidasi batch bupot 21', function (): void {
    $branch = Branch::factory()->create();
    $template = schemaEndpointTemplate(CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML);
    $batch = schemaEndpointBatch($branch, $template);

    Sanctum::actingAs(schemaEndpointUser($branch, ['coretax_export']), ['*']);

    postJson("/api/coretax-exports/{$batch->ulid}/validate")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
});

test('job menolak XML tidak valid sebelum menandai batch completed dan menulis pesan tersamarkan', function (): void {
    $branch = Branch::factory()->create(['npwp_16' => '0999999999999999']);
    $template = schemaEndpointTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);
    $source = schemaEndpointSource($branch);
    $sensitive = '317401234567890X';
    $invoice = schemaEndpointInvoice($branch, $source, [
        'counterparty_npwp_16' => $sensitive,
    ]);
    schemaEndpointAttachRule($invoice, TaxRule::factory()->consultantApproved()->create());

    $batch = schemaEndpointBatch($branch, $template);
    schemaEndpointRunJob($batch);
    $batch->refresh();

    $expectedPrefix = __('coretax_export.xml_schema_invalid', ['summary' => '']);

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_FAILED)
        ->and($batch->storage_path)->toBeNull()
        ->and($batch->error_message)->toBeString()
        ->and($batch->error_message)->toContain($expectedPrefix)
        ->and($batch->error_message)->toContain('[REDACTED]')
        ->and($batch->error_message)->not->toContain($sensitive)
        ->and($invoice->refresh()->status)->toBe(TaxInvoice::STATUS_READY_TO_EXPORT)
        ->and($invoice->coretax_export_batch_id)->toBeNull();

    Storage::disk(ExportStorage::privateDiskName())
        ->assertMissing("coretax-exports/2026/03/{$batch->batch_number}.xml");
});
