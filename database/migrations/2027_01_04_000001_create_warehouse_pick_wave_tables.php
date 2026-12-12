<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wave picking (T5C1-PR4, #1317): gelombang picking lintas beberapa `DeliveryOrder`
 * dalam satu gudang, dengan tugas picking yang diurutkan menurut `warehouse_bins.pick_sequence`.
 *
 * Aditif di atas hierarki lokasi (T5C1-PR1) dan `stock_movements.warehouse_bin_id`:
 * pergerakan stok level gudang tetap valid karena kolom bin nullable. FK memakai RESTRICT agar
 * data referensi yang masih dipakai tidak bisa dihapus; hanya baris tugas yang ikut terhapus
 * bersama wave-nya (cascade).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_pick_waves', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('wave_number', 40);
            $table->string('status', 20)->default('draft');
            $table->string('picking_mode', 20)->default('wave');
            $table->foreignId('staging_bin_id')->nullable()->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('created_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('released_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'wave_number'], 'warehouse_pick_waves_company_number_uniq');
            $table->index(
                ['company_id', 'warehouse_id', 'status'],
                'warehouse_pick_waves_company_warehouse_status_idx',
            );
        });

        Schema::create('warehouse_pick_tasks', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_pick_wave_id')
                ->constrained('warehouse_pick_waves')
                ->cascadeOnDelete();
            $table->foreignId('delivery_order_id')->nullable()->constrained('delivery_orders')->restrictOnDelete();
            $table->foreignId('delivery_order_item_id')
                ->nullable()
                ->constrained('delivery_order_items')
                ->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->restrictOnDelete();
            $table->foreignId('source_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('target_staging_bin_id')
                ->nullable()
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
            $table->integer('pick_sequence')->default(100);
            $table->decimal('requested_qty', 18, 4);
            $table->decimal('picked_qty', 18, 4)->default(0);
            $table->string('status', 20)->default('pending');
            $table->foreignId('picked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('picked_at')->nullable();
            $table->timestamps();

            $table->index(
                ['warehouse_pick_wave_id', 'pick_sequence', 'id'],
                'warehouse_pick_tasks_wave_sequence_idx',
            );
            $table->index(['delivery_order_item_id', 'status'], 'warehouse_pick_tasks_do_item_status_idx');
            $table->index(
                ['company_id', 'warehouse_pick_wave_id'],
                'warehouse_pick_tasks_company_wave_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_pick_tasks');
        Schema::dropIfExists('warehouse_pick_waves');
    }
};
