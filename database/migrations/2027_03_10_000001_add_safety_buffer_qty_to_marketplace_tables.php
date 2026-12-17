<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buffer stok pengaman per koneksi & pemetaan marketplace (T7B2-PR1a, #1619).
 *
 * - marketplace_connections.safety_buffer_qty: buffer default koneksi (default 0).
 * - marketplace_product_mappings.safety_buffer_qty: override per pemetaan; NULL berarti
 *   mewarisi buffer koneksi, sedangkan '0.0000' menimpa buffer koneksi non-nol menjadi nol.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_connections', function (Blueprint $table): void {
            $table->decimal('safety_buffer_qty', 18, 4)->default(0)->after('is_active');
        });

        Schema::table('marketplace_product_mappings', function (Blueprint $table): void {
            $table->decimal('safety_buffer_qty', 18, 4)->nullable()->after('external_sku');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_product_mappings', function (Blueprint $table): void {
            $table->dropColumn('safety_buffer_qty');
        });

        Schema::table('marketplace_connections', function (Blueprint $table): void {
            $table->dropColumn('safety_buffer_qty');
        });
    }
};
