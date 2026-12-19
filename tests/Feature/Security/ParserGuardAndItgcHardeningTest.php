<?php

use App\Actions\Uploads\ConsumeImportSpreadsheetAction;
use App\Exceptions\ApiErrorException;
use App\Exports\Concerns\TextSafeValueBinder;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\ItgcAuditPackage;
use App\Models\JournalEntry;
use App\Models\User;
use App\Services\ApOcr\ApOcrDocumentBombGuard;
use App\Services\ApOcr\ApOcrManager;
use App\Services\ApOcr\OcrExtractionSanitizer;
use App\Services\ApOcr\OnPremiseEndpointUrlGuard;
use App\Services\DataMigration\SpreadsheetArchiveGuard;
use App\Services\DataMigration\SpreadsheetStreamReader;
use App\Services\Emeterai\PdfStampSanitizer;
use App\Services\ItgcAudit\ItgcAuditPackageGenerator;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('security');

function pghExpectApiError(callable $callback, int $status, string $errorCode): void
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

/**
 * @param  array<string, string>  $entries
 */
function pghZipBytes(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'pghzip');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate temp zip file.');
    }

    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($path);

        throw new RuntimeException('Unable to create temp zip file.');
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

function pghTempFile(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'pghfile');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate temp file.');
    }

    file_put_contents($path, $bytes);

    return $path;
}

function pghMinimalXlsx(string $sheetRows): string
{
    return pghZipBytes([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>',
        '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>',
        'xl/workbook.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets><sheet name="Sheet1" sheetId="1" r:id="rId1"/></sheets>'
            . '</workbook>',
        'xl/_rels/workbook.xml.rels' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '</Relationships>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $sheetRows . '</sheetData>'
            . '</worksheet>',
    ]);
}

function pghPdfWithStreams(int $streamCount): string
{
    $streams = '';

    for ($index = 0; $index < $streamCount; $index++) {
        $streams .= "{$index} 0 obj\n<< /Length 1 >>\nstream\nA\nendstream\nendobj\n";
    }

    return "%PDF-1.7\n1 0 obj\n<< /Type /Page >>\nendobj\n" . $streams . "%%EOF\n";
}

function pghOcrManager(): ApOcrManager
{
    return new ApOcrManager(
        new OnPremiseEndpointUrlGuard,
        new OcrExtractionSanitizer,
        new PdfStampSanitizer,
    );
}

describe('SEC-18 IPv6 IMDS SSRF guard', function () {
    it('always blocks the AWS IPv6 IMDS address in on-premise and cloud modes', function () {
        config([
            'ap_ocr.base_url' => 'http://[fd00:ec2::254]/latest',
            'ap_ocr.allow_cloud' => false,
        ]);

        pghExpectApiError(
            fn () => (new OnPremiseEndpointUrlGuard)->validate(),
            422,
            'ap_ocr.endpoint_not_allowed',
        );

        config([
            'ap_ocr.base_url' => 'https://[fd00:ec2::254]/latest',
            'ap_ocr.allow_cloud' => true,
        ]);

        pghExpectApiError(
            fn () => (new OnPremiseEndpointUrlGuard)->validate(),
            422,
            'ap_ocr.endpoint_not_allowed',
        );
    });
});

