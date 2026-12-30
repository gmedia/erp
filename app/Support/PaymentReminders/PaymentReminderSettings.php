<?php

declare(strict_types=1);

namespace App\Support\PaymentReminders;

use App\Models\Setting;

/**
 * Pengaturan pengingat tagihan otomatis (#2248), berlaku untuk seluruh perusahaan di instalasi ini.
 */
final class PaymentReminderSettings
{
    /** @var list<int> */
    public const DEFAULT_DAYS = [3, 14, 30];

    public const MAX_STAGES = 5;

    public const MAX_DAYS = 365;

    /** @var list<string> */
    public const LOCALES = ['id', 'en'];

    public static function enabled(): bool
    {
        return (bool) Setting::get('payment_reminder_enabled', false);
    }

    /**
     * Hari setelah jatuh tempo, menaik. Posisi pertama adalah jenjang 1.
     *
     * @return list<int>
     */
    public static function days(): array
    {
        return self::parseDays(Setting::get('payment_reminder_days')) ?? self::DEFAULT_DAYS;
    }

    public static function locale(): string
    {
        $locale = Setting::get('payment_reminder_locale');

        return in_array($locale, self::LOCALES, true) ? $locale : self::LOCALES[0];
    }

    /**
     * Daftar seperti `3, 14, 30`: 1 sampai 5 angka bulat, masing-masing 1 sampai 365, dan selalu menaik.
     *
     * @return list<int>|null null bila daftarnya tidak valid
     */
    public static function parseDays(mixed $value): ?array
    {
        if (! is_string($value) || preg_match('/\A\s*\d{1,3}(\s*,\s*\d{1,3})*\s*\z/', $value) !== 1) {
            return null;
        }

        $days = array_map(static fn (string $day): int => (int) trim($day), explode(',', $value));

        if (count($days) > self::MAX_STAGES) {
            return null;
        }

        $previous = 0;
        foreach ($days as $day) {
            if ($day <= $previous || $day > self::MAX_DAYS) {
                return null;
            }

            $previous = $day;
        }

        return $days;
    }
}
