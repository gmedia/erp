<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buku lot persediaan antar perusahaan untuk eliminasi laba belum terealisasi (T9A-PR4, #1681).
 *
 * Setiap baris menyimpan lot yang ditransfer dari perusahaan penjual ke pembeli dalam satu grup,
 * beserta biaya fungsional masing-masing entitas. Eliminasi dihitung murni dari sisa kuantitas
 * di tangan (`quantity_on_hand`) dan kurs penutup yang dibekukan saat run konsolidasi.
 * Seluruh FK tenant/entitas memakai restrictOnDelete; hanya FK audit `created_by` yang nullOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('intercompany_inventory_lot_ledgers', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('parent_company_id')->constrained('companies', 'id', 'ic_inv_lot_parent_company_fk')->restrictOnDelete();
            $table->foreignId('seller_company_id')->constrained('companies', 'id', 'ic_inv_lot_seller_company_fk')->restrictOnDelete();
            $table->foreignId('buyer_company_id')->constrained('companies', 'id', 'ic_inv_lot_buyer_company_fk')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products', 'id', 'ic_inv_lot_product_fk')->restrictOnDelete();
            $table->string('lot_code', 80);
            $table->string('transfer_reference', 80);
            $table->date('transfer_date');
            $table->decimal('quantity_transferred', 15, 4);
            $table->decimal('quantity_on_hand', 15, 4);
            $table->decimal('seller_unit_cost_functional', 15, 4);
            $table->decimal('buyer_unit_cost_functional', 15, 4);
            $table->text('notes')->nullable();
            $table->foreignId('locked_consolidation_run_id')->nullable()->constrained('consolidation_runs', 'id', 'ic_inv_lot_locked_run_fk')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'ic_inv_lot_created_by_fk')->nullOnDelete();
            $table->timestamps();

            $table->index(['parent_company_id', 'transfer_date'], 'ic_inv_lot_parent_date_idx');
            $table->unique(['buyer_company_id', 'product_id', 'lot_code'], 'ic_inv_lot_buyer_product_lot_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('intercompany_inventory_lot_ledgers');
    }
};
