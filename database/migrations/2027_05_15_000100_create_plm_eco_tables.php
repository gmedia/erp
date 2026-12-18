<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PLM / Engineering Change Orders (T9B-PR5, #1677).
 *
 * Aditif: dua tabel baru untuk ECO dan dampak perintah produksi yang sedang berjalan.
 * `bom_versions` sudah memiliki kolom `effective_from`, `effective_to`, dan `status`
 * sehingga transisi versi BOM tidak memerlukan perubahan skema lama.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('engineering_change_orders', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('eco_number', 60);
            $table->foreignId('bom_header_id')->constrained('bom_headers')->restrictOnDelete();
            $table->foreignId('source_bom_version_id')->nullable()->constrained('bom_versions')->restrictOnDelete();
            $table->foreignId('target_bom_version_id')->constrained('bom_versions')->restrictOnDelete();
            $table->string('title', 180);
            $table->string('change_reason', 40);
            $table->text('impact_summary')->nullable();
            $table->date('effective_date');
            $table->string('in_flight_wo_policy', 32)->default('keep_snapshot');
            $table->string('status', 24)->default('draft');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('applied_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'eco_number'], 'eco_company_number_unique');
            $table->index(['company_id', 'status', 'effective_date'], 'eco_company_status_eff_idx');
        });

        Schema::create('engineering_change_order_impacts', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('engineering_change_order_id')
                ->constrained('engineering_change_orders', 'id', 'eco_impacts_eco_fk')
                ->cascadeOnDelete();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('production_order_id')
                ->constrained('production_orders', 'id', 'eco_impacts_po_fk')
                ->cascadeOnDelete();
            $table->string('disposition', 32)->default('keep_snapshot');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['engineering_change_order_id', 'production_order_id'], 'eco_impacts_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('engineering_change_order_impacts');
        Schema::dropIfExists('engineering_change_orders');
    }
};
