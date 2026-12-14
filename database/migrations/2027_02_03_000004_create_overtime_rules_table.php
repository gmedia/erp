<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Aturan pengali lembur per perusahaan dan shift (T6D-PR5, #1395).
 *
 * `work_shift_id` null = aturan default perusahaan. Unik memakai kolom virtual `shift_scope_key`
 * (COALESCE ke 0) karena MariaDB menganggap NULL berbeda pada unique index (pola sama dengan
 * `public_holidays`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('overtime_rules', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('work_shift_id')->nullable()->constrained('work_shifts')->restrictOnDelete();
            $table->decimal('weekday_multiplier', 6, 4)->default(1.5);
            $table->decimal('weekend_multiplier', 6, 4)->default(2.0);
            $table->decimal('holiday_multiplier', 6, 4)->default(3.0);
            $table->unsignedSmallInteger('min_minutes')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unsignedBigInteger('shift_scope_key')->virtualAs('COALESCE(work_shift_id, 0)');
            $table->unique(['company_id', 'shift_scope_key'], 'overtime_rules_company_shift_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('overtime_rules');
    }
};
