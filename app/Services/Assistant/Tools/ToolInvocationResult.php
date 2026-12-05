<?php

namespace App\Services\Assistant\Tools;

/**
 * Hasil pemanggilan tool yang sudah diproyeksi dan aman untuk dikirim ke model.
 *
 * - $data: payload terproyeksi. Daftar dibatasi maks 20 baris; teks bebas di
 *   kunci 'untrusted_text' dipotong dengan truncateUntrustedText().
 * - $redactedArguments: argumen untuk log, dengan teks bebas direduksi (B11).
 */
final readonly class ToolInvocationResult
{
    public const MAX_ROWS = 20;

    public const MAX_UNTRUSTED_TEXT = 200;

    /** Nilai redaksi untuk string bebas dan string panjang (B11). */
    private const LONG_STRING_THRESHOLD = 64;

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $redactedArguments
     */
    public function __construct(
        public array $data,
        public int $rowCount,
        public array $redactedArguments,
    ) {}

    /**
     * Potong teks bebas (mis. catatan user) ke batas karakter. Multibyte-safe.
     */
    public static function truncateUntrustedText(?string $text, int $max = self::MAX_UNTRUSTED_TEXT): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        $clean = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($clean) <= $max ? $clean : rtrim(mb_substr($clean, 0, $max));
    }

    /**
     * Redaksi argumen untuk log. Nilai skalar pendek (ID, enum, tanggal, bool,
     * angka) disimpan apa adanya. String pada $freeTextKeys, atau string lebih
     * dari 64 karakter, diganti dengan panjang dan hash SHA-256 terpotong.
     *
     * @param  array<string, mixed>  $args
     * @param  list<string>  $freeTextKeys
     * @return array<string, mixed>
     */
    public static function redactArgumentsForLog(array $args, array $freeTextKeys = ['query', 'search', 'q', 'text']): array
    {
        $redacted = [];

        foreach ($args as $key => $value) {
            if (is_string($value) && (in_array($key, $freeTextKeys, true) || mb_strlen($value) > self::LONG_STRING_THRESHOLD)) {
                $redacted[$key] = [
                    'len' => mb_strlen($value),
                    'sha256_8' => substr(hash('sha256', $value), 0, 8),
                ];

                continue;
            }

            if (is_array($value)) {
                $redacted[$key] = self::redactArgumentsForLog($value, $freeTextKeys);

                continue;
            }

            $redacted[$key] = $value;
        }

        return $redacted;
    }
}
