<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Blanket Purchase Agreements / Blanket PO & Supplier Contracts (#2304).
 *
 * Tiga tabel: header perjanjian (nomor unik per perusahaan, ULID publik),
 * item kontrak dengan harga dan kuantitas terkomitmen, serta riwayat release
 * call-off ke Purchase Order. Seluruh FK bisnis/tenant memakai restrictOnDelete;
 * hanya aktor opsional yang memakai nullOnDelete, sedangkan item memakai cascade.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blanket_purchase_agreements', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->string('number', 60);
            $table->string('title', 200);
            $table->string('currency_code', 10)->default('IDR');
            $table->date('start_date');
            $table->date('end_date');
            $table->decimal('max_amount', 18, 4)->nullable();
            $table->decimal('committed_amount', 18, 4)->default(0);
            $table->string('status', 24)->default('draft');
            $table->text('terms')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('close_reason', 500)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['company_id', 'number'], 'blanket_purchase_agreements_company_number_unique');
            $table->index(['company_id', 'status', 'start_date', 'end_date'], 'bpa_company_status_dates_idx');
            $table->index('supplier_id');
            $table->index('branch_id');
        });

        Schema::create('blanket_purchase_agreement_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('blanket_purchase_agreement_id')
                ->constrained('blanket_purchase_agreements', 'id', 'bpa_items_agreement_fk')
                ->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->foreignId('unit_id')->constrained('units')->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('agreed_unit_price', 18, 4);
            $table->decimal('contracted_qty', 18, 4);
            $table->decimal('released_qty', 18, 4)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['blanket_purchase_agreement_id', 'product_id'], 'bpa_items_agreement_product_idx');
        });

        Schema::create('blanket_purchase_agreement_releases', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('blanket_purchase_agreement_id')
                ->constrained('blanket_purchase_agreements', 'id', 'bpa_releases_agreement_fk')
                ->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->decimal('released_amount', 18, 4);
            $table->timestamp('released_at');
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'blanket_purchase_agreement_id'], 'bpa_releases_company_agreement_idx');
            $table->index('purchase_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blanket_purchase_agreement_releases');
        Schema::dropIfExists('blanket_purchase_agreement_items');
        Schema::dropIfExists('blanket_purchase_agreements');
    }
};
