<?php

namespace App\Services\DataMigration;

use Illuminate\Support\Facades\File;

/**
 * Katalog preset mapping kolom cutover migrasi data (T7A-PR2, #1588).
 *
 * Menyediakan 4 sumber spreadsheet (Accurate Online/Accurate 5, Mekari Jurnal, Odoo 16-18,
 * dan template Excel/CSV standar) serta 8 entity cutover Track 7A. Setiap entity memiliki
 * skema field target kanonik (tipe string/date/decimal/currency/boolean/code) dan kamus
 * alias header Indonesia/Inggris. `autoMapHeaders()` deterministik: urutan field mengikuti
 * skema, header pertama yang cocok menang, header lain dilaporkan sebagai unmapped.
 *
 * Data statis katalog (definisi sumber, label entity, skema field, alias umum, dan preferensi
 * header per sumber) disimpan sebagai JSON di `resources/data/data-migration-presets.json`
 * dan dimuat sekali per proses; kelas ini hanya menurunkan katalog dan mapping dari data itu.
 *
 * @phpstan-type FieldDefinition array{field: string, type: string, required: bool, label: string}
 * @phpstan-type AliasMap array<string, list<string>>
 * @phpstan-type PresetCatalog array{
 *     source_systems: list<array<string, mixed>>,
 *     entity_types: list<array<string, mixed>>,
 *     presets: array<string, array<string, array{template_headers: list<string>, required_fields: list<string>}>>
 * }
 * @phpstan-type CatalogData array{
 *     source_systems: array<string, array{label: string, description: string}>,
 *     entity_labels: array<string, string>,
 *     schemas: array<string, list<FieldDefinition>>,
 *     common_aliases: array<string, AliasMap>,
 *     source_preferred_aliases: array<string, array<string, AliasMap>>
 * }
 */
final class MigrationPresetRegistry
{
    /**
     * Hasil decode JSON katalog, di-cache per proses karena datanya tidak berubah saat runtime.
     *
     * @var CatalogData|null
     */
    private static ?array $data = null;

    public const SOURCE_ACCURATE = 'accurate';

    public const SOURCE_JURNAL = 'jurnal';

    public const SOURCE_ODOO = 'odoo';

    public const SOURCE_EXCEL_STANDARD = 'excel_standard';

    /**
     * @var list<string>
     */
    public const SOURCE_SYSTEMS = [
        self::SOURCE_ACCURATE,
        self::SOURCE_JURNAL,
        self::SOURCE_ODOO,
        self::SOURCE_EXCEL_STANDARD,
    ];

    public const ENTITY_CUSTOMERS = 'customers';

    public const ENTITY_SUPPLIERS = 'suppliers';

    public const ENTITY_PRODUCTS = 'products';

    public const ENTITY_GL_OPENING_BALANCES = 'gl_opening_balances';

    public const ENTITY_OPEN_AR_INVOICES = 'open_ar_invoices';

    public const ENTITY_OPEN_AP_BILLS = 'open_ap_bills';

    public const ENTITY_OPENING_INVENTORY = 'opening_inventory';

    public const ENTITY_FIXED_ASSETS = 'fixed_assets';

    /**
     * @var list<string>
     */
    public const ENTITY_TYPES = [
        self::ENTITY_CUSTOMERS,
        self::ENTITY_SUPPLIERS,
        self::ENTITY_PRODUCTS,
        self::ENTITY_GL_OPENING_BALANCES,
        self::ENTITY_OPEN_AR_INVOICES,
        self::ENTITY_OPEN_AP_BILLS,
        self::ENTITY_OPENING_INVENTORY,
        self::ENTITY_FIXED_ASSETS,
    ];

    private const DATA_FILE = 'resources/data/data-migration-presets.json';

    /**
     * @return list<array{
     *     key: string,
     *     source_system: string,
     *     label: string,
     *     description: string,
     *     entity_types: list<string>
     * }>
     */
    public function sourceSystems(): array
    {
        $definitions = $this->data()['source_systems'];
        $result = [];

        foreach (self::SOURCE_SYSTEMS as $source) {
            $definition = $definitions[$source];

            $result[] = [
                'key' => $source,
                'source_system' => $source,
                'label' => $definition['label'],
                'description' => $definition['description'],
                'entity_types' => self::ENTITY_TYPES,
            ];
        }

        return $result;
    }

