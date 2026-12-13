<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penugasan pola rotasi ke karyawan (T6D-PR5, #1395).
 *
 * Satu baris per (pola, karyawan, tanggal mulai). Generate ulang dengan input sama tidak menduplikasi
 * karena unik di level DB (idempotensi).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shift_rotations', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('shift_pattern_id')->constrained('shift_patterns')->restrictOnDelete();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->string('status', 16)->default('active');
            $table->timestamps();

            $table->unique(['shift_pattern_id', 'employee_id', 'start_date'], 'shift_rotations_pattern_employee_start_unique');
            $table->index(['company_id', 'employee_id', 'start_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_rotations');
    }
};
