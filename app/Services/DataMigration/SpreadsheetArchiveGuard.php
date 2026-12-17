<?php

namespace App\Services\DataMigration;

use Illuminate\Validation\ValidationException;
use ZipArchive;

/**
 * Guard keamanan spreadsheet cutover migrasi data (T7A-PR1, #1577):
 *
 * - Menolak ekstensi `.xls` dan magic bytes biner Excel legacy (OLE/CFB atau BIFF).
 * - Untuk `.xlsx` (ZIP), menolak ZIP bomb (jumlah entry, total ukuran terdekompresi,
 *   rasio kompresi), entry path traversal, dan external XML entity (DOCTYPE/ENTITY).
 * - `sanitizeCellString()` menetralkan formula injection CSV/Excel tanpa merusak angka
 *   negatif seperti `-12500.50`.
 */
class SpreadsheetArchiveGuard
{
    public const DEFAULT_MAX_ENTRIES = 200;

    public const DEFAULT_MAX_UNCOMPRESSED_BYTES = 100 * 1024 * 1024;

    public const DEFAULT_MAX_COMPRESSION_RATIO = 100.0;

    private const OLE_CFB_MAGIC = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    private const ZIP_LOCAL_HEADER_MAGIC = "PK\x03\x04";

    private const ZIP_EMPTY_MAGIC = "PK\x05\x06";

    public function __construct(
        private readonly int $maxEntries = self::DEFAULT_MAX_ENTRIES,
        private readonly int $maxUncompressedBytes = self::DEFAULT_MAX_UNCOMPRESSED_BYTES,
        private readonly float $maxCompressionRatio = self::DEFAULT_MAX_COMPRESSION_RATIO,
    ) {}

    /**
     * Netralkan formula injection pada sel teks CSV/Excel dengan prefix apostrof.
     * Nilai numerik (termasuk negatif seperti `-12500.50`) dibiarkan apa adanya.
     */
    public static function sanitizeCellString(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        $trimmed = trim($value);

        if (
            $trimmed !== ''
            && is_numeric($trimmed)
            && preg_match('/^[+-]?(?:\d+\.?\d*|\.\d+)(?:[eE][+-]?\d+)?$/', $trimmed) === 1
        ) {
            return $value;
        }

        $dangerousLeading = ['=', '+', '-', '@', "\t", "\r", "\n"];

        if (in_array($value[0], $dangerousLeading, true)) {
            return "'" . $value;
        }

        // Spasi di awal diikuti operator formula juga berbahaya di sebagian aplikasi spreadsheet.
        if (preg_match('/^ +[=+\-@]/', $value) === 1) {
            return "'" . $value;
        }

        return $value;
    }

    /**
     * Validasi arsip spreadsheet. Melempar ValidationException bila tidak aman.
     */
    public function assertSafeArchive(string $path, string $originalName = ''): void
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw $this->unsafeArchive();
        }

        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if ($extension === 'xls' || $this->isLegacyExcelBinary($path)) {
            throw $this->unsafeArchive();
        }

        if ($extension === 'xlsx') {
            $this->assertSafeXlsx($path);

            return;
        }

        // CSV/TXT tidak boleh berupa kontainer ZIP yang menyamar.
        if ($this->hasZipSignature($path)) {
            throw $this->unsafeArchive();
        }
    }

    /**
     * Alias ringkas untuk assertSafeArchive().
     */
    public function assertSafe(string $path, string $originalName = ''): void
    {
        $this->assertSafeArchive($path, $originalName);
    }

    private function assertSafeXlsx(string $path): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw $this->unsafeArchive();
        }

        try {
            $entries = $zip->numFiles;

            if ($entries <= 0 || $entries > $this->maxEntries) {
                throw $this->unsafeArchive();
            }

            $uncompressed = 0;
            $compressed = 0;

            for ($index = 0; $index < $entries; $index++) {
                $stat = $zip->statIndex($index);
                $name = $zip->getNameIndex($index);

                if ($stat === false || $name === false || $this->isUnsafeEntryName($name)) {
                    throw $this->unsafeArchive();
                }

                $size = (int) $stat['size'];
                $compSize = (int) $stat['comp_size'];

                if ($size < 0 || $compSize < 0) {
                    throw $this->unsafeArchive();
                }

                $uncompressed += $size;
                $compressed += $compSize;

                if ($uncompressed > $this->maxUncompressedBytes) {
                    throw $this->unsafeArchive();
                }

                if ($this->isXmlEntry($name) && $this->containsXmlEntityDeclaration($zip, $name)) {
                    throw $this->unsafeArchive();
                }
            }

            if (
                $uncompressed > 0
                && ($compressed <= 0 || ($uncompressed / $compressed) > $this->maxCompressionRatio)
            ) {
                throw $this->unsafeArchive();
            }
        } finally {
            $zip->close();
        }
    }

    private function isLegacyExcelBinary(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return true;
        }

        try {
            $header = (string) fread($handle, 8);
        } finally {
            fclose($handle);
        }

        if (str_starts_with($header, self::OLE_CFB_MAGIC)) {
            return true;
        }

        // Raw BIFF BOF record id 0x0009 (BIFF2-4) atau 0x0809 (BIFF5/8), little-endian.
        if (strlen($header) >= 4) {
            $recordId = substr($header, 0, 2);

            if ($recordId === "\x09\x00" || $recordId === "\x09\x08") {
                return true;
            }
        }

        return false;
    }

    private function hasZipSignature(string $path): bool
    {
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        try {
            $magic = (string) fread($handle, 4);
        } finally {
            fclose($handle);
        }

        return $magic === self::ZIP_LOCAL_HEADER_MAGIC || $magic === self::ZIP_EMPTY_MAGIC;
    }

    private function isUnsafeEntryName(string $name): bool
    {
        if ($name === '' || str_contains($name, "\0") || str_contains($name, '\\')) {
            return true;
        }

        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name) === 1) {
            return true;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '..') {
                return true;
            }
        }

        return false;
    }

    private function isXmlEntry(string $name): bool
    {
        $lower = strtolower($name);

        return str_ends_with($lower, '.xml') || str_ends_with($lower, '.rels');
    }

    private function containsXmlEntityDeclaration(ZipArchive $zip, string $name): bool
    {
        $stream = $zip->getStream($name);

        if (! is_resource($stream)) {
            throw $this->unsafeArchive();
        }

        $isRels = str_ends_with(strtolower($name), '.rels');

        try {
            $tail = '';

            while (! feof($stream)) {
                $chunk = fread($stream, 8192);

                if ($chunk === false) {
                    throw $this->unsafeArchive();
                }

                $buffer = strtolower($tail . $chunk);

                if (
                    str_contains($buffer, '<!doctype')
                    || str_contains($buffer, '<!entity')
                    || ($isRels && (
                        str_contains($buffer, 'targetmode="external"')
                        || str_contains($buffer, "targetmode='external'")
                    ))
                ) {
                    return true;
                }

                $tail = substr($buffer, -32);
            }

            return false;
        } finally {
            fclose($stream);
        }
    }

    private function unsafeArchive(): ValidationException
    {
        return ValidationException::withMessages(['upload_id' => [__('upload.archive_unsafe')]]);
    }
}