describe('SEC-19 PDF bomb guard hardening', function () {
    it('cannot mask an oversized page count with an earlier small count comment', function () {
        $pdf = "%PDF-1.7\n% /Count 1\n1 0 obj\n<< /Type /Page >>\nendobj\n"
            . "2 0 obj\n<< /Type /Pages /Count 500 >>\nendobj\n%%EOF\n";

        pghExpectApiError(
            fn () => (new ApOcrDocumentBombGuard(new PdfStampSanitizer))->assertSafeBytes($pdf, 'application/pdf'),
            422,
            'ap_ocr.pdf_page_limit_exceeded',
        );

        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        pghExpectApiError(
            fn () => pghOcrManager()->extract($pdf, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );
    });

    it('caps total PDF streams at the guard limit', function () {
        $guard = new ApOcrDocumentBombGuard(new PdfStampSanitizer);
        $guard->assertSafeBytes(pghPdfWithStreams(ApOcrDocumentBombGuard::MAX_PDF_STREAMS), 'application/pdf');

        $tooMany = pghPdfWithStreams(ApOcrDocumentBombGuard::MAX_PDF_STREAMS + 1);

        pghExpectApiError(
            fn () => $guard->assertSafeBytes($tooMany, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );

        config(['ap_ocr.driver' => 'deterministic_pdf_text']);

        pghExpectApiError(
            fn () => pghOcrManager()->extract($tooMany, 'application/pdf'),
            422,
            'ap_ocr.unsafe_pdf_content',
        );
    });

    it('bounds the stream header lookback window', function () {
        $padded = str_repeat('A', 50000) . ' obj /Filter /FlateDecode ' . str_repeat('B', 100) . 'stream';
        $streamPos = strpos($padded, 'stream');
        $header = ApOcrDocumentBombGuard::boundedStreamHeader($padded, (int) $streamPos);

        expect(strlen($header))->toBeLessThanOrEqual(2048)
            ->and($header)->toContain('/FlateDecode');

        $paddedPdf = "%PDF-1.7\n" . str_repeat('%', 50000) . "\n"
            . "1 0 obj\n<< /Type /Page >>\nendobj\n"
            . "2 0 obj\n<< /Length 1 >>\nstream\nA\nendstream\nendobj\n%%EOF\n";

        (new ApOcrDocumentBombGuard(new PdfStampSanitizer))->assertSafeBytes($paddedPdf, 'application/pdf');
    });
});

describe('SEC-20 PDF stamp sanitizer dangerous tokens', function () {
    it('rejects object streams, URI, and external/import action tokens', function (string $token) {
        $pdf = "%PDF-1.7\n{$token} 1 0 R\n%%EOF\n";

        pghExpectApiError(
            fn () => (new PdfStampSanitizer)->assertSafeSourcePdf($pdf),
            422,
            'emeterai.unsafe_pdf_content',
        );
    })->with(['/ObjStm', '/URI', '/GoToR', '/GoToE', '/SubmitForm', '/ImportData']);

    it('rejects hex-escaped dangerous tokens while still accepting a clean PDF', function () {
        $sanitizer = new PdfStampSanitizer;

        pghExpectApiError(
            fn () => $sanitizer->assertSafeSourcePdf("%PDF-1.7\n/#4F#62#6A#53#74#6D\n%%EOF\n"),
            422,
            'emeterai.unsafe_pdf_content',
        );

        $sanitizer->assertSafeSourcePdf("%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");
    });
});

describe('SEC-21 sparse-coordinate XLSX limits', function () {
    it('rejects sparse coordinates above row or column limits before loading', function (string $sheetRows) {
        $path = pghTempFile(pghMinimalXlsx($sheetRows));

        try {
            expect(fn () => (new SpreadsheetStreamReader)->readHeaders($path, 'sparse.xlsx'))
                ->toThrow(ValidationException::class, __('data_migration.invalid_spreadsheet'));
        } finally {
            @unlink($path);
        }
    })->with([
        'XFD1 column' => ['<row r="1"><c r="XFD1" t="inlineStr"><is><t>header</t></is></c></row>'],
        'A1048576 row' => ['<row r="1"><c r="A1" t="inlineStr"><is><t>header</t></is></c></row>'
            . '<row r="1048576"><c r="A1048576" t="inlineStr"><is><t>x</t></is></c></row>'],
    ]);

    it('enforces bounds on streamRows and reads existing sparse cells cleanly', function () {
        $reader = new SpreadsheetStreamReader;
        $sparsePath = pghTempFile(pghMinimalXlsx(
            '<row r="1"><c r="A1" t="inlineStr"><is><t>name</t></is></c></row>'
            . '<row r="100001"><c r="A100001" t="inlineStr"><is><t>x</t></is></c></row>',
        ));
        $normalPath = pghTempFile(pghMinimalXlsx(
            '<row r="1"><c r="A1" t="inlineStr"><is><t>name</t></is></c>'
            . '<c r="C1" t="inlineStr"><is><t>amount</t></is></c></row>'
            . '<row r="2"><c r="A2" t="inlineStr"><is><t>Alpha</t></is></c>'
            . '<c r="C2"><v>125</v></c></row>',
        ));

        try {
            expect(fn () => iterator_to_array($reader->streamRows($sparsePath, 'sparse.xlsx'), false))
                ->toThrow(ValidationException::class);

            expect($reader->readHeaders($normalPath, 'normal.xlsx'))->toBe(['name', '', 'amount']);

            $rows = iterator_to_array($reader->streamRows($normalPath, 'normal.xlsx'), false);

            expect($rows)->toHaveCount(1)
                ->and($rows[0]['row_number'])->toBe(2)
                ->and($rows[0]['cells'][0])->toBe('Alpha')
                ->and($rows[0]['cells'][2])->toEqual(125);
        } finally {
            @unlink($sparsePath);
            @unlink($normalPath);
        }
    });
});

describe('SEC-22 ZIP/XML bomb and external-relationship guard', function () {
    it('rejects a single high-ratio entry even when the aggregate ratio stays low', function () {
        $path = pghTempFile(pghZipBytes([
            'xl/worksheets/sheet1.xml' => str_repeat('0', 1024 * 1024),
            'xl/media/random.bin' => random_bytes(1024 * 1024),
        ]));

        try {
            expect(fn () => (new SpreadsheetArchiveGuard)->assertSafeArchive($path, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    });

    it('detects UTF-16 XML entity declarations and external relationships', function (string $name, string $xml, string $encoding) {
        $encoded = match ($encoding) {
            'utf-16le-bom' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'),
            'utf-16be' => mb_convert_encoding($xml, 'UTF-16BE', 'UTF-8'),
            default => $xml,
        };

        $path = pghTempFile(pghZipBytes([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            $name => $encoded,
        ]));

        try {
            expect(fn () => (new SpreadsheetArchiveGuard)->assertSafeArchive($path, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    })->with([
        'UTF-16LE BOM doctype' => [
            'xl/worksheets/sheet1.xml',
            '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet/>',
            'utf-16le-bom',
        ],
        'UTF-16BE entity without BOM' => [
            'xl/worksheets/sheet1.xml',
            '<?xml version="1.0"?><!ENTITY xxe SYSTEM "file:///etc/passwd"><worksheet/>',
            'utf-16be',
        ],
        'UTF-16LE external relationship' => [
            'xl/_rels/workbook.xml.rels',
            '<?xml version="1.0"?><Relationships><Relationship Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://example.com" TargetMode = \'External\'/></Relationships>',
            'utf-16le-bom',
        ],
    ]);

    it('accepts safe UTF-16 XML and rejects traversal through ConsumeImportSpreadsheetAction', function () {
        $safeUtf16 = "\xFF\xFE" . mb_convert_encoding('<?xml version="1.0"?><worksheet/>', 'UTF-16LE', 'UTF-8');
        $safePath = pghTempFile(pghZipBytes(['xl/worksheets/sheet1.xml' => $safeUtf16]));

        try {
            (new SpreadsheetArchiveGuard)->assertSafeArchive($safePath, 'cutover.xlsx');
        } finally {
            @unlink($safePath);
        }

        config(['uploads.disk' => 'local']);
        Storage::fake('local');
        $user = User::factory()->create();
        $upload = completedChunkedUpload(
            $user,
            'import_spreadsheet',
            'traversal.xlsx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            pghZipBytes(['../evil.xml' => '<?xml version="1.0"?><worksheet/>']),
        );

        expect(fn () => app(ConsumeImportSpreadsheetAction::class)->withTempFile($upload->id, static fn (): string => 'never'))
            ->toThrow(ValidationException::class);
    });
});

describe('SEC-23 CSV formula neutralization and bounded ITGC audit', function () {
    it('strips control characters before trimming and neutralizing OCR formula prefixes', function () {
        $result = (new OcrExtractionSanitizer)->sanitize([
            'vendor_name' => "\x01 =CMD()",
            'npwp_hint' => "\x00\x02+SUM(A1:A2)",
            'supplier_invoice_number' => '  =1+1',
            'line_items' => [[
                'description' => "\x01\t@evil",
            ]],
        ]);

        expect($result['vendor_name'])->toBe("'=CMD()")
            ->and($result['npwp_hint'])->toBe("'+SUM(A1:A2)")
            ->and($result['supplier_invoice_number'])->toBe("'=1+1")
            ->and($result['line_items'][0]['description'])->toBe("'@evil");
    });

    it('neutralizes CSV formula prefixes after leading whitespace and newlines', function () {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $binder = new TextSafeValueBinder;
        TextSafeValueBinder::neutralizeFormulaPrefixes(true);

        try {
            $binder->bindValue($sheet->getCell('A1'), '  =CMD()');
            $binder->bindValue($sheet->getCell('A2'), "\n+SUM(A1)");
            $binder->bindValue($sheet->getCell('A3'), ' -1+1');
            $binder->bindValue($sheet->getCell('A4'), '-1500000.00');

            expect($sheet->getCell('A1')->getValue())->toBe("'  =CMD()")
                ->and($sheet->getCell('A1')->getDataType())->toBe(DataType::TYPE_STRING)
                ->and($sheet->getCell('A2')->getValue())->toBe("'\n+SUM(A1)")
                ->and($sheet->getCell('A3')->getValue())->toBe("' -1+1")
                ->and($sheet->getCell('A4')->getValue())->toEqual(-1500000)
                ->and($sheet->getCell('A4')->getDataType())->toBe(DataType::TYPE_NUMERIC);
        } finally {
            TextSafeValueBinder::neutralizeFormulaPrefixes(false);
            $spreadsheet->disconnectWorksheets();
        }
    });

    it('bounds ITGC period ranges and validates fiscal years cleanly', function () {
        $company = Company::factory()->create(['is_default' => true, 'is_active' => true]);
        $fiscalYear = FiscalYear::factory()->create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        $user = createTestUserWithPermissions(['itgc_audit', 'itgc_audit.generate']);
        Sanctum::actingAs($user, ['*']);

        postJson('/api/itgc-audit/generate', ['fiscal_year_id' => 999999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fiscal_year_id']);

        postJson('/api/itgc-audit/generate', [
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => '2026-01-01',
            'period_end' => '2027-01-03',
        ])->assertStatus(422)->assertJsonValidationErrors(['period_end']);

        postJson('/api/itgc-audit/generate', [
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => '2025-12-31',
            'period_end' => '2026-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['period_start']);

        postJson('/api/itgc-audit/generate', [
            'fiscal_year_id' => $fiscalYear->id,
            'period_start' => '2026-12-31',
            'period_end' => '2027-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors(['period_end']);

        expect(ItgcAuditPackage::query()->where('company_id', $company->id)->count())->toBe(0);
    });

    it('chunks journal entry and activity queries without exceeding placeholder slices', function () {
        Storage::fake(ExportStorage::privateDiskName());

        $company = Company::factory()->create(['is_default' => true, 'is_active' => true]);
        $fiscalYear = FiscalYear::factory()->create([
            'name' => '2026',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'status' => 'open',
        ]);
        AccountingBook::ensureStatutory($company->id);
        $account = Account::factory()->create();
        $entry = JournalEntry::factory()->create([
            'company_id' => $company->id,
            'book_code' => AccountingBook::CODE_STATUTORY,
            'fiscal_year_id' => $fiscalYear->id,
            'entry_number' => 'JV-2026-00001',
            'entry_date' => '2026-03-10',
            'description' => 'Bulk line chunking check',
            'status' => 'posted',
            'journal_type' => 'general',
            'posted_at' => Carbon::parse('2026-03-10 12:00:00'),
            'created_by' => null,
            'posted_by' => null,
        ]);

        $now = now()->toDateTimeString();
        $lineRows = [];

        for ($index = 0; $index < 1001; $index++) {
            $lineRows[] = [
                'journal_entry_id' => $entry->id,
                'account_id' => $account->id,
                'debit' => $index % 2 === 0 ? '1.00' : '0.00',
                'credit' => $index % 2 === 0 ? '0.00' : '1.00',
                'memo' => 'line-' . $index,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($lineRows, 500) as $chunk) {
            DB::table('journal_entry_lines')->insert($chunk);
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        try {
            $package = app(ItgcAuditPackageGenerator::class)->generate(
                $company->id,
                $fiscalYear,
                '2026-01-01',
                '2026-12-31',
            );
            $queries = collect(DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
        }

        expect($queries->contains(
            fn (array $query): bool => str_contains($query['query'], 'journal_entries')
                && ! str_contains($query['query'], 'journal_entry_lines')
                && str_contains(strtolower($query['query']), 'limit 500'),
        ))->toBeTrue();

        $activityQueries = $queries
            ->filter(fn (array $query): bool => str_contains($query['query'], 'activity_log')
                && str_contains($query['query'], 'subject_id'))
            ->values();

        expect($activityQueries)->toHaveCount(2)
            ->and($activityQueries->map(fn (array $query): int => substr_count($query['query'], '?'))->max())
            ->toBeLessThanOrEqual(1003);

        $zipPath = pghTempFile((string) Storage::disk(ExportStorage::privateDiskName())->get($package->archive_path));
        $zip = new ZipArchive;

        try {
            expect($zip->open($zipPath))->toBeTrue();
            $cm01 = json_decode((string) $zip->getFromName('cm-01-journal-integrity.json'), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            $zip->close();
            @unlink($zipPath);
        }

        $books = collect($cm01['books'])->keyBy('book_code');

        expect($books['STATUTORY']['posted_entry_count'])->toBe(1)
            ->and($books['STATUTORY']['total_debit'])->toBe('501.00')
            ->and($books['STATUTORY']['total_credit'])->toBe('500.00')
            ->and($books['STATUTORY']['unbalanced_entry_count'])->toBe(1)
            ->and($cm01['unbalanced_entry_count'])->toBe(1);
    });
});
