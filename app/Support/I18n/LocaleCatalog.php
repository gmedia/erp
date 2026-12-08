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
            $catalog = array_replace_recursive($catalog, self::decode($file));
        }

        return $catalog;
    }

    /**
     * Root file (when present) followed by module files sorted alphabetically.
     *
     * @return list<string>
     */
    public static function files(string $locale, ?string $basePath = null): array
    {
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
        $base = rtrim($basePath ?? lang_path(), '/\\');
        $modules = glob("{$base}/{$locale}/*.json") ?: [];
        sort($modules);

        return $modules;
    }

    /**
     * @return array<string, mixed>
     */
    public static function loadFile(string $file): array
    {
        return self::decode($file);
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

        return $decoded;
    }
}
