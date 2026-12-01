<?php

namespace App\Console\Commands;

use App\Backup\BackupRetentionSettings;
use Spatie\Backup\Commands\CleanupCommand;
use Throwable;

/**
 * `backup:clean` dengan retensi dari Pengaturan Admin.
 *
 * Command Spatie membaca `config('backup.cleanup.default_strategy')` saat berjalan,
 * jadi nilai tersimpan diterapkan tepat sebelum cleanup. Binding di
 * SystemHealthServiceProvider membuat command ini menggantikan command paket.
 */
class CleanupBackupsCommand extends CleanupCommand
{
    public function handle(): int
    {
        try {
            BackupRetentionSettings::applyToConfig();
        } catch (Throwable $exception) {
            report($exception);
        }

        return parent::handle();
    }
}
