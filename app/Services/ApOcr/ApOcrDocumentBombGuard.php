<?php

namespace App\Services\ApOcr;

use App\Exceptions\ApiErrorException;
use App\Services\Emeterai\PdfStampSanitizer;
use Illuminate\Support\Facades\Storage;

/**
 * Penjaga bom dokumen AP OCR (T8A-PR3b, #1650).
 *
 * Diperiksa SEBELUM {@see ApOcrManager::extract()} dipanggil dan sebelum decoding
 * raster/PDF berat apa pun:
 * - ukuran mentah wajib 1..10 MB;
 * - PDF wajib lolos {@see PdfStampSanitizer::assertSafeSourcePdf()}, jumlah halaman
 *   1..10, dan total teks hasil dekompresi stream <= 256 KB;
 * - gambar PNG/JPEG/WebP wajib punya header dimensi valid dengan sisi <= 6000 px
 *   dan luas <= 20 juta piksel (dibaca lewat `getimagesizefromstring`, tanpa decode
 *   piksel penuh).
 */
final class ApOcrDocumentBombGuard
{
    public const MAX_DOCUMENT_BYTES = 10 * 1024 * 1024;

    public const MAX_PDF_PAGES = 10;

    public const MAX_PDF_STREAMS = 500;

    public const MAX_PDF_TEXT_BYTES = 262144;

    public const MAX_IMAGE_DIMENSION = 6000;

    public const MAX_IMAGE_PIXELS = 20_000_000;

    /**
     * @var list<string>
     */
    private const IMAGE_MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public function __construct(private readonly PdfStampSanitizer $pdfSanitizer) {}

    public static function boundedStreamHeader(string $content, int $streamPos): string
    {
        $start = max(0, $streamPos - 2048);
        $window = substr($content, $start, $streamPos - $start);
        $objectPos = strrpos($window, 'obj');

        if ($objectPos === false) {
            return substr($window, max(0, strlen($window) - 1024));
        }

        return substr($window, $objectPos);
    }

    public static function maxDeclaredPageCount(string $bytes): int
    {
        $countMatches = [];
        $matches = preg_match_all('/\/Count\s+(\d+)/', $bytes, $countMatches);

        if ($matches === false || $matches === 0 || ! isset($countMatches[1]) || $countMatches[1] === []) {
            return 0;
        }

        return (int) max(array_map('intval', $countMatches[1]));
    }

    /**
     * Baca berkas sumber dari disk privat lalu jalankan seluruh guard sebelum decode.
     */
    public function readSafeSource(string $diskName, string $path, string $mimeType): string
    {
        $disk = Storage::disk($diskName);

        if (! $disk->exists($path)) {
            throw $this->invalidPayload();
        }

        $size = $disk->size($path);

        if ($size === 0) {
            throw $this->invalidPayload();
        }

        if ($size > self::MAX_DOCUMENT_BYTES) {
            throw $this->documentTooLarge();
        }

        $bytes = $disk->get($path);

        if (! is_string($bytes) || $bytes === '') {
            throw $this->invalidPayload();
        }

        $this->assertSafeBytes($bytes, $mimeType);

        return $bytes;
    }

    public function assertSafeBytes(string $bytes, string $mimeType): void
    {
        if ($bytes === '') {
            throw $this->invalidPayload();
        }

        if (strlen($bytes) > self::MAX_DOCUMENT_BYTES) {
            throw $this->documentTooLarge();
        }

        $mime = strtolower(trim($mimeType));

        if ($mime === 'application/pdf') {
            $this->assertSafePdf($bytes);

            return;
        }

        if (in_array($mime, self::IMAGE_MIMES, true)) {
            $this->assertSafeImage($bytes);

            return;
        }

        throw $this->invalidPayload();
    }

    private function assertSafePdf(string $bytes): void
    {
        try {
            $this->pdfSanitizer->assertSafeSourcePdf($bytes);
        } catch (ApiErrorException) {
            throw ApiErrorException::translated(422, 'ap_ocr.unsafe_pdf_content', 'ap_ocr.unsafe_pdf_content');
        }

        $pageCount = preg_match_all('/\/Type\s*\/Page\b/', $bytes);

        if ($pageCount === false || $pageCount === 0 || $pageCount > self::MAX_PDF_PAGES) {
            throw ApiErrorException::translated(422, 'ap_ocr.pdf_page_limit_exceeded', 'ap_ocr.pdf_page_limit_exceeded');
        }

        if (self::maxDeclaredPageCount($bytes) > self::MAX_PDF_PAGES) {
            throw ApiErrorException::translated(422, 'ap_ocr.pdf_page_limit_exceeded', 'ap_ocr.pdf_page_limit_exceeded');
        }

        $this->assertPdfTextWithinLimit($bytes);
    }

