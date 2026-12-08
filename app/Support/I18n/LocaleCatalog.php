<?php

namespace App\Support\I18n;

use RuntimeException;

/**
 * Stateless reader for the JSON translation catalog of a locale.
 *
 * Reads the root `{base}/{locale}.json` first, then deep-merges every
 * `{base}/{locale}/*.json` module file in alphabetical order, so domains can
 * ship their own file instead of editing one hot file.
 */
final class LocaleCatalog
{
    /**
     * @return array<string, mixed>
     */
    public static function load(string $locale, ?string $basePath = null): array
    {
        $catalog = [];

        foreach (self::files($locale, $basePath) as $file) {
            $catalog = self::mergeStrict($catalog, self::decode($file), $file);
        }

        return $catalog;
    }

    /**
     * Deep-merge `$incoming` into `$base`. Shared associative containers
     * (`menu`, `validation`, ...) merge recursively; a duplicate leaf key or a
     * scalar <-> array type clash throws instead of silently overriding.
     *
     * @param  array<string|int, mixed>  $base
     * @param  array<string|int, mixed>  $incoming
     * @return array<string|int, mixed>
     */
    public static function mergeStrict(array $base, array $incoming, string $source, string $path = ''): array
    {
        foreach ($incoming as $key => $value) {
            $keyPath = $path === '' ? (string) $key : "{$path}.{$key}";

            if (! array_key_exists($key, $base)) {
                $base[$key] = $value;

                continue;
            }

            $existing = $base[$key];

            if (is_array($existing) && is_array($value)) {
                $base[$key] = self::mergeStrict($existing, $value, $source, $keyPath);

                continue;
            }

            $kind = is_array($existing) || is_array($value) ? 'type collision (scalar vs array)' : 'duplicate leaf key';

            throw new RuntimeException("Translation key [{$keyPath}] has a {$kind} in [{$source}].");
        }

        return $base;
    }

    /**
     * Root file (when present) followed by module files sorted alphabetically.
     *
     * @return list<string>
     */
    public static function files(string $locale, ?string $basePath = null): array
    {
        if (! self::isValidLocale($locale)) {
            return [];
        }

        $base = rtrim($basePath ?? lang_path(), '/\\');
        $files = [];

        if (is_file($root = "{$base}/{$locale}.json")) {
            $files[] = $root;
        }

        return [...$files, ...self::moduleFiles($locale, $basePath)];
    }

    /**
     * Only the `{base}/{locale}/*.json` module files, sorted alphabetically.
     *
     * @return list<string>
     */
    public static function moduleFiles(string $locale, ?string $basePath = null): array
    {
        if (! self::isValidLocale($locale)) {
            return [];
        }

        $base = rtrim($basePath ?? lang_path(), '/\\');
        $modules = array_values(array_filter(glob("{$base}/{$locale}/*.json") ?: [], 'is_file'));
        sort($modules, SORT_STRING);

        return $modules;
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadFile(string $file): array
    {
        return self::decode($file);
    }

    private static function isValidLocale(string $locale): bool
    {
        return preg_match('/^[a-zA-Z0-9_-]+$/', $locale) === 1;
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $file): array
    {
        $decoded = json_decode((string) file_get_contents($file), true);

        if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException("Translation file [{$file}] contains an invalid JSON structure.");
        }

        if ($decoded !== [] && array_is_list($decoded)) {
            throw new RuntimeException("Translation file [{$file}] must contain a JSON object, not a list.");
        }

        return $decoded;
    }
}
