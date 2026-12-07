<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Komponen gaji (T3A-PR4, #1037).
 *
 * Murni aditif. `type` dan `calculation_type` divalidasi di FormRequest/Action,
 * bukan enum DB, supaya penambahan kategori tidak memerlukan migrasi ulang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_components', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('code', 40)->unique();
            $table->string('name', 120);
            $table->string('type', 20);
            $table->boolean('is_taxable')->default(true);
            $table->boolean('is_bpjs_kesehatan_base')->default(false);
            $table->boolean('is_bpjs_ketenagakerjaan_base')->default(false);
            $table->boolean('is_fixed_allowance')->default(false);
            $table->string('calculation_type', 20);
            $table->foreignId('gl_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['type', 'is_active']);
        });

        Schema::create('employee_salary_components', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->foreignId('payroll_component_id')->constrained('payroll_components')->cascadeOnDelete();
            $table->decimal('amount', 15, 2);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'payroll_component_id', 'effective_from'], 'esc_employee_component_effective_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_salary_components');
        Schema::dropIfExists('payroll_components');
    }
};
