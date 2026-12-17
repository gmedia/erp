<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillOcrJob;
use App\Models\User;
use App\Services\ApOcr\ApOcrDriverInterface;
use App\Services\ApOcr\ApOcrManager;
use App\Services\ApOcr\OcrExtractionSanitizer;
use App\Services\ApOcr\OnPremiseEndpointUrlGuard;
use App\Services\Emeterai\PdfStampSanitizer;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('ap-ocr');

beforeEach(function (): void {
    config([
        'ap_ocr.driver' => 'disabled',
        'ap_ocr.allow_cloud' => false,
        'ap_ocr.base_url' => null,
        'ap_ocr.api_key' => null,
        'ap_ocr.model' => null,
        'ap_ocr.timeout_connect' => 5,
        'ap_ocr.timeout_total' => 60,
    ]);
    Http::preventStrayRequests();
});

/**
 * @param  array<string, list<string>>  $dns
 */
function apOcrGuard(array $dns = []): OnPremiseEndpointUrlGuard
{
    return new OnPremiseEndpointUrlGuard(static fn (string $host): array => $dns[$host] ?? []);
}

function apOcrExpectGuardError(array $dns = []): void
{
    try {
        apOcrGuard($dns)->validate();
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(422)
            ->and($exception->errorCode)->toBe('ap_ocr.endpoint_not_allowed');

        return;
    }

    throw new RuntimeException('Expected AP OCR guard rejection.');
}

function apOcrExpectError(callable $callback, int $status, string $errorCode): void
{
    try {
        $callback();
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe($status)
            ->and($exception->errorCode)->toBe($errorCode);

        return;
    }

    throw new RuntimeException("Expected ApiErrorException [{$errorCode}] was not thrown.");
}

function apOcrManager(): ApOcrManager
{
    return new ApOcrManager(
        apOcrGuard(),
        new OcrExtractionSanitizer,
        new PdfStampSanitizer,
    );
}

function apOcrInvoiceText(): string
{
    return implode("\n", [
        'Vendor: PT Sumber Makmur Abadi',
        'NPWP: 01.234.567.8-901.000',
        'Invoice No: INV/2026/04/0001',
        'Tanggal: 10/04/2026',
        'Jatuh Tempo: 10/05/2026',
        'Mata Uang: IDR',
        'Kertas HVS A4 80gsm 10 150.000,00 1.500.000,00',
        'Tinta Printer 2 x 250.000,00 = 500.000,00',
        'Subtotal: Rp 2.000.000,00',
        'PPN 11%: Rp 220.000,00',
        'Total: Rp 2.220.000,00',
    ]);
}

function apOcrPdf(string $text, bool $flate = false, int $pages = 1): string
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

describe('schema, model, and permissions', function () {
    it('creates supplier_bill_ocr_jobs with ulid, company assignment, casts, and relations', function () {
        expect(Schema::hasTable('supplier_bill_ocr_jobs'))->toBeTrue();

        $company = Company::factory()->create(['is_default' => true, 'is_active' => true]);
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);
        $creator = User::factory()->create();
        $bill = SupplierBill::factory()->create([
            'branch_id' => $branch->id,
            'supplier_id' => $supplier->id,
        ]);

        $job = SupplierBillOcrJob::query()->create([
            'branch_id' => $branch->id,
            'driver' => 'fake',
            'source_disk' => 'local',
            'source_path' => 'ap-ocr/invoice.pdf',
            'source_original_name' => 'invoice.pdf',
            'source_mime_type' => 'application/pdf',
            'source_sha256' => str_repeat('a', 64),
            'status' => 'extracted',
            'extracted_payload_json' => ['vendor_name' => 'PT Sumber Makmur Abadi'],
            'matched_supplier_id' => $supplier->id,
            'applied_supplier_bill_id' => $bill->id,
            'confidence_score' => '0.9750',
            'created_by' => $creator->id,
            'processed_at' => '2026-04-10 09:00:00',
        ]);

        expect($job->company_id)->toBe($company->id)
            ->and(strlen($job->ulid))->toBe(26)
            ->and($job->getRouteKeyName())->toBe('ulid')
            ->and($job->uniqueIds())->toBe(['ulid'])
            ->and($job->extracted_payload_json)->toBe(['vendor_name' => 'PT Sumber Makmur Abadi'])
            ->and($job->confidence_score)->toBe('0.9750')
            ->and($job->processed_at?->toDateTimeString())->toBe('2026-04-10 09:00:00')
            ->and($job->company?->id)->toBe($company->id)
            ->and($job->branch->id)->toBe($branch->id)
            ->and($job->matchedSupplier?->id)->toBe($supplier->id)
            ->and($job->appliedSupplierBill?->id)->toBe($bill->id)
            ->and($job->creator?->id)->toBe($creator->id);
    });

    it('registers supplier_bill.ocr under supplier_bill from migration and seeder', function () {
        $permission = Permission::query()->where('name', 'supplier_bill.ocr')->first();

        expect($permission)->not->toBeNull()
            ->and($permission->display_name)->not->toBeEmpty()
            ->and($permission->parent?->name)->toBe('supplier_bill');

        $this->seed(PermissionSeeder::class);

        $seeded = Permission::query()->where('name', 'supplier_bill.ocr')->first();

        expect($seeded)->not->toBeNull()
            ->and($seeded->display_name)->not->toBeEmpty()
            ->and($seeded->parent?->name)->toBe('supplier_bill');
    });
});

