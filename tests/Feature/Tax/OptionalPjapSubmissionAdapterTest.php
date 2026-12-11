<?php

use App\Jobs\GenerateCoretaxExportBatchJob;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\CoretaxExportTemplate;
use App\Models\PjapConfig;
use App\Models\PjapSubmission;
use App\Models\TaxDocumentLine;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\Tax\CoretaxBatchDatasetResolver;
use App\Services\Tax\CoretaxCsvExporter;
use App\Services\Tax\CoretaxXmlExporter;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;
use Tests\Traits\WebhookTestSupport;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('coretax-export');

/**
 * @return array{company: Company, branch: Branch, user: User}
 */
function pjapWorld(): array
{
    $company = Company::factory()->create(['is_default' => false]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $user = CreatesBranchScopedUser::make($branch->id, ['coretax_export', 'coretax_export.create']);

    return ['company' => $company, 'branch' => $branch, 'user' => $user];
}

/**
 * @param  array{company: Company, branch: Branch, user: User}  $world
 * @param  array<string, mixed>  $overrides
 */
function pjapConfigRecord(array $world, array $overrides = []): PjapConfig
{
    return PjapConfig::query()->create(array_merge([
        'company_id' => $world['company']->id,
        'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://pjap.example.test/v1/submissions',
        'api_key_encrypted' => 'pjap-api-key-uji-123',
        'webhook_secret_encrypted' => 'pjap-webhook-secret-uji-456',
        'is_active' => true,
        'updated_by_user_id' => $world['user']->id,
    ], $overrides));
}

function pjapXmlDocument(): string
{
    return '<?xml version="1.0" encoding="UTF-8"?><DaftarFakturPajakKeluaran><Faktur><NomorFaktur>010-26.00000001</NomorFaktur></Faktur></DaftarFakturPajakKeluaran>';
}

/**
 * Rincian pajak dengan aturan yang sudah disetujui U6 (syarat ekspor produksi yang sudah ada).
 */
function pjapAttachApprovedRule(TaxInvoice $invoice): void
{
    $rule = TaxRule::factory()->create(['consultant_approved_at' => now()]);

    TaxDocumentLine::query()->create([
        'branch_id' => $invoice->branch_id,
        'taxable_type' => $invoice->source_type,
        'taxable_id' => $invoice->source_id,
        'tax_rule_id' => $rule->id,
        'account_id' => $rule->account_id,
        'tax_type' => 'ppn_output',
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
 * Batch produksi selesai + templat U6 + faktur konstituen yang sudah diekspor.
 *
 * @param  array{company: Company, branch: Branch, user: User}  $world
 * @param  array<string, mixed>  $batchOverrides
 * @param  array<string, mixed>  $templateOverrides
 * @param  array<string, mixed>  $invoiceOverrides
 * @return array{batch: CoretaxExportBatch, template: CoretaxExportTemplate, invoice: TaxInvoice}
 */
function pjapCompletedBatch(
    array $world,
    array $batchOverrides = [],
    array $templateOverrides = [],
    array $invoiceOverrides = [],
    bool $storeFile = true,
): array {
    $template = CoretaxExportTemplate::factory()->consultantApproved()->create(array_merge([
        'company_id' => $world['company']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'is_active' => true,
    ], $templateOverrides));

    $batch = CoretaxExportBatch::factory()->completed()->create(array_merge([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'export_type' => $template->export_type,
        'coretax_export_template_id' => $template->id,
        'schema_version' => $template->schema_version,
        'is_simulation' => false,
        'record_count' => 1,
        'consultant_signoff_ref' => $template->consultant_license_ref,
        'storage_disk' => ExportStorage::privateDiskName(),
        'storage_path' => 'coretax-exports/2026/03/' . $template->export_type . '.xml',
        'checksum_sha256' => hash('sha256', pjapXmlDocument()),
    ], $batchOverrides));

    $invoice = TaxInvoice::factory()->create(array_merge([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'status' => TaxInvoice::STATUS_EXPORTED,
        'coretax_export_batch_id' => $batch->id,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ], $invoiceOverrides));

    if ($storeFile && $batch->storage_path !== null) {
        Storage::disk((string) $batch->storage_disk)->put($batch->storage_path, pjapXmlDocument());
    }

    // Dokumen konstituen nyata selalu ber-TaxRule yang disetujui U6 sebelum batch selesai.
    pjapAttachApprovedRule($invoice);

    return ['batch' => $batch, 'template' => $template, 'invoice' => $invoice];
}

function pjapFakeAccepted(): void
{
    Http::fake([
        'pjap.example.test/*' => Http::response([
            'status' => 'accepted',
            'reference' => 'PJAP-REF-0001',
            'code' => '00',
            'message' => 'Diterima',
        ], 200),
    ]);
}

beforeEach(function (): void {
    Storage::fake(ExportStorage::privateDiskName());
    // Host `pjap.example.test` tidak punya DNS nyata; guard SSRF tetap diuji dengan IP privat literal.
    WebhookTestSupport::fakeDns(['pjap.example.test' => ['93.184.216.34']]);
    Http::preventStrayRequests();
});

// ---------------------------------------------------------------------------
// Jalur utama on-premise tetap utuh tanpa adapter PJAP
// ---------------------------------------------------------------------------

test('ekspor XML mandiri tetap berjalan penuh tanpa konfigurasi PJAP', function (): void {
    $world = pjapWorld();
    $template = CoretaxExportTemplate::factory()->consultantApproved()->create([
        'company_id' => $world['company']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'is_active' => true,
    ]);

    $invoice = TaxInvoice::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'direction' => TaxInvoice::DIRECTION_OUTPUT,
        'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);
    pjapAttachApprovedRule($invoice);

    Sanctum::actingAs($world['user'], ['*']);

    $response = postJson('/api/coretax-exports', [
        'branch_id' => $world['branch']->id,
        'export_type' => CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        'coretax_export_template_id' => $template->ulid,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'is_simulation' => false,
    ])->assertStatus(202);

    $batch = CoretaxExportBatch::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    if ($batch->status !== CoretaxExportBatch::STATUS_COMPLETED) {
        (new GenerateCoretaxExportBatchJob($batch->id))->handle(
            app(CoretaxBatchDatasetResolver::class),
            app(CoretaxXmlExporter::class),
            app(CoretaxCsvExporter::class),
        );
    }

    $batch->refresh();

    expect($batch->status)->toBe(CoretaxExportBatch::STATUS_COMPLETED)
        ->and($batch->consultant_signoff_ref)->toBe($template->consultant_license_ref);

    getJson("/api/coretax-exports/{$batch->ulid}/download")
        ->assertOk()
        ->assertHeader('X-Checksum-SHA256', (string) $batch->checksum_sha256);

    $this->assertDatabaseCount('pjap_configs', 0);
    $this->assertDatabaseCount('pjap_submissions', 0);
});

// ---------------------------------------------------------------------------
// Nonaktif default: 422 tax.pjap_disabled
// ---------------------------------------------------------------------------

test('submit-pjap menolak 422 tax.pjap_disabled bila konfigurasi tidak ada', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.pjap_disabled');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

test('submit-pjap menolak 422 tax.pjap_disabled bila konfigurasi nonaktif', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world, ['is_active' => false]);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.pjap_disabled');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

// ---------------------------------------------------------------------------
// Gerbang U6 wajib: tidak ada pengiriman tanpa persetujuan konsultan
// ---------------------------------------------------------------------------

test('submit-pjap menolak 422 tax.u6_review_required bila templat belum disetujui U6', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world, templateOverrides: [
        'consultant_approved_at' => null,
        'consultant_approved_by_name' => null,
        'consultant_license_ref' => null,
    ], batchOverrides: [
        'consultant_signoff_ref' => null,
    ]);
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

test('submit-pjap menolak 422 tax.u6_review_required bila batch belum selesai diproses', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world, batchOverrides: [
        'status' => CoretaxExportBatch::STATUS_QUEUED,
        'completed_at' => null,
    ]);
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
});

test('submit-pjap menolak 422 tax.u6_review_required untuk batch simulasi', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world, batchOverrides: [
        'is_simulation' => true,
        'consultant_signoff_ref' => null,
    ]);
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
});

test('submit-pjap menolak 422 tax.u6_review_required bila jejak signoff konsultan kosong', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world, batchOverrides: ['consultant_signoff_ref' => null]);
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
});

