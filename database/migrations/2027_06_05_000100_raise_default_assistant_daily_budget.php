<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Naikkan default kuota token harian Asisten AI dari 100000 ke 500000 untuk
 * instalasi yang masih memakai nilai bawaan lama (belum diubah admin).
 *
 * Idempoten: hanya baris dengan value '100000' yang diubah; nilai kustom lain
 * (termasuk yang sudah dinaikkan admin atau sudah 500000) tidak disentuh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::query()
            ->where('key', 'assistant_daily_budget_units')
            ->where('value', '100000')
            ->update(['value' => '500000']);

        Setting::clearSharedCache();
    }

    public function down(): void
    {
        // Intentionally empty. Kuota yang sudah terlanjur dinaikkan atau diubah admin tidak diturunkan kembali; no-op aman diulang.
    }
};
