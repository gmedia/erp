<?php

namespace App\Support;

/**
 * Penulis PDF tabel teks minimal tanpa dependensi (T4D-PR5, #1098): A4 lanskap, font Helvetica bawaan,
 * paginasi otomatis. Cukup untuk laporan keuangan datar; kolom angka rata kanan.
 */
final class SimpleTablePdf
{
    private const PAGE_WIDTH = 842;

    private const PAGE_HEIGHT = 595;

    private const MARGIN = 40;

    private const LINE_HEIGHT = 14;

    private const FONT_SIZE = 9;

    /**
     * @param  list<string>  $headings
     * @param  list<list<string>>  $rows
     */
    public static function render(string $title, string $subtitle, array $headings, array $rows): string
    {
        $columnCount = max(1, count($headings));
        $usable = self::PAGE_WIDTH - (2 * self::MARGIN);
        $widths = self::columnWidths($columnCount, $usable);

        $perPage = (int) floor((self::PAGE_HEIGHT - (2 * self::MARGIN) - 50) / self::LINE_HEIGHT);
        $chunks = array_chunk($rows === [] ? [[]] : $rows, max(1, $perPage));

        $streams = [];
        foreach ($chunks as $index => $chunk) {
            $streams[] = self::pageStream($title, $subtitle, $headings, $chunk, $widths, $index + 1, count($chunks));
        }

        return self::assemble($streams);
    }

    /**
     * @return list<int>
     */
    private static function columnWidths(int $columnCount, int $usable): array
    {
        if ($columnCount === 3) {
            return [90, $usable - 90 - 160, 160];
        }

        if ($columnCount === 4) {
            return [90, $usable - 90 - 300, 150, 150];
        }

        return array_fill(0, $columnCount, intdiv($usable, $columnCount));
    }

    /**
     * @param  list<string>  $headings
     * @param  list<list<string>>  $rows
     * @param  list<int>  $widths
     */
    private static function pageStream(string $title, string $subtitle, array $headings, array $rows, array $widths, int $page, int $pages): string
    {
        $y = self::PAGE_HEIGHT - self::MARGIN;
        $out = '';
        $out .= self::text(self::MARGIN, $y, 'Helvetica-Bold', 12, $title);
        $y -= 16;
        $out .= self::text(self::MARGIN, $y, 'Helvetica', 9, $subtitle . "   (page {$page}/{$pages})");
        $y -= 24;

        $out .= self::row($headings, $widths, $y, true);
        $y -= self::LINE_HEIGHT;

        foreach ($rows as $row) {
            if ($row === []) {
                continue;
            }
            $out .= self::row($row, $widths, $y, false);
            $y -= self::LINE_HEIGHT;
        }

        return $out;
    }

    /**
     * @param  list<string>  $cells
     * @param  list<int>  $widths
     */
    private static function row(array $cells, array $widths, int $y, bool $bold): string
    {
        $out = '';
        $x = self::MARGIN;
        $last = count($widths) - 1;

        foreach ($widths as $i => $width) {
            $value = (string) ($cells[$i] ?? '');
            $isNumeric = $i === $last || ($i >= 2 && preg_match('/^-?\d+(\.\d+)?$/', $value) === 1);
            $maxChars = max(1, (int) floor($width / 5));
            $value = mb_strlen($value) > $maxChars ? mb_substr($value, 0, $maxChars - 1) . '.' : $value;
            $textWidth = (int) (strlen($value) * 4.9);
            $position = $isNumeric && $i > 0 ? $x + $width - $textWidth - 6 : $x;
            $out .= self::text($position, $y, $bold ? 'Helvetica-Bold' : 'Helvetica', self::FONT_SIZE, $value);
            $x += $width;
        }

        return $out;
    }

    private static function text(int|float $x, int|float $y, string $font, int $size, string $value): string
    {
        $fontKey = $font === 'Helvetica-Bold' ? 'F2' : 'F1';

        return sprintf("BT /%s %d Tf %.2f %.2f Td (%s) Tj ET\n", $fontKey, $size, $x, $y, self::escape($value));
    }

    private static function escape(string $value): string
    {
        $ascii = (string) preg_replace('/[^\x20-\x7E]/', '?', $value);

        return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
    }

    /**
     * @param  list<string>  $streams
     */
    private static function assemble(array $streams): string
    {
        $objects = [];
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';

        $kids = [];
        $nextId = 5;
        $pageObjects = [];
        foreach ($streams as $stream) {
            $pageId = $nextId++;
            $contentId = $nextId++;
            $kids[] = "{$pageId} 0 R";
            $pageObjects[$pageId] = sprintf(
                '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %d %d] /Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents %d 0 R >>',
                self::PAGE_WIDTH,
                self::PAGE_HEIGHT,
                $contentId,
            );
            $pageObjects[$contentId] = sprintf("<< /Length %d >>\nstream\n%sendstream", strlen($stream), $stream);
        }

        $objects[2] = sprintf('<< /Type /Pages /Kids [%s] /Count %d >>', implode(' ', $kids), count($kids));
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $objects[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>';
        foreach ($pageObjects as $id => $body) {
            $objects[$id] = $body;
        }
        ksort($objects);

        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "{$id} 0 obj\n{$body}\nendobj\n";
        }

        $xref = strlen($pdf);
        $pdf .= sprintf("xref\n0 %d\n0000000000 65535 f \n", count($objects) + 1);
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= sprintf("trailer\n<< /Size %d /Root 1 0 R >>\nstartxref\n%d\n%%%%EOF\n", count($objects) + 1, $xref);

        return $pdf;
    }
}
