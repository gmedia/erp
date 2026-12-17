<?php

use App\Exceptions\ApiErrorException;
use App\Jobs\ApOcr\ProcessSupplierBillOcrJob;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillOcrJob;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\ApOcr\ApOcrDocumentBombGuard;
use App\Support\ExportStorage;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('ap-ocr');

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00'));
    config([
        'ap_ocr.driver' => 'disabled',
        'ap_ocr.allow_cloud' => false,
        'ap_ocr.base_url' => null,
        'ap_ocr.api_key' => null,
        'ap_ocr.model' => null,
        'uploads.disk' => 'local',
        'filesystems.export_disk' => 'public',
    ]);
    Storage::fake(ExportStorage::privateDiskName());
    Http::preventStrayRequests();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{company: Company, branch: Branch, user: User}
 */
function apOcrApiWorld(bool $allBranches = false): array
{
    $company = Company::factory()->create(['is_default' => true, 'is_active' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $extra = ['supplier_bill.ocr', 'supplier_bill.create', 'supplier_bill.edit', 'supplier_bill.delete'];

    if ($allBranches) {
        $extra[] = 'view_all_branches';
    }

    $user = CreatesBranchScopedUser::make($branch->id, ['supplier_bill'], $extra);
    Sanctum::actingAs($user, ['*']);

    return ['company' => $company, 'branch' => $branch, 'user' => $user];
}

function apOcrApiPdf(string $text = "Vendor: PT Sumber Makmur Abadi\nTotal: Rp 1.665.000,00", bool $flate = false, int $pages = 1): string
{
    $contentStream = '';

    foreach (preg_split('/\R/', trim($text)) ?: [] as $line) {
        $escaped = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $line);
        $contentStream .= "({$escaped}) Tj\nT*\n";
    }

    $streamData = $flate ? gzcompress($contentStream) : $contentStream;
    $filter = $flate ? ' /Filter /FlateDecode' : '';
    $pageObjects = '';

    for ($page = 1; $page <= $pages; $page++) {
        $pageObjects .= "{$page} 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj\n";
    }

    $streamObject = $pages + 10;

    return "%PDF-1.7\n"
        . "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n"
        . "2 0 obj\n<< /Type /Pages /Kids [] /Count {$pages} >>\nendobj\n"
        . $pageObjects
        . "{$streamObject} 0 obj\n<< /Length " . strlen($streamData) . "{$filter} >>\nstream\n"
        . $streamData
        . "\nendstream\nendobj\n%%EOF\n";
}

function apOcrApiPng(int $width = 10, int $height = 10): string
{
    $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);

    return "\x89PNG\r\n\x1a\n"
        . pack('N', strlen($ihdr)) . 'IHDR' . $ihdr . pack('N', crc32('IHDR' . $ihdr))
        . "\x00\x00\x00\x00IEND\xaeB`\x82";
}

/**
 * @param  array<string, mixed>  $payload
 */
function apOcrApiCompletedJob(
    Company $company,
    Branch $branch,
    ?int $supplierId,
    array $payload = [],
    string $status = 'completed',
): SupplierBillOcrJob {
    return SupplierBillOcrJob::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'driver' => 'fake',
        'source_disk' => 'local',
        'source_path' => 'ap-ocr/documents/source.pdf',
        'source_original_name' => 'invoice.pdf',
        'source_mime_type' => 'application/pdf',
        'source_sha256' => str_repeat('a', 64),
        'status' => $status,
        'extracted_payload_json' => array_merge([
            'vendor_name' => 'PT Sumber Makmur Abadi',
            'npwp_hint' => '01.234.567.8-901.000',
            'supplier_invoice_number' => 'INV/2026/06/0001',
            'invoice_date' => '2026-06-10',
            'due_date' => '2026-07-10',
            'currency' => 'IDR',
            'subtotal' => '1500000.0000',
            'tax_amount' => '165000.0000',
            'total' => '1665000.0000',
            'line_items' => [[
                'description' => 'Kertas HVS A4 80gsm',
                'quantity' => '10.0000',
                'unit_price' => '150000.0000',
                'amount' => '1500000.0000',
                'sku_hint' => 'KRT-A4-80',
            ]],
        ], $payload),
        'matched_supplier_id' => $supplierId,
        'confidence_score' => '0.9000',
        'processed_at' => $status === 'completed' ? now() : null,
    ]);
}

function apOcrApiRunJob(int $jobId): void
{
    app()->call([new ProcessSupplierBillOcrJob($jobId), 'handle']);
}

