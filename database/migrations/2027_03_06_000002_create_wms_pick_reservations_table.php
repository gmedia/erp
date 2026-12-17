<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pre-reservasi stok picking WMS (Track 7C PR1, #1578).
 *
 * Satu baris menahan kuantitas per `(warehouse_bin_id, product_lot_id)` untuk satu tugas
 * picking pada wave yang sudah dirilis, sehingga pemindaian RF offline memiliki anggaran
 * stok yang tidak bisa dipakai wave/pesanan lain. Semua FK memakai RESTRICT agar data
 * referensi yang masih dirujuk reservasi tidak dapat dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wms_pick_reservations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('warehouse_bin_id')->constrained('warehouse_bins')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->restrictOnDelete();
            $table->foreignId('warehouse_pick_wave_id')
                ->constrained('warehouse_pick_waves')
                ->restrictOnDelete();
            $table->foreignId('warehouse_pick_task_id')
                ->constrained('warehouse_pick_tasks')
                ->restrictOnDelete();
            $table->decimal('reserved_qty', 18, 4);
            $table->decimal('fulfilled_qty', 18, 4)->default(0);
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique('warehouse_pick_task_id', 'wms_pick_reservations_task_uniq');
            $table->index(
                ['company_id', 'warehouse_id', 'product_id', 'status'],
                'wms_pick_reservations_atp_idx',
            );
            $table->index(
                ['company_id', 'warehouse_bin_id', 'product_lot_id', 'status'],
                'wms_pick_reservations_bin_lot_idx',
            );
            $table->index(
                ['warehouse_pick_wave_id', 'status'],
                'wms_pick_reservations_wave_status_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wms_pick_reservations');
    }
};
