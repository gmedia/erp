<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Titik pemesanan ulang per (gudang, produk) untuk peringatan ATP rendah dan
 * pembuatan draf PurchaseRequest 1-klik (T2B-PR5, #1000).
 *
 * Migrasi ini murni aditif: tidak mengubah permission (sudah di
 * `2026_12_20_000021_add_wms_permissions`) dan tidak menyeed `document_sequences`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_reorder_points', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->decimal('min_qty', 15, 4);
            $table->decimal('max_qty', 15, 4)->nullable();
            $table->decimal('reorder_qty', 15, 4);
            $table->foreignId('preferred_supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->unsignedSmallInteger('lead_time_days')->default(7);
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_id'], 'warehouse_reorder_points_wh_prod_unique');
            $table->index(['branch_id', 'is_active']);
            $table->index(['company_id', 'branch_id']);
            $table->index(['product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('warehouse_reorder_points');
    }
};
