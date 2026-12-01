<?php

namespace App\Services\Employees;

/**
 * Streams a CSV file and reports structural problems without importing it.
 *
 * The report is advisory: it never changes or blocks the existing import flow.
 * Parsing is bounded by byte, row, column, and issue limits so a large or
 * hostile upload cannot exhaust memory or the response payload.
 */
class CsvStructureChecker
{
    private const DELIMITERS = [',', ';', "\t", '|'];

    /**
     * Inspect a CSV file and return a structured, advisory report.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, mixed>
     */
    public function check(string $path, array $options = []): array
    {
        $startedAt = microtime(true);

        $expected = array_values((array) ($options['expected_headers'] ?? []));
        $required = array_values((array) ($options['required_headers'] ?? $expected));
        $maxBytes = (int) ($options['max_bytes'] ?? 10485760);
        $maxRows = (int) ($options['max_rows'] ?? 50000);
        $maxColumns = (int) ($options['max_columns'] ?? 64);
        $maxIssues = (int) ($options['max_issues'] ?? 200);

        $issues = [];
        $truncated = false;
        $issuesTruncated = false;
        $encoding = 'utf-8';
        $delimiter = ',';

        $addIssue = function (string $code, string $severity, ?int $row, ?string $column, string $message) use (&$issues, $maxIssues, &$issuesTruncated): void {
            if (count($issues) >= $maxIssues) {
                $issuesTruncated = true;

                return;
            }

            $issue = [
                'severity' => $severity,
                'code' => $code,
                'message' => $message,
            ];

            if ($row !== null) {
                $issue['row'] = $row;
            }

            if ($column !== null) {
                $issue['column'] = $column;
            }

            $issues[] = $issue;
        };

        $result = [
            'available' => true,
            'engine' => 'php',
            'supported' => true,
            'ok' => false,
            'format' => 'csv',
            'encoding' => $encoding,
            'delimiter' => $delimiter,
            'header' => [
                'expected' => $expected,
                'found' => [],
                'missing' => [],
                'unexpected' => [],
                'order_matches' => false,
            ],
            'rows' => [
                'data_rows' => 0,
                'max_columns' => 0,
                'columns_consistent' => true,
            ],
            'issues' => [],
            'limits' => [
                'max_bytes' => $maxBytes,
                'max_rows' => $maxRows,
                'max_columns' => $maxColumns,
                'max_issues' => $maxIssues,
                'truncated' => false,
                'issues_truncated' => false,
            ],
            'duration_ms' => 0,
        ];

        $size = @filesize($path);

        if ($size === false) {
            $addIssue('file_unreadable', 'error', null, null, 'The uploaded file could not be read.');

            return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
        }

        if ($size > $maxBytes) {
            $truncated = true;
            $addIssue('file_too_large', 'error', null, null, 'The file exceeds the structure check size limit.');

            return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
        }

        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            $addIssue('file_unreadable', 'error', null, null, 'The uploaded file could not be opened.');

            return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
        }

