<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Process manufacturing co-product & by-product (T9B-PR3, #1683).
 *
 * - `bom_version_outputs`: daftar output standar per versi BOM (primary, co_product, by_product)
 *   beserta parameter alokasi biaya bersama (NRV, bobot fisik, atau persentase tetap).
 * - `production_order_outputs`: output aktual per perintah produksi, hasil alokasi biaya bersama
 *   (`allocated_total_cost`, `allocated_unit_cost`), dan `lot_code` untuk alokasi lot masuk.
 *
 * Seluruh FK tenant/produk memakai restrictOnDelete; hanya relasi dokumen (versi BOM / order)
 * yang cascadeOnDelete agar penghapusan draft tidak meninggalkan baris yatim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bom_version_outputs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bom_version_id')->constrained('bom_versions')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('output_role', 24);
            $table->decimal('yield_quantity', 15, 4);
            $table->string('allocation_method', 24)->default('nrv');
            $table->decimal('allocation_percent', 8, 4)->nullable();
            $table->decimal('estimated_selling_price', 15, 4)->default(0);
            $table->decimal('separable_further_cost', 15, 4)->default(0);
            $table->decimal('physical_weight_factor', 15, 4)->default(1);
            $table->timestamps();

            $table->unique(['bom_version_id', 'product_id'], 'bom_ver_outputs_ver_prod_unique');
        });

        Schema::create('production_order_outputs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('production_order_id')->constrained('production_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('output_role', 24);
            $table->string('allocation_method', 24)->default('nrv');
            $table->decimal('allocation_percent', 8, 4)->nullable();
            $table->decimal('planned_qty', 15, 4)->default(0);
            $table->decimal('actual_good_qty', 15, 4)->default(0);
            $table->decimal('scrap_qty', 15, 4)->default(0);
            $table->decimal('estimated_selling_price', 15, 4)->default(0);
            $table->decimal('separable_further_cost', 15, 4)->default(0);
            $table->decimal('physical_weight_factor', 15, 4)->default(1);
            $table->decimal('allocated_total_cost', 15, 2)->default(0);
            $table->decimal('allocated_unit_cost', 15, 6)->default(0);
            $table->string('lot_code', 80)->nullable();
            $table->timestamps();

            $table->unique(['production_order_id', 'product_id'], 'prod_order_outputs_order_prod_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_order_outputs');
        Schema::dropIfExists('bom_version_outputs');
    }
};
