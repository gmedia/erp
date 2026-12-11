<?php

namespace App\Services\Banking;

use App\Services\Banking\Contracts\BankStatementParserDriver;
use DateTimeImmutable;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Throwable;

/**
 * Driver CSV netral format untuk mutasi bank (T5B-PR8, #1300).
 *
 * - Header dapat dipetakan lewat `options.mapping` atau dideteksi dari alias umum
 *   (`date`/`transaction_date`, `description`, `reference`, `debit`, `credit`,
 *   `amount`, `balance`).
 * - Delimiter dideteksi otomatis (`,` `;` tab `|`) atau ditentukan lewat `options.delimiter`.
 * - BOM UTF-8 dibuang sebelum header dibaca.
 * - Semua nilai uang dinormalisasi dengan BCMath (string 2 desimal), tanpa float.
 */
class StandardCsvBankStatementParser implements BankStatementParserDriver
{
    /**
     * Alias header per field logis. Urutan menentukan prioritas deteksi otomatis.
     *
     * @var array<string, list<string>>
     */
    private const FIELD_ALIASES = [
        'date' => ['date', 'transaction_date', 'transaction date', 'tanggal', 'tanggal_transaksi', 'tgl'],
        'value_date' => ['value_date', 'value date', 'tanggal_valuta', 'valuta'],
        'description' => ['description', 'deskripsi', 'keterangan', 'uraian', 'remark', 'remarks', 'memo'],
        'reference' => ['reference', 'reference_number', 'reference number', 'ref', 'no_ref', 'nomor_referensi'],
        'debit' => ['debit', 'debit_amount', 'debit amount', 'debet', 'pengeluaran'],
        'credit' => ['credit', 'credit_amount', 'credit amount', 'kredit', 'pemasukan'],
        'amount' => ['amount', 'nominal', 'jumlah', 'nilai', 'mutasi'],
        'balance' => ['balance', 'saldo', 'running_balance', 'running balance'],
    ];

    public function name(): string
    {
        return 'standard_csv';
    }

