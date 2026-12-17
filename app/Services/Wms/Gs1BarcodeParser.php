<?php

namespace App\Services\Wms;

/**
 * Parser barcode GS1-128 (T7C-PR3, #1583) yang identik dengan
 * `resources/js/components/wms/gs1-128.ts`.
 *
 * Input yang didukung:
 * - Prefix symbology `]C1` (opsional).
 * - Element string mentah dengan pemisah FNC1 `\x1D` untuk AI variabel.
 * - Human-readable interpretation (HRI) ber-tanda kurung, mis.
 *   `(01)08991234567891(17)270200(10)LOT-26A`.
 *
 * AI yang didukung: `00`, `01`, `02`, `10`, `11`, `12`, `13`, `15`, `17`,
 * `20`, `21`, `30`, `37`, dan internal `90`–`99`. GTIN-14/EAN-13 divalidasi
 * dengan check digit Mod-10; tanggal `YYMMDD` mendukung `YYMM00` (akhir bulan)
 * dengan aturan kabisat Gregorian.
 */
class Gs1BarcodeParser
{
    public const MAX_LENGTH = 255;

    public const GROUP_SEPARATOR = "\x1D";

    /**
     * @return array{
     *     valid: bool,
     *     error: string|null,
     *     format: string|null,
     *     symbology: string|null,
     *     gtin: string|null,
     *     gtin_13: string|null,
     *     sscc: string|null,
     *     lot_number: string|null,
     *     serial_number: string|null,
     *     expiry_date: string|null,
     *     best_before_date: string|null,
     *     production_date: string|null,
     *     quantity: int|null,
     *     quantity_ai: string|null,
     *     trade_item_count: int|null,
     *     elements: list<array{ai: string, value: string}>
     * }
     */
    public static function parse(string $input): array
    {
        $result = self::emptyResult();

        if ($input === '') {
            return self::failed($result, 'empty');
        }

        if (strlen($input) > self::MAX_LENGTH) {
            return self::failed($result, 'too_long');
        }

        $body = $input;

        if (str_starts_with($body, ']C1')) {
            $result['symbology'] = ']C1';
            $body = substr($body, 3);
        } elseif (str_starts_with($body, ']C')) {
            return self::failed($result, 'unsupported_symbology');
        }

        if ($body === '') {
            return self::failed($result, 'empty');
        }

        if (preg_match('/[^\x20-\x7E\x1D]/', $body) === 1) {
            return self::failed($result, 'invalid_character');
        }

        $isHri = str_starts_with($body, '(');
        $result['format'] = $isHri ? 'hri' : 'raw';

        $elements = $isHri ? self::parseHri($body) : self::parseRaw($body);

        if (is_string($elements)) {
            return self::failed($result, $elements);
        }

        if ($elements === []) {
            return self::failed($result, 'empty');
        }

        $result['elements'] = $elements;
        $fields = self::extractFields($elements);

        if (is_string($fields)) {
            return self::failed($result, $fields);
        }

        $result = array_merge($result, $fields);
        $result['valid'] = true;

        return $result;
    }

    /**
     * @return array{
     *     valid: bool,
     *     error: string|null,
     *     format: string|null,
     *     symbology: string|null,
     *     gtin: string|null,
     *     gtin_13: string|null,
     *     sscc: string|null,
     *     lot_number: string|null,
     *     serial_number: string|null,
     *     expiry_date: string|null,
     *     best_before_date: string|null,
     *     production_date: string|null,
     *     quantity: int|null,
     *     quantity_ai: string|null,
     *     trade_item_count: int|null,
     *     elements: list<array{ai: string, value: string}>
     * }|null
     */
    public static function tryParse(string $input): ?array
    {
        $result = self::parse($input);

        return $result['valid'] ? $result : null;
    }

    public static function isValid(string $input): bool
    {
        return self::parse($input)['valid'];
    }

    /**
     * Validasi check digit Mod-10 GS1 (GTIN-14, EAN-13, SSCC).
     */
    public static function isValidGs1CheckDigit(string $digits): bool
    {
        if (preg_match('/^\d{2,}$/', $digits) !== 1) {
            return false;
        }

        $body = substr($digits, 0, -1);
        $expected = (int) substr($digits, -1);
        $sum = 0;
        $weight = 3;

        for ($i = strlen($body) - 1; $i >= 0; $i--) {
            $sum += ((int) $body[$i]) * $weight;
            $weight = $weight === 3 ? 1 : 3;
        }

        return ((10 - ($sum % 10)) % 10) === $expected;
    }

    /**
     * Normalisasi GTIN-14 atau EAN-13 menjadi GTIN-14 14 digit; null bila bukan numerik valid.
     */
    public static function normalizeGtin14(string $code): ?string
    {
        $code = trim($code);

        if (preg_match('/^\d{14}$/', $code) === 1) {
            return self::isValidGs1CheckDigit($code) ? $code : null;
        }

        if (preg_match('/^\d{13}$/', $code) === 1) {
            $gtin = '0' . $code;

            return self::isValidGs1CheckDigit($gtin) ? $gtin : null;
        }

        return null;
    }

