<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Baris instruksi pembayaran massal AP (Bank Host-to-Host, T5B-PR10 #1302).
 *
 * Satu ApPayment hanya boleh berada di satu batch aktif (draft/approved/exported);
 * penegakan lintas batch dilakukan di transaksi pembuatan batch dengan lock baris
 * ap_payments, sedangkan unique(batch, payment) mencegah duplikasi di batch yang sama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ap_disbursement_batch_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ap_disbursement_batch_id')
                ->constrained('ap_disbursement_batches')
                ->cascadeOnDelete();
            $table->foreignId('ap_payment_id')->constrained('ap_payments')->restrictOnDelete();
            $table->string('beneficiary_name');
            $table->string('beneficiary_bank_code', 20)->nullable();
            $table->string('beneficiary_account_number', 50);
            $table->decimal('amount', 18, 2);
            $table->string('reference_note')->nullable();
            $table->timestamps();

            $table->unique(['ap_disbursement_batch_id', 'ap_payment_id'], 'ap_disb_batch_item_unique');
            $table->index('ap_payment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ap_disbursement_batch_items');
    }
};
