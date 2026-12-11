<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch instruksi pembayaran massal AP ke bank (Bank Host-to-Host, T5B-PR10 #1302).
 *
 * Status: draft -> approved -> exported, atau draft/approved -> cancelled.
 * Berkas instruksi hanya disimpan di disk privat (file_path + file_sha256).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ap_disbursement_batches', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('batch_number');
            $table->foreignId('source_bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('export_driver', 50)->default('standard_corporate_csv');
            $table->char('currency', 3);
            $table->unsignedInteger('payments_count')->default(0);
            $table->decimal('total_amount', 18, 2)->default(0);
            $table->string('status', 20)->default('draft');
            $table->string('file_path')->nullable();
            $table->char('file_sha256', 64)->nullable();
            $table->foreignId('prepared_by_user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('approved_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('exported_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'batch_number']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ap_disbursement_batches');
    }
};