    /**
     * @return list<array{
     *     key: string,
     *     entity_type: string,
     *     label: string,
     *     fields: list<FieldDefinition>,
     *     required_fields: list<string>,
     *     template_headers: array<string, list<string>>
     * }>
     */
    public function entityTypes(): array
    {
        $labels = $this->data()['entity_labels'];
        $result = [];

        foreach (self::ENTITY_TYPES as $entityType) {
            $templateHeaders = [];

            foreach (self::SOURCE_SYSTEMS as $source) {
                $templateHeaders[$source] = $this->templateHeaders($source, $entityType);
            }

            $result[] = [
                'key' => $entityType,
                'entity_type' => $entityType,
                'label' => $labels[$entityType],
                'fields' => $this->schemaFor($entityType),
                'required_fields' => $this->requiredFields($entityType),
                'template_headers' => $templateHeaders,
            ];
        }

        return $result;
    }

    /**
     * Katalog lengkap untuk endpoint GET /api/data-migration/presets.
     *
     * @return PresetCatalog
     */
    public function catalog(): array
    {
        $entityTypes = $this->entityTypes();
        $presets = [];

        foreach ($entityTypes as $entity) {
            foreach (self::SOURCE_SYSTEMS as $source) {
                $presets[$source][$entity['key']] = [
                    'template_headers' => $entity['template_headers'][$source],
                    'required_fields' => $entity['required_fields'],
                ];
            }
        }

        return [
            'source_systems' => $this->sourceSystems(),
            'entity_types' => $entityTypes,
            'presets' => $presets,
        ];
    }

    /**
     * Alias katalog preset.
     *
     * @return PresetCatalog
     */
    public function presets(): array
    {
        return $this->catalog();
    }

    /**
     * @return list<FieldDefinition>
     */
    public function schemaFor(string $entityType): array
    {
        return $this->data()['schemas'][$entityType] ?? [];
    }

    /**
     * @return list<FieldDefinition>
     */
    public function fieldsFor(string $entityType): array
    {
        return $this->schemaFor($entityType);
    }

    /**
     * @return list<string>
     */
    public function requiredFields(string $entityType): array
    {
        $required = [];

        foreach ($this->schemaFor($entityType) as $field) {
            if ($field['required']) {
                $required[] = $field['field'];
            }
        }

        return $required;
    }

    /**
     * @return list<string>
     */
    public function canonicalFields(string $entityType): array
    {
        return array_map(
            static fn (array $field): string => $field['field'],
            $this->schemaFor($entityType),
        );
    }

    /**
     * @return AliasMap
     */
    public function aliasesFor(string $sourceSystem, string $entityType): array
    {
        $data = $this->data();
        $aliases = [];

        foreach ($this->canonicalFields($entityType) as $field) {
            $preferred = $data['source_preferred_aliases'][$sourceSystem][$entityType][$field] ?? [];
            $common = $data['common_aliases'][$entityType][$field] ?? [];
            $candidates = [
                ...$preferred,
                ...$common,
                $field,
                str_replace('_', ' ', $field),
            ];

            $unique = [];

            foreach ($candidates as $candidate) {
                $trimmed = trim($candidate);

                if ($trimmed !== '' && ! in_array($trimmed, $unique, true)) {
                    $unique[] = $trimmed;
                }
            }

            $aliases[$field] = $unique;
        }

        return $aliases;
    }

    /**
     * @return AliasMap
     */
    public function headerAliases(string $sourceSystem, string $entityType): array
    {
        return $this->aliasesFor($sourceSystem, $entityType);
    }

    /**
     * @return list<string>
     */
    public function templateHeaders(string $sourceSystem, string $entityType): array
    {
        $headers = [];

        foreach ($this->aliasesFor($sourceSystem, $entityType) as $aliases) {
            if ($aliases !== []) {
                $headers[] = $aliases[0];
            }
        }

        return $headers;
    }

