<?php

use App\Models\CoretaxExportTemplate;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use App\Services\Tax\CoretaxXmlExporter;
use App\Services\Tax\CoretaxXmlSchemaValidator;
use Database\Seeders\CoretaxExportTemplateSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('coretax-exports');

beforeEach(function (): void {
    $this->seed(CoretaxExportTemplateSeeder::class);
});

function xsdValidatorTemplate(string $type): CoretaxExportTemplate
{
    return CoretaxExportTemplate::query()->where('export_type', $type)->firstOrFail();
}

function xsdValidatorSchemaFile(string $type): string
{
    return match ($type) {
        CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => 'vat_output_xml.xsd',
        CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => 'nota_retur_xml.xsd',
        CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML => 'withholding_bupot_xml.xsd',
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML => 'vat_digunggung_xml.xsd',
        CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML => 'bupot_21_bulanan_xml.xsd',
        CoretaxExportTemplate::TYPE_BUPOT21_A1_XML => 'bupot_21_a1_xml.xsd',
        default => throw new InvalidArgumentException("Unexpected XML export type {$type}"),
    };
}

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
 * @return list<TaxInvoice|WithholdingTaxSlip|array<string, mixed>>
 */
function xsdValidatorRecords(string $type, bool $withIdentities): array
{
    if ($type === CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML) {
        return [TaxInvoice::factory()->create([
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
            'tax_invoice_number' => '010-26.00000001',
            'transaction_code' => $withIdentities ? '010' : null,
            'tax_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'counterparty_name' => 'PT Mitra Usaha Sejahtera',
            'counterparty_npwp_16' => $withIdentities ? '0123456789012345' : null,
            'counterparty_nitku_22' => $withIdentities ? '0123456789012345678901' : null,
            'dpp_idr' => '10000000.00',
            'ppn_idr' => '1100000.00',
            'ppnbm_idr' => '0.00',
            'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        ])];
    }

    if ($type === CoretaxExportTemplate::TYPE_NOTA_RETUR_XML) {
        $original = TaxInvoice::factory()->create([
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_FAKTUR_PAJAK,
            'tax_invoice_number' => '010-26.11112222',
            'tax_date' => '2026-03-10',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        ]);

        $nota = TaxInvoice::factory()->create([
            'branch_id' => $original->branch_id,
            'direction' => TaxInvoice::DIRECTION_OUTPUT,
            'document_kind' => TaxInvoice::KIND_NOTA_RETUR,
            'source_type' => $original->source_type,
            'source_id' => $original->source_id,
            'replaced_tax_invoice_id' => $original->id,
            'tax_invoice_number' => '010-26.99990000',
            'tax_date' => '2026-03-16',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'counterparty_name' => 'PT Mitra Usaha Sejahtera',
            'counterparty_npwp_16' => $withIdentities ? '0123456789012345' : null,
            'counterparty_nitku_22' => null,
            'dpp_idr' => '1000000.00',
            'ppn_idr' => '110000.00',
            'ppnbm_idr' => '0.00',
            'status' => TaxInvoice::STATUS_READY_TO_EXPORT,
        ]);
        $nota->load('replacedTaxInvoice');

        return [$nota];
    }

    if ($type === CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML) {
        $rule = TaxRule::factory()->withholding()->create(['tax_type' => 'pph_23']);

        return [WithholdingTaxSlip::factory()->issued()->create([
            'tax_rule_id' => $rule->id,
            'account_id' => $rule->account_id,
            'slip_number' => 'BP-PPH23-2026-0001',
            'slip_date' => '2026-03-15',
            'tax_period_month' => 3,
            'tax_period_year' => 2026,
            'counterparty_name' => 'PT Mitra Usaha Sejahtera',
            'counterparty_npwp_16' => $withIdentities ? '0123456789012345' : null,
            'counterparty_nitku_22' => $withIdentities ? '0123456789012345678901' : null,
            'dpp_amount' => '1000000.00',
            'rate_percent_snapshot' => '2.0000',
            'withholding_amount_idr' => '20000.00',
        ])];
    }

    if ($type === CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML) {
        return [[
            'tax_rule_id' => 7,
            'gross_dpp' => '100000.00',
            'gross_vat' => '11000.00',
            'net_dpp' => '100000.00',
            'net_vat' => '11000.00',
        ]];
    }

    if ($type === CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML) {
        return [[
            'name' => 'Budi Santoso',
            'nik' => $withIdentities ? '3174012345678901' : '',
            'npwp' => $withIdentities ? '0123456789012345' : '',
            'ptkp_status' => 'K/1',
            'ter_category' => $withIdentities ? 'B' : '',
            'tax_calculation_method' => 'gross',
            'period_month' => 3,
            'period_year' => 2026,
            'gross_income' => '10000000.00',
            'taxable_gross' => '9500000.00',
            'tax_allowance' => '0.00',
            'pph21_withheld' => '250000.00',
            'pph21_overpaid' => '0.00',
            'pph21_status' => 'dipotong',
        ]];
    }

    if ($type === CoretaxExportTemplate::TYPE_BUPOT21_A1_XML) {
        return [[
            'name' => 'Budi Santoso',
            'nik' => $withIdentities ? '3174012345678901' : '',
            'npwp' => $withIdentities ? '0123456789012345' : '',
            'ptkp_status' => 'K/1',
            'period_start_month' => 1,
            'period_end_month' => 12,
            'period_year' => 2026,
            'gross_income' => '120000000.00',
            'taxable_gross' => '114000000.00',
            'employee_jht_jp' => '3600000.00',
            'pph21_withheld' => '3000000.00',
            'pph21_overpaid' => '0.00',
            'pph21_status' => 'dipotong',
        ]];
    }

    throw new InvalidArgumentException("Unexpected XML export type {$type}");
}

test('semua enam tipe XML CoreTax v2026.1 lolos XSD untuk baris terisi, field nullable kosong, dan simulasi 0 item', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);
    $exporter = app(CoretaxXmlExporter::class);

    $xmlTypes = [
        CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML,
        CoretaxExportTemplate::TYPE_NOTA_RETUR_XML,
        CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML,
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML,
        CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML,
        CoretaxExportTemplate::TYPE_BUPOT21_A1_XML,
    ];

    expect($xmlTypes)->toHaveCount(6);

    foreach ($xmlTypes as $type) {
        $template = xsdValidatorTemplate($type);
        $schemaFile = xsdValidatorSchemaFile($type);

        $populated = $exporter->render($template, xsdValidatorRecords($type, true), xsdValidatorHeader(true));
        $result = $validator->validate($populated, $type, $template->xml_namespace);

        expect($result)->toBe([
            'valid' => true,
            'applicable' => true,
            'schema' => $schemaFile,
            'errors' => [],
        ]);

        $nullable = $exporter->render($template, xsdValidatorRecords($type, false), xsdValidatorHeader(false));
        $result = $validator->validate($nullable, $type, $template->xml_namespace);

        expect($result)->toBe([
            'valid' => true,
            'applicable' => true,
            'schema' => $schemaFile,
            'errors' => [],
        ]);

        $emptySimulation = $exporter->render($template, [], xsdValidatorHeader(false, true));
        $result = $validator->validate($emptySimulation, $type, $template->xml_namespace);

        expect($result)->toBe([
            'valid' => true,
            'applicable' => true,
            'schema' => $schemaFile,
            'errors' => [],
        ]);
    }
});

test('XML rusak ditolak dengan error terstruktur dan nilai NIK/NPWP tersamarkan', function (): void {
    $template = xsdValidatorTemplate(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML);
    $validator = app(CoretaxXmlSchemaValidator::class);
    $exporter = app(CoretaxXmlExporter::class);

    $valid = $exporter->render(
        $template,
        xsdValidatorRecords(CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, true),
        xsdValidatorHeader(true),
    );

    $missingElement = preg_replace('#<Dpp>[^<]*</Dpp>#', '', $valid, 1);
    expect($missingElement)->toBeString();

    $result = $validator->validate((string) $missingElement, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, $template->xml_namespace);

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['schema'])->toBe('vat_output_xml.xsd')
        ->and($result['errors'])->not->toBeEmpty();

    foreach ($result['errors'] as $error) {
        expect($error)->toHaveKeys(['line', 'code', 'message'])
            ->and($error['line'])->toBeInt()
            ->and($error['code'])->toBeInt()
            ->and($error['message'])->toBeString();
    }

    $sensitive = '3174012345678901';

    $badDecimal = preg_replace('#<Dpp>[^<]*</Dpp>#', "<Dpp>{$sensitive},00</Dpp>", $valid, 1);
    expect($badDecimal)->toBeString();

    $result = $validator->validate((string) $badDecimal, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, $template->xml_namespace);
    $messages = implode(' ', array_column($result['errors'], 'message'));

    expect($result['valid'])->toBeFalse()
        ->and($messages)->toContain('[REDACTED]')
        ->and($messages)->not->toContain($sensitive);

    $badIdentity = preg_replace('#<NpwpPembeli>[^<]*</NpwpPembeli>#', "<NpwpPembeli>{$sensitive}X</NpwpPembeli>", $valid, 1);
    expect($badIdentity)->toBeString();

    $result = $validator->validate((string) $badIdentity, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, $template->xml_namespace);
    $messages = implode(' ', array_column($result['errors'], 'message'));

    expect($result['valid'])->toBeFalse()
        ->and($messages)->toContain('[REDACTED]')
        ->and($messages)->not->toContain($sensitive);

    $wrongNamespace = str_replace(
        'urn:djp:coretax:faktur-keluaran:2026',
        'urn:contoh:namespace:2026',
        $valid,
    );

    $result = $validator->validate($wrongNamespace, CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, $template->xml_namespace);

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['errors'])->not->toBeEmpty();
});

