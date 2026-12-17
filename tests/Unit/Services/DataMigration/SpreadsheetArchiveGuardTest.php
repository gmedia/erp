<?php

use App\Services\DataMigration\SpreadsheetArchiveGuard;
use Illuminate\Validation\ValidationException;

uses()->group('data-migration');

/**
 * Membuat byte ZIP dari daftar entry (nama => isi).
 *
 * @param  array<string, string>  $entries
 */
function dataMigrationGuardZipBytes(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'dmzip');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate temp zip file.');
    }

    $zip = new ZipArchive;

    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($path);

        throw new RuntimeException('Unable to create temp zip file.');
    }

    foreach ($entries as $name => $content) {
        $zip->addFromString($name, $content);
    }

    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
}

function dataMigrationGuardTempFile(string $bytes): string
{
    $path = tempnam(sys_get_temp_dir(), 'dmfile');

    if ($path === false) {
        throw new RuntimeException('Unable to allocate temp file.');
    }

    file_put_contents($path, $bytes);

    return $path;
}

function dataMigrationGuardSafeXlsxBytes(): string
{
    return dataMigrationGuardZipBytes([
        '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types/>',
        'xl/worksheets/sheet1.xml' => '<?xml version="1.0" encoding="UTF-8"?><worksheet/>',
    ]);
}

describe('sanitizeCellString (formula injection)', function () {
    test('menetralkan prefix formula berbahaya dengan apostrof', function (string $input, string $expected) {
        $guard = new SpreadsheetArchiveGuard;

        expect($guard->sanitizeCellString($input))->toBe($expected)
            ->and(SpreadsheetArchiveGuard::sanitizeCellString($input))->toBe($expected);
    })->with([
        'equals' => ['=SUM(A1:A2)', "'=SUM(A1:A2)"],
        'plus' => ['+SUM(A1)', "'+SUM(A1)"],
        'minus formula' => ['-SUM(A1)', "'-SUM(A1)"],
        'at' => ['@SUM(A1)', "'@SUM(A1)"],
        'tab' => ["\t=CMD()", "'\t=CMD()"],
        'carriage return' => ["\r=CMD()", "'\r=CMD()"],
        'leading spaces' => ['  =SUM(A1)', "'  =SUM(A1)"],
    ]);

    test('tidak merusak angka, termasuk angka negatif desimal', function (string $value) {
        expect(SpreadsheetArchiveGuard::sanitizeCellString($value))->toBe($value);
    })->with([
        'negative decimal' => ['-12500.50'],
        'positive plus decimal' => ['+12500.50'],
        'positive decimal' => ['12500.50'],
        'zero' => ['0'],
        'negative fraction' => ['-0.5'],
        'scientific' => ['1e-3'],
        'spaced negative decimal' => [' -12500.50'],
    ]);

    test('teks biasa dan nilai kosong dibiarkan apa adanya', function () {
        expect(SpreadsheetArchiveGuard::sanitizeCellString('Budi Santoso'))->toBe('Budi Santoso')
            ->and(SpreadsheetArchiveGuard::sanitizeCellString(''))->toBe('')
            ->and(SpreadsheetArchiveGuard::sanitizeCellString("'=SUDAH-AMAN"))->toBe("'=SUDAH-AMAN");
    });
});

