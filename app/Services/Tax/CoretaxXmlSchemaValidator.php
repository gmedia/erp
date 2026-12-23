<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;
use DOMDocument;
use LibXMLError;

/**
 * Validator kontrak struktur XML Coretax (V31-PR4a, #1774; #1948).
 *
 * Semua jenis ekspor XML dibandingkan langsung dengan berkas contoh resmi DJP. XSD buatan sendiri tidak
 * dipakai lagi karena pernah meloloskan format yang bukan milik DJP.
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
     * Allowlist jenis ekspor => berkas contoh resmi DJP. Berkas resmi tidak memakai namespace.
     *
     * @var array<string, string>
     */
    private const OFFICIAL_SAMPLES = [
        CoretaxExportTemplate::TYPE_VAT_OUTPUT_XML => 'faktur_pk_v1_4.xml',
        CoretaxExportTemplate::TYPE_NOTA_RETUR_XML => 'retur_pm_v1_1.xml',
        CoretaxExportTemplate::TYPE_VAT_DIGUNGGUNG_XML => 'digunggung.xml',
        CoretaxExportTemplate::TYPE_WITHHOLDING_BUPOT_XML => 'bppu.xml',
        CoretaxExportTemplate::TYPE_BUPOT21_MONTHLY_XML => 'bpmp.xml',
        CoretaxExportTemplate::TYPE_BUPOT21_A1_XML => 'bpa1.xml',
    ];

    public function __construct(private readonly CoretaxOfficialSampleComparator $sampleComparator) {}

    /**
     * Validasi konten XML terhadap berkas acuan sesuai tipe ekspor dan namespace.
     *
     * Tipe CSV atau templat kustom ber-namespace tidak dianggap gagal:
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

            return $this->compareWithSample($dom, $schemaFile, $schemaPath);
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
        return blank($xmlNamespace) ? self::OFFICIAL_SAMPLES[$exportType] ?? null : null;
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
     * Samarkan potongan isi dokumen (mis. NIK/NPWP) yang dikutip pesan galat parser libxml.
     */
    private function redactMessage(string $message): string
    {
        return preg_replace(["/'[^']*'/", '/\b\d{15,22}\b/'], ["'[REDACTED]'", '[REDACTED]'], $message) ?? '';
    }
}
