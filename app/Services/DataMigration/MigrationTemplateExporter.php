<?php

namespace App\Services\DataMigration;

use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use ZipArchive;

/**
 * Ekspor template cutover CSV/XLSX (T7A-PR6, #1815).
 *
 * Header selalu berasal dari katalog {@see MigrationPresetRegistry} sehingga berkas
 * unduhan cocok 100% dengan `autoMapHeaders()`. Semua sel teks dinetralkan lewat
 * {@see SpreadsheetArchiveGuard::sanitizeCellString()} untuk mencegah formula injection,
 * dan kolom identifier ditulis sebagai teks eksplisit agar Excel tidak menghapus nol di depan.
 */
final class MigrationTemplateExporter
{
    public const FORMAT_CSV = 'csv';

    public const FORMAT_XLSX = 'xlsx';

    /**
     * @var list<string>
     */
    public const FORMATS = [self::FORMAT_CSV, self::FORMAT_XLSX];

    public const BUNDLE_README = 'README.txt';

    /**
     * @var array<string, string>
     */
    public const CONTENT_TYPES = [
        self::FORMAT_CSV => 'text/csv; charset=UTF-8',
        self::FORMAT_XLSX => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    ];

    private const BUNDLE_README_TEXT = <<<'TXT'
CUTOVER MIGRATION TEMPLATE BUNDLE
=================================

Import the 8 templates strictly in this order:
  01-customers
  02-suppliers
  03-products
  04-gl_opening_balances
  05-open_ar_invoices
  06-open_ap_bills
  07-opening_inventory
  08-fixed_assets

Import 04-gl_opening_balances before 05-open_ar_invoices, 06-open_ap_bills,
07-opening_inventory, and 08-fixed_assets.

BRANCH REFERENCES
-----------------
- branch_code is optional for master entities 01..03 (customers, suppliers, products).
- branch_code is REQUIRED for all 5 financial entities 04..08 (gl_opening_balances,
  open_ar_invoices, open_ap_bills, opening_inventory, fixed_assets).
- branch_code accepts the branch id, name, or ulid. Prefer ulid or id when branch names collide.
- Load valid values from GET /api/data-migration/references or the References panel in the
  cutover UI.

PLACEHOLDERS TO REPLACE
-----------------------
- The sample warehouse_code=GD-UTAMA in 07-opening_inventory is a placeholder; replace it with
  a real warehouse code from GET /api/data-migration/references.
- Blank branch_code values in the sample rows are placeholders; replace them with real branch
  references for financial entities 04..08 (and optionally for master entities 01..03).
TXT;

    /**
     * Field identifier yang wajib ditulis sebagai teks eksplisit di XLSX.
     *
     * @var list<string>
     */
    private const IDENTIFIER_FIELDS = [
        'code',
        'sku',
        'barcode',
        'phone',
        'tax_id',
        'npwp',
        'invoice_number',
        'bill_number',
        'account_code',
        'branch_code',
        'warehouse_code',
        'customer_code',
        'supplier_code',
        'product_code',
        'asset_code',
        'tax_invoice_number',
        'bin_code',
    ];

    /**
     * Satu baris contoh netral per entity (tanpa placeholder terlarang).
     * `branch_code` sengaja kosong karena harus cocok dengan id/nama/ULID cabang nyata.
     * Tiap entity disimpan sebagai spesifikasi `key=value` dipisah `|` agar ringkas.
     *
     * @var array<string, string>
     */
    private const SAMPLE_ROWS = [
        'customers' => 'customer_code=CUST-0001|name=PT Sinar Mandiri|email=keuangan@example.com|phone=081234567890|address=Jl. Jenderal Sudirman No. 45|city=Jakarta Selatan|tax_id=01.234.567.8-901.000|branch_code=|credit_limit=50000000.00|is_active=1',
        'suppliers' => 'supplier_code=SUPP-0001|name=CV Karya Pratama|email=pengadaan@example.com|phone=081298765432|address=Jl. Ahmad Yani No. 18|city=Bandung|tax_id=02.345.678.9-012.000|branch_code=|is_active=1',
        'products' => 'product_code=PRD-0001|name=Kertas A4 80gsm|category_name=Alat Tulis Kantor|unit_name=Rim|barcode=8991234567890|cost_price=45000.00|selling_price=55000.00|tax_rate=11.00|is_active=1|branch_code=',
        'gl_opening_balances' => 'account_code=11110|account_name=Kas dan Bank|debit=1500000.00|credit=0.00|balance=1500000.00|branch_code=|currency_code=IDR|opening_date=2026-01-31',
        'open_ar_invoices' => 'invoice_number=INV-2026-0001|customer_code=CUST-0001|customer_name=PT Sinar Mandiri|invoice_date=2026-01-15|due_date=2026-02-14|total_amount=1500000.00|outstanding_amount=1500000.00|paid_amount=0.00|currency_code=IDR|branch_code=|description=Penjualan barang dagang|tax_invoice_number=010.000-26.00000001|exchange_rate=1.000000',
        'open_ap_bills' => 'bill_number=BILL-2026-0001|supplier_code=SUPP-0001|supplier_name=CV Karya Pratama|bill_date=2026-01-20|due_date=2026-02-19|total_amount=2250000.00|outstanding_amount=2250000.00|paid_amount=0.00|currency_code=IDR|branch_code=|description=Pembelian bahan baku|tax_invoice_number=010.000-26.00000002|exchange_rate=1.000000',
        'opening_inventory' => 'product_code=PRD-0001|warehouse_code=GD-UTAMA|bin_code=|lot_number=|serial_number=|quantity=25|unit_cost=45000.00|total_cost=1125000.00|unit_name=Rim|branch_code=|expiry_date=2027-01-31|currency_code=IDR',
        'fixed_assets' => 'asset_code=AST-0001|name=Laptop Operasional 14 Inci|category_name=Peralatan Kantor|acquisition_date=2025-06-15|acquisition_cost=12500000.00|accumulated_depreciation=1500000.00|useful_life_months=48|salvage_value=500000.00|branch_code=|location=Kantor Pusat|status=active',
    ];

