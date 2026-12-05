<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_prices', function (Blueprint $table) {
            $table->decimal('min_qty', 15, 2)->default(1.00)->after('price');
            $table->foreignId('branch_id')->nullable()->after('customer_category_id')
                ->constrained('branches')->nullOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->after('branch_id')
                ->constrained('companies')->nullOnDelete();
            $table->string('currency', 3)->default('IDR')->after('company_id');
            $table->boolean('is_tax_inclusive')->default(false)->after('currency');
            $table->integer('priority')->default(0)->after('is_tax_inclusive');
            $table->boolean('is_active')->default(true)->after('priority');

            // Indeks dibuat sebelum unique lama dihapus: keduanya diawali product_id,
            // dan MariaDB membutuhkan indeks untuk FK product_id.
            $table->index(
                ['product_id', 'is_active', 'currency', 'effective_from', 'effective_until'],
                'pp_resolve_idx'
            );
            $table->index(
                ['product_id', 'customer_category_id', 'branch_id', 'min_qty'],
                'pp_match_idx'
            );
        });

        Schema::table('product_prices', function (Blueprint $table) {
            // Relaksasi unique: tier min_qty dan override cabang harus bisa berbagi tanggal efektif.
            $table->dropUnique('product_prices_product_category_effective_unique');
        });
    }

    public function down(): void
    {
        // Rollback gagal bila sudah ada baris tier/cabang yang berbagi kunci lama; bersihkan data dulu.
        Schema::table('product_prices', function (Blueprint $table) {
            $table->unique(
                ['product_id', 'customer_category_id', 'effective_from'],
                'product_prices_product_category_effective_unique'
            );
        });

        Schema::table('product_prices', function (Blueprint $table) {
            $table->dropIndex('pp_resolve_idx');
            $table->dropIndex('pp_match_idx');
            $table->dropForeign(['branch_id']);
            $table->dropForeign(['company_id']);
            $table->dropColumn([
                'min_qty',
                'branch_id',
                'company_id',
                'currency',
                'is_tax_inclusive',
                'priority',
                'is_active',
            ]);
        });
    }
};