test('submit-pjap menolak 422 tax.u6_review_required bila dokumen konstituen belum diekspor', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world, invoiceOverrides: [
        'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
    ]);
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
});

// ---------------------------------------------------------------------------
// Pengiriman sukses, idempoten, dan tanpa kebocoran kredensial
// ---------------------------------------------------------------------------

test('batch yang lolos U6 dikirim ke PJAP, tercatat, dan kredensial tidak bocor', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world);
    pjapFakeAccepted();

    Sanctum::actingAs($world['user'], ['*']);

    $response = postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertOk()
        ->assertJsonPath('data.status', PjapSubmission::STATUS_ACCEPTED)
        ->assertJsonPath('data.external_reference', 'PJAP-REF-0001')
        ->assertJsonPath('data.idempotency_key', 'coretax-batch:' . $ctx['batch']->ulid)
        ->assertJsonPath('data.submitted_by_user_id', $world['user']->id)
        ->assertJsonMissingPath('data.api_key_encrypted')
        ->assertJsonMissingPath('data.webhook_secret_encrypted');

    expect($response->getContent())->not->toContain('pjap-api-key-uji-123')
        ->and($response->getContent())->not->toContain('pjap-webhook-secret-uji-456');

    Http::assertSent(function (Request $request) use ($ctx): bool {
        return $request->url() === 'https://pjap.example.test/v1/submissions'
            && $request->hasHeader('Idempotency-Key', 'coretax-batch:' . $ctx['batch']->ulid)
            && $request->hasHeader('Authorization', 'Bearer pjap-api-key-uji-123')
            && $request['batch']['number'] === $ctx['batch']->batch_number
            && $request['batch']['consultant_signoff_ref'] === $ctx['batch']->consultant_signoff_ref
            && $request['document']['format'] === 'xml'
            && $request['document']['sha256'] === hash('sha256', pjapXmlDocument());
    });

    $this->assertDatabaseHas('pjap_submissions', [
        'company_id' => $world['company']->id,
        'coretax_export_batch_id' => $ctx['batch']->id,
        'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
        'status' => PjapSubmission::STATUS_ACCEPTED,
        'external_reference' => 'PJAP-REF-0001',
        'submitted_by_user_id' => $world['user']->id,
    ]);

    $submission = PjapSubmission::query()->firstOrFail();
    expect($submission->ulid)->toHaveLength(26)
        ->and($submission->submitted_at)->not->toBeNull();
});

