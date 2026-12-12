<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pengeluaran komponen/material ke subkontraktor (T6B-PR5, #1343).
 *
 * Setiap baris terhubung ke satu `stock_movements` keluar (`subcontract_issue`) sehingga ledger stok
 * gudang dan dokumen subkontrak tetap konsisten. Bin/lot opsional; gudang wajib.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subcontract_component_issues', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('subcontract_order_id')->constrained('subcontract_orders')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('warehouse_bin_id')->nullable()->constrained('warehouse_bins')->restrictOnDelete();
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->timestamp('issued_at');
            $table->foreignId('stock_movement_id')->nullable()->constrained('stock_movements')->restrictOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'subcontract_order_id'], 'subcontract_component_issues_company_order_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subcontract_component_issues');
    }
};
