<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tabel tarif PPh 21 (TER PP 58/2023, Pasal 17 progresif, PTKP) dan BPJS.
 *
 * Seluruh tarif bertanggal efektif (`effective_from`/`effective_to`) agar
 * perubahan regulasi cukup ditambah baris, tanpa mengubah kode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pph21_ter_brackets', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->char('category', 1);
            $table->decimal('gross_from', 18, 2);
            $table->decimal('gross_to', 18, 2)->nullable();
            $table->decimal('rate_percent', 6, 4);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['category', 'effective_from', 'gross_from'], 'pph21_ter_category_effective_gross_uniq');
        });

        Schema::create('pph21_progressive_brackets', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->decimal('taxable_from', 18, 2);
            $table->decimal('taxable_to', 18, 2)->nullable();
            $table->decimal('rate_percent', 6, 4);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['effective_from', 'taxable_from'], 'pph21_progressive_effective_from_uniq');
        });

        Schema::create('pph21_ptkp_configs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('ptkp_code', 10);
            $table->char('ter_category', 1);
            $table->decimal('annual_ptkp_amount', 18, 2);
            $table->decimal('biaya_jabatan_rate_percent', 6, 4)->default(5.0000);
            $table->decimal('biaya_jabatan_monthly_cap', 15, 2)->default(500000.00);
            $table->decimal('biaya_jabatan_annual_cap', 15, 2)->default(6000000.00);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['ptkp_code', 'effective_from'], 'pph21_ptkp_code_effective_uniq');
        });

        Schema::create('bpjs_rate_configs', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('program', 30);
            $table->string('name', 120);
            $table->decimal('employer_rate_percent', 6, 4);
            $table->decimal('employee_rate_percent', 6, 4);
            $table->decimal('wage_cap', 15, 2)->nullable();
            $table->boolean('employer_is_taxable_object');
            $table->boolean('employee_is_tax_deductible');
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['program', 'effective_from'], 'bpjs_rate_program_effective_uniq');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bpjs_rate_configs');
        Schema::dropIfExists('pph21_ptkp_configs');
        Schema::dropIfExists('pph21_progressive_brackets');
        Schema::dropIfExists('pph21_ter_brackets');
    }
};
