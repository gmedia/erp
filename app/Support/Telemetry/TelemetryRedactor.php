<?php

namespace App\Support\Telemetry;

/**
 * Redacts sensitive telemetry values before they leave the process or reach logs.
 *
 * Query strings, fragments, sensitive headers, SQL comments/whitespace, and OTLP
 * exporter header values are never emitted in raw form. SQL bindings are never
 * accepted by this class at all.
 */
final class TelemetryRedactor
{
    public const REDACTED = '[REDACTED]';

    /** @var list<string> */
    private const SENSITIVE_HEADERS = [
        'authorization',
        'cookie',
        'set-cookie',
        'x-api-key',
        'x-xsrf-token',
        'x-csrf-token',
    ];

    public static function url(string $url): string
    {
        $withoutFragment = explode('#', $url, 2)[0];

        return explode('?', $withoutFragment, 2)[0];
    }

    /**
     * @param  array<string, mixed>  $headers
     * @return array<string, string>
     */
    public static function headers(array $headers): array
    {
        $redacted = [];

        foreach ($headers as $name => $value) {
            $normalized = strtolower(trim((string) $name));

            if ($normalized === '') {
                continue;
            }

            $redacted[$normalized] = self::isSensitiveHeader($normalized)
                ? self::REDACTED
                : self::headerValue($value);
        }

        return $redacted;
    }

    public static function sql(string $sql): string
    {
        $length = strlen($sql);
        $result = '';
        $quote = null;
        $index = 0;

        while ($index < $length) {
            $char = $sql[$index];

            if ($quote !== null) {
                $result .= $char;

                if ($char === '\\' && $index + 1 < $length) {
                    $result .= $sql[$index + 1];
                    $index += 2;

                    continue;
                }

                if ($char === $quote) {
                    if ($index + 1 < $length && $sql[$index + 1] === $quote) {
                        $result .= $sql[$index + 1];
                        $index += 2;

                        continue;
                    }

                    $quote = null;
                }

                $index++;

                continue;
            }

            if ($char === '-' && ($sql[$index + 1] ?? '') === '-') {
                $newline = strpos($sql, "\n", $index + 2);
                $index = $newline === false ? $length : $newline + 1;
                $result = self::appendSeparator($result);

                continue;
            }

            if ($char === '#') {
                $newline = strpos($sql, "\n", $index + 1);
                $index = $newline === false ? $length : $newline + 1;
                $result = self::appendSeparator($result);

                continue;
            }

            if ($char === '/' && ($sql[$index + 1] ?? '') === '*') {
                $end = strpos($sql, '*/', $index + 2);
                $index = $end === false ? $length : $end + 2;
                $result = self::appendSeparator($result);

                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $result .= $char;
                $index++;

                continue;
            }

            if (ctype_space($char)) {
                $result = self::appendSeparator($result);
                $index++;

                continue;
            }

            $result .= $char;
            $index++;
        }

        return trim($result);
    }

    /**
     * @return array<string, string>
     */
    public static function parseHeaders(?string $raw): array
    {
        if ($raw === null || trim($raw) === '') {
            return [];
        }

        $parsed = [];

        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);

            if ($pair === '') {
                continue;
            }

            $separator = strpos($pair, '=');

            if ($separator === false) {
                $key = trim($pair);
                $value = '';
            } else {
                $key = trim(substr($pair, 0, $separator));
                $value = trim(substr($pair, $separator + 1));
            }

            if ($key === '') {
                continue;
            }

            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];

                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            $parsed[$key] = $value;
        }

        return $parsed;
    }

    public static function maskOtlpHeaders(?string $raw): string
    {
        $masked = [];

        foreach (array_keys(self::parseHeaders($raw)) as $key) {
            $masked[] = $key . '=' . self::REDACTED;
        }

        return implode(', ', $masked);
    }

    private static function isSensitiveHeader(string $name): bool
    {
        if (in_array($name, self::SENSITIVE_HEADERS, true)) {
            return true;
        }

        return preg_match('/(secret|token|key|password|auth)/i', $name) === 1;
    }

    private static function headerValue(mixed $value): string
    {
        if (is_array($value)) {
            $parts = [];

            foreach ($value as $item) {
                if (is_scalar($item)) {
                    $parts[] = (string) $item;
                }
            }

            return implode(', ', $parts);
        }

        return is_scalar($value) ? (string) $value : '';
    }

    private static function appendSeparator(string $result): string
    {
        if ($result !== '' && ! str_ends_with($result, ' ')) {
            return $result . ' ';
        }

        return $result;
    }
}
