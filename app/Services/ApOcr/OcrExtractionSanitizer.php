<?php

namespace App\Services\ApOcr;

use App\Exceptions\ApiErrorException;
use Illuminate\Support\Str;

/**
 * Sanitizer payload ekstraksi OCR (T8A-PR3a, #1646).
 *
 * Payload mentah dari OCR/vision model diperlakukan sebagai input tidak tepercaya:
 * - Hanya field yang di-allowlist yang dipertahankan; kunci seperti `account_id`,
 *   `supplier_id`, `status`, `match_status`, `tax_rule_id`, `bank_account*`, dan
 *   `journal_entry_id` dibuang (termasuk kunci asing lainnya).
 * - Semua field teks dinetralkan dari prefiks injeksi formula spreadsheet
 *   (`=`, `+`, `-`, `@`, tab, CR) dengan prefiks apostrof.
 * - Nominal/kuantitas divalidasi ketat sebagai string desimal (tanpa cast float)
 *   dan dinormalisasi ke 4 angka desimal memakai BCMath.
 * - Tanggal wajib berformat ISO `Y-m-d` yang valid.
 */
final class OcrExtractionSanitizer
{
    private const DECIMAL_PATTERN = '/\A\d{1,14}(?:\.\d{1,4})?\z/';

    private const ISO_DATE_PATTERN = '/\A(\d{4})-(\d{2})-(\d{2})\z/';

    private const MAX_TEXT_LENGTH = 255;

    private const MAX_LINE_ITEMS = 200;

    /**
     * @return array{
     *     vendor_name: string|null,
     *     npwp_hint: string|null,
     *     supplier_invoice_number: string|null,
     *     invoice_date: string|null,
     *     due_date: string|null,
     *     currency: string|null,
     *     subtotal: string|null,
     *     tax_amount: string|null,
     *     total: string|null,
     *     po_number?: string|null,
     *     supplier_code?: string|null,
     *     line_items: list<array{
     *         description: string|null,
     *         quantity: string|null,
     *         unit_price: string|null,
     *         amount: string|null,
     *         sku_hint: string|null
     *     }>
     * }
     */
    public function sanitize(mixed $payload): array
    {
        if (! is_array($payload)) {
            throw $this->invalidPayload();
        }

        $result = [
            'vendor_name' => $this->sanitizeText($payload['vendor_name'] ?? null, self::MAX_TEXT_LENGTH),
            'npwp_hint' => $this->sanitizeText($payload['npwp_hint'] ?? null, 64),
            'supplier_invoice_number' => $this->sanitizeText($payload['supplier_invoice_number'] ?? null, 120),
            'invoice_date' => $this->sanitizeDate($payload['invoice_date'] ?? null),
            'due_date' => $this->sanitizeDate($payload['due_date'] ?? null),
            'currency' => $this->sanitizeText($payload['currency'] ?? null, 10),
            'subtotal' => $this->sanitizeDecimal($payload['subtotal'] ?? null),
            'tax_amount' => $this->sanitizeDecimal($payload['tax_amount'] ?? null),
            'total' => $this->sanitizeDecimal($payload['total'] ?? null),
            'line_items' => $this->sanitizeLineItems($payload['line_items'] ?? null),
        ];

        // `po_number` hanya dipertahankan bila dikirim driver; klien lama tanpa kunci ini
        // mempertahankan bentuk payload lama (tanpa kunci tambahan).
        if (array_key_exists('po_number', $payload)) {
            $result['po_number'] = $this->sanitizeText($payload['po_number'], 80);
        }

        if (array_key_exists('supplier_code', $payload)) {
            $result['supplier_code'] = $this->sanitizeText($payload['supplier_code'], 80);
        }

        return $result;
    }

    private function sanitizeText(mixed $value, int $maxLength): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw $this->invalidPayload();
        }

        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', (string) $value) ?? '';
        $text = trim($text);

        if ($text === '') {
            return null;
        }

        if (preg_match('/\A[\s]*[=+\-@]|\A[\t\r\n]/', $text) === 1) {
            $text = "'" . $text;
        }

        return Str::limit($text, $maxLength, '');
    }

    private function sanitizeDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value)) {
            throw $this->invalidPayload();
        }

        $date = trim($value);

        if ($date === '') {
            return null;
        }

        if (preg_match(self::ISO_DATE_PATTERN, $date, $matches) !== 1) {
            throw $this->invalidPayload();
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];

        if (! checkdate($month, $day, $year)) {
            throw $this->invalidPayload();
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private function sanitizeDecimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            throw $this->invalidPayload();
        }

        $decimal = trim($value);

        if ($decimal === '') {
            return null;
        }

        if (preg_match(self::DECIMAL_PATTERN, $decimal) !== 1) {
            throw $this->invalidPayload();
        }

        return bcadd($decimal, '0', 4);
    }

    /**
     * @return list<array{
     *     description: string|null,
     *     quantity: string|null,
     *     unit_price: string|null,
     *     amount: string|null,
     *     sku_hint: string|null
     * }>
     */
    private function sanitizeLineItems(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if (! is_array($value) || ! array_is_list($value)) {
            throw $this->invalidPayload();
        }

        if (count($value) > self::MAX_LINE_ITEMS) {
            throw $this->invalidPayload();
        }

        $items = [];

        foreach ($value as $item) {
            if (! is_array($item)) {
                throw $this->invalidPayload();
            }

            $items[] = [
                'description' => $this->sanitizeText($item['description'] ?? null, self::MAX_TEXT_LENGTH),
                'quantity' => $this->sanitizeDecimal($item['quantity'] ?? null),
                'unit_price' => $this->sanitizeDecimal($item['unit_price'] ?? null),
                'amount' => $this->sanitizeDecimal($item['amount'] ?? null),
                'sku_hint' => $this->sanitizeText($item['sku_hint'] ?? null, 80),
            ];
        }

        return $items;
    }

    private function invalidPayload(): ApiErrorException
    {
        return ApiErrorException::translated(422, 'ap_ocr.invalid_payload', 'ap_ocr.invalid_payload');
    }
}