describe('SpreadsheetArchiveGuard validasi arsip', function () {
    test('menerima xlsx aman dan csv/txt biasa', function () {
        $guard = new SpreadsheetArchiveGuard;

        $xlsx = dataMigrationGuardTempFile(dataMigrationGuardSafeXlsxBytes());
        $csv = dataMigrationGuardTempFile("account_code,name\n11110,Cash in Bank\n");
        $txt = dataMigrationGuardTempFile("account_code\tname\n");

        try {
            $guard->assertSafeArchive($xlsx, 'cutover.xlsx');
            $guard->assertSafe($xlsx, 'CUTOVER.XLSX');
            $guard->assertSafeArchive($csv, 'cutover.csv');
            $guard->assertSafeArchive($txt, 'cutover.txt');

            expect(true)->toBeTrue();
        } finally {
            @unlink($xlsx);
            @unlink($csv);
            @unlink($txt);
        }
    });

    test('menolak ekstensi .xls (case-insensitive) walau isinya teks', function () {
        $guard = new SpreadsheetArchiveGuard;
        $path = dataMigrationGuardTempFile("account_code,name\n");

        try {
            expect(fn () => $guard->assertSafeArchive($path, 'cutover.xls'))
                ->toThrow(ValidationException::class)
                ->and(fn () => $guard->assertSafeArchive($path, 'CUTOVER.XLS'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    });

    test('menolak magic bytes OLE/CFB dan BIFF biner legacy', function () {
        $guard = new SpreadsheetArchiveGuard;
        $ole = dataMigrationGuardTempFile("\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1" . str_repeat("\0", 64));
        $biff = dataMigrationGuardTempFile("\x09\x00\x04\x00" . str_repeat("\0", 64));

        try {
            expect(fn () => $guard->assertSafeArchive($ole, 'cutover.xlsx'))
                ->toThrow(ValidationException::class)
                ->and(fn () => $guard->assertSafeArchive($ole, 'cutover.csv'))
                ->toThrow(ValidationException::class)
                ->and(fn () => $guard->assertSafeArchive($biff, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($ole);
            @unlink($biff);
        }
    });

    test('menolak xlsx yang bukan ZIP valid (fail-closed) dan CSV yang menyamar sebagai ZIP', function () {
        $guard = new SpreadsheetArchiveGuard;
        $invalidXlsx = dataMigrationGuardTempFile('bukan-arsip-zip');
        $zipAsCsv = dataMigrationGuardTempFile(dataMigrationGuardSafeXlsxBytes());

        try {
            expect(fn () => $guard->assertSafeArchive($invalidXlsx, 'cutover.xlsx'))
                ->toThrow(ValidationException::class)
                ->and(fn () => $guard->assertSafeArchive($zipAsCsv, 'cutover.csv'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($invalidXlsx);
            @unlink($zipAsCsv);
        }
    });

    test('menolak ZIP bomb berdasarkan jumlah entry, ukuran terdekompresi, dan rasio kompresi', function () {
        $entries = [];
        for ($i = 0; $i < 4; $i++) {
            $entries["f{$i}.txt"] = 'x';
        }

        $manyEntries = dataMigrationGuardTempFile(dataMigrationGuardZipBytes($entries));
        $largeUncompressed = dataMigrationGuardTempFile(dataMigrationGuardZipBytes([
            'xl/worksheets/sheet1.xml' => str_repeat('0', 2048),
        ]));
        $highRatio = dataMigrationGuardTempFile(dataMigrationGuardZipBytes([
            'xl/worksheets/sheet1.xml' => str_repeat('0', 1024 * 1024),
        ]));

        try {
            expect(fn () => (new SpreadsheetArchiveGuard(maxEntries: 3))->assertSafeArchive($manyEntries, 'cutover.xlsx'))
                ->toThrow(ValidationException::class)
                ->and(fn () => (new SpreadsheetArchiveGuard(maxUncompressedBytes: 100))->assertSafeArchive($largeUncompressed, 'cutover.xlsx'))
                ->toThrow(ValidationException::class)
                ->and(fn () => (new SpreadsheetArchiveGuard)->assertSafeArchive($highRatio, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($manyEntries);
            @unlink($largeUncompressed);
            @unlink($highRatio);
        }
    });

    test('menolak entry path traversal', function (string $entryName) {
        $guard = new SpreadsheetArchiveGuard;
        $path = dataMigrationGuardTempFile(dataMigrationGuardZipBytes([
            $entryName => '<?xml version="1.0"?><worksheet/>',
        ]));

        try {
            expect(fn () => $guard->assertSafeArchive($path, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    })->with([
        'parent segment' => ['../evil.xml'],
        'nested parent segment' => ['xl/../../evil.xml'],
        'absolute path' => ['/etc/passwd'],
        'backslash traversal' => ['..\\evil.xml'],
        'drive letter' => ['C:/evil.xml'],
    ]);

    test('menolak external XML entity (DOCTYPE/ENTITY) di dalam xlsx', function (string $xml) {
        $guard = new SpreadsheetArchiveGuard;
        $path = dataMigrationGuardTempFile(dataMigrationGuardZipBytes([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            'xl/worksheets/sheet1.xml' => $xml,
        ]));

        try {
            expect(fn () => $guard->assertSafeArchive($path, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    })->with([
        'doctype xxe' => ['<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><worksheet>&xxe;</worksheet>'],
        'lowercase doctype' => ['<?xml version="1.0"?><!doctype foo><worksheet/>'],
        'entity declaration' => ['<?xml version="1.0"?><!ENTITY xxe SYSTEM "file:///etc/passwd"><worksheet/>'],
    ]);

    test('menolak berkas yang tidak ada', function () {
        $guard = new SpreadsheetArchiveGuard;

        expect(fn () => $guard->assertSafeArchive('/tmp/tidak-ada-' . bin2hex(random_bytes(4)) . '.xlsx', 'cutover.xlsx'))
            ->toThrow(ValidationException::class);
    });

    test('menolak relationship XML eksternal di dalam xlsx', function () {
        $guard = new SpreadsheetArchiveGuard;
        $path = dataMigrationGuardTempFile(dataMigrationGuardZipBytes([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types/>',
            'xl/_rels/workbook.xml.rels' => '<?xml version="1.0"?><Relationships><Relationship Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink" Target="https://example.com" TargetMode="External"/></Relationships>',
        ]));

        try {
            expect(fn () => $guard->assertSafeArchive($path, 'cutover.xlsx'))
                ->toThrow(ValidationException::class);
        } finally {
            @unlink($path);
        }
    });
});