    /**
     * Tanggal GS1 `YYMMDD` / `YYMM00` -> ISO `YYYY-MM-DD`; null bila tidak valid.
     */
    public static function parseDate(string $value): ?string
    {
        if (preg_match('/^\d{6}$/', $value) !== 1) {
            return null;
        }

        $yearPart = (int) substr($value, 0, 2);
        $month = (int) substr($value, 2, 2);
        $day = (int) substr($value, 4, 2);

        if ($month < 1 || $month > 12) {
            return null;
        }

        $year = $yearPart >= 50 ? 1900 + $yearPart : 2000 + $yearPart;
        $leap = ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
        $daysInMonth = [31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31][$month - 1];

        if ($day === 0) {
            $day = $daysInMonth;
        } elseif ($day < 1 || $day > $daysInMonth) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * @return array{
     *     valid: bool,
     *     error: string|null,
     *     format: string|null,
     *     symbology: string|null,
     *     gtin: string|null,
     *     gtin_13: string|null,
     *     sscc: string|null,
     *     lot_number: string|null,
     *     serial_number: string|null,
     *     expiry_date: string|null,
     *     best_before_date: string|null,
     *     production_date: string|null,
     *     quantity: int|null,
     *     quantity_ai: string|null,
     *     trade_item_count: int|null,
     *     elements: list<array{ai: string, value: string}>
     * }
     */
    private static function emptyResult(): array
    {
        return [
            'valid' => false,
            'error' => null,
            'format' => null,
            'symbology' => null,
            'gtin' => null,
            'gtin_13' => null,
            'sscc' => null,
            'lot_number' => null,
            'serial_number' => null,
            'expiry_date' => null,
            'best_before_date' => null,
            'production_date' => null,
            'quantity' => null,
            'quantity_ai' => null,
            'trade_item_count' => null,
            'elements' => [],
        ];
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function failed(array $result, string $error): array
    {
        $result['valid'] = false;
        $result['error'] = $error;

        return $result;
    }

    /**
     * @return array{type: 'fixed'|'variable', length: int}|null
     */
    private static function aiRule(string $ai): ?array
    {
        return match ($ai) {
            '00' => ['type' => 'fixed', 'length' => 18],
            '01' => ['type' => 'fixed', 'length' => 14],
            '02' => ['type' => 'fixed', 'length' => 14],
            '11', '12', '13', '15', '17' => ['type' => 'fixed', 'length' => 6],
            '20' => ['type' => 'fixed', 'length' => 2],
            '10', '21' => ['type' => 'variable', 'length' => 20],
            '30', '37' => ['type' => 'variable', 'length' => 8],
            '90' => ['type' => 'variable', 'length' => 30],
            default => preg_match('/^9[1-9]$/', $ai) === 1
                ? ['type' => 'variable', 'length' => 90]
                : null,
        };
    }

    /**
     * @return list<array{ai: string, value: string}>|string
     */
    private static function parseHri(string $body): array|string
    {
        $body = str_replace(self::GROUP_SEPARATOR, '', $body);
        $length = strlen($body);
        $offset = 0;
        $elements = [];

        while ($offset < $length) {
            if ($body[$offset] !== '(') {
                return 'malformed_hri';
            }

            $close = strpos($body, ')', $offset + 1);

            if ($close === false) {
                return 'malformed_hri';
            }

            $ai = substr($body, $offset + 1, $close - $offset - 1);

            if (preg_match('/^\d{2,4}$/', $ai) !== 1) {
                return 'malformed_hri';
            }

            $rule = self::aiRule($ai);

            if ($rule === null) {
                return 'invalid_ai';
            }

            $valueStart = $close + 1;
            $next = strpos($body, '(', $valueStart);
            $value = $next === false
                ? substr($body, $valueStart)
                : substr($body, $valueStart, $next - $valueStart);

            if ($rule['type'] === 'fixed' && strlen($value) !== $rule['length']) {
                return 'invalid_length';
            }

            if ($rule['type'] === 'variable' && (strlen($value) === 0 || strlen($value) > $rule['length'])) {
                return $value === '' ? 'missing_value' : 'invalid_length';
            }

            $elements[] = ['ai' => $ai, 'value' => $value];
            $offset = $next === false ? $length : $next;
        }

        return $elements;
    }

    /**
     * @return list<array{ai: string, value: string}>|string
     */
    private static function parseRaw(string $body): array|string
    {
        $length = strlen($body);
        $offset = 0;
        $elements = [];
        $first = true;

        while ($offset < $length) {
            if ($body[$offset] === self::GROUP_SEPARATOR) {
                $offset++;

                continue;
            }

            if ($offset + 2 > $length) {
                return $first ? 'not_gs1' : 'invalid_ai';
            }

            $ai = substr($body, $offset, 2);

            if (preg_match('/^\d{2}$/', $ai) !== 1) {
                return $first ? 'not_gs1' : 'invalid_ai';
            }

            $rule = self::aiRule($ai);

            if ($rule === null) {
                return $first ? 'not_gs1' : 'invalid_ai';
            }

            $first = false;
            $valueStart = $offset + 2;

            if ($rule['type'] === 'fixed') {
                if ($valueStart + $rule['length'] > $length) {
                    return 'invalid_length';
                }

                $value = substr($body, $valueStart, $rule['length']);
                $offset = $valueStart + $rule['length'];
            } else {
                $separator = strpos($body, self::GROUP_SEPARATOR, $valueStart);

                if ($separator === false) {
                    $value = substr($body, $valueStart);
                    $offset = $length;
                } else {
                    $value = substr($body, $valueStart, $separator - $valueStart);
                    $offset = $separator;
                }
            }

            $elements[] = ['ai' => $ai, 'value' => $value];
        }

        return $elements;
    }

    /**
     * @param  list<array{ai: string, value: string}>  $elements
     * @return array{
     *     gtin: string|null,
     *     gtin_13: string|null,
     *     sscc: string|null,
     *     lot_number: string|null,
     *     serial_number: string|null,
     *     expiry_date: string|null,
     *     best_before_date: string|null,
     *     production_date: string|null,
     *     quantity: int|null,
     *     quantity_ai: string|null,
     *     trade_item_count: int|null
     * }|string
     */
    private static function extractFields(array $elements): array|string
    {
        $fields = [
            'gtin' => null,
            'gtin_13' => null,
            'sscc' => null,
            'lot_number' => null,
            'serial_number' => null,
            'expiry_date' => null,
            'best_before_date' => null,
            'production_date' => null,
            'quantity' => null,
            'quantity_ai' => null,
            'trade_item_count' => null,
        ];
        $seen = [];

        foreach ($elements as $element) {
            $ai = $element['ai'];
            $value = $element['value'];

            if (isset($seen[$ai])) {
                return 'duplicate_ai';
            }

            $seen[$ai] = true;

            switch ($ai) {
                case '00':
                    if (preg_match('/^\d{18}$/', $value) !== 1) {
                        return 'invalid_length';
                    }

                    if (! self::isValidGs1CheckDigit($value)) {
                        return 'invalid_sscc_check_digit';
                    }

                    $fields['sscc'] = $value;

                    break;

                case '01':
                case '02':
                    if (preg_match('/^\d{14}$/', $value) !== 1) {
                        return 'invalid_length';
                    }

                    if (! self::isValidGs1CheckDigit($value)) {
                        return 'invalid_gtin_check_digit';
                    }

                    if ($ai === '01') {
                        $fields['gtin'] = $value;
                        $fields['gtin_13'] = str_starts_with($value, '0') ? substr($value, 1) : null;
                    }

                    break;

                case '10':
                case '21':
                    if ($value === '') {
                        return 'missing_value';
                    }

                    if (strlen($value) > 20) {
                        return 'invalid_length';
                    }

                    if ($ai === '10') {
                        $fields['lot_number'] = $value;
                    } else {
                        $fields['serial_number'] = $value;
                    }

                    break;

                case '11':
                case '12':
                case '13':
                case '15':
                case '17':
                    $date = self::parseDate($value);

                    if ($date === null) {
                        return 'invalid_date';
                    }

                    if ($ai === '11') {
                        $fields['production_date'] = $date;
                    } elseif ($ai === '15') {
                        $fields['best_before_date'] = $date;
                    } elseif ($ai === '17') {
                        $fields['expiry_date'] = $date;
                    }

                    break;

                case '20':
                    if (preg_match('/^\d{2}$/', $value) !== 1) {
                        return 'invalid_format';
                    }

                    break;

                case '30':
                case '37':
                    if ($value === '') {
                        return 'missing_value';
                    }

                    if (preg_match('/^\d+$/', $value) !== 1) {
                        return 'invalid_quantity';
                    }

                    if (strlen($value) > 8) {
                        return 'invalid_length';
                    }

                    $quantity = (int) $value;

                    if ($ai === '30') {
                        $fields['quantity'] = $quantity;
                        $fields['quantity_ai'] = '30';
                    } else {
                        $fields['trade_item_count'] = $quantity;

                        if ($fields['quantity'] === null) {
                            $fields['quantity'] = $quantity;
                            $fields['quantity_ai'] = '37';
                        }
                    }

                    break;

                default:
                    if (preg_match('/^9[0-9]$/', $ai) === 1) {
                        $rule = self::aiRule($ai);

                        if ($rule === null) {
                            return 'invalid_ai';
                        }

                        if ($value === '') {
                            return 'missing_value';
                        }

                        if (strlen($value) > $rule['length']) {
                            return 'invalid_length';
                        }
                    } else {
                        return 'invalid_ai';
                    }
            }
        }

        return $fields;
    }
}
