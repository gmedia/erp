<?php

namespace App\Services\ApOcr;

/**
 * Kontrak driver ekstraksi AP OCR (T8A-PR3a, #1646).
 *
 * Setiap driver menerima konten dokumen mentah dan wajib mengembalikan payload
 * yang sudah lolos {@see OcrExtractionSanitizer}. Implementasi konkret dipilih
 * oleh {@see ApOcrManager} berdasarkan `config('ap_ocr.driver')`.
 */
interface ApOcrDriverInterface
{
    public function name(): string;

    /**
     * @return array<string, mixed>
     */
    public function extract(string $content, string $mimeType, string $originalName = ''): array;
}
