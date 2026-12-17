<?php

namespace App\Services\DataMigration;

use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

/**
 * Normalisasi & validasi baris staging cutover (T7A-PR2, #1588).
 *
 * Formula injection dinetralkan pada field teks/kode lewat
 * {@see SpreadsheetArchiveGuard::sanitizeCellString()}, sedangkan kolom angka
 * tetap menerima angka negatif sah seperti `-250000.00` dan menolak string
 * formula seperti `=SUM(...)` / `-CMD|...` sebagai nilai desimal tidak valid.
 */
final class MigrationRowNormalizer
{
    public function __construct(private readonly MigrationPresetRegistry $registry) {}

    /**
     * @param  array<string, mixed>  $rawValues  field target => nilai sel mentah
     * @param  list<string>  $missingSourceFields  field target yang kolom sumbernya tidak ditemukan
     * @return array{payload: array<string, mixed>, normalized: array<string, mixed>, errors: array<string, list<string>>}
     */
    public function normalize(array $rawValues, string $entityType, array $missingSourceFields = []): array
    {
        $payload = [];
        $normalized = [];
        $errors = [];

        foreach ($this->registry->schemaFor($entityType) as $definition) {
            $field = $definition['field'];
            $type = $definition['type'];
            $required = $definition['required'];
            $raw = $rawValues[$field] ?? null;

            if (in_array($field, $missingSourceFields, true)) {
                $payload[$field] = null;
                $normalized[$field] = null;
                $errors[$field][] = __('data_migration.validation.source_column_missing', ['field' => $field]);

                continue;
            }

            $payload[$field] = $this->payloadValue($raw, $type);
            $result = $this->normalizeValue($raw, $type);

            if ($result['error'] !== null) {
                $normalized[$field] = null;
                $errors[$field][] = __('data_migration.validation.' . $result['error'], ['field' => $field]);

                continue;
            }

            $value = $result['value'];
            $normalized[$field] = $value;

            if ($required && ($value === null || $value === '')) {
                $errors[$field][] = __('data_migration.validation.required', ['field' => $field]);
            }
        }

        return [
            'payload' => $payload,
            'normalized' => $normalized,
            'errors' => $errors,
        ];
    }