    private function assertPdfTextWithinLimit(string $bytes): void
    {
        $offset = 0;
        $totalDecompressed = 0;
        $streamCount = 0;
        $length = strlen($bytes);

        while (($streamPos = strpos($bytes, 'stream', $offset)) !== false) {
            $previous = $streamPos > 0 ? $bytes[$streamPos - 1] : '';

            if ($previous !== '' && (ctype_alnum($previous) || $previous === '_')) {
                $offset = $streamPos + 6;

                continue;
            }

            $streamCount++;

            if ($streamCount > self::MAX_PDF_STREAMS) {
                throw ApiErrorException::translated(422, 'ap_ocr.unsafe_pdf_content', 'ap_ocr.unsafe_pdf_content');
            }

            $dataStart = $streamPos + 6;

            if (($bytes[$dataStart] ?? '') === "\r") {
                $dataStart++;
            }

            if (($bytes[$dataStart] ?? '') === "\n") {
                $dataStart++;
            }

            $end = strpos($bytes, 'endstream', $dataStart);

            if ($end === false || $end > $length) {
                throw ApiErrorException::translated(422, 'ap_ocr.unsafe_pdf_content', 'ap_ocr.unsafe_pdf_content');
            }

            $raw = substr($bytes, $dataStart, $end - $dataStart);
            $header = self::boundedStreamHeader($bytes, $streamPos);
            $offset = $end + 9;
            $hasFilter = preg_match('/\/Filter\b/', $header) === 1;
            $isFlate = preg_match('/\/FlateDecode\b/', $header) === 1;

            if ($hasFilter && ! $isFlate) {
                continue;
            }

            $decoded = $isFlate ? $this->inflateWithinLimit($raw) : $raw;
            $totalDecompressed += strlen($decoded);

            if ($totalDecompressed > self::MAX_PDF_TEXT_BYTES) {
                throw ApiErrorException::translated(422, 'ap_ocr.pdf_text_limit_exceeded', 'ap_ocr.pdf_text_limit_exceeded');
            }
        }
    }

    private function inflateWithinLimit(string $raw): string
    {
        $fast = @gzuncompress($raw, self::MAX_PDF_TEXT_BYTES + 1);

        if (is_string($fast)) {
            return $this->assertTextLength($fast);
        }

        $fastRaw = @gzinflate($raw, self::MAX_PDF_TEXT_BYTES + 1);

        if (is_string($fastRaw)) {
            return $this->assertTextLength($fastRaw);
        }

        $candidate = $raw;

        if (str_ends_with($candidate, "\r\n")) {
            $candidate = substr($candidate, 0, -2);
        } elseif (str_ends_with($candidate, "\n") || str_ends_with($candidate, "\r")) {
            $candidate = substr($candidate, 0, -1);
        }

        foreach ([ZLIB_ENCODING_DEFLATE, ZLIB_ENCODING_RAW] as $encoding) {
            $output = $this->tryInflate($candidate, $encoding);

            if ($output !== null) {
                return $this->assertTextLength($output);
            }
        }

        throw ApiErrorException::translated(422, 'ap_ocr.unsafe_pdf_content', 'ap_ocr.unsafe_pdf_content');
    }

    private function tryInflate(string $raw, int $encoding): ?string
    {
        $context = @inflate_init($encoding);

        if ($context === false) {
            return null;
        }

        $output = '';
        $length = strlen($raw);
        $chunkSize = 1024;

        for ($offset = 0; $offset < $length; $offset += $chunkSize) {
            $chunk = substr($raw, $offset, $chunkSize);
            $mode = $offset + $chunkSize >= $length ? ZLIB_FINISH : ZLIB_SYNC_FLUSH;
            $part = @inflate_add($context, $chunk, $mode);

            if ($part === false) {
                return null;
            }

            $output .= $part;

            if (strlen($output) > self::MAX_PDF_TEXT_BYTES) {
                throw ApiErrorException::translated(422, 'ap_ocr.pdf_text_limit_exceeded', 'ap_ocr.pdf_text_limit_exceeded');
            }
        }

        return inflate_get_status($context) === ZLIB_STREAM_END ? $output : null;
    }

    private function assertTextLength(string $decoded): string
    {
        if (strlen($decoded) > self::MAX_PDF_TEXT_BYTES) {
            throw ApiErrorException::translated(422, 'ap_ocr.pdf_text_limit_exceeded', 'ap_ocr.pdf_text_limit_exceeded');
        }

        return $decoded;
    }

    private function assertSafeImage(string $bytes): void
    {
        $info = @getimagesizefromstring($bytes);

        if ($info === false) {
            throw ApiErrorException::translated(422, 'ap_ocr.image_dimensions_exceeded', 'ap_ocr.image_dimensions_exceeded');
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $mime = strtolower((string) $info['mime']);

        if (
            $width <= 0
            || $height <= 0
            || $width > self::MAX_IMAGE_DIMENSION
            || $height > self::MAX_IMAGE_DIMENSION
            || $width * $height > self::MAX_IMAGE_PIXELS
            || ! in_array($mime, self::IMAGE_MIMES, true)
        ) {
            throw ApiErrorException::translated(422, 'ap_ocr.image_dimensions_exceeded', 'ap_ocr.image_dimensions_exceeded');
        }
    }

    private function invalidPayload(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.invalid_payload', 'ap_ocr.invalid_payload');
    }

    private function documentTooLarge(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.document_too_large', 'ap_ocr.document_too_large');
    }
}
