<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom aditif custom fields v2 (T8B-CF1, #1637): aturan visibilitas bersyarat per definisi.
 * `custom_field_values.value_json` sudah tersedia dari T6A-PR2 (#1414), jadi tidak diduplikasi.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('custom_field_definitions') || Schema::hasColumn('custom_field_definitions', 'visibility_rule')) {
            return;
        }

        Schema::table('custom_field_definitions', function (Blueprint $table): void {
            $table->json('visibility_rule')->nullable()->after('validation');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('custom_field_definitions') || ! Schema::hasColumn('custom_field_definitions', 'visibility_rule')) {
            return;
        }

        Schema::table('custom_field_definitions', function (Blueprint $table): void {
            $table->dropColumn('visibility_rule');
        });
    }
};
