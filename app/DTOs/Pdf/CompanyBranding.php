<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Identitas perusahaan penerbit pada kop PDF. `logoDataUri` null berarti template menampilkan monogram. Data penanda
 * tangan hanya terisi bila pemanggil memintanya; `signatureDataUri` null berarti ruang di atas garis kosong untuk
 * ditandatangani manual.
 */
final readonly class CompanyBranding
{
    public function __construct(
        public string $name,
        public string $monogram,
        public ?string $logoDataUri = null,
        public ?string $legalName = null,
        public ?string $address = null,
        public ?string $phone = null,
        public ?string $email = null,
        public ?string $taxId = null,
        public ?string $website = null,
        public ?string $signerName = null,
        public ?string $signerTitle = null,
        public ?string $signatureDataUri = null,
    ) {}
}
