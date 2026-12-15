<?php

declare(strict_types=1);

namespace App\Services\Omnichannel;

/**
 * Pseudonimisasi PII untuk payload yang menghadap LLM (T6C-CRM-PR2, #1453).
 *
 * Pola yang dikenali: email, telepon (Indonesia/internasional), NIK 16 digit,
 * NPWP format lama/15 digit, serta nama berlabel (`Nama: ...`) dan nama eksplisit.
 * Token deterministik per scope (mis. per percakapan): `[EMAIL_<hash>]`, `[PHONE_<hash>]`,
 * `[NIK_<hash>]`, `[NPWP_<hash>]`, `[NAME_<hash>]`.
 *
 * Peta token -> nilai asli hanya hidup di memori instance ini dan tidak pernah
 * ditulis ke DB/cache/log. Teks operasional pesan tetap disimpan terpisah; hanya
 * payload LLM (`pseudonymized_body`) yang memakai hasil pseudonimisasi.
 */
final class PiiPseudonymizer
{
    private const TOKEN_HASH_LENGTH = 10;

    private const TOKEN_PATTERN = '/\[(?:EMAIL|PHONE|NIK|NPWP|NAME)_[a-f0-9]{10}\]/';

    /**
     * @var array<string, string> token => nilai asli
     */
    private array $originalByToken = [];

    /**
     * @var list<string>
     */
    private readonly array $names;

    private readonly string $defaultScope;

    /**
     * @param  list<string>|string  $names  nama orang yang selalu dianggap PII, atau scope default
     */
    public function __construct(array|string $names = [], string $defaultScope = 'default')
    {
        if (is_string($names)) {
            $this->names = [];
            $this->defaultScope = $names;

            return;
        }

        $this->names = $names;
        $this->defaultScope = $defaultScope;
    }

    /**
     * @param  list<string>  $names  nama tambahan yang dikenali pada pemanggilan ini
     */
    public function pseudonymize(string $text, ?string $scope = null, array $names = []): string
    {
        if ($text === '') {
            return $text;
        }

        $scope ??= $this->defaultScope;

        $text = $this->replacePattern(
            $text,
            '/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i',
            'EMAIL',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<!\d)\d{2}\.\d{3}\.\d{3}\.\d-\d{3}\.\d{3}(?!\d)/',
            'NPWP',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<!\d)(?:\d[\s.\-]?){15}\d(?!\d)/',
            'NIK',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<!\d)\d{15}(?!\d)/',
            'NPWP',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<![\d+])(?:\+?62|0)[\s.\-]?8(?:[\s.\-]?\d){7,11}(?!\d)/',
            'PHONE',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<![\d+])\+\d{1,3}[\s.\-]?(?:\d[\s.\-]?){7,14}\d(?!\d)/',
            'PHONE',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<!\d)\(0\d{1,3}\)[\s.\-]?\d{3,4}[\s.\-]?\d{3,4}(?!\d)/',
            'PHONE',
            $scope,
        );

        $text = $this->replacePattern(
            $text,
            '/(?<!\d)0[1-9]\d{1,2}[\s.\-]\d{3,4}[\s.\-]?\d{3,4}(?!\d)/',
            'PHONE',
            $scope,
        );

        $text = (string) preg_replace_callback(
            '/\b(nama(?:\s+saya)?|my\s+name\s+is)(\s*[:=]?\s*)([A-Z][\pL\'.\-]+(?:\s+[A-Z][\pL\'.\-]+){0,3})/iu',
            fn (array $matches): string => $matches[1]
                . $matches[2]
                . $this->token('NAME', $matches[3], $scope),
            $text,
        );

        $allNames = array_values(array_unique([
            ...$this->names,
            ...$names,
        ]));

        usort($allNames, static fn (string $a, string $b): int => [mb_strlen($b), $a] <=> [mb_strlen($a), $b]);

        foreach ($allNames as $rawName) {
            $name = trim($rawName);

            if (mb_strlen($name) < 2) {
                continue;
            }

            $pattern = '/(?<![\pL\pN_])' . preg_quote($name, '/') . '(?![\pL\pN_])/iu';
            $token = $this->token('NAME', $name, $scope);
            $text = (string) preg_replace($pattern, $token, $text);
        }

        return $text;
    }

    /**
     * Alias eksplisit untuk redaksi PII.
     *
     * @param  list<string>  $names
     */
    public function redact(string $text, ?string $scope = null, array $names = []): string
    {
        return $this->pseudonymize($text, $scope, $names);
    }

    /**
     * @param  list<string>  $names
     */
    public function mask(string $text, ?string $scope = null, array $names = []): string
    {
        return $this->pseudonymize($text, $scope, $names);
    }

    /**
     * @param  list<string>  $names
     */
    public function sanitize(string $text, ?string $scope = null, array $names = []): string
    {
        return $this->pseudonymize($text, $scope, $names);
    }

    /**
     * Pseudonimisasi seluruh nilai string dalam array/payload secara rekursif.
     *
     * @param  array<mixed>  $payload
     * @param  list<string>  $names
     * @return array<mixed>
     */
    public function pseudonymizeArray(array $payload, ?string $scope = null, array $names = []): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->pseudonymizeArray($value, $scope, $names);
            } elseif (is_string($value)) {
                $payload[$key] = $this->pseudonymize($value, $scope, $names);
            }
        }

        return $payload;
    }

    /**
     * @param  array<mixed>  $payload
     * @param  list<string>  $names
     * @return array<mixed>
     */
    public function maskArray(array $payload, ?string $scope = null, array $names = []): array
    {
        return $this->pseudonymizeArray($payload, $scope, $names);
    }

    /**
     * Mengembalikan token yang dikenal instance ini menjadi nilai asli.
     */
    public function restore(string $text): string
    {
        if ($this->originalByToken === []) {
            return $text;
        }

        return (string) preg_replace_callback(
            self::TOKEN_PATTERN,
            fn (array $matches): string => $this->originalByToken[$matches[0]] ?? $matches[0],
            $text,
        );
    }

    public function containsPii(string $text): bool
    {
        if ($text === '') {
            return false;
        }

        return $this->pseudonymize($text, '__detect__') !== $text;
    }

    private function replacePattern(string $text, string $pattern, string $type, string $scope): string
    {
        return (string) preg_replace_callback(
            $pattern,
            fn (array $matches): string => $this->token($type, $matches[0], $scope),
            $text,
        );
    }

    private function token(string $type, string $value, string $scope): string
    {
        $normalized = in_array($type, ['PHONE', 'NIK', 'NPWP'], true)
            ? (preg_replace('/\D+/', '', $value) ?? $value)
            : mb_strtolower(trim($value));

        $hash = substr(
            hash_hmac('sha256', $scope . '|' . $type . '|' . $normalized, $this->key()),
            0,
            self::TOKEN_HASH_LENGTH,
        );
        $token = '[' . $type . '_' . $hash . ']';
        $this->originalByToken[$token] = $value;

        return $token;
    }

    private function key(): string
    {
        $appKey = (string) config('app.key', '');

        return $appKey !== '' ? $appKey : 'omnichannel-pii-pseudonymizer';
    }
}
