<?php

use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    $this->seed(CoretaxExportTemplateSeeder::class);
});

/**
 * @return array<string, mixed>
 */
function xsdValidatorHeader(bool $withIdentities, bool $simulation = false): array
{
    return [
        'schema_version' => '2026.1',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
        'branch_npwp' => $withIdentities ? '0999999999999999' : null,
        'branch_nitku' => $withIdentities ? '0123456789012345678901' : null,
        'is_simulation' => $simulation,
    ];
}

/**
 * Digunggung adalah satu-satunya jenis XML yang masih memakai XSD v2026.1. Jenis lain memakai contoh resmi
 * DJP dan diuji di CoretaxVatOutputXmlTest, CoretaxReturPmXmlTest, CoretaxBppuXmlTest, CoretaxBpmpXmlTest,
 * dan CoretaxBpa1XmlTest.
 *
 * @param  array<string, mixed>  $header
 */
function xsdValidatorXml(array $header, bool $withRow = true): string
{
    $template = CoretaxExportTemplate::query()->where('export_type', CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML)->firstOrFail();

    return app(CoretaxXmlExporter::class)->render($template, $withRow ? [[
        'tax_rule_id' => 7,
        'gross_dpp' => '100000.00',
        'gross_vat' => '11000.00',
        'net_dpp' => '100000.00',
        'net_vat' => '11000.00',
    ]] : [], $header);
}

/**
 * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
 */
function xsdValidatorResult(string $xml): array
{
    return app(CoretaxXmlSchemaValidator::class)->validate(
        $xml,
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
        'urn:djp:coretax:faktur-digunggung:2026',
    );
}

test('Digunggung tetap lolos XSD v2026.1 untuk baris terisi, field nullable kosong, dan simulasi 0 item', function (): void {
    $documents = [
        xsdValidatorXml(xsdValidatorHeader(true)),
        xsdValidatorXml(xsdValidatorHeader(false)),
        xsdValidatorXml(xsdValidatorHeader(false, true), withRow: false),
    ];

    foreach ($documents as $xml) {
        expect(xsdValidatorResult($xml))->toBe([
            'valid' => true,
            'applicable' => true,
            'schema' => 'vat_digunggung_xml.xsd',
            'errors' => [],
        ]);
    }
});

test('XML rusak ditolak dengan error terstruktur dan nilai NIK/NPWP tersamarkan', function (): void {
    $valid = xsdValidatorXml(xsdValidatorHeader(true));
    $missingElement = (string) preg_replace('#<DppBruto>[^<]*</DppBruto>#', '', $valid, 1);
    expect($missingElement)->not->toBe($valid);

    $result = xsdValidatorResult($missingElement);

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['schema'])->toBe('vat_digunggung_xml.xsd')
        ->and($result['errors'])->not->toBeEmpty();

    foreach ($result['errors'] as $error) {
        expect($error)->toHaveKeys(['line', 'code', 'message'])
            ->and($error['line'])->toBeInt()
            ->and($error['code'])->toBeInt()
            ->and($error['message'])->toBeString();
    }

    $sensitive = '3174012345678901';

    foreach (['DppBruto' => "{$sensitive},00", 'branch_npwp' => "{$sensitive}X"] as $element => $value) {
        $tampered = (string) preg_replace("#<{$element}>[^<]*</{$element}>#", "<{$element}>{$value}</{$element}>", $valid, 1);
        expect($tampered)->not->toBe($valid);

        $result = xsdValidatorResult($tampered);
        $messages = implode(' ', array_column($result['errors'], 'message'));

        expect($result['valid'])->toBeFalse()
            ->and($messages)->toContain('[REDACTED]')
            ->and($messages)->not->toContain($sensitive);
    }

    $result = xsdValidatorResult(str_replace('urn:djp:coretax:faktur-digunggung:2026', 'urn:contoh:namespace:2026', $valid));

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['errors'])->not->toBeEmpty();
});

