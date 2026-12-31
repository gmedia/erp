<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Laporan keuangan siap cetak. Seperti {@see BusinessDocument}, semua nilai sudah berupa teks terformat.
 *
 * @phpstan-import-type PdfField from BusinessDocument
 *
 * @phpstan-type ReportColumn array{label: string, kind: 'code'|'name'|'type'|'amount'|'percent', width?: float}
 * @phpstan-type ReportRow array{cells: list<string>, depth: int, style: 'account'|'group'|'total'|'grand'}
 * @phpstan-type ReportTable array{title: string, columns: list<ReportColumn>, rows: list<ReportRow>, empty: string|null, new_page: bool}
 */
final readonly class FinancialReportDocument
{
    /**
     * @param  string  $number  nama tahun fiskal, tampil di bawah judul dan di kaki halaman
     * @param  list<PdfField>  $details
     * @param  list<ReportTable>  $tables  lebar kolom dalam milimeter
     * @param  'portrait'|'landscape'  $orientation
     */
    public function __construct(
        public string $title,
        public string $number,
        public array $details,
        public ?string $note,
        public array $tables,
        public string $orientation,
    ) {}
}
