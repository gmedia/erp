<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Log punch mentah perangkat biometrik (T6D-PR7, #1397). Hanya menyimpan identifier karyawan, waktu,
 * arah, dan payload perangkat untuk audit (tanpa template biometrik). Idempotensi dijaga unique
 * `(biometric_device_id, dedupe_hash)`. Semua FK memakai RESTRICT.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('biometric_attendance_logs')) {
            return;
        }

        Schema::create('biometric_attendance_logs', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('biometric_device_id')->constrained('biometric_devices')->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->string('employee_code', 40);
            $table->timestamp('punched_at');
            $table->string('direction', 10)->default('unknown');
            $table->char('dedupe_hash', 64);
            $table->json('raw_payload')->nullable();
            $table->foreignId('attendance_record_id')->nullable()->constrained('attendance_records')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->string('error_code', 60)->nullable();
            $table->timestamps();

            $table->unique(['biometric_device_id', 'dedupe_hash']);
            $table->index(['company_id', 'punched_at']);
            $table->index('employee_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('biometric_attendance_logs');
    }
};
