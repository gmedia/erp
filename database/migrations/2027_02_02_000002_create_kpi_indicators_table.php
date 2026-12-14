<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indikator KPI dengan bobot data-driven (T6D-PR3, #1393). Total bobot aktif per siklus
 * wajib 100 saat siklus diaktifkan (diperiksa di aksi, 422 bila tidak).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kpi_indicators', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->decimal('weight', 8, 4);
            $table->decimal('max_score', 8, 2)->default(100);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'kpi_indicators_company_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kpi_indicators');
    }
};
