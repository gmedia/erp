<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tautan O2C pada tabel AR eksisting (T1B-PR6, blueprint §3.2 #7).
 *
 * Seluruh kolom bersifat nullable dan aditif. Faktur dan nota kredit standalone (v1.4.0)
 * tetap valid dengan semua kolom ini null.
 *
 * - FK aktif: sales_order_id, sales_order_milestone_id, sales_order_item_id (tabel sudah ada).
 * - Tanpa FK (kolom indeks saja): delivery_order_id, delivery_order_item_id, sales_return_id.
 *   Tabel tujuannya dibuat di T1B-PR7/T1B-PR8; FK ditambahkan di migrasi lanjutan saat itu.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->foreignId('sales_order_id')->nullable()->constrained('sales_orders')->nullOnDelete();
            $table->unsignedBigInteger('delivery_order_id')->nullable()->index();
            $table->foreignId('sales_order_milestone_id')->nullable()->constrained('sales_order_billing_milestones')->nullOnDelete();
        });

        Schema::table('customer_invoice_items', function (Blueprint $table): void {
            $table->foreignId('sales_order_item_id')->nullable()->constrained('sales_order_items')->nullOnDelete();
            $table->unsignedBigInteger('delivery_order_item_id')->nullable()->index();
        });

        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->unsignedBigInteger('sales_return_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropIndex(['sales_return_id']);
            $table->dropColumn('sales_return_id');
        });

        Schema::table('customer_invoice_items', function (Blueprint $table): void {
            $table->dropForeign(['sales_order_item_id']);
            $table->dropIndex(['delivery_order_item_id']);
            $table->dropColumn(['sales_order_item_id', 'delivery_order_item_id']);
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropForeign(['sales_order_id']);
            $table->dropForeign(['sales_order_milestone_id']);
            $table->dropIndex(['delivery_order_id']);
            $table->dropColumn(['sales_order_id', 'delivery_order_id', 'sales_order_milestone_id']);
        });
    }
};
