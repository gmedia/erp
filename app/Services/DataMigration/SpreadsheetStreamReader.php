<?php

namespace App\Services\DataMigration;

use Generator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Throwable;

/**
 * Pembaca spreadsheet streaming untuk staging cutover (T7A-PR2, #1588).
 *
 * - XLSX: PhpSpreadsheet `Reader\Xlsx` dengan `IReadFilter` jendela 1.000 baris,
 *   `setReadDataOnly(true)`, dan tanpa evaluasi formula (`rangeToArray` dengan
 *   `calculateFormulas=false`; nilai formula dibaca mentah sebagai string `=...`).
 * - CSV/TXT: `fgetcsv` streaming dengan deteksi delimiter `,`/`;`/tab/`|`.
 * - Tidak pernah memuat seluruh sheet ke memori / `ToCollection` penuh.
 */
final class SpreadsheetStreamReader
{
    public const CHUNK_SIZE = 1000;

    public const MAX_ROWS = 100000;

    public const MAX_COLUMNS = 200;

    /**
     * @return list<string> header per indeks kolom (0-based), termasuk kemungkinan string kosong
     */
    public function readHeaders(string $localPath, string $originalName): array
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        try {
            return $extension === 'xlsx'
                ? $this->readXlsxHeaders($localPath)
                : $this->readCsvHeaders($localPath);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw $this->invalidSpreadsheet();
        }
    }

    /**
     * @return Generator<int, array{row_number: int, cells: array<int, mixed>}>
     */
    public function streamRows(string $localPath, string $originalName, int $chunkSize = self::CHUNK_SIZE): Generator
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($extension === 'xlsx') {
            yield from $this->streamXlsxRows($localPath, max(1, $chunkSize));

            return;
        }

        yield from $this->streamCsvRows($localPath);
    }

    /**
     * @return list<string>
     */
    private function readXlsxHeaders(string $localPath): array
    {
        $info = $this->xlsxInfo($localPath);
        $sheetName = $info['sheet_name'];
        $reader = $this->makeXlsxReader($sheetName, 1, 1);
        $spreadsheet = $reader->load($localPath);

        try {
            $sheet = $spreadsheet->getSheetByName($sheetName) ?? $spreadsheet->getSheet(0);
            $lastColumn = Coordinate::stringFromColumnIndex(max(1, min(self::MAX_COLUMNS, $info['total_columns'])));
            $rows = $sheet->rangeToArray("A1:{$lastColumn}1", null, false, false);
            $rawHeaders = $rows[0] ?? [];
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $this->normalizeHeaders($rawHeaders);
    }

    /**
     * @return list<string>
     */
    private function readCsvHeaders(string $localPath): array
    {
        $delimiter = $this->detectDelimiter($localPath);
        $handle = $this->openFile($localPath);

        try {
            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                if (! $this->rowIsBlank($row)) {
                    return $this->normalizeHeaders($row);
                }
            }
        } finally {
            fclose($handle);
        }

        throw $this->invalidSpreadsheet();
    }

    /**
     * @return Generator<int, array{row_number: int, cells: array<int, mixed>}>
     */
    private function streamXlsxRows(string $localPath, int $chunkSize): Generator
    {
        $info = $this->xlsxInfo($localPath);
        $sheetName = $info['sheet_name'];
        $totalRows = $info['total_rows'];
        $lastColumn = Coordinate::stringFromColumnIndex(max(1, min(self::MAX_COLUMNS, $info['total_columns'])));

        if ($totalRows < 2) {
            return;
        }

        for ($startRow = 2; $startRow <= $totalRows; $startRow += $chunkSize) {
            $endRow = min($startRow + $chunkSize - 1, $totalRows);
            $reader = $this->makeXlsxReader($sheetName, $startRow, $endRow);
            $spreadsheet = $reader->load($localPath);

            try {
                $sheet = $spreadsheet->getSheetByName($sheetName) ?? $spreadsheet->getSheet(0);
                $highestRow = min($endRow, $sheet->getHighestRow());

                if ($highestRow < $startRow) {
                    continue;
                }

                foreach ($sheet->getRowIterator($startRow, $highestRow) as $row) {
                    $cells = [];
                    $cellIterator = $row->getCellIterator('A', $lastColumn);
                    $cellIterator->setIterateOnlyExistingCells(true);

                    foreach ($cellIterator as $column => $cell) {
                        $value = $cell->getValue();

                        if ($value instanceof RichText) {
                            $value = $value->getPlainText();
                        }

                        $cells[Coordinate::columnIndexFromString((string) $column) - 1] = $value;
                    }

                    if (! $this->rowIsBlank($cells)) {
                        yield ['row_number' => $row->getRowIndex(), 'cells' => $cells];
                    }
                }
            } finally {
                $spreadsheet->disconnectWorksheets();
            }
        }
    }

    /**
     * @return Generator<int, array{row_number: int, cells: array<int, mixed>}>
     */
    private function streamCsvRows(string $localPath): Generator
    {
        $delimiter = $this->detectDelimiter($localPath);
        $handle = $this->openFile($localPath);

        try {
            $rowNumber = 0;
            $headerSeen = false;

            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $rowNumber++;

                if (! $headerSeen) {
                    if (! $this->rowIsBlank($row)) {
                        $headerSeen = true;
                    }

                    continue;
                }

                if ($this->rowIsBlank($row)) {
                    continue;
                }

                yield ['row_number' => $rowNumber, 'cells' => $row];
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return array{sheet_name: string, total_rows: int, total_columns: int}
     */
    private function xlsxInfo(string $localPath): array
    {
        $reader = new Xlsx;
        $this->configureReader($reader);
        $info = $reader->listWorksheetInfo($localPath);

        if ($info === [] || ! isset($info[0]['worksheetName'], $info[0]['totalRows'])) {
            throw $this->invalidSpreadsheet();
        }

        $totalRows = (int) $info[0]['totalRows'];
        $totalColumns = (int) ($info[0]['totalColumns'] ?? 0);

        if ($totalRows < 0 || $totalRows > self::MAX_ROWS || $totalColumns < 0 || $totalColumns > self::MAX_COLUMNS) {
            throw $this->invalidSpreadsheet();
        }

        return [
            'sheet_name' => (string) $info[0]['worksheetName'],
            'total_rows' => $totalRows,
            'total_columns' => $totalColumns,
        ];
    }

    private function makeXlsxReader(string $sheetName, int $startRow, int $endRow): Xlsx
    {
        $reader = new Xlsx;
        $this->configureReader($reader);
        $reader->setLoadSheetsOnly([$sheetName]);
        $reader->setReadFilter(new class($sheetName, $startRow, $endRow) implements IReadFilter
        {
            public function __construct(
                private readonly string $sheetName,
                private readonly int $startRow,
                private readonly int $endRow,
            ) {}

            /**
             * @param  string  $columnAddress
             * @param  int  $row
             * @param  string  $worksheetName
             */
            public function readCell($columnAddress, $row, $worksheetName = '')
            {
                if ($worksheetName !== '' && $worksheetName !== $this->sheetName) {
                    return false;
                }

                $rowNumber = (int) $row;

                return $rowNumber === 1 || ($rowNumber >= $this->startRow && $rowNumber <= $this->endRow);
            }
        });

        return $reader;
    }

    private function configureReader(Xlsx $reader): void
    {
        $reader->setReadDataOnly(true);

        // PhpSpreadsheet Reader tidak memiliki kalkulator formula; method ini ada pada
        // sebagian versi/wrapper. Panggil bila tersedia agar formula tidak pernah dihitung.
        if (method_exists($reader, 'setPreCalculateFormulas')) {
            $reader->setPreCalculateFormulas(false);
        }
    }

    /**
     * @param  array<int, mixed>  $rawHeaders
     * @return list<string>
     */
    private function normalizeHeaders(array $rawHeaders): array
    {
        $headers = [];

        foreach (array_values($rawHeaders) as $index => $header) {
            $value = $header === null ? '' : (string) $header;

            if ($index === 0) {
                $value = preg_replace('/^\xEF\xBB\xBF/', '', $value) ?? $value;
            }

            $headers[] = trim(SpreadsheetArchiveGuard::sanitizeCellString($value));
        }

        while ($headers !== [] && end($headers) === '') {
            array_pop($headers);
        }

        return $headers;
    }

    private function detectDelimiter(string $localPath): string
    {
        $handle = $this->openFile($localPath);
        $line = '';

        try {
            while (($candidate = fgets($handle)) !== false) {
                if (trim($candidate) !== '') {
                    $line = $candidate;

                    break;
                }
            }
        } finally {
            fclose($handle);
        }

        $counts = [',' => 0, ';' => 0, "\t" => 0, '|' => 0];
        $inQuotes = false;
        $length = strlen($line);

        for ($i = 0; $i < $length; $i++) {
            $character = $line[$i];

            if ($character === '"') {
                $inQuotes = ! $inQuotes;

                continue;
            }

            if (! $inQuotes && array_key_exists($character, $counts)) {
                $counts[$character]++;
            }
        }

        arsort($counts);
        $delimiter = (string) array_key_first($counts);

        return $counts[$delimiter] > 0 ? $delimiter : ',';
    }

    /**
     * @return resource
     */
    private function openFile(string $localPath)
    {
        $handle = @fopen($localPath, 'rb');

        if ($handle === false) {
            throw $this->invalidSpreadsheet();
        }

        return $handle;
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function rowIsBlank(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function invalidSpreadsheet(): ValidationException
    {
        return ValidationException::withMessages([
            'upload_id' => [__('data_migration.invalid_spreadsheet')],
        ]);
    }
}
