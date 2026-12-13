<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pelamar lowongan (T6D-PR1, #1391). Tahap pipeline dikendalikan `TransitionJobApplicantStageAction`.
 * `resume_upload_id` merujuk token chunk upload (`chunked_uploads`); berkas permanen disimpan di
 * `resume_path`. `converted_employee_id` terisi saat pelamar dikonversi menjadi karyawan.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_applicants')) {
            return;
        }

        Schema::create('job_applicants', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('job_vacancy_id')->constrained('job_vacancies')->restrictOnDelete();
            $table->string('name', 150);
            $table->string('email', 150);
            $table->string('phone', 30)->nullable();
            // `chunked_uploads.id` adalah ULID (char 26), bukan bigint.
            $table->char('resume_upload_id', 26)->nullable();
            $table->foreign('resume_upload_id')->references('id')->on('chunked_uploads')->restrictOnDelete();
            $table->string('resume_path', 255)->nullable();
            $table->string('source', 30)->nullable();
            $table->string('stage', 30)->default('applied');
            $table->timestamp('applied_at');
            $table->text('notes')->nullable();
            $table->foreignId('converted_employee_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['job_vacancy_id', 'email']);
            $table->index(['company_id', 'stage']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_applicants');
    }
};
