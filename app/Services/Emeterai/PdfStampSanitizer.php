<?php

namespace App\Services\Emeterai;

use App\Exceptions\ApiErrorException;

/**
 * Sanitizer PDF e-Meterai (T7B2-PR4, #1623): fail-closed terhadap berkas berbahaya.
 *
 * PDF sumber dan hasil meterai wajib berstruktur PDF valid (`%PDF-1.x`/`%PDF-2.x` dan `%%EOF`),
 * berukuran di bawah batas, serta bebas token aktif berbahaya (enkripsi, JavaScript, aksi
 * otomatis, lampiran tertanam, XFA, RichMedia). Escape nama heksadesimal PDF (`#4A#53`)
 * dinormalisasi lebih dulu agar tidak menyamarkan token seperti `/JS`.
 */
final class PdfStampSanitizer
{
    public const MAX_SOURCE_BYTES = 10 * 1024 * 1024;

    public const MAX_STAMPED_BYTES = 15 * 1024 * 1024;

    /** Batas panjang base64 (20 MB) diperiksa SEBELUM decoding agar payload raksasa gagal murah. */
    public const MAX_STAMPED_BASE64_LENGTH = 20_971_520;

    /**
     * @var list<string>
     */
    private const DANGEROUS_TOKENS = [
        '/Encrypt',
        '/JavaScript',
        '/JS',
        '/Launch',
        '/EmbeddedFile',
        '/EmbeddedFiles',
        '/RichMedia',
        '/XFA',
        '/AA',
        '/OpenAction',
        '/ObjStm',
        '/URI',
        '/GoToR',
        '/GoToE',
        '/SubmitForm',
        '/ImportData',
    ];

    public function assertSafeSourcePdf(string $content): void
    {
        $this->assertSafePdf($content, self::MAX_SOURCE_BYTES);
    }

    public function assertSafeStampedPdf(string $content): void
    {
        $this->assertSafePdf($content, self::MAX_STAMPED_BYTES);
    }

    public function decodeAndAssertSafeStampedPdf(string $base64): string
    {
        if ($base64 === '' || strlen($base64) > self::MAX_STAMPED_BASE64_LENGTH) {
            throw $this->unsafe();
        }

        $decoded = base64_decode($base64, true);

        if ($decoded === false || $decoded === '') {
            throw $this->unsafe();
        }

        $this->assertSafeStampedPdf($decoded);

        return $decoded;
    }

    private function assertSafePdf(string $content, int $maxBytes): void
    {
        if ($content === '' || strlen($content) > $maxBytes) {
            throw $this->unsafe();
        }

        if (! str_starts_with($content, '%PDF-1.') && ! str_starts_with($content, '%PDF-2.')) {
            throw $this->unsafe();
        }

        if (! str_contains(substr($content, -2048), '%%EOF')) {
            throw $this->unsafe();
        }

        $normalized = preg_replace_callback(
            '/#([0-9A-Fa-f]{2})/',
            static fn (array $matches): string => chr((int) hexdec($matches[1])),
            $content,
        );

        if ($normalized === null) {
            throw $this->unsafe();
        }

        foreach (self::DANGEROUS_TOKENS as $token) {
            if (str_contains($normalized, $token)) {
                throw $this->unsafe();
            }
        }
    }

    private function unsafe(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'emeterai.unsafe_pdf_content', 'emeterai.unsafe_pdf_content');
    }
}
