<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kunci idempoten penutupan shift POS (T6C-POS-PR6, #1255).
 *
 * `client_idempotency_key` pada `pos_shifts` adalah kunci pembukaan shift; penutupan (Z-Report)
 * membutuhkan kunci sendiri agar replay request tutup yang sama mengembalikan shift `closed`
 * tanpa memposting jurnal selisih kas dua kali.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pos_shifts', function (Blueprint $table) {
            $table->string('closing_client_idempotency_key', 100)->nullable()->after('client_idempotency_key');
            $table->unique(['company_id', 'closing_client_idempotency_key'], 'pos_shifts_company_closing_idempotency_uniq');
        });
    }

    public function down(): void
    {
        Schema::table('pos_shifts', function (Blueprint $table) {
            $table->dropUnique('pos_shifts_company_closing_idempotency_uniq');
            $table->dropColumn('closing_client_idempotency_key');
        });
    }
};
