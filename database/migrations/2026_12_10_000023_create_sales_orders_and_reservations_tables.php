<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan penjualan O2C beserta milestone penagihan dan reservasi stok (T1B-PR5, blueprint §3.2 #3–4).
 *
 * Migrasi ini hanya skema. Definisi nomor `sales_order` (SO) dibuat on-demand oleh
 * GenerateSalesOrderNumber, bukan ditanam di sini, agar tidak terikat pada baris `companies`
 * tertentu dan tidak menghalangi penghapusan perusahaan.
 *
 * Reservasi stok memakai `stock_movements.balance_after` sebagai saldo sumber kebenaran.
 * Tabel ini tidak menyentuh `product_stocks`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('order_number', 64)->unique();
            $table->foreignId('sales_quotation_id')->nullable()->constrained('sales_quotations')->nullOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('default_warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->string('billing_mode', 24)->default('standard');
            $table->string('currency', 3)->default('IDR');
            $table->decimal('subtotal', 15, 2)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('grand_total', 15, 2)->default(0);
            $table->decimal('billed_amount', 15, 2)->default(0);
            $table->string('status', 32)->default('draft');
            $table->boolean('credit_override_approved')->default(false);
            $table->string('payment_terms', 100)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'status'], 'sales_orders_branch_status_idx');
            $table->index(['customer_id', 'status'], 'sales_orders_customer_status_idx');
        });

        Schema::create('sales_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('sales_quotation_item_id')->nullable()->constrained('sales_quotation_items')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->foreignId('warehouse_id')->nullable()->constrained('warehouses')->nullOnDelete();
            $table->string('item_type', 24)->default('stockable');
            $table->foreignId('unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->foreignId('account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('description', 500);
            $table->decimal('quantity', 15, 2);
            $table->decimal('delivered_quantity', 15, 2)->default(0);
            $table->decimal('returned_quantity', 15, 2)->default(0);
            $table->decimal('billed_quantity', 15, 2)->default(0);
            $table->decimal('unit_price', 15, 2);
            $table->string('price_source', 24)->default('manual_override');
            $table->decimal('discount_percent', 5, 2)->default(0);
            $table->foreignId('tax_group_id')->nullable()->constrained('tax_groups')->nullOnDelete();
            $table->foreignId('tax_rule_id')->nullable()->constrained('tax_rules')->nullOnDelete();
            $table->decimal('tax_percent', 8, 4)->default(0);
            $table->boolean('is_tax_inclusive')->default(false);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('sales_order_billing_milestones', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->unsignedInteger('sequence');
            $table->string('name', 150);
            $table->decimal('percentage', 5, 2);
            $table->decimal('amount', 15, 2);
            $table->string('due_condition', 255)->nullable();
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->nullOnDelete();
            $table->string('status', 24)->default('pending');
            $table->timestamps();

            $table->unique(['sales_order_id', 'sequence'], 'sales_order_milestones_sequence_unique');
        });

        Schema::create('stock_reservations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items')->cascadeOnDelete();
            $table->decimal('reserved_qty', 15, 2);
            $table->decimal('fulfilled_qty', 15, 2)->default(0);
            $table->decimal('released_qty', 15, 2)->default(0);
            $table->string('status', 24)->default('active');
            $table->timestamp('expires_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['warehouse_id', 'product_id', 'status'], 'stock_reservations_wh_product_status_idx');
            $table->index(['sales_order_id', 'status'], 'stock_reservations_so_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_reservations');
        Schema::dropIfExists('sales_order_billing_milestones');
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
    }
};
