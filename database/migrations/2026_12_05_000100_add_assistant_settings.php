<?php

use App\Assistant\AssistantSettings;
use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah grup Setting "assistant" (Asisten AI, F0a-1) pada instalasi yang sudah berjalan.
 *
 * Idempoten: baris yang sudah ada (dan mungkin sudah diubah admin) tidak disentuh.
 * Dibuat lewat migrasi, bukan seeder, agar instalasi produksi yang tidak menjalankan
 * seeder tetap memiliki seluruh kunci.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (AssistantSettings::definitions() as $key => $definition) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                [
                    'group' => AssistantSettings::GROUP,
                    'value' => $this->defaultValue($definition['default']),
                    'type' => $definition['type'],
                ],
            );
        }
    }

    public function down(): void
    {
        Setting::query()
            ->where('group', AssistantSettings::GROUP)
            ->delete();
    }

    private function defaultValue(mixed $default): ?string
    {
        return match (true) {
            $default === null => null,
            is_bool($default) => $default ? '1' : '0',
            default => (string) $default,
        };
    }
};