    public function __construct(private readonly MigrationPresetRegistry $registry) {}

    /**
     * @return array{filename: string, content_type: string, body: string}
     */
    public function export(
        string $sourceSystem,
        string $entityType,
        string $format = self::FORMAT_CSV,
        bool $includeSample = false,
    ): array {
        $this->assertValidSourceSystem($sourceSystem);
        $this->assertValidEntityType($entityType);
        $this->assertValidFormat($format);

        $headers = $this->registry->catalog()['presets'][$sourceSystem][$entityType]['template_headers'];
        $rows = $includeSample ? [$this->sampleRowValues($entityType)] : [];
        $body = $format === self::FORMAT_CSV
            ? $this->renderCsv($headers, $rows)
            : $this->renderXlsx($headers, $rows, $this->columnTypes($entityType));

        return [
            'filename' => $this->filename($sourceSystem, $entityType, $format),
            'content_type' => self::CONTENT_TYPES[$format],
            'body' => $body,
        ];
    }

    /**
     * Ekspor bundel ZIP berisi 8 template terurut + README.txt.
     *
     * @return string Path berkas ZIP sementara; pemanggil wajib menghapusnya.
     */
    public function exportBundle(
        string $sourceSystem,
        string $format = self::FORMAT_CSV,
        bool $includeSample = false,
    ): string {
        $this->assertValidSourceSystem($sourceSystem);
        $this->assertValidFormat($format);

        $path = tempnam(sys_get_temp_dir(), 'migration-bundle-');

        if ($path === false) {
            throw new RuntimeException('Unable to allocate bundle temp file.');
        }

        $zip = new ZipArchive;
        $opened = $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if ($opened !== true) {
            @unlink($path);

            throw new RuntimeException('Unable to create template bundle archive.');
        }

        $completed = false;

        try {
            foreach (MigrationPresetRegistry::ENTITY_TYPES as $index => $entityType) {
                $export = $this->export($sourceSystem, $entityType, $format, $includeSample);
                $entry = sprintf('%02d-%s.%s', $index + 1, $entityType, $format);

                if (! $zip->addFromString($entry, $export['body'])) {
                    throw new RuntimeException('Unable to add bundle entry: ' . $entry);
                }
            }

            if (! $zip->addFromString(self::BUNDLE_README, self::BUNDLE_README_TEXT)) {
                throw new RuntimeException('Unable to add bundle README.');
            }

            if (! $zip->close()) {
                throw new RuntimeException('Unable to finalize template bundle archive.');
            }

            $completed = true;
        } finally {
            if (! $completed) {
                @$zip->close();
                @unlink($path);
            }
        }

        return $path;
    }

    public function bundleFilename(string $sourceSystem, string $format): string
    {
        $this->assertValidSourceSystem($sourceSystem);
        $this->assertValidFormat($format);

        return sprintf('cutover-%s-bundle-%s.zip', $sourceSystem, $format);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     */
    public function renderCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'w+b');

        if ($handle === false) {
            throw new RuntimeException('Unable to allocate CSV buffer.');
        }

