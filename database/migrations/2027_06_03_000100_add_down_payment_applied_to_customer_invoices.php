<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uang muka yang sudah dipakai untuk faktur pelanggan (#2097), termasuk PPN. Nilainya jumlah alokasi uang muka aktif dan
 * hanya ditulis server. Aman diulang: kolom yang sudah ada (atau sudah hilang saat rollback) dilewati.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('customer_invoices', 'down_payment_applied')) {
            return;
        }

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->decimal('down_payment_applied', 15, 2)->default(0)->after('withholding_tax_amount');
        });
    }

    public function down(): void
    {
        if (! Schema::hasColumn('customer_invoices', 'down_payment_applied')) {
            return;
        }

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropColumn('down_payment_applied');
        });
    }
};
