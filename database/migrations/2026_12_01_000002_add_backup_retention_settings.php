<?php

use App\Backup\BackupRetentionSettings;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah grup Setting "backup" (retensi arsip) pada instalasi yang sudah berjalan.
 * Nilai awal sama dengan default `config/backup.php`, jadi perilaku tidak berubah.
 * Idempoten: baris yang sudah ada (dan mungkin sudah diubah admin) tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (BackupRetentionSettings::definitions() as $key => $definition) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                [
                    'group' => BackupRetentionSettings::GROUP,
                    'value' => (string) $definition['default'],
                    'type' => 'integer',
                ],
            );
        }
    }

    public function down(): void
    {
        Setting::query()
            ->where('group', BackupRetentionSettings::GROUP)
            ->delete();
    }
};
