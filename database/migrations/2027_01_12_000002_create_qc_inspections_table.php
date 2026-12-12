<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catatan inspeksi mutu (T6B-PR3, #1334).
 *
 * `source_type`/`source_id` merujuk dokumen sumber (`goods_receipts` atau `production_orders`)
 * tanpa FK keras karena dua tabel berbeda; kepemilikan perusahaan/cabang divalidasi FormRequest
 * dengan 422 seragam. `product_lot_id` opsional menautkan hasil inspeksi ke lot (dipakai PR4
 * untuk karantina otomatis).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qc_inspections', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('qc_inspection_plan_id')->nullable()->constrained('qc_inspection_plans')->restrictOnDelete();
            $table->string('inspection_number', 40);
            $table->string('source_type', 30);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('product_lot_id')->nullable()->constrained('product_lots')->restrictOnDelete();
            $table->decimal('inspected_qty', 18, 4)->default(0);
            $table->decimal('passed_qty', 18, 4)->default(0);
            $table->decimal('failed_qty', 18, 4)->default(0);
            $table->string('status', 20)->default('draft');
            $table->foreignId('inspector_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('inspected_at')->nullable();
            $table->json('results')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'inspection_number'], 'qc_inspections_company_number_unique');
            $table->index(['company_id', 'branch_id', 'status', 'inspected_at'], 'qc_inspections_scope_idx');
            $table->index(['source_type', 'source_id'], 'qc_inspections_source_idx');
            $table->index(['product_id', 'product_lot_id'], 'qc_inspections_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qc_inspections');
    }
};