function apOcrApiQueuedJob(
    Company $company,
    Branch $branch,
    string $driver,
    string $path,
    string $mime = 'application/pdf',
    string $disk = 'local',
): SupplierBillOcrJob {
    return SupplierBillOcrJob::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'driver' => $driver,
        'source_disk' => $disk,
        'source_path' => $path,
        'source_original_name' => 'invoice.pdf',
        'source_mime_type' => $mime,
        'source_sha256' => str_repeat('d', 64),
        'status' => 'queued',
    ]);
}

function apOcrApiUpload(User $user, string $bytes, string $name = 'invoice.pdf', string $mime = 'application/pdf'): ChunkedUpload
{
    return completedChunkedUpload($user, 'supplier_bill_ocr_document', $name, $mime, $bytes);
}

describe('config, permission, and chunked upload purpose', function () {
    it('registers the private chunk upload purpose and permission', function () {
        expect(config('uploads.purposes.supplier_bill_ocr_document'))->toBe([
            'folder' => 'ap-ocr/documents',
            'disk' => 'export_private',
            'extensions' => ['pdf', 'png', 'jpg', 'jpeg', 'webp'],
            'mimes' => ['application/pdf', 'image/png', 'image/jpeg', 'image/webp'],
            'max_kb' => 10240,
        ]);

        $permission = Permission::query()->where('name', 'supplier_bill.ocr')->first();

        expect($permission)->not->toBeNull()
            ->and($permission->parent?->name)->toBe('supplier_bill');
    });

    it('rejects a disabled driver before consuming the upload token', function () {
        $world = apOcrApiWorld();
        $upload = apOcrApiUpload($world['user'], apOcrApiPdf());

        postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ap_ocr.driver_disabled');

        expect($upload->refresh()->used_at)->toBeNull()
            ->and(SupplierBillOcrJob::query()->count())->toBe(0);
    });

    it('validates the upload token and branch scope on store', function () {
        $world = apOcrApiWorld();
        config(['ap_ocr.driver' => 'fake']);
        $otherPurpose = completedChunkedUpload($world['user'], 'test', 'invoice.pdf', 'application/pdf', apOcrApiPdf());

        postJson('/api/supplier-bill-ocr-jobs', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['upload_id']);

        postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $otherPurpose->id,
            'branch_id' => $world['branch']->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['upload_id']);
    });
});

