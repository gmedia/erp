<?php

namespace App\Support\Uploads;

/**
 * Aturan purpose chunk upload yang dipakai bersama oleh init, complete, dan promote:
 * ketersediaan purpose per environment dan allowlist ekstensi (CWE-434).
 */
final class UploadPurposePolicy
{
    /** Purpose yang hanya boleh ada di environment non-produksi. */
    private const NON_PRODUCTION_PURPOSES = ['test'];

    /**
     * Purpose yang dapat dipakai pada environment saat ini.
     *
     * @return list<string>
     */
    public static function availablePurposes(): array
    {
        $purposes = array_map(strval(...), array_keys((array) config('uploads.purposes', [])));

        if (app()->environment(['local', 'testing'])) {
            return $purposes;
        }

        return array_values(array_diff($purposes, self::NON_PRODUCTION_PURPOSES));
    }

    /**
     * Ekstensi huruf kecil dari nama berkas ('' bila tidak ada).
     */
    public static function extensionOf(string $fileName): string
    {
        return strtolower(pathinfo(basename($fileName), PATHINFO_EXTENSION));
    }

    /**
     * @return list<string>
     */
    public static function allowedExtensions(string $purpose): array
    {
        $extensions = config('uploads.purposes.' . $purpose . '.extensions');

        if (! is_array($extensions)) {
            return [];
        }

        return array_values(array_map(strtolower(...), array_filter($extensions, is_string(...))));
    }

    public static function isExtensionAllowed(string $purpose, string $fileName): bool
    {
        $extension = self::extensionOf($fileName);

        return $extension !== '' && in_array($extension, self::allowedExtensions($purpose), true);
    }
}
