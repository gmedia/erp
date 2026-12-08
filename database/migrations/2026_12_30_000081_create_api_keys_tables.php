<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * API key terlingkup & log pemakaian (T4E-PR1, #1088).
 *
 * `key_prefix` menyimpan `erp_live_<8 hex>` (unik, kunci pencarian); `key_hash` = SHA-256 hex
 * dari seluruh kunci plaintext (plaintext TIDAK PERNAH disimpan). Kolom waktu memakai `dateTime`
 * (bukan `timestamp`) agar aman dari batas Y2038.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('api_keys')) {
            Schema::create('api_keys', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->string('name', 120);
                $table->string('key_prefix', 32)->unique();
                $table->char('key_hash', 64)->unique();
                $table->char('last4', 4);
                $table->json('scopes');
                $table->json('allowed_fields');
                $table->json('allowed_ips')->nullable();
                $table->unsignedInteger('rate_limit_per_minute')->default(60);
                $table->dateTime('expires_at')->nullable();
                $table->dateTime('revoked_at')->nullable();
                $table->dateTime('last_used_at')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['company_id', 'revoked_at']);
            });
        }

        if (! Schema::hasTable('api_key_usage_logs')) {
            Schema::create('api_key_usage_logs', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('api_key_id')->constrained('api_keys')->cascadeOnDelete();
                $table->foreignId('company_id')->constrained('companies')->cascadeOnDelete();
                $table->string('method', 10);
                $table->string('path', 255);
                $table->unsignedSmallInteger('status_code');
                $table->string('ip_address', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->unsignedInteger('duration_ms')->nullable();
                $table->dateTime('created_at')->index();

                $table->index(['api_key_id', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('api_key_usage_logs');
        Schema::dropIfExists('api_keys');
    }
};
