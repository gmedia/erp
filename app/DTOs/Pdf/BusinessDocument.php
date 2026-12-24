<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Dokumen bisnis yang siap cetak: semua nilai sudah berupa teks terformat, template hanya menata dan meng-escape.
 *
 * @phpstan-type PdfField array{label: string, value: string}
 * @phpstan-type PdfLine array{description: string, detail: string|null, quantity: string, unit: string, unit_price: string, discount: string, tax: string, line_total: string}
 */
final readonly class BusinessDocument
{
    /**
     * @param  list<PdfField>  $details
     * @param  list<PdfLine>  $lines
     * @param  list<PdfField>  $totals
     */
    public function __construct(
        public string $title,
        public string $number,
        public string $status,
        public array $details,
        public string $partyLabel,
        public string $partyName,
        public ?string $partyAddress,
        public ?string $partyTaxId,
        public ?string $shipTo,
        public array $lines,
        public array $totals,
        public string $grandTotal,
        public ?string $taxIncluded,
        public ?string $paymentTerms,
        public ?string $notes,
    ) {}
}
