<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Surat jalan / pengiriman barang O2C (T1B-PR7, blueprint §3.2 #5, §4.2).
 *
 * Migrasi ini hanya skema. Nomor `delivery_order` (DO) dibuat on-demand lewat
 * GenerateDeliveryOrderNumberAction (EnsureDefaultDocumentSequenceAction), bukan ditanam di sini.
 *
 * `branch_id` = cabang penjualan (dari SalesOrder); `warehouse_id` = gudang pengirim fisik.
 * Keduanya dapat berbeda cabang (skenario kliring 1999-IBC).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('delivery_orders', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('delivery_number', 64)->unique();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->date('delivery_date');
            $table->text('shipping_address')->nullable();
            $table->string('driver_name', 120)->nullable();
            $table->string('vehicle_number', 32)->nullable();
            $table->string('tracking_number', 64)->nullable();
            $table->string('status', 24)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('dispatched_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status'], 'delivery_orders_branch_status_idx');
            $table->index(['sales_order_id', 'status'], 'delivery_orders_so_status_idx');
            $table->index(['warehouse_id', 'delivery_date'], 'delivery_orders_wh_date_idx');
        });

        Schema::create('delivery_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('delivery_order_id')->constrained('delivery_orders')->cascadeOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->decimal('quantity_ordered', 15, 2);
            $table->decimal('quantity_delivered', 15, 2);
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->decimal('cogs_amount', 15, 2)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_order_items');
        Schema::dropIfExists('delivery_orders');
    }
};
