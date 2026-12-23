<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;
use DOMDocument;
use LibXMLError;

/**
 * Validator kontrak struktur XML Coretax (V31-PR4a, #1774; #1948).
 *
 * Faktur keluaran dibandingkan langsung dengan berkas contoh resmi DJP. Jenis lain masih memakai XSD
 * buatan sendiri v2026.1 sampai PR lanjutan #1948 memindahkannya ke contoh resmi masing-masing.
 *
 * Stateless dan aman-Octane: hanya membaca berkas acuan allowlisted di
 * `resources/schemas/coretax` dan tidak menyimpan state permintaan. Dokumen yang
 * mengandung DOCTYPE/ENTITY/PI stylesheet/XInclude ditolak sebelum parsing, dan
 * parsing selalu berjalan tanpa resolusi entitas eksternal (XXE/billion-laughs).
 * Pesan error libxml disanitasi agar nilai field sensitif (NIK/NPWP/NITKU) tidak bocor.
 */
final class CoretaxXmlSchemaValidator
{
    private const MAX_XML_BYTES = 26_214_400;

    private const UNSAFE_XML_PATTERN = '/<!\s*(?:DOCTYPE|ENTITY)\b|<\?\s*xml-stylesheet\b|<xi:include\b/i';

    /**
     * Allowlist ($exportType, $xmlNamespace) => berkas acuan. Berkas `.xml` adalah contoh resmi DJP
     * (tanpa namespace, kunci kosong), berkas `.xsd` adalah skema kanonik v2026.1.
     *
     * @var array<string, array<string, string>>
     */
    private const SCHEMA_MAP = [
        CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => [
            '' => 'faktur_pk_v1_4.xml',
        ],
        CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => [
            'urn:djp:coretax:nota-retur:2026' => 'nota_retur_xml.xsd',
        ],
        CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML => [
            'urn:djp:coretax:bupot-pph:2026' => 'withholding_bupot_xml.xsd',
        ],
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML => [
            'urn:djp:coretax:faktur-digunggung:2026' => 'vat_digunggung_xml.xsd',
        ],
        CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML => [
            'urn:djp:coretax:bupot-pph21-bulanan:2026' => 'bupot_21_bulanan_xml.xsd',
        ],
        CoretaxExportTemplate::TYPE_BUPOT21_A1_XML => [
            'urn:djp:coretax:bupot-1721-a1:2026' => 'bupot_21_a1_xml.xsd',
        ],
    ];

    public function __construct(private readonly CoretaxOfficialSampleComparator $sampleComparator) {}

