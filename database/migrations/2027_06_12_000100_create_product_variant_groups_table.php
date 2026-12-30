<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Varian produk (#2254): setiap varian tetap produk biasa, grup hanya menautkan produk yang sejenis.
 *
 * `options` = daftar opsi berurutan, mis. [{"name":"Ukuran","values":["S","M"]}]. `variant_values` di produk berisi satu
 * nilai per opsi dengan urutan yang sama, dan `variant_key` adalah sidiknya supaya satu kombinasi hanya ada sekali.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('product_variant_groups')) {
            Schema::create('product_variant_groups', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                // Grup tanpa perusahaan = grup produk bersama, sama seperti produknya.
                $table->foreignId('company_id')->nullable()->constrained('companies')->cascadeOnDelete();
                $table->string('name');
                $table->string('code_prefix');
                $table->json('options');
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('products', 'variant_group_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->foreignId('variant_group_id')->nullable()->constrained('product_variant_groups')->restrictOnDelete();
                $table->json('variant_values')->nullable();
                $table->char('variant_key', 64)->nullable();

                $table->unique(['variant_group_id', 'variant_key'], 'products_variant_combination_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'variant_group_id')) {
            Schema::table('products', function (Blueprint $table): void {
                $table->dropForeign(['variant_group_id']);
                $table->dropUnique('products_variant_combination_unique');
                $table->dropColumn(['variant_group_id', 'variant_values', 'variant_key']);
            });
        }

        Schema::dropIfExists('product_variant_groups');
    }
};
