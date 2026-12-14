<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Perangkat absensi biometrik (T6D-PR7, #1397). Perangkat mengirim data punch (ADMS/ZKTeco-class push)
 * dengan token per perangkat; token hanya disimpan sebagai hash SHA-256. Sistem TIDAK menyimpan template
 * biometrik. Semua FK memakai RESTRICT (aturan zero-rework: tidak ada nullOnDelete pada FK tenant).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('biometric_devices')) {
            return;
        }

        Schema::create('biometric_devices', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('serial_number', 80);
            $table->char('token_hash', 64)->unique();
            $table->timestamp('last_seen_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'serial_number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_devices');
    }
};
