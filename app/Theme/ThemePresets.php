<?php

namespace App\Theme;

use App\Models\Setting;

/**
 * Preset warna utama perusahaan yang boleh dipilih di Pengaturan Admin.
 * Nilai disimpan sebagai Setting grup "general" dengan key "theme_preset".
 */
final class ThemePresets
{
    public const GROUP = 'general';

    public const KEY = 'theme_preset';

    public const DEFAULT = 'neutral';

    /**
     * Daftar preset yang tersedia. `neutral` memakai token tema bawaan.
     *
     * @return list<string>
     */
    public static function all(): array
    {
        return [
            'neutral',
            'blue',
            'green',
            'maroon',
            'orange',
            'purple',
            'teal',
        ];
    }

    public static function isValid(string $value): bool
    {
        return in_array($value, self::all(), true);
    }

    /**
     * Preset aktif, dengan fallback ke default bila nilai tidak dikenal.
     */
    public static function current(): string
    {
        $values = Setting::getManyCached([self::KEY]);

        return self::normalize($values[self::KEY] ?? null);
    }

    public static function normalize(mixed $value): string
    {
        return is_string($value) && self::isValid($value) ? $value : self::DEFAULT;
    }
}
