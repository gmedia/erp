<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rencana inspeksi mutu (T6B-PR3, #1334).
 *
 * Satu rencana menentukan `stage` pemeriksaan (`incoming`, `in_process`, `final`) dan daftar
 * kriteria checklist. `product_id`/`product_category_id` null berarti rencana berlaku umum
 * untuk semua produk pada tahap tersebut. FK memakai RESTRICT agar produk/kategori/cabang/
 * perusahaan yang masih dirujuk rencana tidak bisa dihapus tanpa guard 422 di controller.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qc_inspection_plans', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->string('code', 40);
            $table->string('name', 150);
            $table->string('stage', 20);
            $table->foreignId('product_id')->nullable()->constrained('products')->restrictOnDelete();
            $table->foreignId('product_category_id')->nullable()->constrained('product_categories')->restrictOnDelete();
            $table->json('criteria');
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'code'], 'qc_inspection_plans_company_code_unique');
            $table->index(['company_id', 'branch_id', 'stage', 'is_active'], 'qc_inspection_plans_scope_idx');
            $table->index(['product_id', 'product_category_id'], 'qc_inspection_plans_product_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qc_inspection_plans');
    }
};