test('pengiriman ulang batch yang sudah accepted bersifat idempoten tanpa HTTP kedua', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world);
    pjapFakeAccepted();

    Sanctum::actingAs($world['user'], ['*']);

    $first = postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")->assertOk();
    $second = postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertOk()
        ->assertJsonPath('data.id', $first->json('data.id'));

    expect($second->json('data.status'))->toBe(PjapSubmission::STATUS_ACCEPTED);
    Http::assertSentCount(1);
    $this->assertDatabaseCount('pjap_submissions', 1);
});

test('respons ditolak penyedia tercatat rejected tanpa melempar 500', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world);

    Http::fake([
        'pjap.example.test/*' => Http::response([
            'status' => 'rejected',
            'reference' => 'PJAP-REF-REJECT',
            'code' => 'E01',
            'message' => 'Dokumen tidak valid',
        ], 200),
    ]);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertOk()
        ->assertJsonPath('data.status', PjapSubmission::STATUS_REJECTED)
        ->assertJsonPath('data.response_code', 'E01')
        ->assertJsonPath('data.response_summary', 'Dokumen tidak valid');
});

// ---------------------------------------------------------------------------
// Konfigurasi: default nonaktif, secret terenkripsi, tidak pernah diserialisasi
// ---------------------------------------------------------------------------

test('GET pjap-config mengembalikan default nonaktif saat belum dikonfigurasi', function (): void {
    $world = pjapWorld();
    Sanctum::actingAs($world['user'], ['*']);

    getJson('/api/tax/pjap-config')
        ->assertOk()
        ->assertJsonPath('data.driver', PjapConfig::DRIVER_GENERIC_HTTPS)
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.has_api_key', false)
        ->assertJsonPath('data.has_webhook_secret', false)
        ->assertJsonPath('data.id', null);
});

