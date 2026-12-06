<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Template ekspor Coretax berversi & batch ekspor (T1A-PR6, blueprint §2 #3-4, §3.2 F, §5.4).
 *
 * - Pemetaan XML/CSV, namespace, dan kode transaksi disimpan di `mapping_config` (JSON), bukan
 *   konstanta PHP. Template membawa jejak gerbang U6 (`consultant_*`, `u6_verification_notes`).
 * - `coretax_export_batch_id` pada tax_invoices & withholding_tax_slips sudah ada sejak T1A-PR4
 *   tanpa FK; migrasi ini hanya menambahkan FK-nya.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('coretax_export_templates', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('code', 64)->unique();
            $table->string('name', 150);
            $table->string('export_type', 32);
            $table->string('schema_version', 50);
            $table->string('xml_namespace', 255)->nullable();
            $table->json('mapping_config');
            $table->boolean('is_active')->default(true);
            $table->timestamp('consultant_approved_at')->nullable();
            $table->string('consultant_approved_by_name', 150)->nullable();
            $table->string('consultant_license_ref', 100)->nullable();
            $table->text('u6_verification_notes')->nullable();
            $table->timestamps();

            $table->index(['export_type', 'is_active', 'schema_version'], 'coretax_export_templates_type_active_version_idx');
        });

        Schema::create('coretax_export_batches', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('batch_number', 64)->unique();
            $table->string('export_type', 32);
            $table->foreignId('coretax_export_template_id')->constrained('coretax_export_templates')->restrictOnDelete();
            $table->string('schema_version', 50);
            $table->unsignedTinyInteger('tax_period_month');
            $table->unsignedSmallInteger('tax_period_year');
            $table->boolean('is_simulation')->default(false);
            $table->unsignedInteger('record_count')->default(0);
            $table->decimal('total_dpp_idr', 18, 2)->default(0);
            $table->decimal('total_tax_idr', 18, 2)->default(0);
            $table->string('status', 24)->default('queued');
            $table->string('storage_disk', 32);
            $table->string('storage_path', 255)->nullable();
            $table->string('checksum_sha256', 64)->nullable();
            $table->string('consultant_signoff_ref', 100)->nullable();
            $table->text('error_message')->nullable();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(
                ['branch_id', 'tax_period_year', 'tax_period_month', 'export_type', 'status'],
                'coretax_export_batches_period_status_idx',
            );
        });

        Schema::table('tax_invoices', function (Blueprint $table): void {
            $table->foreign('coretax_export_batch_id')
                ->references('id')
                ->on('coretax_export_batches')
                ->nullOnDelete();
        });

        Schema::table('withholding_tax_slips', function (Blueprint $table): void {
            $table->foreign('coretax_export_batch_id')
                ->references('id')
                ->on('coretax_export_batches')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        // FK harus dilepas sebelum tabel batch di-drop agar tidak melanggar constraint.
        Schema::table('tax_invoices', function (Blueprint $table): void {
            $table->dropForeign(['coretax_export_batch_id']);
        });

        Schema::table('withholding_tax_slips', function (Blueprint $table): void {
            $table->dropForeign(['coretax_export_batch_id']);
        });

        Schema::dropIfExists('coretax_export_batches');
        Schema::dropIfExists('coretax_export_templates');
    }
};
