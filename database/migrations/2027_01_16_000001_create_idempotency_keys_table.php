<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan idempotensi mutasi (T5C2-PR1, #1368).
 *
 * Satu baris per `(company_id, client_mutation_id)`. `client_mutation_id` adalah ULID yang dibuat
 * klien (antrean offline) dan dikirim sebagai header `Idempotency-Key`. Unik di level DB adalah
 * penjaga terakhir: dua permintaan paralel dengan kunci sama tidak mungkin sama-sama mengeksekusi.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            // Pemilik permintaan (null untuk endpoint publik). Ikut dalam hash: kunci yang sama dari
            // pengguna lain tidak pernah me-replay respons pengguna pertama.
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->char('client_mutation_id', 26);
            $table->string('endpoint', 120);
            $table->char('request_hash', 64);
            $table->enum('status', ['processing', 'completed', 'failed']);
            // Token fencing: hanya pemegang klaim terakhir yang boleh menulis/menghapus baris.
            $table->char('claim_token', 26);
            $table->unsignedSmallInteger('response_code')->nullable();
            $table->json('response_body')->nullable();
            $table->string('response_content_type', 120)->nullable();
            $table->timestamp('locked_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'client_mutation_id'], 'idempotency_keys_company_mutation_unique');
            $table->index(['status', 'locked_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