        try {
            fputcsv($handle, $this->sanitizeHeaders($headers), ',', '"', '');

            foreach ($rows as $row) {
                fputcsv($handle, array_map($this->csvCell(...), $row), ',', '"', '');
            }

            rewind($handle);
            $contents = stream_get_contents($handle);

            return $contents === false ? '' : $contents;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  list<string>  $headers
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $columnTypes
     */
    public function renderXlsx(array $headers, array $rows, array $columnTypes = []): string
    {
        $spreadsheet = new Spreadsheet;

        try {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle('Template');

            foreach ($headers as $columnIndex => $header) {
                $sheet->setCellValueExplicit(
                    $this->coordinate($columnIndex, 1),
                    SpreadsheetArchiveGuard::sanitizeCellString($header),
                    DataType::TYPE_STRING,
                );
            }

            $lastColumn = max(1, count($headers));
            $sheet->getStyle('A1:' . Coordinate::stringFromColumnIndex($lastColumn) . '1')->getFont()->setBold(true);
            $sheet->freezePane('A2');

            // Format teks untuk seluruh kolom, supaya nol di depan (mis. nomor telepon) tidak hilang saat pengguna mengisi.
            foreach (array_keys($columnTypes, 'identifier', true) as $columnIndex) {
                $column = Coordinate::stringFromColumnIndex($columnIndex + 1);
                $sheet->getStyle("{$column}:{$column}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            }

            foreach ($rows as $rowIndex => $row) {
                $excelRow = $rowIndex + 2;

                foreach ($row as $columnIndex => $value) {
                    $this->writeXlsxCell(
                        $sheet,
                        $this->coordinate($columnIndex, $excelRow),
                        $value,
                        $columnTypes[$columnIndex] ?? 'string',
                    );
                }
            }

            for ($column = 1; $column <= $lastColumn; $column++) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
            }

            $path = tempnam(sys_get_temp_dir(), 'migration-template-');

            if ($path === false) {
                throw new RuntimeException('Unable to allocate XLSX temp file.');
            }

            try {
                (new Xlsx($spreadsheet))->save($path);
                $contents = file_get_contents($path);

                if ($contents === false) {
                    throw new RuntimeException('Unable to read generated XLSX file.');
                }

                return $contents;
            } finally {
                @unlink($path);
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @return list<string>
     */
    private function sampleRowValues(string $entityType): array
    {
        $samples = $this->parseSampleRow($entityType);
        $values = [];

        foreach ($this->registry->schemaFor($entityType) as $field) {
            $values[] = $samples[$field['field']] ?? '';
        }

        return $values;
    }

    /**
     * @return array<string, string>
     */
    private function parseSampleRow(string $entityType): array
    {
        $spec = self::SAMPLE_ROWS[$entityType] ?? '';
        $samples = [];

        foreach ($spec === '' ? [] : explode('|', $spec) as $pair) {
            $parts = explode('=', $pair, 2);

            if (count($parts) !== 2) {
                continue;
            }

            $samples[$parts[0]] = $parts[1];
        }

        return $samples;
    }

    /**
     * @return list<string>
     */
    private function columnTypes(string $entityType): array
    {
        $types = [];

        foreach ($this->registry->schemaFor($entityType) as $field) {
            $types[] = in_array($field['field'], self::IDENTIFIER_FIELDS, true)
                ? 'identifier'
                : $field['type'];
        }

        return $types;
    }

    /**
     * @param  list<string>  $headers
     * @return list<string>
     */
    private function sanitizeHeaders(array $headers): array
    {
        return array_map(
            static fn (string $header): string => SpreadsheetArchiveGuard::sanitizeCellString($header),
            $headers,
        );
    }

    private function csvCell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (! is_scalar($value)) {
            return '';
        }

        return SpreadsheetArchiveGuard::sanitizeCellString((string) $value);
    }

    private function writeXlsxCell(Worksheet $sheet, string $coordinate, mixed $value, string $type): void
    {
        if ($value === null) {
            $sheet->setCellValueExplicit($coordinate, '', DataType::TYPE_STRING);

            return;
        }

        if ($type === 'decimal' && $this->isNumericValue($value)) {
            $number = is_int($value) || is_float($value) ? $value : (float) trim((string) $value);
            $sheet->setCellValue($coordinate, $number);

            return;
        }

        $text = is_bool($value)
            ? ($value ? '1' : '0')
            : (is_scalar($value) ? (string) $value : '');

        $sheet->setCellValueExplicit(
            $coordinate,
            SpreadsheetArchiveGuard::sanitizeCellString($text),
            DataType::TYPE_STRING,
        );
    }

    private function isNumericValue(mixed $value): bool
    {
        if (is_int($value) || is_float($value)) {
            return is_finite((float) $value);
        }

        return is_string($value) && is_numeric(trim($value));
    }

    private function coordinate(int $zeroBasedColumn, int $row): string
    {
        return Coordinate::stringFromColumnIndex($zeroBasedColumn + 1) . $row;
    }

    private function filename(string $sourceSystem, string $entityType, string $format): string
    {
        return sprintf('cutover-%s-%s.%s', $sourceSystem, $entityType, $format);
    }

    private function assertValidSourceSystem(string $sourceSystem): void
    {
        if (! in_array($sourceSystem, MigrationPresetRegistry::SOURCE_SYSTEMS, true)) {
            throw new InvalidArgumentException('Unsupported source system: ' . $sourceSystem);
        }
    }

    private function assertValidEntityType(string $entityType): void
    {
        if (! in_array($entityType, MigrationPresetRegistry::ENTITY_TYPES, true)) {
            throw new InvalidArgumentException('Unsupported entity type: ' . $entityType);
        }
    }

    private function assertValidFormat(string $format): void
    {
        if (! in_array($format, self::FORMATS, true)) {
            throw new InvalidArgumentException('Unsupported template format: ' . $format);
        }
    }
}
