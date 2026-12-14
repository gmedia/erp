<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Siklus penilaian kinerja/KPI (T6D-PR3, #1393).
 *
 * Status: draft -> active -> closed. Siklus `closed` bersifat tetap (immutable) di level aksi.
 * Semua FK memakai restrictOnDelete; penghapusan yang masih dipakai ditolak 422 di controller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appraisal_cycles', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('name', 150);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status', 20)->default('draft');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'name', 'period_start'], 'appraisal_cycles_company_name_period_unique');
            $table->index(['company_id', 'status'], 'appraisal_cycles_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('appraisal_cycles');
    }
};
