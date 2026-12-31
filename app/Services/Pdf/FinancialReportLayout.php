<?php

declare(strict_types=1);

namespace App\Services\Pdf;

use App\DTOs\Pdf\FinancialReportDocument;

/**
 * Lebar kolom dan arah kertas laporan keuangan, dihitung dari teks yang benar-benar dicetak supaya angka panjang tidak
 * pernah menimpa kolom sebelahnya atau keluar dari kertas.
 *
 * @phpstan-import-type ReportTable from FinancialReportDocument
 */
final class FinancialReportLayout
{
    /** Lebar isi A4 dalam milimeter setelah dikurangi margin 14 mm di kedua sisi. */
    private const PORTRAIT_WIDTH = 182.0;

    private const LANDSCAPE_WIDTH = 269.0;

    /** Lebar terkecil per jenis kolom (mm); kolom nama mengambil sisa lebar. */
    private const MIN_WIDTHS = ['code' => 16.0, 'name' => 52.0, 'type' => 22.0, 'amount' => 24.0, 'percent' => 16.0];

    /** Kode akun yang lebih panjang dari ini dilipat. */
    private const MAX_CODE_WIDTH = 30.0;

    private const FONT_SIZE_PT = 7.5;

    private const MM_PER_PT = 0.3528;

    /** Padding kiri dan kanan sel, ditambah cadangan pembulatan. */
    private const CELL_PADDING = 3.0;

    /**
     * Jumlah kolom angka yang muat di satu halaman mendatar bersama kolom kode dan nama.
     *
     * @param  list<string>  $codes
     * @param  list<string>  $amounts
     */
    public function amountColumnsPerPage(array $codes, array $amounts): int
    {
        $available = self::LANDSCAPE_WIDTH - $this->width('code', $codes) - self::MIN_WIDTHS['name'];

        return max(1, (int) floor($available / $this->width('amount', $amounts)));
    }

    /**
     * Kolom sejenis mendapat lebar yang sama di semua tabel, jadi angkanya sejajar dari atas ke bawah.
     *
     * @param  list<ReportTable>  $tables
     * @return array{tables: list<ReportTable>, orientation: 'portrait'|'landscape'}
     */
    public function fit(array $tables): array
    {
        $texts = [];
        foreach ($tables as $table) {
            foreach ($table['columns'] as $index => $column) {
                $texts[$column['kind']] = [...$texts[$column['kind']] ?? [], ...array_column(array_column($table['rows'], 'cells'), $index)];
            }
        }

        $widths = ['name' => self::MIN_WIDTHS['name']];
        foreach (array_diff_key($texts, $widths) as $kind => $values) {
            $widths[$kind] = $this->width($kind, $values);
        }

        $needed = array_map(
            fn (array $table): float => array_sum(array_map(fn (array $column): float => $widths[$column['kind']], $table['columns'])),
            $tables,
        );
        $isLandscape = $needed !== [] && max($needed) > self::PORTRAIT_WIDTH;
        $pageWidth = $isLandscape ? self::LANDSCAPE_WIDTH : self::PORTRAIT_WIDTH;

        foreach ($tables as $position => $table) {
            $tables[$position]['columns'] = array_map(fn (array $column): array => [
                ...$column,
                'width' => $widths[$column['kind']] + ($column['kind'] === 'name' ? max(0.0, $pageWidth - $needed[$position]) : 0.0),
            ], $table['columns']);
        }

        return ['tables' => $tables, 'orientation' => $isLandscape ? 'landscape' : 'portrait'];
    }

    /**
     * @param  list<string>  $texts
     */
    private function width(string $kind, array $texts): float
    {
        $ems = $texts === [] ? 0.0 : max(array_map($this->ems(...), $texts));
        $width = max(self::MIN_WIDTHS[$kind], $ems * self::FONT_SIZE_PT * self::MM_PER_PT + self::CELL_PADDING);

        return $kind === 'code' ? min(self::MAX_CODE_WIDTH, $width) : $width;
    }

    /**
     * Lebar teks menurut metrik DejaVu Sans Bold: digit 0,696 em, pemisah dan tanda minus paling lebar 0,415 em,
     * huruf rata-rata 0,8 em.
     */
    private function ems(string $text): float
    {
        $digits = strlen((string) preg_replace('/\D/', '', $text));
        $marks = (int) preg_match_all("/[.,'\s-]/u", $text);

        return $digits * 0.696 + $marks * 0.415 + (mb_strlen($text) - $digits - $marks) * 0.8;
    }
}
