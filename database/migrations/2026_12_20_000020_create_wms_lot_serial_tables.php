<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi WMS lanjutan (T2B-PR1, #991): pelacakan lot & serial.
 *
 * Migrasi ini murni aditif:
 * - kolom pelacakan pada `products` (default `none`/`fifo`, data lama tidak berubah);
 * - `product_lots`, `product_serials`, `stock_movement_lots`, `document_lot_allocations`.
 *
 * Tidak membuat `product_stocks` dan tidak menyeed `document_sequences`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('tracking_mode', 16)->default('none')->after('billing_model');
            $table->string('picking_strategy', 16)->default('fifo')->after('tracking_mode');
            $table->unsignedInteger('shelf_life_days')->nullable()->after('picking_strategy');
        });

        Schema::create('product_lots', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('lot_number', 64);
            $table->date('manufacture_date')->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('qty_on_hand', 15, 2)->default(0);
            $table->decimal('qty_reserved', 15, 2)->default(0);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->string('status', 24)->default('active');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_id', 'lot_number'], 'product_lots_wh_product_lot_unique');
            $table->index(['warehouse_id', 'product_id', 'status', 'expiry_date'], 'product_lots_wh_product_status_expiry_idx');
        });

        Schema::create('product_serials', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->nullOnDelete();
            $table->string('serial_number', 100);
            $table->string('status', 24)->default('in_stock');
            $table->foreignId('goods_receipt_item_id')->nullable()->constrained('goods_receipt_items')->nullOnDelete();
            $table->foreignId('delivery_order_item_id')->nullable()->constrained('delivery_order_items')->nullOnDelete();
            $table->date('warranty_end_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['product_id', 'serial_number'], 'product_serials_product_serial_unique');
            $table->index(['warehouse_id', 'product_id', 'status'], 'product_serials_wh_product_status_idx');
        });

        Schema::create('stock_movement_lots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_movement_id')->constrained('stock_movements')->cascadeOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->nullOnDelete();
            $table->foreignId('product_serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->decimal('quantity', 15, 2);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('document_lot_allocations', function (Blueprint $table): void {
            $table->id();
            $table->string('document_item_type', 120);
            $table->unsignedBigInteger('document_item_id');
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->nullOnDelete();
            $table->foreignId('product_serial_id')->nullable()->constrained('product_serials')->nullOnDelete();
            $table->string('lot_number', 64)->nullable();
            $table->date('expiry_date')->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->decimal('quantity', 15, 2);
            $table->timestamps();

            $table->index(['document_item_type', 'document_item_id'], 'document_lot_allocations_item_idx');
        });
    }

    public function down(): void
    {
        // Tabel wave/batch picking (2027) mereferensikan product_lots. Saat migrasi ini
        // di-rollback di luar urutan normal (mis. uji skema), dependen tersebut dilepas
        // lebih dulu agar FK tidak memblokir drop product_lots.
        Schema::dropIfExists('warehouse_pick_task_allocations');
        Schema::dropIfExists('warehouse_pick_tasks');
        Schema::dropIfExists('warehouse_pick_waves');

        Schema::dropIfExists('document_lot_allocations');
        Schema::dropIfExists('stock_movement_lots');
        Schema::dropIfExists('product_serials');
        Schema::dropIfExists('product_lots');

        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['tracking_mode', 'picking_strategy', 'shelf_life_days']);
        });
    }
};