    private function payloadValue(mixed $raw, string $type): mixed
    {
        if ($raw === null) {
            return null;
        }

        if (is_bool($raw) || is_int($raw) || is_float($raw)) {
            return in_array($type, ['string', 'code'], true)
                ? $this->cleanText((string) $raw)
                : $raw;
        }

        if (! is_string($raw)) {
            return null;
        }

        if (in_array($type, ['string', 'code'], true)) {
            return $this->cleanText($raw);
        }

        $trimmed = trim($raw);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @return array{value: mixed, error: string|null}
     */
    private function normalizeValue(mixed $raw, string $type): array
    {
        if ($raw === null) {
            return ['value' => null, 'error' => null];
        }

        if (is_string($raw) && trim($raw) === '') {
            return ['value' => null, 'error' => null];
        }

        return match ($type) {
            'date' => $this->parseDate($raw),
            'decimal' => $this->parseDecimal($raw),
            'currency' => $this->parseCurrency($raw),
            'boolean' => $this->parseBoolean($raw),
            default => ['value' => $this->cleanText($this->scalarToString($raw)), 'error' => null],
        };
    }

    private function cleanText(string $value): ?string
    {
        $sanitized = SpreadsheetArchiveGuard::sanitizeCellString($value);
        $trimmed = trim($sanitized);

        return $trimmed === '' ? null : $trimmed;
    }

    private function scalarToString(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return '';
    }

    /**
     * @return array{value: string|null, error: string|null}
     */
    private function parseDate(mixed $raw): array
    {
        if ($raw instanceof DateTimeInterface) {
            return ['value' => $raw->format('Y-m-d'), 'error' => null];
        }

        if (is_int($raw) || is_float($raw)) {
            return $this->parseNumericDate((float) $raw);
        }

        if (! is_string($raw)) {
            return ['value' => null, 'error' => 'invalid_date'];
        }

        $value = trim($raw);

        if ($value === '') {
            return ['value' => null, 'error' => null];
        }

        if (is_numeric($value)) {
            $numeric = (float) $value;

            if ($numeric >= 20000 && $numeric <= 80000) {
                return $this->parseNumericDate($numeric);
            }

            if (preg_match('/^\d{8}$/', $value) === 1) {
                return $this->buildDate((int) substr($value, 0, 4), (int) substr($value, 4, 2), (int) substr($value, 6, 2));
            }

            return ['value' => null, 'error' => 'invalid_date'];
        }

        $datePart = preg_split('/[ T]/', $value, 2)[0] ?? $value;

        if (preg_match('/^(\d{4})[\/\-.](\d{1,2})[\/\-.](\d{1,2})$/', $datePart, $matches) === 1) {
            return $this->buildDate((int) $matches[1], (int) $matches[2], (int) $matches[3]);
        }

        if (preg_match('/^(\d{1,2})[\/\-.](\d{1,2})[\/\-.](\d{4})$/', $datePart, $matches) === 1) {
            return $this->buildDate((int) $matches[3], (int) $matches[2], (int) $matches[1]);
        }

        return ['value' => null, 'error' => 'invalid_date'];
    }

    /**
     * @return array{value: string|null, error: string|null}
     */
    private function parseNumericDate(float $serial): array
    {
        if ($serial < 1 || $serial > 2958465) {
            return ['value' => null, 'error' => 'invalid_date'];
        }

        try {
            $date = ExcelDate::excelToDateTimeObject($serial);
        } catch (Throwable) {
            return ['value' => null, 'error' => 'invalid_date'];
        }

        return ['value' => $date->format('Y-m-d'), 'error' => null];
    }

    /**
     * @return array{value: string|null, error: string|null}
     */
    private function buildDate(int $year, int $month, int $day): array
    {
        if ($year < 1900 || $year > 2100 || ! checkdate($month, $day, $year)) {
            return ['value' => null, 'error' => 'invalid_date'];
        }

        return ['value' => sprintf('%04d-%02d-%02d', $year, $month, $day), 'error' => null];
    }

    /**
     * @return array{value: string|null, error: string|null}
     */
    private function parseDecimal(mixed $raw): array
    {
        if (is_int($raw) || is_float($raw)) {
            $numeric = (float) $raw;

            if (! is_finite($numeric)) {
                return ['value' => null, 'error' => 'invalid_decimal'];
            }

            $canonical = $this->canonicalNumber(is_float($raw) ? $this->floatToString($raw) : (string) $raw);

            return $canonical === null
                ? ['value' => null, 'error' => 'invalid_decimal']
                : ['value' => $canonical, 'error' => null];
        }

        if (! is_string($raw)) {
            return ['value' => null, 'error' => 'invalid_decimal'];
        }

        $value = trim($raw);

        if ($value === '') {
            return ['value' => null, 'error' => null];
        }

        $sign = '';

        if ($value[0] === '+' || $value[0] === '-') {
            $sign = $value[0];
            $value = trim(substr($value, 1));
        }

        if ($value === '' || preg_match('/^[=@\t\r\n]/', $value) === 1) {
            return ['value' => null, 'error' => 'invalid_decimal'];
        }

        $value = preg_replace('/^(?:rp\.?|idr|usd|us\$|\$|€|£)\s*/i', '', $value) ?? $value;
        $value = preg_replace('/\s*(?:rp|idr|usd)$/i', '', $value) ?? $value;
        $value = str_replace(["\xC2\xA0", ' '], '', $value);

        if ($value === '' || preg_match('/^[0-9][0-9.,]*$/', $value) !== 1) {
            return ['value' => null, 'error' => 'invalid_decimal'];
        }

        $normalized = $this->normalizeNumericSeparators($value);

        if ($normalized === null) {
            return ['value' => null, 'error' => 'invalid_decimal'];
        }

        $result = $this->canonicalNumber($sign . $normalized);

        return $result === null
            ? ['value' => null, 'error' => 'invalid_decimal']
            : ['value' => $result, 'error' => null];
    }

    private function normalizeNumericSeparators(string $value): ?string
    {
        $lastComma = strrpos($value, ',');
        $lastDot = strrpos($value, '.');
        $hasComma = $lastComma !== false;
        $hasDot = $lastDot !== false;

        if ($hasComma && $hasDot) {
            $decimalSeparator = $lastComma > $lastDot ? ',' : '.';
            $thousandsSeparator = $decimalSeparator === ',' ? '.' : ',';
            $value = str_replace($thousandsSeparator, '', $value);

            if ($decimalSeparator === ',') {
                $value = str_replace(',', '.', $value);
            }

            return is_numeric($value) ? $value : null;
        }

        if (! $hasComma && ! $hasDot) {
            return ctype_digit($value) ? $value : null;
        }

        $separator = $hasComma ? ',' : '.';
        $parts = explode($separator, $value);
        $count = count($parts) - 1;

        if ($count > 1) {
            $value = str_replace($separator, '', $value);

            return ctype_digit($value) ? $value : null;
        }

        [$before, $after] = $parts;

        if ($before === '' || $after === '') {
            return null;
        }

        $isThousands = strlen($after) === 3
            && $before !== '0'
            && strlen(ltrim($before, '0')) <= 3;

        if ($isThousands) {
            $combined = $before . $after;

            return ctype_digit($combined) ? $combined : null;
        }

        $combined = $before . '.' . $after;

        return is_numeric($combined) ? $combined : null;
    }

    private function canonicalNumber(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        $negative = str_starts_with($value, '-');

        if ($negative || str_starts_with($value, '+')) {
            $value = substr($value, 1);
        }

        if (preg_match('/^(\d+)(?:\.(\d+))?$/', $value, $matches) !== 1) {
            return null;
        }

        $integer = ltrim($matches[1], '0');
        $integer = $integer === '' ? '0' : $integer;
        $fraction = $matches[2] ?? '';
        $isZero = $integer === '0' && trim($fraction, '0') === '';

        $result = ($negative && ! $isZero ? '-' : '') . $integer;

        if ($fraction !== '') {
            $result .= '.' . $fraction;
        }

        return is_numeric($result) ? $result : null;
    }

    private function floatToString(float $value): string
    {
        $formatted = sprintf('%.10F', $value);
        $formatted = rtrim($formatted, '0');

        return rtrim($formatted, '.');
    }

    /**
     * @return array{value: string|null, error: string|null}
     */
    private function parseCurrency(mixed $raw): array
    {
        if (! is_string($raw) && ! is_int($raw) && ! is_float($raw)) {
            return ['value' => null, 'error' => 'invalid_currency'];
        }

        $value = strtoupper(trim($this->scalarToString($raw)));

        if ($value === '') {
            return ['value' => null, 'error' => null];
        }

        $aliases = [
            'RP' => 'IDR',
            'RUPIAH' => 'IDR',
            '$' => 'USD',
            'US$' => 'USD',
            'DOLLAR' => 'USD',
        ];

        if (isset($aliases[$value])) {
            return ['value' => $aliases[$value], 'error' => null];
        }

        if (preg_match('/^[A-Z]{3}$/', $value) === 1) {
            return ['value' => $value, 'error' => null];
        }

        return ['value' => null, 'error' => 'invalid_currency'];
    }

    /**
     * @return array{value: bool|null, error: string|null}
     */
    private function parseBoolean(mixed $raw): array
    {
        if (is_bool($raw)) {
            return ['value' => $raw, 'error' => null];
        }

        if ($raw === 1 || $raw === 0) {
            return ['value' => $raw === 1, 'error' => null];
        }

        if (! is_string($raw)) {
            return ['value' => null, 'error' => 'invalid_boolean'];
        }

        $value = mb_strtolower(trim($raw), 'UTF-8');

        if ($value === '') {
            return ['value' => null, 'error' => null];
        }

        if (in_array($value, ['1', 'true', 'yes', 'y', 'ya', 'aktif', 'active', 'on'], true)) {
            return ['value' => true, 'error' => null];
        }

        if (in_array($value, ['0', 'false', 'no', 'n', 'tidak', 'nonaktif', 'inactive', 'off'], true)) {
            return ['value' => false, 'error' => null];
        }

        return ['value' => null, 'error' => 'invalid_boolean'];
    }
}