describe('store, promotion, dispatch, and job execution', function () {
    it('promotes upload to export_private, stores sha256, dispatches afterCommit job, and completes with fake driver', function () {
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create([
            'branch_id' => $world['branch']->id,
            'name' => 'PT Sumber Makmur Abadi',
            'npwp_16' => '012345678901000',
        ]);
        config(['ap_ocr.driver' => 'fake']);
        Queue::fake();
        $bytes = apOcrApiPdf();
        $upload = apOcrApiUpload($world['user'], $bytes);

        $response = postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'queued')
            ->assertJsonPath('data.driver', 'fake')
            ->assertJsonPath('data.source_sha256', hash('sha256', $bytes))
            ->assertJsonPath('data.matched_supplier_id', null);

        $jobId = (int) $response->json('data.id');
        $job = SupplierBillOcrJob::query()->findOrFail($jobId);

        expect(strlen((string) $response->json('data.ulid')))->toBe(26)
            ->and($job->source_disk)->toBe(ExportStorage::privateDiskName())
            ->and($job->source_path)->toStartWith('ap-ocr/documents/')
            ->and(Storage::disk($job->source_disk)->exists($job->source_path))->toBeTrue()
            ->and($upload->refresh()->status)->toBe('used')
            ->and($upload->promoted_path)->toBe($job->source_path);

        Queue::assertPushed(ProcessSupplierBillOcrJob::class, fn (ProcessSupplierBillOcrJob $queued): bool => $queued->ocrJobId === $jobId
            && $queued->afterCommit === true);

        apOcrApiRunJob($jobId);
        $job->refresh();

        expect($job->status)->toBe('completed')
            ->and($job->matched_supplier_id)->toBe($supplier->id)
            ->and($job->extracted_payload_json['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and($job->confidence_score)->not->toBeNull()
            ->and($job->processed_at)->not->toBeNull()
            ->and($job->error_code)->toBeNull();
    });

    it('extracts deterministic pdf text and matches supplier by normalized tax id', function () {
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create([
            'branch_id' => $world['branch']->id,
            'name' => 'Nama Berbeda',
            'npwp_16' => '012345678901000',
        ]);
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);
        Queue::fake();
        $pdf = apOcrApiPdf(implode("\n", [
            'Vendor: PT Sumber Makmur Abadi',
            'NPWP: 01.234.567.8-901.000',
            'Invoice No: INV/2026/06/0042',
            'Tanggal: 2026-06-10',
            'Jatuh Tempo: 2026-07-10',
            'Mata Uang: IDR',
            'Kertas HVS A4 80gsm 10 150.000,00 1.500.000,00',
            'Subtotal: Rp 1.500.000,00',
            'PPN 11%: Rp 165.000,00',
            'Total: Rp 1.665.000,00',
        ]), flate: true);
        $upload = apOcrApiUpload($world['user'], $pdf);

        $jobId = (int) postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertCreated()->json('data.id');

        apOcrApiRunJob($jobId);
        $job = SupplierBillOcrJob::query()->findOrFail($jobId);

        expect($job->status)->toBe('completed')
            ->and($job->matched_supplier_id)->toBe($supplier->id)
            ->and($job->extracted_payload_json['supplier_invoice_number'])->toBe('INV/2026/06/0042')
            ->and($job->extracted_payload_json['total'])->toBe('1665000.0000')
            ->and($job->extracted_payload_json['line_items'])->toHaveCount(1);
    });

    it('returns job detail with ULID route binding, filters index, and scopes tenant/branch', function () {
        $world = apOcrApiWorld();
        $job = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $branchJob = apOcrApiCompletedJob($world['company'], $otherBranch, null);
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignJob = apOcrApiCompletedJob($foreignCompany, $foreignBranch, null);

        getJson('/api/supplier-bill-ocr-jobs/' . $job->ulid)
            ->assertOk()
            ->assertJsonPath('data.id', $job->id)
            ->assertJsonPath('data.ulid', $job->ulid);

        getJson('/api/supplier-bill-ocr-jobs?status=completed')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 1);

        getJson('/api/supplier-bill-ocr-jobs/' . $branchJob->ulid)->assertNotFound();
        getJson('/api/supplier-bill-ocr-jobs/' . $foreignJob->ulid)
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        config(['ulid.numeric_route_fallback' => false]);
        getJson('/api/supplier-bill-ocr-jobs/' . $job->id)->assertNotFound();
        getJson('/api/supplier-bill-ocr-jobs/' . Str::ulid())->assertNotFound();
    });
});

