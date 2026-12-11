<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Baris barang yang dikirim ke subkontraktor (T6B-PR5, #1343).
 *
 * `quantity_remaining` dihitung di resource sebagai `sent - returned - scrap` (BCMath), bukan disimpan,
 * agar tidak ada kolom turunan yang bisa basi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subcontract_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subcontract_order_id')->constrained('subcontract_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('quantity_sent', 18, 4)->default(0);
            $table->decimal('quantity_returned', 18, 4)->default(0);
            $table->decimal('quantity_scrap', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['subcontract_order_id', 'product_id'], 'subcontract_order_items_order_product_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subcontract_order_items');
    }
};