    public function parse(string $contents, array $options = []): array
    {
        if (str_starts_with($contents, "\xEF\xBB\xBF")) {
            $contents = substr($contents, 3);
        }

        if (trim($contents) === '') {
            throw new InvalidArgumentException(__('bank_statement_import.file_empty'));
        }

        $delimiter = $this->resolveDelimiter($contents, $options);
        $handle = fopen('php://temp', 'r+');

        if ($handle === false) {
            throw new InvalidArgumentException(__('bank_statement_import.file_unreadable'));
        }

        fwrite($handle, $contents);
        rewind($handle);

        try {
            $header = $this->readHeader($handle, $delimiter);
            $columns = $this->resolveColumns($header, (array) ($options['mapping'] ?? []));
            $rows = [];
            $rowNumber = 1;

            while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $rowNumber++;

                if ($this->isEmptyRow($cells)) {
                    continue;
                }

                $rows[] = $this->parseRow($cells, $columns, $rowNumber);
            }

            return $rows;
        } finally {
            fclose($handle);
        }
    }

    /**
     * @param  resource  $handle
     * @return list<string>
     */
    private function readHeader($handle, string $delimiter): array
    {
        while (($cells = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if ($this->isEmptyRow($cells)) {
                continue;
            }

            $header = array_map(fn (mixed $cell): string => $this->normalizeHeader((string) $cell), $cells);

            if (array_filter($header, fn (string $value): bool => $value !== '') === []) {
                continue;
            }

            return $header;
        }

        throw new InvalidArgumentException(__('bank_statement_import.header_missing'));
    }

    /**
     * @param  list<string>  $header
     * @param  array<string, mixed>  $mapping
     * @return array<string, int>
     */
    private function resolveColumns(array $header, array $mapping): array
    {
        $indexByHeader = [];

        foreach ($header as $index => $name) {
            if ($name !== '' && ! array_key_exists($name, $indexByHeader)) {
                $indexByHeader[$name] = $index;
            }
        }

        $columns = [];

        foreach (self::FIELD_ALIASES as $field => $aliases) {
            $configured = $mapping[$field] ?? null;

            if (is_string($configured) && trim($configured) !== '') {
                $key = $this->normalizeHeader($configured);

                if (! array_key_exists($key, $indexByHeader)) {
                    throw new InvalidArgumentException(__('bank_statement_import.mapping_column_missing', [
                        'column' => $configured,
                        'field' => $field,
                    ]));
                }

                $columns[$field] = $indexByHeader[$key];

                continue;
            }

            foreach ($aliases as $alias) {
                $key = $this->normalizeHeader($alias);

                if (array_key_exists($key, $indexByHeader)) {
                    $columns[$field] = $indexByHeader[$key];
                    break;
                }
            }
        }

        if (! array_key_exists('date', $columns)) {
            throw new InvalidArgumentException(__('bank_statement_import.date_column_required'));
        }

        if (! array_key_exists('description', $columns)) {
            throw new InvalidArgumentException(__('bank_statement_import.description_column_required'));
        }

        $amountExplicit = is_string($mapping['amount'] ?? null) && trim((string) $mapping['amount']) !== '';
        $debitCreditExplicit = is_string($mapping['debit'] ?? null)
            && trim((string) $mapping['debit']) !== ''
            && is_string($mapping['credit'] ?? null)
            && trim((string) $mapping['credit']) !== '';

        $hasAmount = array_key_exists('amount', $columns);
        $hasDebitCredit = array_key_exists('debit', $columns) && array_key_exists('credit', $columns);

        if ($amountExplicit) {
            unset($columns['debit'], $columns['credit']);
        } elseif ($debitCreditExplicit || $hasDebitCredit) {
            unset($columns['amount']);
        }

        if (! $hasAmount && ! $hasDebitCredit) {
            throw new InvalidArgumentException(__('bank_statement_import.amount_or_debit_credit_required'));
        }

        return $columns;
    }

    /**
     * @param  list<mixed>  $cells
     * @param  array<string, int>  $columns
     * @return array{
     *     transaction_date: string,
     *     value_date: string|null,
     *     reference_number: string|null,
     *     description: string,
     *     debit_amount: string,
     *     credit_amount: string,
     *     running_balance: string|null
     * }
     */
    private function parseRow(array $cells, array $columns, int $rowNumber): array
    {
        $dateRaw = $this->cell($cells, $columns['date'] ?? null);

        if ($dateRaw === '') {
            throw new InvalidArgumentException($this->rowMessage($rowNumber, __('bank_statement_import.date_required')));
        }

        $descriptionRaw = $this->cell($cells, $columns['description'] ?? null);

        if ($descriptionRaw === '') {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.description_required'))
            );
        }

        if (array_key_exists('amount', $columns)) {
            $amountRaw = $this->cell($cells, $columns['amount']);

            if ($amountRaw === '') {
                throw new InvalidArgumentException(
                    $this->rowMessage($rowNumber, __('bank_statement_import.amount_required'))
                );
            }

            $amount = $this->parseDecimal($amountRaw, $rowNumber);

            if (bccomp($amount, '0', 2) < 0) {
                $debit = bcsub('0.00', $amount, 2);
                $credit = '0.00';
            } else {
                $debit = '0.00';
                $credit = $amount;
            }
        } else {
            $debit = $this->parseDecimalOrZero($this->cell($cells, $columns['debit'] ?? null), $rowNumber);
            $credit = $this->parseDecimalOrZero($this->cell($cells, $columns['credit'] ?? null), $rowNumber);

            // Nilai negatif pada kolom debit/kredit dipindah ke sisi lawannya.
            if (bccomp($debit, '0', 2) < 0) {
                $credit = bcadd($credit, bcsub('0.00', $debit, 2), 2);
                $debit = '0.00';
            }

            if (bccomp($credit, '0', 2) < 0) {
                $debit = bcadd($debit, bcsub('0.00', $credit, 2), 2);
                $credit = '0.00';
            }

            if (bccomp($debit, '0', 2) === 0 && bccomp($credit, '0', 2) === 0) {
                throw new InvalidArgumentException(
                    $this->rowMessage($rowNumber, __('bank_statement_import.amount_required'))
                );
            }
        }

        $valueDate = null;

        if (array_key_exists('value_date', $columns)) {
            $valueDateRaw = $this->cell($cells, $columns['value_date']);

            if ($valueDateRaw !== '') {
                $valueDate = $this->parseDate($valueDateRaw, $rowNumber);
            }
        }

        $reference = null;

        if (array_key_exists('reference', $columns)) {
            $referenceRaw = $this->cell($cells, $columns['reference']);

            if ($referenceRaw !== '') {
                $reference = mb_substr($referenceRaw, 0, 120);
            }
        }

        $runningBalance = null;

        if (array_key_exists('balance', $columns)) {
            $balanceRaw = $this->cell($cells, $columns['balance']);

            if ($balanceRaw !== '') {
                $runningBalance = $this->parseDecimal($balanceRaw, $rowNumber);
            }
        }

        return [
            'transaction_date' => $this->parseDate($dateRaw, $rowNumber),
            'value_date' => $valueDate,
            'reference_number' => $reference,
            'description' => trim($descriptionRaw),
            'debit_amount' => $debit,
            'credit_amount' => $credit,
            'running_balance' => $runningBalance,
        ];
    }

    /**
     * @param  list<mixed>  $cells
     */
    private function cell(array $cells, ?int $index): string
    {
        if ($index === null || ! array_key_exists($index, $cells)) {
            return '';
        }

        return trim((string) ($cells[$index] ?? ''));
    }

    /**
     * @param  list<mixed>  $cells
     */
    private function isEmptyRow(array $cells): bool
    {
        foreach ($cells as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<string, mixed>  $options
     */
    private function resolveDelimiter(string $contents, array $options): string
    {
        $configured = $options['delimiter'] ?? null;

        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $firstLine = '';

        foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
            if (trim($line) !== '') {
                $firstLine = $line;
                break;
            }
        }

        $best = ',';
        $bestCount = 0;

        foreach ([',', ';', "\t", '|'] as $candidate) {
            $count = substr_count($firstLine, $candidate);

            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    private function normalizeHeader(string $value): string
    {
        $value = mb_strtolower(trim($value), 'UTF-8');
        $value = preg_replace('/[^a-z0-9]+/u', '_', $value) ?? $value;

        return trim($value, '_');
    }

    private function parseDate(string $value, int $rowNumber): string
    {
        $value = trim($value);

        if ($value === '') {
            throw new InvalidArgumentException($this->rowMessage($rowNumber, __('bank_statement_import.date_required')));
        }

        $formats = ['Y-m-d', 'd/m/Y', 'm/d/Y', 'd-m-Y', 'd.m.Y', 'Y/m/d', 'd/m/y', 'm/d/y', 'Ymd'];

        foreach ($formats as $format) {
            $date = DateTimeImmutable::createFromFormat('!' . $format, $value);
            $errors = DateTimeImmutable::getLastErrors();

            if (
                $date !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format($format) === $value
            ) {
                return $date->format('Y-m-d');
            }
        }

        try {
            return Carbon::parse($value)->format('Y-m-d');
        } catch (Throwable) {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.invalid_date', ['value' => $value]))
            );
        }
    }

    private function parseDecimalOrZero(string $value, int $rowNumber): string
    {
        return $value === '' ? '0.00' : $this->parseDecimal($value, $rowNumber);
    }

    /**
     * Normalisasi angka desimal ke string 2 desimal dengan BCMath.
     *
     * Mendukung pemisah ribuan/desimal Indonesia dan internasional, prefix `Rp`/`IDR`,
     * tanda kurung negatif, dan sufiks `-`. Nilai non-numerik ditolak.
     */
    private function parseDecimal(string $raw, int $rowNumber): string
    {
        $value = trim($raw);

        if ($value === '') {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.invalid_amount', ['value' => $raw]))
            );
        }

        $value = str_replace(["\xC2\xA0", ' '], '', $value);
        $value = preg_replace('/^(?:rp\.?|idr)\s*/i', '', $value) ?? $value;

        $negative = false;

        if (str_starts_with($value, '(') && str_ends_with($value, ')')) {
            $negative = true;
            $value = substr($value, 1, -1);
        }

        if (str_ends_with($value, '-')) {
            $negative = true;
            $value = substr($value, 0, -1);
        }

        $sign = '';

        if (str_starts_with($value, '-') || str_starts_with($value, '+')) {
            $sign = $value[0] === '-' ? '-' : '+';
            $value = substr($value, 1);
        }

        if ($value === '') {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.invalid_amount', ['value' => $raw]))
            );
        }

        $value = $this->normalizeSeparators($value, $rowNumber, $raw);
        $normalized = ($negative ? '-' : $sign) . $value;

        // Batas kolom DB `decimal(18,2)`: maksimal 16 digit integer + 2 desimal.
        // Angka di luar kapasitas ditolak 422 di sini, bukan meluap/gagal di MariaDB.
        if (! preg_match('/^[+-]?\d{1,16}(?:\.\d{1,2})?$/', $normalized)) {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.invalid_amount', ['value' => $raw]))
            );
        }

        return bcadd($normalized, '0', 2);
    }

    private function normalizeSeparators(string $value, int $rowNumber, string $raw): string
    {
        $hasComma = str_contains($value, ',');
        $hasDot = str_contains($value, '.');

        if ($hasComma && $hasDot) {
            $lastComma = (int) strrpos($value, ',');
            $lastDot = (int) strrpos($value, '.');

            if ($lastComma > $lastDot) {
                $value = str_replace('.', '', $value);

                return str_replace(',', '.', $value);
            }

            return str_replace(',', '', $value);
        }

        if (! $hasComma && ! $hasDot) {
            return $value;
        }

        $separator = $hasComma ? ',' : '.';
        $groups = explode($separator, $value);
        $lastGroupLength = strlen((string) end($groups));

        // Satu pemisah dengan 1–2 digit di belakang = desimal.
        if (count($groups) === 2 && $lastGroupLength >= 1 && $lastGroupLength <= 2) {
            return str_replace($separator, '.', $value);
        }

        // Pemisah ribuan: setiap grup setelah grup pertama harus tepat 3 digit.
        $validThousands = count($groups) > 1;

        foreach (array_slice($groups, 1) as $group) {
            if (strlen($group) !== 3) {
                $validThousands = false;
                break;
            }
        }

        if ($validThousands && count($groups) === 2 && strlen($groups[0]) > 3) {
            // `1234.567` ambigu (ribuan atau 3 desimal): tolak, jangan menebak.
            $validThousands = false;
        }

        if (! $validThousands) {
            throw new InvalidArgumentException(
                $this->rowMessage($rowNumber, __('bank_statement_import.invalid_amount', ['value' => $raw]))
            );
        }

        return str_replace($separator, '', $value);
    }

    private function rowMessage(int $rowNumber, string $message): string
    {
        return "Row {$rowNumber}: {$message}";
    }
}