test('muatan XXE, Billion Laughs, xml-stylesheet, dan XInclude ditolak sebelum parsing', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);
    $type = CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML;
    $namespace = null;
    $sample = (string) file_get_contents(base_path('tests/Fixtures/Coretax/faktur_pk_v1_4/Sample Faktur PK Template v.1.4.xml'));

    // Tanpa muatan berbahaya berkas ini sah, sehingga penolakan di bawah murni karena muatannya.
    expect($validator->validate($sample, $type, $namespace)['valid'])->toBeTrue();

    $laughs = '<!ENTITY lol "lol">';
    foreach (range(1, 9) as $level) {
        $laughs .= sprintf('<!ENTITY lol%d "%s">', $level, str_repeat($level === 1 ? '&lol;' : '&lol' . ($level - 1) . ';', 10));
    }

    $beforeRoot = fn (string $markup): string => str_replace('<TaxInvoiceBulk ', $markup . '<TaxInvoiceBulk ', $sample);
    $payloads = [
        'xxe' => str_replace('Barang', '&xxe;', $beforeRoot('<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>')),
        'billion_laughs' => str_replace('Barang', '&lol9;', $beforeRoot('<!DOCTYPE lolz [' . $laughs . ']>')),
        'xml_stylesheet' => $beforeRoot('<?XML-STYLESHEET type="text/xsl" href="file:///etc/passwd"?>'),
        'xi_include' => str_replace('<RefDesc/>', '<RefDesc><XI:INCLUDE href="file:///etc/passwd"/></RefDesc>', $sample),
    ];

    foreach ($payloads as $name => $payload) {
        $result = $validator->validate($payload, $type, $namespace);
        $messages = implode(' ', array_column($result['errors'], 'message'));

        expect($result['valid'])->toBeFalse("Payload {$name} harus ditolak.")
            ->and($result['applicable'])->toBeTrue()
            ->and($result['errors'])->not->toBeEmpty()
            ->and($messages)->not->toContain('root:x:0:0');
    }
});

test('tipe CSV dan namespace kustom di luar peta kanonik v2026.1 tidak berlaku tanpa error', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);

    foreach ([
        CoretaxExportTemplate::TYPE_VAT_INPUT_CSV,
        CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_CSV,
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_CSV,
        CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_CSV,
    ] as $csvType) {
        expect($validator->validate('<DaftarFakturPajakKeluaran/>', $csvType, null))->toBe([
            'valid' => true,
            'applicable' => false,
            'schema' => null,
            'errors' => [],
        ]);
    }

    foreach ([
        [CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, 'urn:contoh:konsultan:faktur:2026'],
        [CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, '../../etc/passwd'],
        [CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, 'urn:djp:coretax:faktur-keluaran:2026'],
        [CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML, 'urn:djp:coretax:bupot-pph:2026'],
        [CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML, 'urn:djp:coretax:bupot-pph21-bulanan:2026'],
        [CoretaxExportTemplate::TYPE_BUPOT21_A1_XML, 'urn:djp:coretax:bupot-1721-a1:2026'],
        [CoretaxExportTemplate::TYPE_NOTA_RETUR_XML, 'urn:djp:coretax:nota-retur:2026'],
        [CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML, null],
        [CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML, ''],
        [CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML, 'urn:djp:coretax:faktur-keluaran:2026'],
        ['custom_xml_type', 'urn:djp:coretax:faktur-keluaran:2026'],
    ] as [$type, $namespace]) {
        expect($validator->validate('<not-valid-xml', $type, $namespace))->toBe([
            'valid' => true,
            'applicable' => false,
            'schema' => null,
            'errors' => [],
        ]);
    }
});

test('payload XML melebihi batas 25 MB ditolak dengan error terstruktur', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);
    $oversized = str_repeat('x', 26_214_401);

    $result = $validator->validate(
        $oversized,
        CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
    );

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['schema'])->toBe('faktur_pk_v1_4.xml')
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain('26214400');
});
