<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adapter PJAP/CoreTax API opsional (T5B-PR11, #1303): konfigurasi per perusahaan dan riwayat
 * pengiriman batch ekspor. Nonaktif secara default (`is_active = false`); ekspor XML/CSV mandiri
 * tetap jalur utama. Kredensial disimpan terenkripsi (cast `encrypted`) dan tidak pernah
 * diserialisasi. Seluruh FK bisnis RESTRICT; kolom waktu bisnis memakai DATETIME.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pjap_configs', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('driver', 40)->default('generic_https');
            $table->string('endpoint_url', 2048)->nullable();
            $table->text('api_key_encrypted')->nullable();
            $table->text('webhook_secret_encrypted')->nullable();
            $table->boolean('is_active')->default(false);
            $table->foreignId('updated_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique('company_id');
        });

        Schema::create('pjap_submissions', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('coretax_export_batch_id')->constrained('coretax_export_batches')->restrictOnDelete();
            $table->string('driver', 40);
            $table->string('idempotency_key', 100);
            $table->string('status', 20)->default('pending');
            $table->string('external_reference', 191)->nullable();
            $table->string('response_code', 40)->nullable();
            $table->text('response_summary')->nullable();
            $table->foreignId('submitted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->dateTime('submitted_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'idempotency_key'], 'pjap_company_idempotency_uniq');
            $table->unique(['company_id', 'coretax_export_batch_id'], 'pjap_company_batch_uniq');
            $table->index(['coretax_export_batch_id', 'status'], 'pjap_batch_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pjap_submissions');
        Schema::dropIfExists('pjap_configs');
    }
};
