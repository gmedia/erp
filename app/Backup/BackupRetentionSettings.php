<?php

namespace App\Backup;

use App\Models\Setting;
use InvalidArgumentException;

/**
 * Retensi arsip backup. Nilai dibaca dari grup Setting "backup" sehingga bisa
 * diubah di Pengaturan Admin tanpa akses server. Default di sini sama dengan
 * nilai `config/backup.php` supaya perilaku tidak berubah saat key belum ada.
 */
final class BackupRetentionSettings
{
    public const GROUP = 'backup';

    public const KEEP_ALL_DAYS = 'backup_keep_all_days';

    public const KEEP_DAILY_DAYS = 'backup_keep_daily_days';

    public const KEEP_WEEKLY_WEEKS = 'backup_keep_weekly_weeks';

    public const KEEP_MONTHLY_MONTHS = 'backup_keep_monthly_months';

    public const KEEP_YEARLY_YEARS = 'backup_keep_yearly_years';

    public const MAX_STORAGE_MB = 'backup_max_storage_mb';

    /**
     * @return array<string, array{default: int, label: string, min: int, max: int, config_key: string}>
     */
    public static function definitions(): array
    {
        return [
            self::KEEP_ALL_DAYS => [
                'default' => 7,
                'label' => 'admin.backup.keep_all_label',
                'min' => 1,
                'max' => 90,
                'config_key' => 'keep_all_backups_for_days',
            ],
            self::KEEP_DAILY_DAYS => [
                'default' => 16,
                'label' => 'admin.backup.keep_daily_label',
                'min' => 1,
                'max' => 365,
                'config_key' => 'keep_daily_backups_for_days',
            ],
            self::KEEP_WEEKLY_WEEKS => [
                'default' => 8,
                'label' => 'admin.backup.keep_weekly_label',
                'min' => 0,
                'max' => 104,
                'config_key' => 'keep_weekly_backups_for_weeks',
            ],
            self::KEEP_MONTHLY_MONTHS => [
                'default' => 4,
                'label' => 'admin.backup.keep_monthly_label',
                'min' => 0,
                'max' => 60,
                'config_key' => 'keep_monthly_backups_for_months',
            ],
            self::KEEP_YEARLY_YEARS => [
                'default' => 2,
                'label' => 'admin.backup.keep_yearly_label',
                'min' => 0,
                'max' => 10,
                'config_key' => 'keep_yearly_backups_for_years',
            ],
            self::MAX_STORAGE_MB => [
                'default' => 5000,
                'label' => 'admin.backup.max_storage_label',
                'min' => 100,
                'max' => 100000,
                'config_key' => 'delete_oldest_backups_when_using_more_megabytes_than',
            ],
        ];
    }

    /**
     * Nilai tersimpan, atau default bila key belum ada.
     */
    public static function get(string $key): int
    {
        $definition = self::definitions()[$key] ?? null;

        if ($definition === null) {
            throw new InvalidArgumentException("Unknown backup retention setting [{$key}].");
        }

        $value = Setting::get($key);

        if (! is_numeric($value)) {
            return $definition['default'];
        }

        $value = (int) $value;

        // Nilai kosong/rusak (mis. field dikosongkan) tidak boleh membuat cleanup
        // menghapus arsip di luar rentang yang diizinkan.
        return $value >= $definition['min'] && $value <= $definition['max']
            ? $value
            : $definition['default'];
    }

    /**
     * Nilai retensi dalam bentuk key konfigurasi `backup.cleanup.default_strategy.*`.
     *
     * @return array<string, int>
     */
    public static function configOverrides(): array
    {
        $overrides = [];

        foreach (self::definitions() as $key => $definition) {
            $overrides['backup.cleanup.default_strategy.' . $definition['config_key']] = self::get($key);
        }

        return $overrides;
    }

    /**
     * Terapkan retensi tersimpan ke konfigurasi yang dibaca `backup:clean`.
     */
    public static function applyToConfig(): void
    {
        config(self::configOverrides());
    }
}