test('PUT pjap-config menyimpan secret terenkripsi dan respons tidak membocorkannya', function (): void {
    $world = pjapWorld();
    Sanctum::actingAs($world['user'], ['*']);

    $response = putJson('/api/tax/pjap-config', [
        'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://pjap.example.test/v1/submissions',
        'api_key' => 'pjap-api-key-uji-123',
        'webhook_secret' => 'pjap-webhook-secret-uji-456',
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.has_api_key', true)
        ->assertJsonPath('data.has_webhook_secret', true)
        ->assertJsonMissingPath('data.api_key_encrypted')
        ->assertJsonMissingPath('data.webhook_secret_encrypted');

    expect($response->getContent())->not->toContain('pjap-api-key-uji-123')
        ->and($response->getContent())->not->toContain('pjap-webhook-secret-uji-456');

    $config = PjapConfig::query()->where('company_id', $world['company']->id)->firstOrFail();
    $rawApiKey = DB::table('pjap_configs')->where('id', $config->id)->value('api_key_encrypted');
    $rawWebhookSecret = DB::table('pjap_configs')->where('id', $config->id)->value('webhook_secret_encrypted');

    expect($config->ulid)->toHaveLength(26)
        ->and($config->api_key_encrypted)->toBe('pjap-api-key-uji-123')
        ->and($rawApiKey)->not->toBe('pjap-api-key-uji-123')
        ->and($rawWebhookSecret)->not->toBe('pjap-webhook-secret-uji-456');

    getJson('/api/tax/pjap-config')
        ->assertOk()
        ->assertJsonMissingPath('data.api_key_encrypted')
        ->assertJsonMissingPath('data.webhook_secret_encrypted');
});

test('PUT pjap-config menolak aktivasi tanpa endpoint', function (): void {
    $world = pjapWorld();
    Sanctum::actingAs($world['user'], ['*']);

    putJson('/api/tax/pjap-config', [
        'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
        'is_active' => true,
    ])->assertStatus(422)->assertJsonValidationErrors('endpoint_url');
});

test('PUT pjap-config parsial mempertahankan endpoint dan boleh aktivasi dengan endpoint tersimpan', function (): void {
    $world = pjapWorld();
    $config = pjapConfigRecord($world, ['is_active' => false]);
    Sanctum::actingAs($world['user'], ['*']);

    putJson('/api/tax/pjap-config', ['api_key' => 'pjap-api-key-baru-123'])
        ->assertOk()
        ->assertJsonPath('data.endpoint_url', 'https://pjap.example.test/v1/submissions')
        ->assertJsonPath('data.is_active', false);

    putJson('/api/tax/pjap-config', ['is_active' => true])
        ->assertOk()
        ->assertJsonPath('data.endpoint_url', 'https://pjap.example.test/v1/submissions')
        ->assertJsonPath('data.is_active', true);

    expect($config->refresh()->endpoint_url)->toBe('https://pjap.example.test/v1/submissions');
});

test('PUT pjap-config menolak endpoint http dan IP privat/metadata dengan 422', function (): void {
    $world = pjapWorld();
    Sanctum::actingAs($world['user'], ['*']);

    putJson('/api/tax/pjap-config', [
        'endpoint_url' => 'http://169.254.169.254/latest/meta-data',
        'is_active' => true,
    ])->assertStatus(422)->assertJsonPath('error_code', 'webhook.url_scheme_not_allowed');

    putJson('/api/tax/pjap-config', [
        'endpoint_url' => 'https://10.0.0.5/v1/submissions',
        'is_active' => true,
    ])->assertStatus(422)->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    $this->assertDatabaseCount('pjap_configs', 0);
});

test('submit-pjap menolak endpoint privat tersimpan dengan 422 tanpa membuat submission', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world, ['endpoint_url' => 'https://10.0.0.5/v1/submissions']);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

test('submit-pjap menolak 403 batch Bukti Potong PPh 21 tanpa izin payroll sensitif', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch(
        $world,
        templateOverrides: ['export_type' => CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML],
        batchOverrides: ['export_type' => CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML],
    );
    pjapConfigRecord($world);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

test('submit-pjap menolak 422 tax.u6_review_required bila TaxRule konstituen dicabut', function (): void {
    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world);

    TaxRule::query()->update(['consultant_approved_at' => null]);

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.u6_review_required');

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

// ---------------------------------------------------------------------------
// Anti-IDOR lintas perusahaan & kunci URL ULID
// ---------------------------------------------------------------------------

test('batch perusahaan lain ditolak 404 untuk submit dan daftar submission', function (): void {
    $worldA = pjapWorld();
    $worldB = pjapWorld();
    $ctxB = pjapCompletedBatch($worldB);
    pjapConfigRecord($worldB);

    Sanctum::actingAs($worldA['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctxB['batch']->ulid}/submit-pjap")->assertNotFound();
    getJson("/api/coretax-exports/batches/{$ctxB['batch']->ulid}/pjap-submissions")->assertNotFound();

    Http::assertNothingSent();
    $this->assertDatabaseCount('pjap_submissions', 0);
});

test('kunci URL submit-pjap adalah ULID: id numerik dan ULID acak 404', function (): void {
    config(['ulid.numeric_route_fallback' => false]);

    $world = pjapWorld();
    $ctx = pjapCompletedBatch($world);
    pjapConfigRecord($world);
    pjapFakeAccepted();

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$ctx['batch']->id}/submit-pjap")->assertNotFound();
    postJson('/api/coretax-exports/batches/' . Str::ulid() . '/submit-pjap')->assertNotFound();

    postJson("/api/coretax-exports/batches/{$ctx['batch']->ulid}/submit-pjap")->assertOk();
});

test('daftar submission hanya memuat riwayat batch tersebut', function (): void {
    $world = pjapWorld();
    $first = pjapCompletedBatch($world);
    $second = pjapCompletedBatch($world, batchOverrides: ['batch_number' => 'CTX-202603-SECOND01']);
    pjapConfigRecord($world);
    pjapFakeAccepted();

    Sanctum::actingAs($world['user'], ['*']);

    postJson("/api/coretax-exports/batches/{$first['batch']->ulid}/submit-pjap")->assertOk();

    getJson("/api/coretax-exports/batches/{$second['batch']->ulid}/pjap-submissions")
        ->assertOk()
        ->assertJsonCount(0, 'data');

    getJson("/api/coretax-exports/batches/{$first['batch']->ulid}/pjap-submissions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.coretax_export_batch_id', $first['batch']->id);
});