describe('pre-decode document bomb guards', function () {
    it('enforces raw size, mime, pdf structure, page count, text limit, and image dimensions', function () {
        $guard = app(ApOcrDocumentBombGuard::class);

        $assertRejected = function (string $bytes, string $mime, string $errorCode) use ($guard): void {
            try {
                $guard->assertSafeBytes($bytes, $mime);
                $this->fail("Expected bomb guard rejection [{$errorCode}].");
            } catch (ApiErrorException $exception) {
                expect($exception->getStatusCode())->toBe(422)
                    ->and($exception->errorCode)->toBe($errorCode);
            }
        };

        $assertRejected('', 'application/pdf', 'ap_ocr.invalid_payload');
        $assertRejected('plain text', 'text/plain', 'ap_ocr.invalid_payload');
        $assertRejected(str_repeat('A', ApOcrDocumentBombGuard::MAX_DOCUMENT_BYTES + 1), 'application/pdf', 'ap_ocr.document_too_large');
        $assertRejected(apOcrApiPdf('Total: 1000', pages: 11), 'application/pdf', 'ap_ocr.pdf_page_limit_exceeded');
        $assertRejected("%PDF-1.7\n%%EOF\n", 'application/pdf', 'ap_ocr.pdf_page_limit_exceeded');
        $assertRejected("%PDF-1.7\n/JS alert(1)\n/Type /Page\n%%EOF\n", 'application/pdf', 'ap_ocr.unsafe_pdf_content');

        $compressed = gzcompress(str_repeat('A', ApOcrDocumentBombGuard::MAX_PDF_TEXT_BYTES + 1));
        $oversizedText = "%PDF-1.7\n1 0 obj\n<< /Type /Page /Parent 2 0 R >>\nendobj\n2 0 obj\n<< /Length "
            . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n{$compressed}\nendstream\nendobj\n%%EOF\n";
        $assertRejected($oversizedText, 'application/pdf', 'ap_ocr.pdf_text_limit_exceeded');

        $assertRejected('not-an-image', 'image/png', 'ap_ocr.image_dimensions_exceeded');
        $assertRejected(apOcrApiPng(7000, 4000), 'image/png', 'ap_ocr.image_dimensions_exceeded');
        $assertRejected(apOcrApiPng(6001, 1), 'image/png', 'ap_ocr.image_dimensions_exceeded');

        $guard->assertSafeBytes(apOcrApiPdf(), 'application/pdf');
        $guard->assertSafeBytes(apOcrApiPng(10, 10), 'image/png');
    });

    it('covers pdf stream variants, raw deflate limits, and image header boundaries', function () {
        $guard = app(ApOcrDocumentBombGuard::class);

        $assertRejected = function (string $bytes, string $mime, string $errorCode) use ($guard): void {
            try {
                $guard->assertSafeBytes($bytes, $mime);
                $this->fail("Expected bomb guard rejection [{$errorCode}].");
            } catch (ApiErrorException $exception) {
                expect($exception->getStatusCode())->toBe(422)
                    ->and($exception->errorCode)->toBe($errorCode);
            }
        };

        $countOnly = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Count 11 >>\nendobj\n%%EOF\n";
        $assertRejected($countOnly, 'application/pdf', 'ap_ocr.pdf_page_limit_exceeded');

        $dct = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Filter /DCTDecode >>\nstream\nxxxx\nendstream\nendobj\n%%EOF\n";
        $guard->assertSafeBytes($dct, 'application/pdf');

        $raw = gzdeflate('(Total: 1000) Tj');
        $rawPdf = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Filter /FlateDecode /Length "
            . strlen($raw) . " >>\nstream\n{$raw}\nendstream\nendobj\n%%EOF\n";
        $guard->assertSafeBytes($rawPdf, 'application/pdf');

        $corrupt = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Filter /FlateDecode >>\nstream\nxxxx\nendstream\nendobj\n%%EOF\n";
        $assertRejected($corrupt, 'application/pdf', 'ap_ocr.unsafe_pdf_content');

        $oversizedRaw = gzdeflate(str_repeat('A', ApOcrDocumentBombGuard::MAX_PDF_TEXT_BYTES + 1));
        $oversizedRawPdf = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Filter /FlateDecode /Length "
            . strlen($oversizedRaw) . " >>\nstream\n{$oversizedRaw}\nendstream\nendobj\n%%EOF\n";
        $assertRejected($oversizedRawPdf, 'application/pdf', 'ap_ocr.pdf_text_limit_exceeded');

        $oversizedPlain = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n2 0 obj\n<< /Length 262145 >>\nstream\n"
            . str_repeat('A', ApOcrDocumentBombGuard::MAX_PDF_TEXT_BYTES + 1)
            . "\nendstream\nendobj\n%%EOF\n";
        $assertRejected($oversizedPlain, 'application/pdf', 'ap_ocr.pdf_text_limit_exceeded');

        $variants = "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\nmystream marker\n2 0 obj\n<< /Length 5 >>\nstream\r\nhello\r\nendstream\nendobj\n%%EOF\n";
        $guard->assertSafeBytes($variants, 'application/pdf');

        $noObj = "%PDF-1.7\n/Type /Page\nstream\nhello\nendstream\n%%EOF\n";
        $guard->assertSafeBytes($noObj, 'application/pdf');

        $missingEnd = "%PDF-1.7\n/Type /Page\nstream\nhello\n%%EOF\n";
        $assertRejected($missingEnd, 'application/pdf', 'ap_ocr.unsafe_pdf_content');

        $assertRejected(apOcrApiPng(5000, 5000), 'image/png', 'ap_ocr.image_dimensions_exceeded');
        $assertRejected(apOcrApiPng(1, 6001), 'image/png', 'ap_ocr.image_dimensions_exceeded');
        $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
        $assertRejected((string) $gif, 'image/png', 'ap_ocr.image_dimensions_exceeded');

        Storage::fake('local');
        $missingDisk = function (callable $callback) use ($guard): void {
            try {
                $callback($guard);
                $this->fail('Expected readSafeSource rejection.');
            } catch (ApiErrorException $exception) {
                expect($exception->getStatusCode())->toBe(422);
            }
        };
        $missingDisk(fn () => $guard->readSafeSource('local', 'missing.pdf', 'application/pdf'));
        Storage::disk('local')->put('empty.pdf', '');
        $missingDisk(fn () => $guard->readSafeSource('local', 'empty.pdf', 'application/pdf'));
        Storage::disk('local')->put('big.pdf', str_repeat('A', ApOcrDocumentBombGuard::MAX_DOCUMENT_BYTES + 1));
        $missingDisk(fn () => $guard->readSafeSource('local', 'big.pdf', 'application/pdf'));
    });

    it('marks the job failed with a safe error code and timestamp when bomb guard rejects', function () {
        $world = apOcrApiWorld();
        $path = 'ap-ocr/documents/unsafe-' . Str::ulid() . '.pdf';
        Storage::disk('local')->put($path, apOcrApiPdf('Total: 1000', pages: 11));
        $job = SupplierBillOcrJob::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'driver' => 'fake',
            'source_disk' => 'local',
            'source_path' => $path,
            'source_original_name' => 'unsafe.pdf',
            'source_mime_type' => 'application/pdf',
            'source_sha256' => str_repeat('b', 64),
            'status' => 'queued',
        ]);

        apOcrApiRunJob($job->id);
        $job->refresh();

        expect($job->status)->toBe('failed')
            ->and($job->error_code)->toBe('ap_ocr.pdf_page_limit_exceeded')
            ->and($job->error_message)->not->toBeEmpty()
            ->and($job->error_message)->not->toContain('Trace')
            ->and($job->processed_at)->not->toBeNull()
            ->and($job->extracted_payload_json)->toBeNull();
    });

    it('rejects an image bomb through the job pipeline and leaves a failed row', function () {
        $world = apOcrApiWorld();
        $path = 'ap-ocr/documents/image-' . Str::ulid() . '.png';
        Storage::disk('local')->put($path, apOcrApiPng(7000, 4000));
        $job = SupplierBillOcrJob::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'driver' => 'fake',
            'source_disk' => 'local',
            'source_path' => $path,
            'source_original_name' => 'image.png',
            'source_mime_type' => 'image/png',
            'source_sha256' => str_repeat('c', 64),
            'status' => 'queued',
        ]);

        apOcrApiRunJob($job->id);
        $job->refresh();

        expect($job->status)->toBe('failed')
            ->and($job->error_code)->toBe('ap_ocr.image_dimensions_exceeded');
    });
});

