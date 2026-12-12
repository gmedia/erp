<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dimensi fisik produk untuk laporan okupansi bin (T5C1-PR7, #1320).
 *
 * Berat dan volume per unit bersifat opsional; bin tanpa kapasitas atau produk tanpa dimensi
 * tetap dihitung unitnya, sedangkan utilisasi berat/volume hanya muncul bila datanya lengkap.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->decimal('weight_kg', 12, 4)->nullable()->after('selling_price');
            $table->decimal('volume_m3', 12, 6)->nullable()->after('weight_kg');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['weight_kg', 'volume_m3']);
        });
    }
};
