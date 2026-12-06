<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Landed cost (T2B-PR7, #1015): biaya pembelian tambahan (freight, bea, asuransi, dll.) yang
 * dialokasikan proporsional ke baris penerimaan barang. Porsi yang masih di gudang menambah nilai
 * persediaan (11300); porsi yang sudah terjual menjadi HPP tambahan (51000).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('landed_costs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('landed_cost_number', 64)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->date('cost_date');
            $table->string('allocation_method', 20);
            $table->char('currency', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->decimal('total_cost', 18, 2)->default(0);
            $table->decimal('base_total_cost', 18, 2)->default(0);
            $table->string('status', 20)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['branch_id', 'status']);
            $table->index('goods_receipt_id');
        });

        Schema::create('landed_cost_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->string('cost_type', 32);
            $table->string('description', 255);
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->nullOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->constrained('supplier_bills')->nullOnDelete();
            $table->foreignId('credit_account_id')->constrained('accounts')->restrictOnDelete();
            $table->decimal('amount', 18, 2);
            $table->decimal('base_amount', 18, 2);
            $table->timestamps();
        });

        Schema::create('landed_cost_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('landed_cost_id')->constrained('landed_costs')->cascadeOnDelete();
            $table->foreignId('goods_receipt_item_id')->constrained('goods_receipt_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->decimal('original_qty', 15, 2);
            $table->decimal('remaining_qty_at_post', 15, 2)->default(0);
            $table->decimal('allocated_amount', 18, 2);
            $table->decimal('inventory_amount', 18, 2)->default(0);
            $table->decimal('cogs_amount', 18, 2)->default(0);
            $table->decimal('unit_cost_delta', 18, 6)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('landed_cost_allocations');
        Schema::dropIfExists('landed_cost_lines');
        Schema::dropIfExists('landed_costs');
    }
};
