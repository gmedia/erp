<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Default akun GL selisih kurs (#990, T2A-PR1). Nilai kosong = belum diatur.
 * Mapping FX tidak disimpan di account_mappings, mengikuti pola akun pajak.
 */
return new class extends Migration
{
    private const KEYS = [
        'fx_realized_gain_account_id',
        'fx_realized_loss_account_id',
        'fx_unrealized_gain_account_id',
        'fx_unrealized_loss_account_id',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            Setting::query()->firstOrCreate(
                ['key' => $key],
                [
                    'group' => 'accounting',
                    'value' => null,
                    'type' => 'string',
                ]
            );
        }
    }

    public function down(): void
    {
        Setting::query()->whereIn('key', self::KEYS)->delete();
    }
};
