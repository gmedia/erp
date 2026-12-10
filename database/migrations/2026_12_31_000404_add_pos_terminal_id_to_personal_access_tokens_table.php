<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Token Sanctum aplikasi kasir terikat ke satu terminal POS (T6C-POS-PR4, #1248). Kolom nullable:
 * token umum (web/mobile) tetap `pos_terminal_id = null`. Tanpa FK fisik agar `down()` migrasi fondasi
 * (`pos_terminals`) tetap dapat berjalan; token terminal dihapus bersama terminalnya lewat hook
 * `PosTerminal::deleting` (AppServiceProvider), setara `ON DELETE CASCADE`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('personal_access_tokens', 'pos_terminal_id')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('pos_terminal_id')->nullable()->after('tokenable_id')->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('personal_access_tokens', 'pos_terminal_id')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['pos_terminal_id']);
            $table->dropColumn('pos_terminal_id');
        });
    }
};
