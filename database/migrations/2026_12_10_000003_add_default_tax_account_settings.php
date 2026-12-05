<?php

use App\Models\Setting;
use Illuminate\Database\Migrations\Migration;

/**
 * Default akun GL pajak (#958, T1A-PR1). Nilai kosong = belum diatur.
 * Mapping akun pajak TIDAK disimpan di account_mappings (lihat blueprint §5.1).
 */
return new class extends Migration
{
    private const KEYS = [
        'tax_ppn_output_default_account_id',
        'tax_ppn_input_default_account_id',
        'tax_pph_prepaid_default_account_id',
        'tax_pph_payable_default_account_id',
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
