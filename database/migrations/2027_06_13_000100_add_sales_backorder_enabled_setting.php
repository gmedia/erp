<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Pengaturan pesanan yang melebihi stok (#2261). Nonaktif sampai admin menyalakannya, jadi upgrade tidak mengubah konfirmasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Setting::query()->firstOrCreate(
            ['key' => 'sales_backorder_enabled'],
            ['group' => 'sales', 'value' => '0', 'type' => 'boolean'],
        );
    }

    public function down(): void
    {
        Setting::query()->where('key', 'sales_backorder_enabled')->delete();
    }
};
