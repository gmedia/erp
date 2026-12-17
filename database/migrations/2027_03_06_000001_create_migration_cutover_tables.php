<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fondasi Guided Cutover & Migration Engine (T7A-PR1, #1577).
 *
 * - migration_batches: header batch cutover per perusahaan, termasuk sumber spreadsheet,
 *   status, ringkasan baris, dan waktu commit/rollback.
 * - migration_staging_rows: baris hasil parsing spreadsheet yang belum/telah divalidasi.
 * - migration_batch_records: jejak record yang dibuat/diubah batch. Record bersifat
 *   polimorfik lewat `(record_type, record_id)` + `book_code` (default STATUTORY) agar
 *   kompatibel dengan Multi-Book; tidak ada FK tunggal `journal_entry_id`.
 *
 * Semua FK tenant/induk memakai restrictOnDelete (ZeroRework guard); hanya `created_by`
 * audit user opsional yang memakai nullOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('migration_batches')) {
            Schema::create('migration_batches', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('name', 150)->nullable();
                $table->string('status', 32)->default('draft');
                $table->string('source_filename')->nullable();
                $table->string('source_path')->nullable();
                $table->char('source_hash', 64)->nullable();
                $table->unsignedInteger('total_rows')->default(0);
                $table->unsignedInteger('valid_rows')->default(0);
                $table->unsignedInteger('invalid_rows')->default(0);
                $table->timestamp('committed_at')->nullable();
                $table->timestamp('rolled_back_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status'], 'migration_batches_company_status_index');
                $table->index(['company_id', 'created_at'], 'migration_batches_company_created_index');
                $table->index('created_by');
            });
        }

        if (! Schema::hasTable('migration_staging_rows')) {
            Schema::create('migration_staging_rows', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('migration_batch_id')->constrained('migration_batches')->restrictOnDelete();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->unsignedInteger('row_number');
                $table->string('entity_type', 60)->nullable();
                $table->string('status', 20)->default('pending');
                $table->json('payload')->nullable();
                $table->json('errors')->nullable();
                $table->timestamp('validated_at')->nullable();
                $table->timestamp('committed_at')->nullable();
                $table->timestamps();

                $table->unique(['migration_batch_id', 'row_number'], 'migration_staging_rows_batch_row_unique');
                $table->index(['company_id', 'status'], 'migration_staging_rows_company_status_index');
            });
        }

        if (! Schema::hasTable('migration_batch_records')) {
            Schema::create('migration_batch_records', function (Blueprint $table): void {
                $table->id();
                $table->ulid('ulid')->unique();
                $table->foreignId('migration_batch_id')->constrained('migration_batches')->restrictOnDelete();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->morphs('record');
                $table->string('book_code', 32)->default('STATUTORY');
                $table->string('action', 20)->default('created');
                $table->json('metadata')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['migration_batch_id', 'record_type'], 'migration_batch_records_batch_record_type_index');
                $table->index(['company_id', 'book_code'], 'migration_batch_records_company_book_index');
                $table->index('created_by');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('migration_batch_records');
        Schema::dropIfExists('migration_staging_rows');
        Schema::dropIfExists('migration_batches');
    }
};
