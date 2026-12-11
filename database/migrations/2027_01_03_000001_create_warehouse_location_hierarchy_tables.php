<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hierarki lokasi gudang Zone -> Rack -> Bin (T5C1-PR1, #1309).
 *
 * Aditif di atas `warehouses` dan `stock_movements.warehouse_id`: pergerakan stok level gudang
 * yang sudah ada tetap valid karena `stock_movements.warehouse_bin_id` nullable. FK lokasi memakai
 * RESTRICT agar lokasi yang masih dipakai tidak bisa dihapus (controller juga memberi 422 lebih dulu).
 *
 * `pos_terminals.default_bin_id` sengaja TIDAK diberi FK di sini: kolom itu sudah ada sebagai
 * `unsignedBigInteger` nullable sejak T6C-POS-PR1 dan mungkin sudah berisi nilai pada instalasi
 * lama; membiarkannya tanpa FK menjaga migrasi tetap kompatibel untuk DB baru maupun yang sudah ada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_zones', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('zone_type', 30)->default('storage');
            $table->string('temperature_class', 30)->default('ambient');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code'], 'warehouse_zones_warehouse_code_uniq');
            $table->index(['company_id', 'warehouse_id', 'is_active'], 'warehouse_zones_company_warehouse_active_idx');
        });

        Schema::create('warehouse_racks', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('warehouse_zone_id')->constrained('warehouse_zones')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 120);
            $table->string('aisle', 30)->nullable();
            $table->decimal('max_weight_kg', 14, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code'], 'warehouse_racks_warehouse_code_uniq');
            $table->index(['warehouse_zone_id', 'is_active'], 'warehouse_racks_zone_active_idx');
        });

        Schema::create('warehouse_bins', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('warehouse_zone_id')->constrained('warehouse_zones')->restrictOnDelete();
            $table->foreignId('warehouse_rack_id')->nullable()->constrained('warehouse_racks')->restrictOnDelete();
            $table->string('code', 60);
            $table->string('barcode', 80)->nullable();
            $table->string('level', 20)->nullable();
            $table->string('position', 20)->nullable();
            $table->string('bin_type', 30)->default('storage');
            $table->decimal('max_weight_kg', 14, 2)->nullable();
            $table->decimal('max_volume_m3', 14, 4)->nullable();
            $table->decimal('max_units', 18, 4)->nullable();
            $table->integer('pick_sequence')->default(100);
            $table->boolean('is_pickable')->default(true);
            $table->boolean('is_putaway_allowed')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['warehouse_id', 'code'], 'warehouse_bins_warehouse_code_uniq');
            $table->unique(['company_id', 'barcode'], 'warehouse_bins_company_barcode_uniq');
            $table->index(['warehouse_zone_id', 'warehouse_rack_id', 'is_active'], 'warehouse_bins_zone_rack_active_idx');
            $table->index(['warehouse_id', 'pick_sequence'], 'warehouse_bins_warehouse_pick_seq_idx');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('warehouse_bin_id')
                ->nullable()
                ->after('warehouse_id')
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
            $table->index(
                ['warehouse_id', 'warehouse_bin_id', 'product_id'],
                'stock_movements_warehouse_bin_product_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_movements_warehouse_bin_product_idx');
            $table->dropConstrainedForeignId('warehouse_bin_id');
        });

        Schema::dropIfExists('warehouse_bins');
        Schema::dropIfExists('warehouse_racks');
        Schema::dropIfExists('warehouse_zones');
    }
};
