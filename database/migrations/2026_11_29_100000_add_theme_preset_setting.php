<?php

use App\Models\Setting;
use App\Theme\ThemePresets;
use Illuminate\Database\Migrations\Migration;

/**
 * Menambah Setting "theme_preset" pada grup general untuk instalasi yang sudah berjalan.
 * Idempoten: hanya menambah baris bila belum ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => ThemePresets::KEY],
            [
                'group' => ThemePresets::GROUP,
                'value' => ThemePresets::DEFAULT,
                'type' => 'string',
            ],
        );
    }

    public function down(): void
    {
        Setting::query()->where('key', ThemePresets::KEY)->delete();
    }
};
