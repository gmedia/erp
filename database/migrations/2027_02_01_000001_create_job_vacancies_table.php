<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lowongan kerja HRM recruitment (T6D-PR1, #1391). Kode lowongan unik per perusahaan.
 * Semua FK memakai RESTRICT: induk (perusahaan/cabang/departemen/jabatan) tidak boleh
 * terhapus selagi lowongan masih merujuknya.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_vacancies')) {
            return;
        }

        Schema::create('job_vacancies', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('employment_type', 20);
            $table->unsignedSmallInteger('headcount')->default(1);
            $table->string('status', 20)->default('draft');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_vacancies');
    }
};