describe('untrusted OCR payload sanitization and tenant-scoped matching', function () {
    it('strips forbidden OCR keys, neutralizes formula injection, and never matches cross-company tax id', function () {
        $world = apOcrApiWorld();
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        Supplier::factory()->create([
            'branch_id' => $foreignBranch->id,
            'name' => 'PT Sumber Makmur Abadi',
            'npwp_16' => '012345678901000',
        ]);
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
            'ap_ocr.api_key' => 'secret-ocr-key',
        ]);
        Http::fake(function (HttpRequest $request): mixed {
            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => '=CMD|/C calc!A0',
                            'npwp_hint' => '01.234.567.8-901.000',
                            'supplier_invoice_number' => 'INV-OCR-001',
                            'invoice_date' => '2026-06-10',
                            'due_date' => '2026-07-10',
                            'currency' => 'IDR',
                            'subtotal' => '1500000',
                            'tax_amount' => '165000',
                            'total' => '1665000',
                            'account_id' => 99,
                            'supplier_id' => 7,
                            'status' => 'paid',
                            'match_status' => 'matched',
                            'tax_rule_id' => 5,
                            'bank_account_id' => 3,
                            'journal_entry_id' => 44,
                            'line_items' => [[
                                'description' => '+SUM(A1:A2)',
                                'quantity' => '10',
                                'unit_price' => '150000',
                                'amount' => '1500000',
                                'account_id' => 88,
                                'journal_entry_id' => 55,
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ],
                ]],
            ], 200);
        });
        Queue::fake();
        $upload = apOcrApiUpload($world['user'], apOcrApiPng(10, 10), 'invoice.png', 'image/png');

        $jobId = (int) postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertCreated()->json('data.id');

        apOcrApiRunJob($jobId);
        $job = SupplierBillOcrJob::query()->findOrFail($jobId);
        $payload = $job->extracted_payload_json;

        expect($job->status)->toBe('completed')
            ->and($job->matched_supplier_id)->toBeNull()
            ->and($payload)->not->toHaveKeys([
                'account_id',
                'supplier_id',
                'status',
                'match_status',
                'tax_rule_id',
                'bank_account_id',
                'journal_entry_id',
            ])
            ->and($payload['vendor_name'])->toBe("'=CMD|/C calc!A0")
            ->and($payload['line_items'][0]['description'])->toBe("'+SUM(A1:A2)")
            ->and($payload['line_items'][0])->not->toHaveKey('account_id')
            ->and($payload['line_items'][0])->not->toHaveKey('journal_entry_id');
    });

    it('leaves matched_supplier_id null when supplier names are ambiguous within the company', function () {
        $world = apOcrApiWorld();
        Supplier::factory()->create(['branch_id' => $world['branch']->id, 'name' => 'PT Sumber Makmur Abadi']);
        Supplier::factory()->create(['branch_id' => $world['branch']->id, 'name' => 'PT Sumber Makmur Abadi']);
        config(['ap_ocr.driver' => 'fake']);
        Queue::fake();
        $upload = apOcrApiUpload($world['user'], apOcrApiPdf());

        $jobId = (int) postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertCreated()->json('data.id');

        apOcrApiRunJob($jobId);
        $job = SupplierBillOcrJob::query()->findOrFail($jobId);

        expect($job->status)->toBe('completed')
            ->and($job->matched_supplier_id)->toBeNull();
    });

    it('matches a unique supplier name and verifies a purchase order hint in the same company/branch/supplier', function () {
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create([
            'branch_id' => $world['branch']->id,
            'name' => 'PT Sumber Makmur Abadi',
        ]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $world['branch']->id]);
        $purchaseOrder = PurchaseOrder::factory()->create([
            'company_id' => $world['company']->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'po_number' => 'PO-2026-0001',
            'status' => 'confirmed',
        ]);
        $job = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        $job->update([
            'status' => 'queued',
            'extracted_payload_json' => null,
            'matched_supplier_id' => null,
        ]);
        $path = 'ap-ocr/documents/po-' . Str::ulid() . '.pdf';
        Storage::disk('local')->put($path, apOcrApiPdf());
        $job->update([
            'driver' => 'openai_compatible_vision',
            'source_disk' => 'local',
            'source_path' => $path,
            'source_original_name' => 'invoice.pdf',
            'source_mime_type' => 'application/pdf',
        ]);
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);
        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => 'PT Sumber Makmur Abadi',
                            'po_number' => 'PO-2026-0001',
                            'currency' => 'IDR',
                            'subtotal' => '1000',
                            'total' => '1000',
                        ], JSON_THROW_ON_ERROR),
                    ],
                ]],
            ], 200),
        ]);

        apOcrApiRunJob($job->id);
        $job->refresh();

        expect($job->status)->toBe('completed')
            ->and($job->matched_supplier_id)->toBe($supplier->id)
            ->and($job->extracted_payload_json['matched_purchase_order_id'])->toBe($purchaseOrder->id)
            ->and($job->extracted_payload_json['po_number'])->toBe('PO-2026-0001');
    });
    it('handles middleware, idempotent no-op, missing jobs, generic failures, ambiguous tax ids, and supplier code hints', function () {
        expect((new ProcessSupplierBillOcrJob(1))->middleware())->toHaveCount(1);

        apOcrApiRunJob(999999);

        $world = apOcrApiWorld();
        $completed = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        apOcrApiRunJob($completed->id);
        expect($completed->refresh()->status)->toBe('completed');

        $broken = apOcrApiQueuedJob($world['company'], $world['branch'], 'fake', 'missing.pdf', disk: 'missing-disk');
        apOcrApiRunJob($broken->id);
        expect($broken->refresh()->status)->toBe('failed')
            ->and($broken->error_code)->toBe('ap_ocr.processing_failed');

        Supplier::factory()->count(2)->create([
            'branch_id' => $world['branch']->id,
            'npwp_16' => '012345678901000',
        ]);
        Storage::disk('local')->put('ap-ocr/documents/ambiguous-tax.pdf', apOcrApiPdf());
        $ambiguous = apOcrApiQueuedJob(
            $world['company'],
            $world['branch'],
            'fake',
            'ap-ocr/documents/ambiguous-tax.pdf',
        );
        apOcrApiRunJob($ambiguous->id);
        expect($ambiguous->refresh()->matched_supplier_id)->toBeNull();

        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);
        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'supplier_code' => 'SUP-001',
                            'currency' => 'IDR',
                            'subtotal' => '1000',
                            'total' => '1000',
                        ], JSON_THROW_ON_ERROR),
                    ],
                ]],
            ], 200),
        ]);
        Storage::disk('local')->put('ap-ocr/documents/supplier-code.pdf', apOcrApiPdf());
        $codeJob = apOcrApiQueuedJob(
            $world['company'],
            $world['branch'],
            'openai_compatible_vision',
            'ap-ocr/documents/supplier-code.pdf',
        );
        apOcrApiRunJob($codeJob->id);
        expect($codeJob->refresh()->status)->toBe('completed')
            ->and($codeJob->matched_supplier_id)->toBeNull()
            ->and($codeJob->extracted_payload_json['supplier_code'])->toBe('SUP-001');

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode(['currency' => 'IDR', 'total' => '1000'], JSON_THROW_ON_ERROR),
                    ],
                ]],
            ], 200),
        ]);
        Storage::disk('local')->put('ap-ocr/documents/no-vendor.pdf', apOcrApiPdf());
        $noVendor = apOcrApiQueuedJob(
            $world['company'],
            $world['branch'],
            'openai_compatible_vision',
            'ap-ocr/documents/no-vendor.pdf',
        );
        apOcrApiRunJob($noVendor->id);
        expect($noVendor->refresh()->status)->toBe('completed')
            ->and($noVendor->matched_supplier_id)->toBeNull();
    });
});

