<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom kredit potong PPh pada alokasi pelunasan dan agregat invoice/bill (T1A-PR5, blueprint §3.2-E).
 * Aditif dengan default 0: alur tanpa bukti potong tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ar_receipt_allocations', function (Blueprint $table): void {
            $table->decimal('withholding_amount', 18, 2)->default(0);
            $table->foreignId('withholding_tax_slip_id')
                ->nullable()
                ->constrained('withholding_tax_slips')
                ->nullOnDelete();
            $table->index('withholding_tax_slip_id');
        });

        Schema::table('ap_payment_allocations', function (Blueprint $table): void {
            $table->decimal('withholding_amount', 18, 2)->default(0);
            $table->foreignId('withholding_tax_slip_id')
                ->nullable()
                ->constrained('withholding_tax_slips')
                ->nullOnDelete();
            $table->index('withholding_tax_slip_id');
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->decimal('withholding_tax_amount', 18, 2)->default(0);
        });

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->decimal('withholding_tax_amount', 18, 2)->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('ar_receipt_allocations', function (Blueprint $table): void {
            $table->dropForeign(['withholding_tax_slip_id']);
            $table->dropIndex(['withholding_tax_slip_id']);
            $table->dropColumn(['withholding_amount', 'withholding_tax_slip_id']);
        });

        Schema::table('ap_payment_allocations', function (Blueprint $table): void {
            $table->dropForeign(['withholding_tax_slip_id']);
            $table->dropIndex(['withholding_tax_slip_id']);
            $table->dropColumn(['withholding_amount', 'withholding_tax_slip_id']);
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropColumn('withholding_tax_amount');
        });

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->dropColumn('withholding_tax_amount');
        });
    }
};
