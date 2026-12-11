<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Alokasi sortasi batch picking (T5C1-PR5, #1318).
 *
 * Satu tugas picking batch menggabungkan kebutuhan beberapa `DeliveryOrder` untuk kombinasi
 * (produk, lot, bin) yang sama. Rincian per pesanan disimpan di sini agar hasil picking dapat
 * disortir ke staging bin masing-masing sebelum dikirim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_pick_task_allocations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('warehouse_pick_task_id')
                ->constrained('warehouse_pick_tasks')
                ->cascadeOnDelete();
            // Non-nullable: setiap alokasi sortasi selalu berasal dari satu baris DO. FK RESTRICT
            // mencegah DO/barisnya dihapus saat alokasi masih ada (controller memberi 422 lebih dulu).
            $table->foreignId('delivery_order_id')->constrained('delivery_orders')->restrictOnDelete();
            $table->foreignId('delivery_order_item_id')
                ->constrained('delivery_order_items')
                ->restrictOnDelete();
            $table->foreignId('target_staging_bin_id')
                ->nullable()
                ->constrained('warehouse_bins')
                ->restrictOnDelete();
            $table->decimal('allocated_qty', 18, 4);
            $table->decimal('sorted_qty', 18, 4)->default(0);
            $table->string('status', 20)->default('pending');
            $table->foreignId('sorted_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('sorted_at')->nullable();
            $table->timestamps();

            $table->index(
                ['warehouse_pick_task_id', 'status'],
                'warehouse_pick_task_allocations_task_status_idx',
            );
            $table->index(
                ['delivery_order_item_id', 'status'],
                'warehouse_pick_task_allocations_do_item_status_idx',
            );
            $table->index(
                ['company_id', 'warehouse_pick_task_id'],
                'warehouse_pick_task_allocations_company_task_idx',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_pick_task_allocations');
    }
};