    /**
     * Peta header terdeteksi ke field target secara deterministik.
     *
     * @param  array<int, mixed>  $detectedHeaders
     * @return array{
     *     source_system: string,
     *     entity_type: string,
     *     detected_headers: list<string>,
     *     mapping: array<string, string>,
     *     mapped: array<string, string>,
     *     mapped_fields: list<string>,
     *     unmapped_headers: list<string>,
     *     unmapped: list<string>,
     *     missing_required_fields: list<string>,
     *     missing_required: list<string>
     * }
     */
    public function autoMapHeaders(array $detectedHeaders, string $sourceSystem, string $entityType): array
    {
        $cleanDetected = [];

        foreach ($detectedHeaders as $header) {
            if ($header === null || ! is_scalar($header)) {
                continue;
            }

            $clean = trim($this->stripBom((string) $header));

            if ($clean !== '') {
                $cleanDetected[] = $clean;
            }
        }

        $lookup = [];

        foreach ($this->aliasesFor($sourceSystem, $entityType) as $field => $aliases) {
            foreach ($aliases as $alias) {
                $normalized = $this->normalizeHeader($alias);

                if ($normalized !== '' && ! isset($lookup[$normalized])) {
                    $lookup[$normalized] = $field;
                }
            }
        }

        $mapping = [];
        $unmapped = [];

        foreach ($cleanDetected as $header) {
            $normalized = $this->normalizeHeader($header);
            $field = $lookup[$normalized] ?? null;

            if ($field !== null && ! array_key_exists($field, $mapping)) {
                $mapping[$field] = $header;
            } else {
                $unmapped[] = $header;
            }
        }

        $ordered = [];

        foreach ($this->canonicalFields($entityType) as $field) {
            if (array_key_exists($field, $mapping)) {
                $ordered[$field] = $mapping[$field];
            }
        }

        $missing = array_values(array_diff($this->requiredFields($entityType), array_keys($ordered)));

        return [
            'source_system' => $sourceSystem,
            'entity_type' => $entityType,
            'detected_headers' => $cleanDetected,
            'mapping' => $ordered,
            'mapped' => $ordered,
            'mapped_fields' => array_keys($ordered),
            'unmapped_headers' => $unmapped,
            'unmapped' => $unmapped,
            'missing_required_fields' => $missing,
            'missing_required' => $missing,
        ];
    }

    /**
     * Normalisasi nama header untuk pencocokan: BOM dibuang, lowercase, separator jadi spasi.
     */
    public function normalizeHeader(string $header): string
    {
        $header = $this->stripBom($header);
        $header = mb_strtolower(trim($header), 'UTF-8');
        $header = str_replace(['_', '-', '.', '/', '\\', '(', ')', '[', ']', ':'], ' ', $header);
        $header = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $header) ?? $header;
        $header = preg_replace('/\s+/u', ' ', $header) ?? $header;

        return trim($header);
    }

    /**
     * Normalisasi input column_mapping menjadi target_field => source_header.
     * Menerima dua arah: {target: header} maupun {header: target}.
     *
     * @param  array<int|string, mixed>  $mapping
     * @return array<string, string>
     */
    public function normalizeMapping(array $mapping, string $entityType): array
    {
        $fields = $this->canonicalFields($entityType);
        $normalized = [];

        foreach ($mapping as $key => $value) {
            if (! is_string($value)) {
                continue;
            }

            $keyString = trim((string) $key);
            $valueString = trim($value);

            if ($keyString === '' || $valueString === '') {
                continue;
            }

            if (in_array($keyString, $fields, true)) {
                $normalized[$keyString] = $valueString;
            } elseif (in_array($valueString, $fields, true)) {
                $normalized[$valueString] = $keyString;
            }
        }

        $ordered = [];

        foreach ($fields as $field) {
            if (isset($normalized[$field])) {
                $ordered[$field] = $normalized[$field];
            }
        }

        return $ordered;
    }

    /**
     * @return CatalogData
     */
    private function data(): array
    {
        if (self::$data === null) {
            /** @var CatalogData $data */
            $data = File::json(base_path(self::DATA_FILE), JSON_THROW_ON_ERROR);
            self::$data = $data;
        }

        return self::$data;
    }

    private function stripBom(string $value): string
    {
        return preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
    }
}