        try {
            $bom = fread($handle, 3) === "\xEF\xBB\xBF";
            rewind($handle);

            if ($bom) {
                fseek($handle, 3);
                $encoding = 'utf-8-bom';
            }

            $firstLine = fgets($handle);

            if ($firstLine === false) {
                $addIssue('empty_file', 'error', null, null, 'The file is empty.');

                return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
            }

            if (! mb_check_encoding($firstLine, 'UTF-8')) {
                $encoding = 'unknown';
                $addIssue('encoding_issue', 'warning', 1, null, 'The file is not valid UTF-8.');
            }

            $delimiter = $this->sniffDelimiter($firstLine);

            rewind($handle);

            if ($bom) {
                fseek($handle, 3);
            }

            $headerRow = fgetcsv($handle, 0, $delimiter, '"', '');

            if (! is_array($headerRow)) {
                $addIssue('empty_file', 'error', null, null, 'The file has no readable header row.');

                return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
            }

            $found = array_map(fn ($cell): string => $this->normalizeHeader((string) $cell), $headerRow);
            $headerCount = count($found);

            $missing = array_values(array_diff($required, $found));
            $unexpected = array_values(array_diff($found, $expected));
            $knownFound = array_values(array_intersect($found, $expected));
            $knownExpected = array_values(array_intersect($expected, $found));
            $orderMatches = $knownFound === $knownExpected;

            foreach ($missing as $column) {
                $addIssue('missing_required_column', 'error', 1, $column, "Required column [{$column}] is missing.");
            }

            foreach ($unexpected as $column) {
                $addIssue('unexpected_column', 'warning', 1, $column, "Unexpected column [{$column}] is ignored by the importer.");
            }

            if (! $orderMatches) {
                $addIssue('column_order_mismatch', 'warning', 1, null, 'Column order differs from the expected template.');
            }

            $dataRows = 0;
            $maxColumnsSeen = $headerCount;
            $columnsConsistent = true;
            $rowNumber = 1;
            $encodingIssueReported = $encoding === 'unknown';

            while (($row = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $rowNumber++;

                if ($this->isEmptyRow($row)) {
                    continue;
                }

                if ($dataRows >= $maxRows) {
                    $truncated = true;
                    $addIssue('row_limit_reached', 'warning', $rowNumber, null, 'The row limit was reached; remaining rows were not checked.');

                    break;
                }

                if (! $encodingIssueReported) {
                    foreach ($row as $cell) {
                        if (! mb_check_encoding((string) $cell, 'UTF-8')) {
                            $encoding = 'unknown';
                            $addIssue('encoding_issue', 'warning', $rowNumber, null, 'The file is not valid UTF-8.');
                            $encodingIssueReported = true;

                            break;
                        }
                    }
                }

                $dataRows++;
                $columnCount = count($row);
                $maxColumnsSeen = max($maxColumnsSeen, $columnCount);

                if ($columnCount > $maxColumns) {
                    $truncated = true;
                    $addIssue('column_limit_reached', 'warning', $rowNumber, null, 'The column limit was reached; remaining rows were not checked.');

                    break;
                }

                if ($columnCount !== $headerCount) {
                    $columnsConsistent = false;
                    $addIssue('ragged_row', 'error', $rowNumber, null, "Row has {$columnCount} columns but the header has {$headerCount}.");
                }
            }

            if ($dataRows === 0) {
                $addIssue('no_data_rows', 'warning', null, null, 'The file only contains a header row.');
            }

            $result['header'] = [
                'expected' => $expected,
                'found' => $found,
                'missing' => $missing,
                'unexpected' => $unexpected,
                'order_matches' => $orderMatches,
            ];
            $result['rows'] = [
                'data_rows' => $dataRows,
                'max_columns' => $maxColumnsSeen,
                'columns_consistent' => $columnsConsistent,
            ];
        } finally {
            fclose($handle);
        }

        return $this->finish($result, $issues, $truncated, $issuesTruncated, $encoding, $delimiter, $startedAt);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<int, array<string, mixed>>  $issues
     * @return array<string, mixed>
     */
    private function finish(array $result, array $issues, bool $truncated, bool $issuesTruncated, string $encoding, string $delimiter, float $startedAt): array
    {
        $hasErrors = false;

        foreach ($issues as $issue) {
            if (($issue['severity'] ?? null) === 'error') {
                $hasErrors = true;

                break;
            }
        }

        $result['ok'] = ! $hasErrors;
        $result['encoding'] = $encoding;
        $result['delimiter'] = $delimiter;
        $result['issues'] = $issues;

        $limits = (array) $result['limits'];
        $limits['truncated'] = $truncated;
        $limits['issues_truncated'] = $issuesTruncated;
        $result['limits'] = $limits;

        $result['duration_ms'] = (int) round((microtime(true) - $startedAt) * 1000);

        return $result;
    }

    /**
     * Pick the delimiter with the most occurrences on the header line.
     */
    private function sniffDelimiter(string $line): string
    {
        $best = ',';
        $bestCount = 0;

        foreach (self::DELIMITERS as $candidate) {
            $count = substr_count($line, $candidate);

            if ($count > $bestCount) {
                $best = $candidate;
                $bestCount = $count;
            }
        }

        return $best;
    }

    /**
     * Normalize a header cell the same way the importer's heading row does.
     */
    private function normalizeHeader(string $header): string
    {
        $header = preg_replace('/^\xEF\xBB\xBF/', '', $header) ?? $header;
        $header = strtolower(trim($header));
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? $header;

        return trim($header, '_');
    }

    /**
     * @param  array<int, string|null>  $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim((string) $cell) !== '') {
                return false;
            }
        }

        return true;
    }
}
