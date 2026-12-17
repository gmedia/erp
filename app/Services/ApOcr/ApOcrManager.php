<?php

namespace App\Services\ApOcr;

use App\Exceptions\ApiErrorException;
use App\Services\Emeterai\PdfStampSanitizer;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Manajer sekaligus registry driver AP OCR (T8A-PR3a, #1646).
 *
 * Driver dipilih dari `config('ap_ocr.driver')` dan seluruh implementasi
 * dikonsolidasikan di kelas ini agar permukaan modul tetap kecil; setiap
 * ekstraksi mengembalikan payload yang sudah disanitasi. `driver()` menghasilkan
 * instance baru yang terikat pada nama driver sehingga kontrak
 * {@see ApOcrDriverInterface} tetap dapat dipakai sebagai strategi.
 */
final class ApOcrManager implements ApOcrDriverInterface
{
    public const DRIVER_DISABLED = 'disabled';

    public const DRIVER_DETERMINISTIC_PDF_TEXT = 'deterministic_pdf_text';

    public const DRIVER_OPENAI_COMPATIBLE_VISION = 'openai_compatible_vision';

    public const DRIVER_FAKE = 'fake';

    public const MAX_PAGES = 10;

    public const MAX_TEXT_BYTES = 262144;

    /** @var list<string> */
    private const SUPPORTED_DRIVERS = [
        self::DRIVER_DISABLED,
        self::DRIVER_DETERMINISTIC_PDF_TEXT,
        self::DRIVER_OPENAI_COMPATIBLE_VISION,
        self::DRIVER_FAKE,
    ];

    private const MAX_LINE_ITEMS = 200;

    private const MAX_TEXT_DOCUMENT_BYTES = 262144;

    public function __construct(
        private readonly OnPremiseEndpointUrlGuard $endpointGuard,
        private readonly OcrExtractionSanitizer $sanitizer,
        private readonly PdfStampSanitizer $pdfSanitizer,
        private readonly ?string $driverName = null,
    ) {}

    public function driver(?string $name = null): ApOcrDriverInterface
    {
        $requested = $this->normalizeDriverName($name ?? (string) config('ap_ocr.driver', self::DRIVER_DISABLED));

        if (! in_array($requested, self::SUPPORTED_DRIVERS, true)) {
            throw ApiErrorException::translated(422, 'ap_ocr.driver_unsupported', 'ap_ocr.driver_unsupported');
        }

        return new self($this->endpointGuard, $this->sanitizer, $this->pdfSanitizer, $requested);
    }

    public function name(): string
    {
        return $this->normalizeDriverName(
            $this->driverName ?? (string) config('ap_ocr.driver', self::DRIVER_DISABLED),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function extract(string $content, string $mimeType, string $originalName = ''): array
    {
        return match ($this->name()) {
            self::DRIVER_DISABLED => throw ApiErrorException::translated(
                422,
                'ap_ocr.driver_disabled',
                'ap_ocr.driver_disabled',
            ),
            self::DRIVER_DETERMINISTIC_PDF_TEXT => $this->sanitizer->sanitize(
                $this->parseInvoice($this->plainText($content)),
            ),
            self::DRIVER_OPENAI_COMPATIBLE_VISION => $this->extractVision($content, $mimeType, $originalName),
            self::DRIVER_FAKE => $this->extractFake(),
            default => throw ApiErrorException::translated(
                422,
                'ap_ocr.driver_unsupported',
                'ap_ocr.driver_unsupported',
            ),
        };
    }

    private function normalizeDriverName(string $name): string
    {
        $normalized = strtolower(trim($name));

        return $normalized === '' ? self::DRIVER_DISABLED : $normalized;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractFake(): array
    {
        return $this->sanitizer->sanitize([
            'vendor_name' => 'PT Sumber Makmur Abadi',
            'npwp_hint' => '01.234.567.8-901.000',
            'supplier_invoice_number' => 'INV/2026/04/0001',
            'invoice_date' => '2026-04-10',
            'due_date' => '2026-05-10',
            'currency' => 'IDR',
            'subtotal' => '1500000.00',
            'tax_amount' => '165000.00',
            'total' => '1665000.00',
            'line_items' => [
                [
                    'description' => 'Kertas HVS A4 80gsm',
                    'quantity' => '10',
                    'unit_price' => '150000.00',
                    'amount' => '1500000.00',
                    'sku_hint' => 'KRT-A4-80',
                ],
            ],
        ]);
    }

    /**
     * Ekstrak teks polos PDF yang sudah lolos guard keamanan.
     */
    private function plainText(string $content): string
    {
        try {
            $this->pdfSanitizer->assertSafeSourcePdf($content);
        } catch (ApiErrorException) {
            throw $this->unsafe();
        }

        $pageCount = preg_match_all('/\/Type\s*\/Page\b/', $content);

        if ($pageCount !== false && $pageCount > self::MAX_PAGES) {
            throw $this->unsafe();
        }

        if (preg_match('/\/Count\s+(\d+)/', $content, $countMatch) === 1 && (int) $countMatch[1] > self::MAX_PAGES) {
            throw $this->unsafe();
        }

        return $this->extractStreamText($content);
    }

    private function extractStreamText(string $content): string
    {
        $text = '';
        $decompressedBytes = 0;
        $offset = 0;

        while (($streamPos = strpos($content, 'stream', $offset)) !== false) {
            $before = $streamPos > 0 ? $content[$streamPos - 1] : '';

            if ($before !== '' && (ctype_alnum($before) || $before === '_')) {
                $offset = $streamPos + 6;

                continue;
            }

            $dataStart = $streamPos + 6;

            if (($content[$dataStart] ?? '') === "\r") {
                $dataStart++;
            }

            if (($content[$dataStart] ?? '') === "\n") {
                $dataStart++;
            }

            $end = strpos($content, 'endstream', $dataStart);

            if ($end === false) {
                break;
            }

            $raw = substr($content, $dataStart, $end - $dataStart);
            $header = $this->streamHeader($content, $streamPos);
            $offset = $end + 9;
            $hasFilter = preg_match('/\/Filter\b/', $header) === 1;
            $isFlate = preg_match('/\/FlateDecode\b/', $header) === 1;

            if ($hasFilter && ! $isFlate) {
                continue;
            }

            if ($isFlate) {
                $remaining = self::MAX_TEXT_BYTES - $decompressedBytes;
                $decoded = @gzuncompress($raw, $remaining + 1);

                if ($decoded === false) {
                    $decoded = @gzinflate($raw, $remaining + 1);
                }

                if ($decoded === false) {
                    throw $this->unsafe();
                }
            } else {
                $decoded = $raw;
            }

            $decompressedBytes += strlen($decoded);

            if ($decompressedBytes > self::MAX_TEXT_BYTES) {
                throw $this->unsafe();
            }

            $text .= $this->parseContentStream($decoded) . "\n";

            if (strlen($text) > self::MAX_TEXT_BYTES) {
                throw $this->unsafe();
            }
        }

        return trim($text);
    }

    private function streamHeader(string $content, int $streamPos): string
    {
        $prefix = substr($content, 0, $streamPos);
        $objectPos = strrpos($prefix, 'obj');

        if ($objectPos !== false) {
            return substr($prefix, $objectPos);
        }

        return substr($prefix, max(0, strlen($prefix) - 1024));
    }

    private function parseContentStream(string $stream): string
    {
        $length = strlen($stream);
        $output = '';
        $index = 0;

        while ($index < $length) {
            $char = $stream[$index];

            if ($char === '(') {
                [$literal, $index] = $this->readLiteralString($stream, $index);
                $output .= $literal . ' ';

                continue;
            }

            if ($char === '%') {
                $newline = strpos($stream, "\n", $index);
                $index = $newline === false ? $length : $newline + 1;

                continue;
            }

            if ($char === '<' && ($stream[$index + 1] ?? '') === '<') {
                $index += 2;

                continue;
            }

            if ($char === '>' && ($stream[$index + 1] ?? '') === '>') {
                $index += 2;

                continue;
            }

            if (in_array($char, ['<', '>', '[', ']', '/', ')'], true)) {
                $index++;

                continue;
            }

            if (ctype_space($char)) {
                $index++;

                continue;
            }

            $start = $index;

            while (
                $index < $length
                && ! ctype_space($stream[$index])
                && ! in_array($stream[$index], ['(', ')', '<', '>', '[', ']', '/', '%'], true)
            ) {
                $index++;
            }

            $token = substr($stream, $start, $index - $start);

            if (in_array($token, ['Td', 'TD', 'T*', 'ET', "'", '"'], true)) {
                $output .= "\n";
            }

            if ($token === 'Tj' || $token === 'TJ') {
                $output .= ' ';
            }
        }

        $lines = preg_split('/\R/u', $output) ?: [];
        $clean = [];

        foreach ($lines as $line) {
            $normalized = trim(preg_replace('/[ \t]+/u', ' ', $line) ?? '');

            if ($normalized !== '') {
                $clean[] = $normalized;
            }
        }

        return implode("\n", $clean);
    }

    /**
     * @return array{0: string, 1: int}
     */
    private function readLiteralString(string $stream, int $start): array
    {
        $length = strlen($stream);
        $index = $start + 1;
        $depth = 1;
        $result = '';
        $escapes = [
            'n' => "\n",
            'r' => "\r",
            't' => "\t",
            'b' => "\b",
            'f' => "\f",
            '(' => '(',
            ')' => ')',
            '\\' => '\\',
        ];

        while ($index < $length && $depth > 0) {
            $char = $stream[$index];

            if ($char === '\\') {
                $index++;

                if ($index >= $length) {
                    break;
                }

                $next = $stream[$index];

                if (isset($escapes[$next])) {
                    $result .= $escapes[$next];
                    $index++;

                    continue;
                }

                if ($next === "\r" || $next === "\n") {
                    if ($next === "\r" && ($stream[$index + 1] ?? '') === "\n") {
                        $index++;
                    }

                    $index++;

                    continue;
                }

                if (ctype_digit($next)) {
                    $octal = $next;
                    $index++;

                    for ($digits = 0; $digits < 2 && $index < $length; $digits++) {
                        if (! ctype_digit($stream[$index]) || $stream[$index] > '7') {
                            break;
                        }

                        $octal .= $stream[$index];
                        $index++;
                    }

                    $result .= chr(octdec($octal) & 0xFF);

                    continue;
                }

                $result .= $next;
                $index++;

                continue;
            }

            if ($char === '(') {
                $depth++;
                $result .= '(';
                $index++;

                continue;
            }

            if ($char === ')') {
                $depth--;

                if ($depth > 0) {
                    $result .= ')';
                }

                $index++;

                continue;
            }

            $result .= $char;
            $index++;
        }

        return [$result, $index];
    }

    /**
     * @return array<string, mixed>
     */
    private function parseInvoice(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $currency = $this->firstMatch('/(?:Currency|Mata\s*Uang)\s*[:\-]?\s*([A-Z]{3})/i', $text);

        if ($currency === null && preg_match('/\bIDR\b/i', $text) === 1) {
            $currency = 'IDR';
        }

        return [
            'vendor_name' => $this->firstMatch('/(?:Vendor|Supplier|Penjual|Nama\s*Pemasok)\s*[:\-]?\s*([^\r\n]{1,150})/i', $text),
            'npwp_hint' => $this->firstMatch('/(?:NPWP)\s*[:\-]?\s*([0-9][0-9.\- ]{10,24})/i', $text),
            'supplier_invoice_number' => $this->firstMatch(
                '/(?:Invoice\s*(?:No|Number|#)|No\.?\s*Faktur|Nomor\s*Faktur)\s*[:\-]?\s*([A-Za-z0-9][A-Za-z0-9\/._-]{0,80})/i',
                $text,
            ),
            'invoice_date' => $this->parseDate($this->firstMatch(
                '/(?:Tanggal(?:\s*Invoice)?|Invoice\s*Date|Date)\s*[:\-]?\s*(\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4})/i',
                $text,
            )),
            'due_date' => $this->parseDate($this->firstMatch(
                '/(?:Jatuh\s*Tempo|Due\s*Date)\s*[:\-]?\s*(\d{4}-\d{2}-\d{2}|\d{1,2}[\/\-.]\d{1,2}[\/\-.]\d{2,4})/i',
                $text,
            )),
            'currency' => $currency,
            'subtotal' => $this->parseAmount($this->firstMatch(
                '/(?:Subtotal|Sub\s*Total|DPP|Dasar\s*Pengenaan\s*Pajak)\s*[:\-]?\s*(?:Rp\.?\s*|IDR\s*)?([0-9][0-9.,]{0,20})/i',
                $text,
            )),
            'tax_amount' => $this->parseAmount($this->firstMatch(
                '/(?:PPN|VAT|Pajak|Tax)(?:\s*\(?\d+(?:[.,]\d+)?%\)?)?\s*[:\-]?\s*(?:Rp\.?\s*|IDR\s*)?([0-9][0-9.,]{0,20})/i',
                $text,
            )),
            'total' => $this->parseAmount($this->firstMatch(
                '/(?<!Sub)\b(?:Grand\s*Total|Total\s*Tagihan|Total)\b\s*[:\-]?\s*(?:Rp\.?\s*|IDR\s*)?([0-9][0-9.,]{0,20})/i',
                $text,
            )),
            'line_items' => $this->parseLineItems($text),
        ];
    }

    private function firstMatch(string $pattern, string $text): ?string
    {
        if (preg_match($pattern, $text, $matches) !== 1) {
            return null;
        }

        $value = trim((string) ($matches[1] ?? ''));

        return $value !== '' ? $value : null;
    }

    private function parseDate(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = trim($raw);

        if (preg_match('/\A(\d{4})-(\d{1,2})-(\d{1,2})\z/', $value, $matches) === 1) {
            $year = (int) $matches[1];
            $month = (int) $matches[2];
            $day = (int) $matches[3];
        } elseif (preg_match('/\A(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{2,4})\z/', $value, $matches) === 1) {
            $day = (int) $matches[1];
            $month = (int) $matches[2];
            $year = (int) $matches[3];

            if ($year < 100) {
                $year += 2000;
            }
        } else {
            return null;
        }

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function parseAmount(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $value = trim($raw);

        if ($value === '') {
            return null;
        }

        $value = preg_replace('/^(?:Rp\.?|IDR)\s*/i', '', $value) ?? $value;
        $value = str_replace(' ', '', $value);

        if ($value === '') {
            return null;
        }

        $hasComma = str_contains($value, ',');
        $hasDot = str_contains($value, '.');
        $commaPos = strrpos($value, ',');
        $dotPos = strrpos($value, '.');

        if ($hasComma && $hasDot) {
            if ($commaPos !== false && $dotPos !== false && $commaPos > $dotPos) {
                $value = str_replace(',', '.', str_replace('.', '', $value));
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif ($hasComma) {
            $parts = explode(',', $value);

            if (count($parts) === 2 && strlen($parts[1]) <= 4) {
                $value = $parts[0] . '.' . $parts[1];
            } else {
                $value = str_replace(',', '', $value);
            }
        } elseif ($hasDot && substr_count($value, '.') > 1) {
            $value = str_replace('.', '', $value);
        }

        if (preg_match('/\A\d{1,14}(?:\.\d{1,4})?\z/', $value) !== 1) {
            return null;
        }

        return $value;
    }

    /**
     * @return list<array{description: string, quantity: string, unit_price: string, amount: string}>
     */
    private function parseLineItems(string $text): array
    {
        $items = [];
        $lines = preg_split('/\R/u', $text) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);

            if ($line === '' || count($items) >= self::MAX_LINE_ITEMS) {
                continue;
            }

            if (preg_match(
                '/^(?:Invoice|No\.?\s*Faktur|Nomor\s*Faktur|Tanggal|Date|Jatuh\s*Tempo|Due\s*Date|NPWP|Vendor|Supplier|Penjual|Nama\s*Pemasok|Subtotal|Sub\s*Total|DPP|Dasar\s*Pengenaan\s*Pajak|PPN|VAT|Pajak|Tax|Total|Grand\s*Total|Deskripsi|Description|Qty|Jumlah|Harga|Amount)\b/i',
                $line,
            ) === 1) {
                continue;
            }

            if (preg_match(
                '/^(.+?)\s+(\d{1,9}(?:[.,]\d{1,4})?)\s+(?:x\s+)?(?:Rp\.?\s*|IDR\s*)?([0-9][0-9.,]*)\s+(?:=\s*)?(?:Rp\.?\s*|IDR\s*)?([0-9][0-9.,]*)$/i',
                $line,
                $matches,
            ) !== 1) {
                continue;
            }

            $description = trim($matches[1]);
            $quantity = $this->parseAmount($matches[2]);
            $unitPrice = $this->parseAmount($matches[3]);
            $amount = $this->parseAmount($matches[4]);

            if ($description === '' || $quantity === null || $unitPrice === null || $amount === null) {
                continue;
            }

            $items[] = [
                'description' => $description,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'amount' => $amount,
            ];
        }

        return $items;
    }

    /**
     * @return array<string, mixed>
     */
    private function extractVision(string $content, string $mimeType, string $originalName): array
    {
        if ($content === '') {
            throw ApiErrorException::translated(422, 'ap_ocr.invalid_payload', 'ap_ocr.invalid_payload');
        }

        $target = $this->endpointGuard->validate();
        $model = trim((string) config('ap_ocr.model', ''));

        if ($model === '') {
            throw ApiErrorException::translated(422, 'ap_ocr.driver_misconfigured', 'ap_ocr.driver_misconfigured');
        }

        $apiKey = trim((string) config('ap_ocr.api_key', ''));
        $normalizedMime = strtolower(trim($mimeType)) ?: 'application/octet-stream';
        $userContent = $this->buildVisionUserContent($content, $normalizedMime, $originalName);
        $timeoutTotal = max(1, (int) config('ap_ocr.timeout_total', 60));
        $timeoutConnect = max(1, (int) config('ap_ocr.timeout_connect', 5));
        $url = rtrim($target['url'], '/') . '/chat/completions';
        $request = Http::acceptJson()
            ->asJson()
            ->timeout($timeoutTotal)
            ->connectTimeout(min($timeoutConnect, $timeoutTotal))
            ->withOptions([
                'allow_redirects' => false,
                'curl' => $target['curl'],
            ]);

        if ($apiKey !== '') {
            $request = $request->withToken($apiKey);
        }

        try {
            $response = $request->post($url, [
                'model' => $model,
                'temperature' => 0,
                'messages' => [
                    [
                        'role' => 'system',
                        'content' => 'Extract supplier invoice data as strict JSON using only: vendor_name, npwp_hint, supplier_invoice_number, invoice_date, due_date, currency, subtotal, tax_amount, total, line_items. Never include account_id, supplier_id, status, match_status, tax_rule_id, bank_account, or journal_entry_id.',
                    ],
                    ['role' => 'user', 'content' => $userContent],
                ],
            ]);
        } catch (Throwable $exception) {
            Log::warning('ap_ocr.upstream_transport_error', [
                'message' => $this->redact($exception->getMessage(), $apiKey),
            ]);

            throw ApiErrorException::translated(502, 'ap_ocr.upstream_error', 'ap_ocr.upstream_error');
        }

        if (! $response->successful()) {
            Log::warning('ap_ocr.upstream_error', ['status' => $response->status()]);

            throw ApiErrorException::translated(502, 'ap_ocr.upstream_error', 'ap_ocr.upstream_error');
        }

        $payload = $response->json();

        if (! is_array($payload)) {
            throw ApiErrorException::translated(502, 'ap_ocr.upstream_error', 'ap_ocr.upstream_error');
        }

        $messageContent = $payload['choices'][0]['message']['content'] ?? null;

        if (is_array($messageContent)) {
            $parts = [];

            foreach ($messageContent as $part) {
                if (is_array($part) && isset($part['text']) && is_string($part['text'])) {
                    $parts[] = $part['text'];
                } elseif (is_string($part)) {
                    $parts[] = $part;
                }
            }

            $messageContent = implode('', $parts);
        }

        if (! is_string($messageContent) || trim($messageContent) === '') {
            throw ApiErrorException::translated(502, 'ap_ocr.upstream_error', 'ap_ocr.upstream_error');
        }

        return $this->sanitizer->sanitize($this->decodeVisionJson($messageContent));
    }

    /**
     * @return array<int, array<string, mixed>>|string
     */
    private function buildVisionUserContent(string $content, string $mimeType, string $originalName): array|string
    {
        $instruction = 'Extract the supplier invoice fields and return strict JSON only.';

        if (str_starts_with($mimeType, 'image/')) {
            return [
                ['type' => 'text', 'text' => $instruction],
                [
                    'type' => 'image_url',
                    'image_url' => ['url' => 'data:' . $mimeType . ';base64,' . base64_encode($content)],
                ],
            ];
        }

        if ($mimeType === 'application/pdf' || str_starts_with($content, '%PDF-')) {
            $documentText = $this->plainText($content);
            $header = $originalName !== '' ? "Document: {$originalName}\n" : '';

            return $instruction . "\n\n" . $header . $documentText;
        }

        $documentText = substr($content, 0, self::MAX_TEXT_DOCUMENT_BYTES);
        $header = $originalName !== '' ? "Document: {$originalName}\n" : '';

        return $instruction . "\n\n" . $header . $documentText;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeVisionJson(string $content): array
    {
        $trimmed = trim($content);

        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/is', $trimmed, $matches) === 1) {
            $trimmed = trim($matches[1]);
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            $start = strpos($trimmed, '{');
            $end = strrpos($trimmed, '}');

            if ($start !== false && $end !== false && $end > $start) {
                $decoded = json_decode(substr($trimmed, $start, $end - $start + 1), true);
            }
        }

        if (! is_array($decoded)) {
            throw ApiErrorException::translated(422, 'ap_ocr.invalid_payload', 'ap_ocr.invalid_payload');
        }

        return $decoded;
    }

    private function redact(string $text, string $apiKey): string
    {
        if ($apiKey === '') {
            return $text;
        }

        return str_replace($apiKey, '[redacted]', $text);
    }

    private function unsafe(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.unsafe_pdf_content', 'ap_ocr.unsafe_pdf_content');
    }
}
