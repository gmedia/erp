<?php

require_once __DIR__ . '/../../Support/DocumentPdfFixtures.php';

uses()->group('document-pdf');

/** Satu objek stream dengan susunan yang ditulis Dompdf (`Cpdf::o_contents`). */
function docPdfHelperStream(string $bytes, string $dictionary = '/Filter /FlateDecode'): string
{
    return "\n7 0 obj\n<< {$dictionary}\n/Length " . strlen($bytes) . " >>\nstream\n{$bytes}\nendstream\nendobj";
}

function docPdfHelperContent(string $text, string $comment = ''): string
{
    return 'BT /F1 12 Tf [(' . mb_convert_encoding($text, 'UTF-16BE', 'UTF-8') . ")] TJ ET\n% {$comment}";
}

/**
 * Byte terakhir zlib adalah byte rendah jumlah Adler-32 dari isi, jadi hasilnya sama di semua versi zlib. Setiap "!"
 * menambah 33 (ganjil), sehingga 256 langkah pasti mencapai semua nilai byte.
 */
function docPdfHelperCompressedEndingWith(string $lastByte, string $text): string
{
    for ($counter = 0; $counter < 256; $counter++) {
        $compressed = (string) gzcompress(docPdfHelperContent($text, str_repeat('!', $counter)), 6);

        if (str_ends_with($compressed, $lastByte)) {
            return $compressed;
        }
    }

    throw new RuntimeException('No payload ends with the requested byte.');
}

test('teks terbaca walau byte terakhir stream terkompresi adalah akhir baris', function (string $lastByte) {
    $compressed = docPdfHelperCompressedEndingWith($lastByte, 'Purchase Order');

    expect(docPdfText("%PDF-1.7\n" . docPdfHelperStream($compressed) . "\n%%EOF\n"))->toBe('Purchase Order');
})->with([
    'carriage return' => ["\x0D"],
    'line feed' => ["\x0A"],
]);

test('stream tanpa kompresi dan gambar diabaikan, teks sesudahnya tetap terbaca', function () {
    $pdf = "%PDF-1.7\n"
        . docPdfHelperStream("begincmap\nendstream\nendcmap", '')
        . docPdfHelperStream("\xFF\xD8 bukan zlib", '/Subtype /Image /Filter /DCTDecode')
        . docPdfHelperStream('bukan zlib', "/Subtype /Image\n/Filter /FlateDecode\n/DecodeParms << /Predictor 15 >>")
        . docPdfHelperStream((string) gzcompress(docPdfHelperContent('Grand Total')))
        . "\n%%EOF\n";

    expect(docPdfText($pdf))->toBe('Grand Total');
});

test('stream FlateDecode yang rusak melempar pesan yang jelas', function () {
    $withoutChecksum = substr((string) gzcompress(docPdfHelperContent('Purchase Order')), 0, -4);

    docPdfText("%PDF-1.7\n" . docPdfHelperStream($withoutChecksum) . "\n%%EOF\n");
})->throws(RuntimeException::class, 'Cannot decompress the FlateDecode stream');
