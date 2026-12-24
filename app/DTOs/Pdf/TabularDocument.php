<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Dokumen cetak yang kolom tabelnya ditentukan per jenis (surat jalan, bukti penerimaan). Seperti {@see BusinessDocument},
 * semua nilai sudah berupa teks terformat; template hanya menata dan meng-escape.
 *
 * @phpstan-import-type PdfField from BusinessDocument
 *
 * @phpstan-type PdfColumn array{label: string, width: int, numeric: bool}
 * @phpstan-type PdfCell array{text: string, detail: string|null}
 */
final readonly class TabularDocument
{
    /**
     * @param  list<PdfField>  $details
     * @param  list<PdfColumn>  $columns  lebar dalam persen; kolom nomor baris (5%) ditambahkan template
     * @param  list<list<PdfCell>>  $rows
     * @param  list<PdfField>  $totals
     * @param  PdfField|null  $grandTotal
     * @param  list<string>  $signatures
     * @param  int  $signerIndex  urutan kotak di `$signatures` milik perusahaan penerbit
     */
    public function __construct(
        public string $title,
        public string $number,
        public array $details,
        public string $partyLabel,
        public string $partyName,
        public ?string $partyAddress,
        public ?string $partyTaxId,
        public ?string $shipTo,
        public array $columns,
        public array $rows,
        public string $emptyText,
        public array $totals,
        public ?array $grandTotal,
        public ?string $notes,
        public array $signatures,
        public int $signerIndex,
    ) {}
}
