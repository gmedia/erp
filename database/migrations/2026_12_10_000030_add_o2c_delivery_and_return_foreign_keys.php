<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menambahkan FK pada kolom tautan O2C yang sebelumnya hanya berupa indeks
 * (2026_12_10_000024 menunda FK sampai tabel tujuannya ada).
 *
 * Semua kolom tetap nullable; penghapusan induk men-null-kan tautan (nullOnDelete),
 * sehingga faktur dan nota kredit standalone tidak terpengaruh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->foreign('delivery_order_id')->references('id')->on('delivery_orders')->nullOnDelete();
        });

        Schema::table('customer_invoice_items', function (Blueprint $table): void {
            $table->foreign('delivery_order_item_id')->references('id')->on('delivery_order_items')->nullOnDelete();
        });

        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->foreign('sales_return_id')->references('id')->on('sales_returns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('credit_notes', function (Blueprint $table): void {
            $table->dropForeign(['sales_return_id']);
        });

        Schema::table('customer_invoice_items', function (Blueprint $table): void {
            $table->dropForeign(['delivery_order_item_id']);
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropForeign(['delivery_order_id']);
        });
    }
};