describe('create-draft-bill endpoint', function () {
    it('creates only a draft supplier bill with BCMath totals and prevents double apply', function () {
        $this->seed(CoaSeeder::class);
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create([
            'branch_id' => $world['branch']->id,
            'name' => 'PT Sumber Makmur Abadi',
            'npwp_16' => '012345678901000',
        ]);
        config(['ap_ocr.driver' => 'fake']);
        Queue::fake();
        $upload = apOcrApiUpload($world['user'], apOcrApiPdf());
        $jobId = (int) postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $upload->id,
            'branch_id' => $world['branch']->id,
        ])->assertCreated()->json('data.id');
        apOcrApiRunJob($jobId);
        $job = SupplierBillOcrJob::query()->findOrFail($jobId);

        $response = postJson('/api/supplier-bill-ocr-jobs/' . $job->ulid . '/create-draft-bill', [
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
            'currency' => 'IDR',
        ])->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.journal_entry_id', null)
            ->assertJsonPath('data.supplier.id', $supplier->id)
            ->assertJsonPath('data.subtotal', '1500000.00')
            ->assertJsonPath('data.tax_amount', '165000.00')
            ->assertJsonPath('data.grand_total', '1665000.00')
            ->assertJsonPath('data.items.0.description', 'Kertas HVS A4 80gsm');

        $billId = (int) $response->json('data.id');
        $bill = SupplierBill::query()->with('items')->findOrFail($billId);

        expect($bill->status)->toBe('draft')
            ->and($bill->journal_entry_id)->toBeNull()
            ->and($bill->confirmed_at)->toBeNull()
            ->and($bill->confirmed_by)->toBeNull()
            ->and($bill->amount_due)->toBe('0.00')
            ->and($bill->items)->toHaveCount(1)
            ->and($bill->items->first()->account_id)->not->toBeNull()
            ->and($job->refresh()->applied_supplier_bill_id)->toBe($billId);

        postJson('/api/supplier-bill-ocr-jobs/' . $job->ulid . '/create-draft-bill', [
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonPath('error_code', 'ap_ocr.already_applied');
    });

    it('rejects unfinished jobs, missing suppliers, invalid dates, and cross-tenant or cross-branch references', function () {
        $this->seed(CoaSeeder::class);
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create(['branch_id' => $world['branch']->id]);
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
        $foreignSupplier = Supplier::factory()->create(['branch_id' => $foreignBranch->id]);
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
        $otherBranchPo = PurchaseOrder::factory()->create([
            'company_id' => $world['company']->id,
            'supplier_id' => $supplier->id,
            'warehouse_id' => $otherWarehouse->id,
            'po_number' => 'PO-OTHER-BRANCH',
            'status' => 'confirmed',
        ]);
        $foreignWarehouse = Warehouse::factory()->create(['branch_id' => $foreignBranch->id]);
        $foreignPo = PurchaseOrder::factory()->create([
            'company_id' => $foreignCompany->id,
            'supplier_id' => $foreignSupplier->id,
            'warehouse_id' => $foreignWarehouse->id,
            'po_number' => 'PO-FOREIGN',
            'status' => 'confirmed',
        ]);

        $queuedJob = apOcrApiCompletedJob($world['company'], $world['branch'], $supplier->id, status: 'queued');
        postJson('/api/supplier-bill-ocr-jobs/' . $queuedJob->ulid . '/create-draft-bill')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ap_ocr.job_not_completed');

        $noSupplierJob = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonPath('error_code', 'ap_ocr.supplier_required');

        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'supplier_id' => $foreignSupplier->id,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $otherBranchPo->id,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertNotFound();

        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $foreignPo->id,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'supplier_id' => $supplier->id,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-06-10',
        ])->assertStatus(422)->assertJsonValidationErrors(['due_date']);

        postJson('/api/supplier-bill-ocr-jobs/' . $noSupplierJob->ulid . '/create-draft-bill', [
            'supplier_id' => $supplier->id,
            'currency' => 'ZZZ',
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonValidationErrors(['currency']);
    });

    it('creates a draft with fallback account, payload currency, derived tax, and fallback line item', function () {
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create(['branch_id' => $world['branch']->id]);
        $fiscalYear = FiscalYear::factory()->create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
        $account = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'type' => 'expense',
            'is_active' => true,
            'parent_id' => null,
        ]);
        $job = apOcrApiCompletedJob($world['company'], $world['branch'], $supplier->id, [
            'supplier_invoice_number' => null,
            'invoice_date' => null,
            'due_date' => null,
            'currency' => 'IDR',
            'subtotal' => 1000,
            'tax_amount' => null,
            'total' => '1110.0000',
            'line_items' => ['not-an-array'],
        ]);

        $response = postJson('/api/supplier-bill-ocr-jobs/' . $job->ulid . '/create-draft-bill', [])
            ->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.currency', 'IDR')
            ->assertJsonPath('data.subtotal', '1000.00')
            ->assertJsonPath('data.tax_amount', '110.00')
            ->assertJsonPath('data.grand_total', '1110.00')
            ->assertJsonPath('data.supplier_invoice_number', null);

        expect($response->json('data.items.0.account_id'))->toBe($account->id)
            ->and($response->json('data.items.0.description'))->toBe('PT Sumber Makmur Abadi');
    });

    it('validates missing supplier/purchase order references, supplier mismatch, and fiscal year coverage', function () {
        $this->seed(CoaSeeder::class);
        $world = apOcrApiWorld();
        $supplier = Supplier::factory()->create(['branch_id' => $world['branch']->id]);
        $otherSupplier = Supplier::factory()->create(['branch_id' => $world['branch']->id]);
        $warehouse = Warehouse::factory()->create(['branch_id' => $world['branch']->id]);
        $otherSupplierPo = PurchaseOrder::factory()->create([
            'company_id' => $world['company']->id,
            'supplier_id' => $otherSupplier->id,
            'warehouse_id' => $warehouse->id,
            'po_number' => 'PO-OTHER-SUPPLIER',
            'status' => 'confirmed',
        ]);
        $job = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        $url = '/api/supplier-bill-ocr-jobs/' . $job->ulid . '/create-draft-bill';

        postJson($url, [
            'supplier_id' => 999999,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonValidationErrors(['supplier_id']);

        postJson($url, [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => 999999,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonValidationErrors(['purchase_order_id']);

        postJson($url, [
            'supplier_id' => $supplier->id,
            'purchase_order_id' => $otherSupplierPo->id,
            'bill_date' => '2026-06-15',
            'due_date' => '2026-07-15',
        ])->assertStatus(422)->assertJsonValidationErrors(['purchase_order_id']);

        postJson($url, [
            'supplier_id' => $supplier->id,
            'bill_date' => '2035-01-01',
            'due_date' => '2035-02-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['bill_date']);
    });

    it('requires a branch for an unscoped admin and rejects empty promoted source bytes', function () {
        $world = apOcrApiWorld();
        $admin = CreatesBranchScopedUser::make(
            $world['branch']->id,
            ['supplier_bill'],
            ['supplier_bill.ocr', 'supplier_bill.create', 'view_all_branches'],
        );
        Sanctum::actingAs($admin, ['*']);
        config(['ap_ocr.driver' => 'fake']);
        $upload = apOcrApiUpload($admin, apOcrApiPdf());

        postJson('/api/supplier-bill-ocr-jobs', ['upload_id' => $upload->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['branch_id']);

        $emptyUpload = apOcrApiUpload($admin, '', 'empty.pdf', 'application/pdf');
        postJson('/api/supplier-bill-ocr-jobs', [
            'upload_id' => $emptyUpload->id,
            'branch_id' => $world['branch']->id,
        ])->assertStatus(422)->assertJsonPath('error_code', 'ap_ocr.invalid_payload');
    });

    it('requires both supplier_bill.ocr and supplier_bill.create permissions for draft creation', function () {
        $world = apOcrApiWorld();
        $job = apOcrApiCompletedJob($world['company'], $world['branch'], null);
        $limited = CreatesBranchScopedUser::make($world['branch']->id, ['supplier_bill'], ['supplier_bill.ocr']);
        Sanctum::actingAs($limited, ['*']);

        postJson('/api/supplier-bill-ocr-jobs/' . $job->ulid . '/create-draft-bill')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
    });
});