    /**
     * Validasi konten XML terhadap berkas acuan sesuai tipe ekspor dan namespace.
     *
     * Tipe CSV atau namespace kustom di luar peta kanonik tidak dianggap gagal:
     * hasilnya `applicable = false` dengan `valid = true` agar template kustom tidak rusak.
     *
     * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
     */
    public function validate(string $xmlContent, string $exportType, ?string $xmlNamespace = null): array
    {
        $schemaFile = $this->schemaFor($exportType, $xmlNamespace);

        if ($schemaFile === null) {
            return $this->result(true, false, null, []);
        }

        $schemaPath = $this->resolveSchemaPath($schemaFile);

        if ($schemaPath === null) {
            return $this->failure($schemaFile, 'Coretax XML schema is unavailable.');
        }

        if (strlen($xmlContent) > self::MAX_XML_BYTES) {
            return $this->failure(
                $schemaFile,
                sprintf('XML payload exceeds maximum allowed size of %d bytes.', self::MAX_XML_BYTES),
            );
        }

        if (preg_match(self::UNSAFE_XML_PATTERN, $xmlContent) === 1) {
            return $this->failure($schemaFile, 'XML contains a disallowed construct.');
        }

        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $dom = new DOMDocument;

            if (! $dom->loadXML($xmlContent, LIBXML_NONET | LIBXML_COMPACT)) {
                return $this->validationFailure($schemaFile, libxml_get_errors(), 'XML is not well-formed.');
            }

            if ($dom->doctype !== null) {
                return $this->failure($schemaFile, 'XML documents with a DOCTYPE declaration are not allowed.');
            }

            libxml_clear_errors();

            if (str_ends_with($schemaFile, '.xml')) {
                return $this->compareWithSample($dom, $schemaFile, $schemaPath);
            }

            if (! $dom->schemaValidate($schemaPath)) {
                return $this->validationFailure(
                    $schemaFile,
                    libxml_get_errors(),
                    'XML failed Coretax schema validation.',
                );
            }

            return $this->result(true, true, $schemaFile, []);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
     */
    private function compareWithSample(DOMDocument $dom, string $schemaFile, string $schemaPath): array
    {
        $sample = new DOMDocument;

        if (! $sample->load($schemaPath, LIBXML_NONET) || $sample->documentElement === null || $dom->documentElement === null) {
            return $this->failure($schemaFile, 'Coretax XML schema is unavailable.');
        }

        $errors = $this->sampleComparator->compare($dom->documentElement, $sample->documentElement);

        return $this->result($errors === [], true, $schemaFile, $errors);
    }

    private function schemaFor(string $exportType, ?string $xmlNamespace): ?string
    {
        return self::SCHEMA_MAP[$exportType][$xmlNamespace ?? ''] ?? null;
    }

    private function resolveSchemaPath(string $schemaFile): ?string
    {
        $baseDirectory = realpath(resource_path('schemas/coretax'));
        $schemaPath = realpath(resource_path('schemas/coretax/' . $schemaFile));

        if ($baseDirectory === false || $schemaPath === false || ! is_file($schemaPath)) {
            return null;
        }

        $prefix = rtrim($baseDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;

        return str_starts_with($schemaPath, $prefix) ? $schemaPath : null;
    }

    /**
     * @param  array<int, LibXMLError>  $errors
     * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
     */
    private function validationFailure(string $schemaFile, array $errors, string $fallback): array
    {
        $formatted = [];

        foreach ($errors as $error) {
            $formatted[] = [
                'line' => max(0, (int) $error->line),
                'code' => (int) $error->code,
                'message' => $this->redactMessage(trim($error->message)),
            ];
        }

        if ($formatted === []) {
            return $this->failure($schemaFile, $fallback);
        }

        return $this->result(false, true, $schemaFile, $formatted);
    }

    /**
     * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
     */
    private function failure(string $schemaFile, string $message): array
    {
        return $this->result(false, true, $schemaFile, [[
            'line' => 0,
            'code' => LIBXML_ERR_FATAL,
            'message' => $message,
        ]]);
    }

    /**
     * @param  list<array{line: int, code: int, message: string}>  $errors
     * @return array{valid: bool, applicable: bool, schema: string|null, errors: list<array{line: int, code: int, message: string}>}
     */
    private function result(bool $valid, bool $applicable, ?string $schema, array $errors): array
    {
        return [
            'valid' => $valid,
            'applicable' => $applicable,
            'schema' => $schema,
            'errors' => $errors,
        ];
    }

    /**
     * Ganti nilai field di dalam kutip tunggal (mis. NIK/NPWP pada pesan facet libxml)
     * dengan `[REDACTED]`, sambil mempertahankan QName elemen/tipe dan nama facet.
     */
    private function redactMessage(string $message): string
    {
        $preservedQuotes = [
            'pattern', 'maxLength', 'minLength', 'enumeration', 'length',
            'totalDigits', 'fractionDigits', 'minInclusive', 'maxInclusive',
        ];

        $redacted = preg_replace_callback(
            "/'([^']*)'/",
            static function (array $matches) use ($preservedQuotes): string {
                $content = $matches[1];

                if (str_starts_with($content, '{') || in_array($content, $preservedQuotes, true)) {
                    return "'" . $content . "'";
                }

                return "'[REDACTED]'";
            },
            $message,
        ) ?? $message;

        return preg_replace('/\b\d{15,22}\b/', '[REDACTED]', $redacted) ?? $redacted;
    }
}