describe('OnPremiseEndpointUrlGuard', function () {
    it('allows on-premise loopback and RFC1918 with pinned curl options and no redirects', function () {
        config([
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.allow_cloud' => false,
        ]);

        $target = apOcrGuard()->validate();

        expect($target['url'])->toBe('http://127.0.0.1:11434/v1')
            ->and($target['scheme'])->toBe('http')
            ->and($target['host'])->toBe('127.0.0.1')
            ->and($target['port'])->toBe(11434)
            ->and($target['resolved_ip'])->toBe('127.0.0.1')
            ->and($target['allow_redirects'])->toBeFalse()
            ->and($target['curl'][CURLOPT_RESOLVE])->toBe(['127.0.0.1:11434:127.0.0.1'])
            ->and($target['curl'][CURLOPT_MAXREDIRS])->toBe(0);

        config(['ap_ocr.base_url' => 'http://192.168.1.50:8000/v1']);
        $lan = apOcrGuard()->validate();

        expect($lan['curl'][CURLOPT_RESOLVE])->toBe(['192.168.1.50:8000:192.168.1.50']);
    });

    it('pins hostname resolution and IPv6 ULA in brackets', function () {
        config([
            'ap_ocr.base_url' => 'http://ocr.onprem.test:8080/v1',
            'ap_ocr.allow_cloud' => false,
        ]);

        $target = apOcrGuard(['ocr.onprem.test' => ['10.1.2.3']])->validate();

        expect($target['resolved_ip'])->toBe('10.1.2.3')
            ->and($target['curl'][CURLOPT_RESOLVE])->toBe(['ocr.onprem.test:8080:10.1.2.3']);

        config(['ap_ocr.base_url' => 'https://ocr.onprem.test:8443/v1']);
        $ula = apOcrGuard(['ocr.onprem.test' => ['fd12:3456::1']])->validate();

        expect($ula['curl'][CURLOPT_RESOLVE])->toBe(['ocr.onprem.test:8443:[fd12:3456::1]']);
    });

    it('rejects public, metadata, internal, or unresolved targets when cloud mode is disabled', function (string $url, array $dns) {
        config([
            'ap_ocr.base_url' => $url,
            'ap_ocr.allow_cloud' => false,
        ]);

        apOcrExpectGuardError($dns);
    })->with([
        'public literal' => ['http://8.8.8.8/v1', []],
        'public hostname' => ['http://ocr.example.test/v1', ['ocr.example.test' => ['93.184.216.34']]],
        'mixed answers' => ['http://ocr.example.test/v1', ['ocr.example.test' => ['10.0.0.5', '93.184.216.34']]],
        'unresolved' => ['http://ocr.example.test/v1', []],
        'metadata v4' => ['http://169.254.169.254/latest', []],
        'metadata alibaba' => ['http://100.100.100.200/latest', []],
        'unspecified' => ['http://0.0.0.0/v1', []],
        'multicast' => ['http://224.0.0.1/v1', []],
        'broadcast' => ['http://255.255.255.255/v1', []],
        'link local v6' => ['http://[fe80::1]/v1', []],
        'metadata hostname' => ['http://metadata.google.internal/v1', ['metadata.google.internal' => ['10.0.0.1']]],
        'metadata prefix hostname' => ['http://metadata/v1', ['metadata' => ['127.0.0.1']]],
        'internal suffix hostname' => ['http://api.internal/v1', ['api.internal' => ['10.0.0.1']]],
    ]);

    it('rejects malformed urls, credentials, query strings, and non-standard IP notation', function (string $url) {
        config([
            'ap_ocr.base_url' => $url,
            'ap_ocr.allow_cloud' => false,
        ]);

        apOcrExpectGuardError();
    })->with([
        'empty' => '',
        'invalid scheme' => 'ftp://127.0.0.1/v1',
        'credentials' => 'http://user:pass@127.0.0.1/v1',
        'query string' => 'http://127.0.0.1:11434/v1?target=evil',
        'fragment' => 'http://127.0.0.1:11434/v1#fragment',
        'non-standard decimal ip' => 'http://2130706433/v1',
        'non-standard hex ip' => 'http://0x7f.0.0.1/v1',
        'trailing dot' => 'http://ocr.onprem.test./v1',
        'invalid port' => 'http://127.0.0.1:70000/v1',
        'port zero' => 'http://127.0.0.1:0/v1',
        'invalid hostname' => 'http://exa_mple.test/v1',
        'invalid ipv6 literal' => 'http://[not-ipv6]/v1',
    ]);

    it('requires https and rejects internal targets in cloud mode', function () {
        config([
            'ap_ocr.allow_cloud' => true,
            'ap_ocr.base_url' => 'http://8.8.8.8/v1',
        ]);
        apOcrExpectGuardError();

        config(['ap_ocr.base_url' => 'https://8.8.8.8/v1']);
        $target = apOcrGuard()->validate();

        expect($target['scheme'])->toBe('https')
            ->and($target['curl'][CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTPS)
            ->and($target['curl'][CURLOPT_RESOLVE])->toBe(['8.8.8.8:443:8.8.8.8']);

        config(['ap_ocr.base_url' => 'https://ocr.example.test/v1']);
        $hostname = apOcrGuard(['ocr.example.test' => ['93.184.216.34']])->validate();

        expect($hostname['resolved_ip'])->toBe('93.184.216.34');
    });

    it('rejects loopback, RFC1918, ULA, link-local, metadata, and mixed targets in cloud mode', function (string $url, array $dns) {
        config([
            'ap_ocr.base_url' => $url,
            'ap_ocr.allow_cloud' => true,
        ]);

        apOcrExpectGuardError($dns);
    })->with([
        'loopback' => ['https://127.0.0.1/v1', []],
        'loopback v6' => ['https://[::1]/v1', []],
        'rfc1918 10' => ['https://10.0.0.1/v1', []],
        'rfc1918 172' => ['https://172.16.0.1/v1', []],
        'rfc1918 192' => ['https://192.168.1.50/v1', []],
        'ula' => ['https://[fd12:3456::1]/v1', []],
        'link local' => ['https://169.254.169.254/v1', []],
        'link local v6' => ['https://[fe80::1]/v1', []],
        'metadata alibaba' => ['https://100.100.100.200/v1', []],
        'hostname private' => ['https://ocr.example.test/v1', ['ocr.example.test' => ['10.0.0.5']]],
        'hostname mixed' => ['https://ocr.example.test/v1', ['ocr.example.test' => ['93.184.216.34', '10.0.0.5']]],
        'metadata hostname' => ['https://metadata.google.internal/v1', ['metadata.google.internal' => ['93.184.216.34']]],
    ]);

    it('resolves localhost via the default system resolver', function () {
        config([
            'ap_ocr.base_url' => 'http://localhost:11434/v1',
            'ap_ocr.allow_cloud' => false,
        ]);

        $target = (new OnPremiseEndpointUrlGuard)->validate();

        expect($target['host'])->toBe('localhost')
            ->and($target['curl'][CURLOPT_RESOLVE][0])->toStartWith('localhost:11434:');
    });

    it('fails closed when the resolver returns malformed values', function () {
        config([
            'ap_ocr.base_url' => 'http://ocr.onprem.test/v1',
            'ap_ocr.allow_cloud' => false,
        ]);

        $resolvers = [
            static fn (): mixed => 'not-an-array',
            static fn (): array => [123],
            static fn (): array => ['not-an-ip'],
        ];

        foreach ($resolvers as $resolver) {
            $guard = new OnPremiseEndpointUrlGuard($resolver);

            try {
                $guard->validate();
                $this->fail('Expected malformed resolver output to be rejected.');
            } catch (ApiErrorException $exception) {
                expect($exception->errorCode)->toBe('ap_ocr.endpoint_not_allowed');
            }
        }
    });

    it('classifies embedded IPv4 and public IPv6 addresses consistently', function (string $url, bool $allowCloud, bool $allowed) {
        config([
            'ap_ocr.base_url' => $url,
            'ap_ocr.allow_cloud' => $allowCloud,
        ]);

        if (! $allowed) {
            apOcrExpectGuardError();

            return;
        }

        expect(apOcrGuard()->validate()['resolved_ip'])->not->toBe('');
    })->with([
        'mapped loopback on-prem' => ['http://[::ffff:127.0.0.1]/v1', false, true],
        'mapped loopback cloud' => ['https://[::ffff:127.0.0.1]/v1', true, false],
        'mapped metadata on-prem' => ['http://[::ffff:169.254.169.254]/v1', false, false],
        'nat64 private on-prem' => ['http://[64:ff9b::7f00:1]/v1', false, true],
        '6to4 private on-prem' => ['http://[2002:7f00:1::]/v1', false, true],
        'ipv4 compatible loopback on-prem' => ['http://[::7f00:1]/v1', false, true],
        'public v6 cloud allowed' => ['https://[2606:2800:220:1:248:1893:25c8:1946]/v1', true, true],
        'public v6 on-prem rejected' => ['http://[2606:2800:220:1:248:1893:25c8:1946]/v1', false, false],
    ]);

    it('reads configuration on every call without leaking state across requests', function () {
        $guard = apOcrGuard(['ocr.onprem.test' => ['10.0.0.7']]);

        config([
            'ap_ocr.base_url' => 'http://ocr.onprem.test:8000/v1',
            'ap_ocr.allow_cloud' => false,
        ]);

        expect($guard->validate()['resolved_ip'])->toBe('10.0.0.7');

        config([
            'ap_ocr.base_url' => 'https://8.8.8.8/v1',
            'ap_ocr.allow_cloud' => true,
        ]);

        expect($guard->validate()['resolved_ip'])->toBe('8.8.8.8');
    });
});

describe('OcrExtractionSanitizer', function () {
    it('keeps allowlisted fields, strips forbidden keys, and normalizes decimals', function () {
        $sanitizer = new OcrExtractionSanitizer;

        $result = $sanitizer->sanitize([
            'vendor_name' => '  PT Sumber Makmur Abadi  ',
            'npwp_hint' => '01.234.567.8-901.000',
            'supplier_invoice_number' => 'INV/2026/04/0001',
            'invoice_date' => '2026-04-10',
            'due_date' => '2026-05-10',
            'currency' => 'IDR',
            'subtotal' => '1500000',
            'tax_amount' => '165000.5',
            'total' => 1665000,
            'account_id' => 99,
            'supplier_id' => 7,
            'status' => 'confirmed',
            'match_status' => 'matched',
            'tax_rule_id' => 5,
            'bank_account_id' => 3,
            'bank_account_number' => '1234567890',
            'journal_entry_id' => 44,
            'unexpected' => 'drop-me',
            'line_items' => [[
                'description' => 'Kertas HVS A4 80gsm',
                'quantity' => '10',
                'unit_price' => '150000.00',
                'amount' => '1500000',
                'sku_hint' => 'KRT-A4-80',
                'account_id' => 88,
                'bank_account_id' => 4,
                'journal_entry_id' => 55,
            ]],
        ]);

        expect(array_keys($result))->toBe([
            'vendor_name',
            'npwp_hint',
            'supplier_invoice_number',
            'invoice_date',
            'due_date',
            'currency',
            'subtotal',
            'tax_amount',
            'total',
            'line_items',
        ])
            ->and($result['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and($result['npwp_hint'])->toBe('01.234.567.8-901.000')
            ->and($result['supplier_invoice_number'])->toBe('INV/2026/04/0001')
            ->and($result['invoice_date'])->toBe('2026-04-10')
            ->and($result['due_date'])->toBe('2026-05-10')
            ->and($result['currency'])->toBe('IDR')
            ->and($result['subtotal'])->toBe('1500000.0000')
            ->and($result['tax_amount'])->toBe('165000.5000')
            ->and($result['total'])->toBe('1665000.0000')
            ->and($result['line_items'][0])->toBe([
                'description' => 'Kertas HVS A4 80gsm',
                'quantity' => '10.0000',
                'unit_price' => '150000.0000',
                'amount' => '1500000.0000',
                'sku_hint' => 'KRT-A4-80',
            ]);
    });

    it('neutralizes spreadsheet formula injection prefixes on every text field', function () {
        $sanitizer = new OcrExtractionSanitizer;

        $result = $sanitizer->sanitize([
            'vendor_name' => '=CMD()',
            'npwp_hint' => '+SUM(A1:A2)',
            'supplier_invoice_number' => '-2+3',
            'currency' => '@evil',
            'line_items' => [[
                'description' => "\t=1+1",
                'sku_hint' => "\r+2+2",
            ]],
        ]);

        expect($result['vendor_name'])->toBe("'=CMD()")
            ->and($result['npwp_hint'])->toBe("'+SUM(A1:A2)")
            ->and($result['supplier_invoice_number'])->toBe("'-2+3")
            ->and($result['currency'])->toBe("'@evil")
            ->and($result['line_items'][0]['description'])->toBe("'=1+1")
            ->and($result['line_items'][0]['sku_hint'])->toBe("'+2+2");
    });

    it('rejects malformed decimals, scientific notation, and non-string numeric values', function (mixed $value) {
        $sanitizer = new OcrExtractionSanitizer;

        apOcrExpectError(
            fn () => $sanitizer->sanitize(['subtotal' => $value]),
            422,
            'ap_ocr.invalid_payload',
        );
    })->with([
        'scientific lower' => '1e5',
        'scientific upper' => '1E5',
        'scientific negative' => '1e-3',
        'too many decimals' => '1.23456',
        'negative' => '-1.00',
        'thousands comma' => '1,000.00',
        'multiple dots' => '12.34.56',
        'letters' => 'abc',
        'too many digits' => '123456789012345',
        'float value' => 12.5,
        'boolean value' => true,
        'array value' => [['100']],
    ]);

    it('handles empty values and rejects non-scalar text and oversized line item lists', function () {
        $sanitizer = new OcrExtractionSanitizer;

        $result = $sanitizer->sanitize([
            'vendor_name' => '',
            'invoice_date' => '',
            'subtotal' => '',
            'line_items' => null,
        ]);

        expect($result['vendor_name'])->toBeNull()
            ->and($result['invoice_date'])->toBeNull()
            ->and($result['subtotal'])->toBeNull()
            ->and($result['line_items'])->toBe([]);

        apOcrExpectError(
            fn () => $sanitizer->sanitize(['vendor_name' => ['bad']]),
            422,
            'ap_ocr.invalid_payload',
        );

        apOcrExpectError(
            fn () => $sanitizer->sanitize(['line_items' => array_fill(0, 201, ['description' => 'Item'])]),
            422,
            'ap_ocr.invalid_payload',
        );
    });

    it('rejects malformed dates, invalid line items, and non-array payloads', function () {
        $sanitizer = new OcrExtractionSanitizer;

        foreach (['10/04/2026', '2026-02-30', '2026-4-1', 20260410] as $date) {
            apOcrExpectError(
                fn () => $sanitizer->sanitize(['invoice_date' => $date]),
                422,
                'ap_ocr.invalid_payload',
            );
        }

        apOcrExpectError(fn () => $sanitizer->sanitize('not-json'), 422, 'ap_ocr.invalid_payload');
        apOcrExpectError(fn () => $sanitizer->sanitize(['line_items' => 'bad']), 422, 'ap_ocr.invalid_payload');
        apOcrExpectError(
            fn () => $sanitizer->sanitize(['line_items' => ['description' => 'assoc']]),
            422,
            'ap_ocr.invalid_payload',
        );
        apOcrExpectError(fn () => $sanitizer->sanitize(['line_items' => ['bad-item']]), 422, 'ap_ocr.invalid_payload');
        apOcrExpectError(
            fn () => $sanitizer->sanitize(['line_items' => [['quantity' => '1e2']]]),
            422,
            'ap_ocr.invalid_payload',
        );
    });
});

describe('AP OCR drivers', function () {
    it('throws translated driver_disabled when extraction is requested', function () {
        config(['ap_ocr.driver' => 'disabled']);

        try {
            apOcrManager()->extract('bytes', 'image/png');
            $this->fail('Expected ApiErrorException for disabled driver.');
        } catch (ApiErrorException $exception) {
            expect($exception->getStatusCode())->toBe(422)
                ->and($exception->errorCode)->toBe('ap_ocr.driver_disabled')
                ->and($exception->getMessage())->toBe(__('ap_ocr.driver_disabled'));
        }

        config(['ap_ocr.driver' => '']);
        apOcrExpectError(fn () => apOcrManager()->extract('bytes', 'image/png'), 422, 'ap_ocr.driver_disabled');
    });

    it('rejects unsupported driver names', function () {
        config(['ap_ocr.driver' => 'mystery']);

        apOcrExpectError(fn () => apOcrManager()->extract('bytes', 'image/png'), 422, 'ap_ocr.driver_unsupported');
    });

    it('resolves a specific driver through the interface and rejects unknown names', function () {
        config(['ap_ocr.driver' => 'disabled']);

        $fake = apOcrManager()->driver('fake');

        expect($fake)->toBeInstanceOf(ApOcrDriverInterface::class)
            ->and($fake->name())->toBe('fake')
            ->and($fake->extract('bytes', 'image/png')['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and(apOcrManager()->driver()->name())->toBe('disabled');

        apOcrExpectError(fn () => apOcrManager()->driver('mystery'), 422, 'ap_ocr.driver_unsupported');
    });

    it('extracts deterministic invoice fields from uncompressed and flate pdf streams', function (bool $flate) {
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        $result = apOcrManager()->extract(apOcrPdf(apOcrInvoiceText(), $flate), 'application/pdf', 'invoice.pdf');

        expect($result['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and($result['npwp_hint'])->toBe('01.234.567.8-901.000')
            ->and($result['supplier_invoice_number'])->toBe('INV/2026/04/0001')
            ->and($result['invoice_date'])->toBe('2026-04-10')
            ->and($result['due_date'])->toBe('2026-05-10')
            ->and($result['currency'])->toBe('IDR')
            ->and($result['subtotal'])->toBe('2000000.0000')
            ->and($result['tax_amount'])->toBe('220000.0000')
            ->and($result['total'])->toBe('2220000.0000')
            ->and($result['line_items'])->toHaveCount(2)
            ->and($result['line_items'][0])->toBe([
                'description' => 'Kertas HVS A4 80gsm',
                'quantity' => '10.0000',
                'unit_price' => '150000.0000',
                'amount' => '1500000.0000',
                'sku_hint' => null,
            ])
            ->and($result['line_items'][1]['description'])->toBe('Tinta Printer')
            ->and($result['line_items'][1]['quantity'])->toBe('2.0000')
            ->and($result['line_items'][1]['unit_price'])->toBe('250000.0000')
            ->and($result['line_items'][1]['amount'])->toBe('500000.0000');
    })->with([
        'uncompressed' => false,
        'flate' => true,
    ]);

    it('extracts pdf edge cases: raw deflate, corrupt flate, non-flate filters, comments, and empty text', function () {
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        $stream = "(Total: Rp 1.000,00) Tj\nT*\n";
        $deflated = gzdeflate($stream);
        $rawDeflate = "%PDF-1.7\n1 0 obj\n<< /Length " . strlen($deflated) . " /Filter /FlateDecode >>\nstream\n"
            . $deflated . "\nendstream\nendobj\n%%EOF\n";
        $deflateResult = apOcrManager()->extract($rawDeflate, 'application/pdf');

        expect($deflateResult['total'])->toBe('1000.0000');

        $corrupt = "%PDF-1.7\n1 0 obj\n<< /Length 4 /Filter /FlateDecode >>\nstream\nxxxx\nendstream\nendobj\n%%EOF\n";
        apOcrExpectError(
            fn () => apOcrManager()->extract($corrupt, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );

        $imageFilter = "%PDF-1.7\n1 0 obj\n<< /Length 4 /Filter /DCTDecode >>\nstream\nxxxx\nendstream\nendobj\n%%EOF\n";
        expect(apOcrManager()->extract($imageFilter, 'application/pdf')['vendor_name'])->toBeNull();

        $commentStream = "% comment line\n<< /A 1 >> [(Invoice) -20 (No: INV/2026/04/0001)] TJ /F1 12 Tf <4869> Tj\n";
        $commentPdf = "%PDF-1.7\n1 0 obj\n<< /Length " . strlen($commentStream) . " >>\nstream\n"
            . $commentStream . "\nendstream\nendobj\n%%EOF\n";
        $commentResult = apOcrManager()->extract($commentPdf, 'application/pdf');

        expect($commentResult['supplier_invoice_number'])->toBe('INV/2026/04/0001');

        expect(apOcrManager()->extract(apOcrPdf(''), 'application/pdf')['vendor_name'])->toBeNull();
    });

    it('parses iso dates, invalid dates, and alternate amount formats from pdf text', function () {
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        $iso = apOcrPdf("Tanggal: 2026-04-10\nSubtotal: 1,500.00\nPPN: 1.500.000\nTotal: 1,500,000\n");
        $isoResult = apOcrManager()->extract($iso, 'application/pdf');

        expect($isoResult['invoice_date'])->toBe('2026-04-10')
            ->and($isoResult['subtotal'])->toBe('1500.0000')
            ->and($isoResult['tax_amount'])->toBe('1500000.0000')
            ->and($isoResult['total'])->toBe('1500000.0000');

        $invalid = apOcrPdf("Tanggal: 2026-02-30\nJatuh Tempo: invalid-date\n");
        $invalidResult = apOcrManager()->extract($invalid, 'application/pdf');

        expect($invalidResult['invoice_date'])->toBeNull()
            ->and($invalidResult['due_date'])->toBeNull();
    });

    it('rejects pdf with active content tokens', function (string $token) {
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        $pdf = "%PDF-1.7\n{$token} alert(1)\n%%EOF\n";

        apOcrExpectError(
            fn () => apOcrManager()->extract($pdf, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );
    })->with(['/JavaScript', '/JS', '/OpenAction', '/Encrypt']);

    it('rejects pdf above the page limit and above the decompressed text limit', function () {
        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        apOcrExpectError(
            fn () => apOcrManager()->extract(apOcrPdf('Total: 1000', false, 11), 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );

        $compressed = gzcompress(str_repeat('A', 262145));
        $oversized = "%PDF-1.7\n1 0 obj\n<< /Length " . strlen($compressed) . " /Filter /FlateDecode >>\nstream\n"
            . $compressed . "\nendstream\nendobj\n%%EOF\n";

        apOcrExpectError(
            fn () => apOcrManager()->extract($oversized, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );

        $countOnly = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Count 11 >>\nendobj\n%%EOF\n";

        apOcrExpectError(
            fn () => apOcrManager()->extract($countOnly, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );
    });

    it('calls openai-compatible vision with pinned options and sanitizes the response', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.allow_cloud' => false,
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.api_key' => 'secret-ocr-key-123',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        $captured = [];

        Http::fake(function (HttpRequest $request, array $options) use (&$captured): mixed {
            $captured = [
                'options' => $options,
                'url' => $request->url(),
                'authorized' => $request->hasHeader('Authorization', 'Bearer secret-ocr-key-123'),
                'body' => $request->body(),
            ];

            return Http::response([
                'choices' => [[
                    'message' => [
                        'content' => json_encode([
                            'vendor_name' => '=CMD()',
                            'supplier_invoice_number' => 'INV/2026/04/0001',
                            'invoice_date' => '2026-04-10',
                            'currency' => 'IDR',
                            'subtotal' => '1500000',
                            'tax_amount' => '165000',
                            'total' => '1665000',
                            'account_id' => 5,
                            'supplier_id' => 9,
                            'bank_account_id' => 2,
                            'line_items' => [[
                                'description' => '+SUM(A1)',
                                'quantity' => '10',
                                'unit_price' => '150000',
                                'amount' => '1500000',
                                'journal_entry_id' => 3,
                            ]],
                        ], JSON_THROW_ON_ERROR),
                    ],
                ]],
            ], 200);
        });

        $result = apOcrManager()->extract('fake-png-bytes', 'image/png', 'invoice.png');

        expect($result['vendor_name'])->toBe("'=CMD()")
            ->and($result['total'])->toBe('1665000.0000')
            ->and($result)->not->toHaveKeys(['account_id', 'supplier_id', 'bank_account_id'])
            ->and($result['line_items'][0]['description'])->toBe("'+SUM(A1)")
            ->and($result['line_items'][0])->not->toHaveKey('journal_entry_id')
            ->and($captured['url'])->toBe('http://127.0.0.1:11434/v1/chat/completions')
            ->and($captured['authorized'])->toBeTrue()
            ->and($captured['options']['allow_redirects'])->toBeFalse()
            ->and($captured['options']['curl'][CURLOPT_RESOLVE])->toBe(['127.0.0.1:11434:127.0.0.1'])
            ->and($captured['options']['curl'][CURLOPT_MAXREDIRS])->toBe(0);

        $body = json_decode($captured['body'], true);

        expect($body['model'])->toBe('qwen2.5-vl')
            ->and($body['messages'][1]['content'][0]['text'])->toContain('Extract')
            ->and($body['messages'][1]['content'][1]['image_url']['url'])->toStartWith('data:image/png;base64,');
    });

    it('sends extracted pdf text as the vision prompt', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        Http::fake([
            '*' => Http::response([
                'choices' => [[
                    'message' => [
                        'content' => '```json' . "\n" . json_encode([
                            'vendor_name' => 'PT Sumber Makmur Abadi',
                            'supplier_invoice_number' => 'INV/2026/04/0001',
                            'total' => '1665000',
                        ], JSON_THROW_ON_ERROR) . "\n```",
                    ],
                ]],
            ], 200),
        ]);

        $pdf = apOcrPdf("Vendor: PT Sumber Makmur Abadi\nInvoice No: INV/2026/04/0001\nTotal: Rp 1.665.000,00\n");
        $result = apOcrManager()->extract($pdf, 'application/pdf', 'invoice.pdf');

        expect($result['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and($result['total'])->toBe('1665000.0000');

        Http::assertSent(function (HttpRequest $request): bool {
            $body = json_decode($request->body(), true);
            $content = $body['messages'][1]['content'] ?? null;

            return is_string($content)
                && str_contains($content, 'Invoice No: INV/2026/04/0001')
                && str_contains($content, 'invoice.pdf');
        });
    });

    it('maps upstream failures to 502 and redacts the api key from logs and errors', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.api_key' => 'super-secret-ocr-key',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        Log::spy();
        Http::fake(function (): never {
            throw new RuntimeException('connection failed using token super-secret-ocr-key');
        });

        try {
            apOcrManager()->extract('bytes', 'image/png');
            $this->fail('Expected ApiErrorException for transport failure.');
        } catch (ApiErrorException $exception) {
            expect($exception->getStatusCode())->toBe(502)
                ->and($exception->errorCode)->toBe('ap_ocr.upstream_error')
                ->and($exception->getMessage())->not->toContain('super-secret-ocr-key');
        }

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            $encodedContext = json_encode($context) ?: '';

            return ! str_contains($message, 'super-secret-ocr-key')
                && ! str_contains($encodedContext, 'super-secret-ocr-key')
                && str_contains((string) ($context['message'] ?? ''), '[redacted]');
        })->once();
    });

    it('handles vision response variants, text documents, empty input, and invalid upstream bodies', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        apOcrExpectError(
            fn () => apOcrManager()->extract('', 'image/png'),
            422,
            'ap_ocr.invalid_payload',
        );

        $calls = 0;

        Http::fake(function () use (&$calls): mixed {
            $calls++;

            if ($calls === 1) {
                return Http::response([
                    'choices' => [[
                        'message' => [
                            'content' => [
                                ['text' => 'prefix {"total":"1000"}'],
                                ' suffix',
                            ],
                        ],
                    ]],
                ], 200);
            }

            if ($calls === 2) {
                return Http::response('not-json', 200);
            }

            return Http::response(['choices' => []], 200);
        });

        $parts = apOcrManager()->extract('plain invoice text', 'text/plain', 'invoice.txt');
        expect($parts['total'])->toBe('1000.0000');

        Http::assertSent(function (HttpRequest $request): bool {
            $body = json_decode($request->body(), true);
            $content = $body['messages'][1]['content'] ?? null;

            return is_string($content)
                && str_contains($content, 'plain invoice text')
                && str_contains($content, 'invoice.txt');
        });

        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            502,
            'ap_ocr.upstream_error',
        );

        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            502,
            'ap_ocr.upstream_error',
        );
    });

    it('rejects invalid vision json, missing model, and blocked endpoints', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        Http::fake([
            '*' => Http::response([
                'choices' => [['message' => ['content' => 'not-json']]],
            ], 200),
        ]);

        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            422,
            'ap_ocr.invalid_payload',
        );

        config(['ap_ocr.model' => '']);
        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            422,
            'ap_ocr.driver_misconfigured',
        );

        config([
            'ap_ocr.model' => 'qwen2.5-vl',
            'ap_ocr.allow_cloud' => true,
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
        ]);
        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            422,
            'ap_ocr.endpoint_not_allowed',
        );
    });

    it('maps non-successful vision responses to upstream_error', function () {
        config([
            'ap_ocr.driver' => 'openai_compatible_vision',
            'ap_ocr.base_url' => 'http://127.0.0.1:11434/v1',
            'ap_ocr.model' => 'qwen2.5-vl',
        ]);

        Log::spy();
        Http::fake(['*' => Http::response('upstream down', 503)]);

        apOcrExpectError(
            fn () => apOcrManager()->extract('bytes', 'image/png'),
            502,
            'ap_ocr.upstream_error',
        );
    });

    it('returns realistic deterministic invoice fields from the fake driver without network calls', function () {
        config(['ap_ocr.driver' => 'fake']);

        $result = apOcrManager()->extract('anything', 'image/jpeg');

        expect($result['vendor_name'])->toBe('PT Sumber Makmur Abadi')
            ->and($result['npwp_hint'])->toBe('01.234.567.8-901.000')
            ->and($result['supplier_invoice_number'])->toBe('INV/2026/04/0001')
            ->and($result['invoice_date'])->toBe('2026-04-10')
            ->and($result['due_date'])->toBe('2026-05-10')
            ->and($result['currency'])->toBe('IDR')
            ->and($result['subtotal'])->toBe('1500000.0000')
            ->and($result['tax_amount'])->toBe('165000.0000')
            ->and($result['total'])->toBe('1665000.0000')
            ->and($result['line_items'])->toHaveCount(1)
            ->and($result['line_items'][0]['sku_hint'])->toBe('KRT-A4-80');

        Http::assertNothingSent();
    });
});
