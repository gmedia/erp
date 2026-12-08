<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Endpoint webhook keluar & antrean pengiriman (T4E-PR2, #1091).
 *
 * `signing_secret` / `previous_secret` disimpan terenkripsi (text). Kolom waktu memakai `dateTime`
 * (bukan `timestamp`) agar aman dari batas Y2038. `idempotency_key` unik per endpoint.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('webhook_endpoints')) {
            Schema::create('webhook_endpoints', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('name', 120);
                $table->string('url', 500);
                $table->json('events');
                $table->text('signing_secret');
                $table->text('previous_secret')->nullable();
                $table->dateTime('previous_secret_expires_at')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('consecutive_failures')->default(0);
                $table->dateTime('disabled_at')->nullable();
                $table->string('disabled_reason', 255)->nullable();
                $table->dateTime('last_delivered_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'is_active']);
            });
        }

        if (! Schema::hasTable('webhook_deliveries')) {
            Schema::create('webhook_deliveries', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('webhook_endpoint_id')->constrained('webhook_endpoints')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->string('event', 80);
                $table->string('idempotency_key', 120);
                $table->json('payload');
                $table->enum('status', ['pending', 'delivered', 'failed', 'dead_letter'])->default('pending');
                $table->unsignedTinyInteger('attempts')->default(0);
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->text('response_body')->nullable();
                $table->text('error_message')->nullable();
                $table->dateTime('next_retry_at')->nullable();
                $table->dateTime('delivered_at')->nullable();
                $table->timestamps();

                $table->unique(['webhook_endpoint_id', 'idempotency_key'], 'webhook_deliveries_endpoint_idempotency_unique');
                $table->index(['company_id', 'status']);
                $table->index(['webhook_endpoint_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_deliveries');
        Schema::dropIfExists('webhook_endpoints');
    }
};
