<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aturan directed putaway data-driven (T5C1-PR2, #1310).
 *
 * Aditif di atas hierarki Zone -> Rack -> Bin (T5C1-PR1): setiap baris menentukan preferensi
 * penempatan barang masuk untuk satu gudang. `priority` kecil = dievaluasi lebih dulu.
 * `product_id`/`product_category_id` null berarti aturan berlaku umum; `target_zone_id` null
 * berarti semua zona. FK memakai RESTRICT agar lokasi/perusahaan yang masih dirujuk aturan
 * tidak bisa dihapus (controller memberi 422 lebih dulu untuk zona yang masih dipakai).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_putaway_rules', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('priority')->default(100);
            $table->foreignId('product_category_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->string('required_temperature_class', 24)->nullable();
            $table->foreignId('target_zone_id')->nullable()->constrained('warehouse_zones')->restrictOnDelete();
            $table->string('target_bin_type', 24)->default('storage');
            $table->boolean('prefer_same_product_bin')->default(false);
            $table->boolean('prefer_same_lot_bin')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'warehouse_id', 'is_active', 'priority'], 'warehouse_putaway_rules_scope_idx');
            $table->index(['warehouse_id', 'product_id', 'product_category_id'], 'warehouse_putaway_rules_match_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_putaway_rules');
    }
};
