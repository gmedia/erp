<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batas kredit pelanggan O2C (T1B-PR5, blueprint §3.2 #7).
 *
 * Ekstensi aditif pada `customers` (nullable/default), tanpa mengubah kolom eksisting.
 * `credit_limit = 0` berarti tanpa batas kredit; `credit_hold` memblokir konfirmasi SO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->decimal('credit_limit', 15, 2)->default(0)->after('notes');
            $table->unsignedInteger('payment_terms_days')->default(30)->after('credit_limit');
            $table->boolean('credit_hold')->default(false)->after('payment_terms_days');
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->dropColumn(['credit_limit', 'payment_terms_days', 'credit_hold']);
        });
    }
};
