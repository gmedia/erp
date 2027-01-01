<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Definisi opsional Ukuran Kinerja Tetapan Manajemen (UKTM / MPM) per perusahaan untuk rekonsiliasi PSAK 118 (#2287).
 * Bawaan kosong sehingga laporan laba rugi standar dan PSAK 118 tidak berubah sampai perusahaan menambah MPM aktif.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('management_performance_measures')) {
            Schema::create('management_performance_measures', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->string('code', 50);
                $table->string('name', 150);
                $table->text('description')->nullable();
                $table->string('base_subtotal', 64);
                $table->json('adjustments');
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->unique(['company_id', 'code'], 'mpm_company_code_unique');
                $table->index(['company_id', 'is_active', 'sort_order'], 'mpm_company_active_sort_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('management_performance_measures');
    }
};
