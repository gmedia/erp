<?php

namespace App\Services\Tax;

use App\Models\CoretaxExportTemplate;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use RuntimeException;

/**
 * Generator CSV Coretax native (blueprint T1A §5.4). Kolom, delimiter, dan BOM dibaca dari
 * `mapping_config` template. Tulisan dibangun di stream memori `php://temp` (tanpa berkas
 * sementara di container).
 *
 * Sanitasi formula injection: nilai teks yang diawali `=`, `+`, `-`, `@`, tab, atau CR diberi
 * apostrof di depan, kecuali angka negatif murni (mis. `-123.45`) yang tetap apa adanya.
 */
class CoretaxCsvExporter
{
    private const FORMULA_PREFIXES = ['=', '+', '-', '@', "\t", "\r"];

    /**
     * @param  iterable<int, Model>  $records
     */
    public function render(CoretaxExportTemplate $template, iterable $records): string
    {
        $config = $template->mapping_config;
        [$columns, $delimiter, $includeBom] = $this->layout($config);

        $stream = fopen('php://temp', 'w+');

        if ($stream === false) {
            throw new RuntimeException('Gagal membuka stream memori untuk ekspor CSV.');
        }

        try {
            if ($includeBom) {
                fwrite($stream, "\xEF\xBB\xBF");
            }

            fputcsv($stream, array_map(fn (array $column): string => $column['header'], $columns), $delimiter, '"', '\\', "\n");

            foreach ($records as $record) {
                $row = [];
                foreach ($columns as $column) {
                    $row[] = $this->cell($record->{$column['field']} ?? null);
                }
                fputcsv($stream, $row, $delimiter, '"', '\\', "\n");
            }

            rewind($stream);
            $content = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        if ($content === false) {
            throw new RuntimeException('Gagal membaca stream CSV hasil ekspor.');
        }

        return $content;
    }

    /**
     * @param  array<string, mixed>  $config
     * @return array{0: list<array{header: string, field: string}>, 1: string, 2: bool}
     */
    private function layout(array $config): array
    {
        $columns = $config['columns'] ?? null;

        if (! is_array($columns) || $columns === []) {
            throw new InvalidArgumentException('mapping_config.columns wajib berisi daftar kolom CSV.');
        }

        $normalized = [];
        foreach ($columns as $column) {
            if (! is_array($column) || ! is_string($column['header'] ?? null) || ! is_string($column['field'] ?? null)) {
                throw new InvalidArgumentException('Setiap kolom CSV wajib memiliki header dan field berupa teks.');
            }
            $normalized[] = ['header' => $column['header'], 'field' => $column['field']];
        }

        $delimiter = $config['delimiter'] ?? ',';

        if (! is_string($delimiter) || strlen($delimiter) !== 1) {
            throw new InvalidArgumentException('mapping_config.delimiter harus satu karakter.');
        }

        return [$normalized, $delimiter, (bool) ($config['include_bom'] ?? false)];
    }

    private function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        $text = is_scalar($value) ? (string) $value : '';

        return $this->neutralizeFormula($text);
    }

    private function neutralizeFormula(string $text): string
    {
        if ($text === '' || ! in_array($text[0], self::FORMULA_PREFIXES, true)) {
            return $text;
        }

        // Angka negatif murni (mis. -123.45) bukan formula dan dibiarkan apa adanya.
        if (preg_match('/^-\d+(\.\d+)?$/', $text) === 1) {
            return $text;
        }

        return "'" . $text;
    }
}
