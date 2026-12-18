<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Paket bukti audit ITGC 5-kontrol (T9C-PR5, #1686).
 *
 * Arsip ZIP disimpan di disk privat (ExportStorage::privateDiskName()) dan
 * metadata integritas (manifest SHA-256, ringkasan kontrol, ukuran arsip)
 * dicatat per perusahaan/tahun fiskal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('itgc_audit_packages', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('fiscal_year_id')->constrained('fiscal_years')->restrictOnDelete();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('package_code', 60);
            $table->string('status', 24)->default('completed');
            $table->json('controls_summary_json');
            $table->char('manifest_sha256', 64);
            $table->string('archive_disk', 32);
            $table->string('archive_path', 255);
            $table->unsignedBigInteger('archive_size_bytes')->default(0);
            $table->foreignId('generated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->unique(['company_id', 'package_code'], 'itgc_packages_company_code_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('itgc_audit_packages');
    }
};
