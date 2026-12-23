<?php

use App\Models\CoretaxExportTemplate;
use App\Services\Tax\CoretaxXmlSchemaValidator;

uses()->group('coretax-exports');

/**
 * Struktur dan format setiap jenis diuji di berkasnya masing-masing: CoretaxVatOutputXmlTest,
 * CoretaxReturPmXmlTest, CoretaxDigunggungXmlTest, CoretaxBppuXmlTest, CoretaxBpmpXmlTest, dan
 * CoretaxBpa1XmlTest. Berkas ini menguji perilaku validator yang sama untuk semua jenis.
 */
test('setiap jenis ekspor XML punya acuan contoh resmi DJP', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);
    $xmlTypes = array_filter(CoretaxExportTemplate::EXPORT_TYPES, fn (string $type): bool => str_ends_with($type, '_xml'));

    expect($xmlTypes)->toHaveCount(6);

    foreach ($xmlTypes as $type) {
        $result = $validator->validate('<ContohAkarLain/>', $type);

        expect($result['applicable'])->toBeTrue()
            ->and($result['valid'])->toBeFalse()
            ->and($result['errors'][0]['message'])->toStartWith('Root element must be')
            ->and(resource_path('schemas/coretax/' . $result['schema']))->toBeFile();
    }
});

test('XML yang tidak well-formed ditolak dengan error terstruktur tanpa membocorkan NIK/NPWP', function (string $xml): void {
    $result = app(CoretaxXmlSchemaValidator::class)->validate($xml, CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML);

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['schema'])->toBe('digunggung.xml')
        ->and($result['errors'])->not->toBeEmpty();

    foreach ($result['errors'] as $error) {
        expect($error)->toHaveKeys(['line', 'code', 'message'])
            ->and($error['line'])->toBeInt()
            ->and($error['code'])->toBeInt()
            ->and($error['message'])->not->toContain('3174012345678901');
    }
})->with([
    'tag tidak ditutup' => ['<RetailInvoiceBulk><TIN>3174012345678901</RetailInvoiceBulk>'],
    'nilai menjadi nama entitas' => ['<RetailInvoiceBulk><TIN>&n3174012345678901;</TIN></RetailInvoiceBulk>'],
    'kosong' => ['<'],
]);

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

test('tipe CSV dan templat kustom ber-namespace tidak berlaku tanpa error', function (): void {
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
        [CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML, 'urn:djp:coretax:faktur-digunggung:2026'],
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
