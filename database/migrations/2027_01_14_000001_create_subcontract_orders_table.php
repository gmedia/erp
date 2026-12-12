<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pesanan subkontrak (T6B-PR5, #1343). Header menyimpan supplier, sumber BOM/perintah produksi,
 * dan status siklus `draft|issued|in_progress|completed|cancelled`. Semua FK domain RESTRICT agar
 * penghapusan master ditolak lewat guard 422, bukan 500.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subcontract_orders', function (Blueprint $table) {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained('branches')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->foreignId('bill_of_material_id')->nullable()->constrained('bill_of_materials')->restrictOnDelete();
            $table->foreignId('production_order_id')->nullable()->constrained('production_orders')->restrictOnDelete();
            $table->string('order_number', 40);
            $table->string('status', 20)->default('draft');
            $table->timestamp('issued_at')->nullable();
            $table->date('due_date')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'order_number'], 'subcontract_orders_company_number_unique');
            $table->index(['company_id', 'status'], 'subcontract_orders_company_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subcontract_orders');
    }
};
