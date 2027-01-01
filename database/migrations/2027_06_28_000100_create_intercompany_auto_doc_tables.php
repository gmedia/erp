<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dokumen otomatis antar perusahaan opt-in (#2310): aturan pairing (buyer ��� seller) dan
 * jejak tautan dokumen hasil mirror (PO ��� draft SO, Customer Invoice ��� draft Supplier Bill).
 *
 * Seluruh FK finansial/tenant (perusahaan, cabang, pemasok, pelanggan, gudang, aturan) memakai
 * restrictOnDelete agar riwayat audit tidak hilang; hanya FK aktor pengguna yang nullOnDelete.
 * Nama indeks/constraint dibuat pendek agar aman untuk batas 64 karakter MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intercompany_auto_doc_rules')) {
            Schema::create('intercompany_auto_doc_rules', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('buyer_company_id')
                    ->constrained('companies', 'id', 'ic_adr_buyer_company_fk')
                    ->restrictOnDelete();
                $table->foreignId('seller_company_id')
                    ->constrained('companies', 'id', 'ic_adr_seller_company_fk')
                    ->restrictOnDelete();
                $table->foreignId('buyer_branch_id')
                    ->nullable()
                    ->constrained('branches', 'id', 'ic_adr_buyer_branch_fk')
                    ->restrictOnDelete();
                $table->foreignId('seller_branch_id')
                    ->nullable()
                    ->constrained('branches', 'id', 'ic_adr_seller_branch_fk')
                    ->restrictOnDelete();
                $table->foreignId('buyer_supplier_id')
                    ->constrained('suppliers', 'id', 'ic_adr_buyer_supplier_fk')
                    ->restrictOnDelete();
                $table->foreignId('seller_customer_id')
                    ->constrained('customers', 'id', 'ic_adr_seller_customer_fk')
                    ->restrictOnDelete();
                $table->foreignId('buyer_warehouse_id')
                    ->nullable()
                    ->constrained('warehouses', 'id', 'ic_adr_buyer_warehouse_fk')
                    ->restrictOnDelete();
                $table->foreignId('seller_warehouse_id')
                    ->nullable()
                    ->constrained('warehouses', 'id', 'ic_adr_seller_warehouse_fk')
                    ->restrictOnDelete();
                $table->boolean('is_enabled')->default(false);
                $table->boolean('auto_generate_so_from_po')->default(false);
                $table->boolean('auto_generate_bill_from_invoice')->default(false);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users', 'id', 'ic_adr_created_by_fk')
                    ->nullOnDelete();
                $table->foreignId('updated_by')
                    ->nullable()
                    ->constrained('users', 'id', 'ic_adr_updated_by_fk')
                    ->nullOnDelete();
                $table->timestamps();

                $table->unique(['buyer_company_id', 'seller_company_id'], 'ic_adr_pair_unique');
                $table->index(['seller_company_id', 'is_enabled'], 'ic_adr_seller_enabled_idx');
            });
        }

        if (! Schema::hasTable('intercompany_auto_doc_links')) {
            Schema::create('intercompany_auto_doc_links', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('rule_id')
                    ->constrained('intercompany_auto_doc_rules', 'id', 'ic_adl_rule_fk')
                    ->restrictOnDelete();
                $table->string('source_type', 40);
                $table->unsignedBigInteger('source_id');
                $table->foreignId('source_company_id')
                    ->constrained('companies', 'id', 'ic_adl_source_company_fk')
                    ->restrictOnDelete();
                $table->string('target_type', 40);
                $table->unsignedBigInteger('target_id');
                $table->foreignId('target_company_id')
                    ->constrained('companies', 'id', 'ic_adl_target_company_fk')
                    ->restrictOnDelete();
                $table->foreignId('generated_by')
                    ->nullable()
                    ->constrained('users', 'id', 'ic_adl_generated_by_fk')
                    ->nullOnDelete();
                $table->timestamp('generated_at');
                $table->timestamps();

                $table->unique(['source_type', 'source_id', 'target_type'], 'ic_adl_source_target_unique');
                $table->index(['target_type', 'target_id'], 'ic_adl_target_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            Schema::dropIfExists('intercompany_auto_doc_links');
            Schema::dropIfExists('intercompany_auto_doc_rules');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
