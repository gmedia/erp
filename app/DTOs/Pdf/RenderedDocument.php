<?php

declare(strict_types=1);

namespace App\DTOs\Pdf;

/**
 * Hasil render satu dokumen: isi PDF beserta identitas yang dipakai respons unduhan dan email.
 */
final readonly class RenderedDocument
{
    public function __construct(
        public string $filename,
        public string $content,
        public string $title,
        public string $number,
        public string $companyName,
    ) {}
}
