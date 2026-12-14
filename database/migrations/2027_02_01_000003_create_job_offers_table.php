<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Penawaran kerja kepada pelamar (T6D-PR1, #1391). Perusahaan diturunkan dari pelamar, sehingga
 * tidak ada cara menaruh penawaran lintas perusahaan. Status diubah hanya lewat aksi terkait.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('job_offers')) {
            return;
        }

        Schema::create('job_offers', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('job_applicant_id')->constrained('job_applicants')->restrictOnDelete();
            $table->foreignId('position_id')->nullable()->constrained('positions')->restrictOnDelete();
            $table->decimal('salary', 18, 2);
            $table->string('status', 20)->default('draft');
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('responded_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('job_offers');
    }
};