test('muatan XXE, Billion Laughs, xml-stylesheet, dan XInclude ditolak sebelum parsing', function (): void {
    $validator = app(CoretaxXmlSchemaValidator::class);
    $type = CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML;
    $namespace = 'urn:djp:coretax:faktur-keluaran:2026';

    $header = '<Header><schema_version>2026.1</schema_version><tax_period_month>3</tax_period_month><tax_period_year>2026</tax_period_year><branch_npwp/><branch_nitku/><is_simulation>false</is_simulation></Header>';
    $item = '<FakturPajak><NomorFaktur>010-26.00000001</NomorFaktur><KodeTransaksi>010</KodeTransaksi><TanggalFaktur>2026-03-15</TanggalFaktur><NamaPembeli>PT Mitra Usaha Sejahtera</NamaPembeli><NpwpPembeli>0123456789012345</NpwpPembeli><NitkuPembeli/><Dpp>10000000.00</Dpp><Ppn>1100000.00</Ppn><PpnBm>0.00</PpnBm></FakturPajak>';

    $payloads = [
        'xxe' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]>'
            . '<DaftarFakturPajakKeluaran xmlns="' . $namespace . '">' . $header . $item . '</DaftarFakturPajakKeluaran>',
        'billion_laughs' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<!DOCTYPE lolz ['
            . '<!ENTITY lol "lol">'
            . '<!ENTITY lol1 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">'
            . '<!ENTITY lol2 "&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;">'
            . '<!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">'
            . '<!ENTITY lol4 "&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;&lol3;">'
            . '<!ENTITY lol5 "&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;&lol4;">'
            . '<!ENTITY lol6 "&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;&lol5;">'
            . '<!ENTITY lol7 "&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;&lol6;">'
            . '<!ENTITY lol8 "&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;&lol7;">'
            . '<!ENTITY lol9 "&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;&lol8;">'
            . ']>'
            . '<DaftarFakturPajakKeluaran xmlns="' . $namespace . '">' . $header . $item . '</DaftarFakturPajakKeluaran>',
        'xml_stylesheet' => '<?xml version="1.0" encoding="UTF-8"?>'
            . '<?XML-STYLESHEET type="text/xsl" href="file:///etc/passwd"?>'
            . '<DaftarFakturPajakKeluaran xmlns="' . $namespace . '">' . $header . '</DaftarFakturPajakKeluaran>',
        'xi_include' => '<DaftarFakturPajakKeluaran xmlns="' . $namespace . '" xmlns:xi="http://www.w3.org/2001/XInclude">'
            . $header . '<XI:INCLUDE href="file:///etc/passwd"/></DaftarFakturPajakKeluaran>',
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
        [CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, null],
        [CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML, ''],
        [CoretaxExportTemplate::TYPE_NOTA_RETUR_XML, 'urn:djp:coretax:faktur-keluaran:2026'],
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
        'urn:djp:coretax:faktur-keluaran:2026',
    );

    expect($result['valid'])->toBeFalse()
        ->and($result['applicable'])->toBeTrue()
        ->and($result['schema'])->toBe('vat_output_xml.xsd')
        ->and($result['errors'])->toHaveCount(1)
        ->and($result['errors'][0]['message'])->toContain('26214400');
});
