<?php

namespace App\Services\Assistant;

/**
 * Pseudonimisasi nama orang untuk satu giliran Asisten AI.
 *
 * Murni di memori: peta nama ↔ token (P1, P2, …) hidup selama instance ini ada dan
 * tidak pernah ditulis ke DB, cache, atau log. Buat instance baru per giliran.
 *
 * Nama diganti dari yang terpanjang agar `Budi` tidak memotong `Budi Santoso`.
 * Restore memakai batas token agar `P1` tidak mengenai `P10`.
 */
final class PersonPseudonymizer
{
    private const MIN_NAME_LENGTH = 2;

    /**
     * @var array<string, string> nama asli => token
     */
    private array $tokenByName = [];

    /**
     * @var array<string, string> token => nama asli
     */
    private array $nameByToken = [];

    /**
     * @param  string  $prefix  awalan token (default 'P'). Tool yang memakai peta sendiri harus memakai
     *                          awalan unik (mis. 'CRM_P') agar tidak bertabrakan dengan token 'P' orkestrator.
     */
    public function __construct(
        private readonly bool $enabled = true,
        private readonly string $prefix = 'P',
    ) {}

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * @param  list<string>  $personNames
     */
    public function mask(string $text, array $personNames): string
    {
        if (! $this->enabled || $text === '') {
            return $text;
        }

        $this->registerNames($personNames);

        foreach ($this->namesLongestFirst() as $name) {
            $text = $this->replaceWholeName($text, $name, $this->tokenByName[$name]);
        }

        return $text;
    }

    /**
     * Mask nilai string di payload secara rekursif. Kunci dan nilai non-string dibiarkan.
     *
     * @param  array<mixed>  $payload
     * @param  list<string>  $personNames
     * @return array<mixed>
     */
    public function maskArray(array $payload, array $personNames): array
    {
        if (! $this->enabled) {
            return $payload;
        }

        $this->registerNames($personNames);

        return $this->maskValue($payload);
    }

    /**
     * Kembalikan token yang dikenal menjadi nama asli. Token yang tidak ada di peta dibiarkan.
     */
    public function restore(string $text): string
    {
        if (! $this->enabled || $this->nameByToken === []) {
            return $text;
        }

        return (string) preg_replace_callback(
            $this->tokenPattern(),
            fn (array $match): string => $this->nameByToken[$this->prefix . $match[1]] ?? $match[0],
            $text,
        );
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    private function maskValue(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->maskValue($value);
            } elseif (is_string($value)) {
                $payload[$key] = $this->mask($value, $this->knownNames());
            }
        }

        return $payload;
    }

    /**
     * @param  list<string>  $personNames
     */
    private function registerNames(array $personNames): void
    {
        foreach ($personNames as $raw) {
            $name = trim($raw);

            if (mb_strlen($name) < self::MIN_NAME_LENGTH || isset($this->tokenByName[$name])) {
                continue;
            }

            $token = $this->prefix . (count($this->tokenByName) + 1);
            $this->tokenByName[$name] = $token;
            $this->nameByToken[$token] = $name;
        }
    }

    /**
     * @return list<string>
     */
    private function namesLongestFirst(): array
    {
        $names = array_keys($this->tokenByName);

        usort($names, fn (string $a, string $b): int => [mb_strlen($b), $a] <=> [mb_strlen($a), $b]);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function knownNames(): array
    {
        return array_keys($this->tokenByName);
    }

    private function replaceWholeName(string $text, string $name, string $token): string
    {
        $pattern = '/(?<![\pL\pN_])' . preg_quote($name, '/') . '(?![\pL\pN_])/u';

        return (string) preg_replace($pattern, $token, $text);
    }

    /**
     * Regex token untuk restore(): awalan + angka tanpa nol di depan, dibatasi karakter kata.
     */
    private function tokenPattern(): string
    {
        return '/(?<![\pL\pN_])' . preg_quote($this->prefix, '/') . '([1-9]\d*)(?![\pL\pN_])/u';
    }
}
