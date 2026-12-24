<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Slip gaji siap cetak. NIK, NPWP, dan nomor rekening di `partyFields` selalu tersamar (UU PDP).
 *
 * @phpstan-import-type PdfField from BusinessDocument
 *
 * @phpstan-type PayslipSection array{title: string, lines: list<PdfField>, total: PdfField}
 */
final readonly class PayslipDocument
{
    /**
     * @param  list<PdfField>  $details
     * @param  list<PdfField>  $partyFields
     * @param  list<PayslipSection>  $sections
     * @param  PdfField  $netPay
     * @param  PayslipSection|null  $employerContributions  ditanggung perusahaan, tidak memotong gaji
     */
    public function __construct(
        public string $title,
        public string $number,
        public array $details,
        public string $partyLabel,
        public string $partyName,
        public array $partyFields,
        public array $sections,
        public array $netPay,
        public ?array $employerContributions,
    ) {}
}
