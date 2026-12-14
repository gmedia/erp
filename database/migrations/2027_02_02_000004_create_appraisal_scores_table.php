<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nilai per indikator pada satu penilaian (T6D-PR3, #1393). Baris anak milik penilaian
 * (cascade); indikator KPI tetap restrict agar indikator yang sudah dinilai tidak hilang.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appraisal_scores', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_appraisal_id')->constrained('employee_appraisals')->cascadeOnDelete();
            $table->foreignId('kpi_indicator_id')->constrained('kpi_indicators')->restrictOnDelete();
            $table->decimal('score', 8, 2);
            $table->decimal('weighted_score', 8, 2)->default(0);
            $table->timestamps();

            $table->unique(['employee_appraisal_id', 'kpi_indicator_id'], 'appraisal_scores_appraisal_indicator_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appraisal_scores');
    }
};
