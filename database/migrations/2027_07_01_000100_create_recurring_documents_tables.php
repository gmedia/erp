<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recurring Documents (#2353): template dokumen berulang untuk Faktur Pelanggan (AR) dan
 * Tagihan Pemasok (AP), beserta baris template dan riwayat eksekusi idempoten.
 *
 * Seluruh FK finansial/tenant (perusahaan, cabang, pelanggan, pemasok, produk, akun, aturan
 * pajak, faktur, tagihan) memakai restrictOnDelete agar riwayat audit tidak hilang; baris
 * template anak memakai cascadeOnDelete, sedangkan aktor created_by/updated_by memakai
 * nullOnDelete. Nama indeks/constraint dibuat pendek agar aman untuk batas 64 karakter MariaDB.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('recurring_documents')) {
            Schema::create('recurring_documents', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')
                    ->constrained('companies', 'id', 'rd_company_fk')
                    ->restrictOnDelete();
                $table->foreignId('branch_id')
                    ->constrained('branches', 'id', 'rd_branch_fk')
                    ->restrictOnDelete();
                $table->string('document_type', 24);
                $table->string('code', 60);
                $table->string('name', 200);
                $table->foreignId('customer_id')
                    ->nullable()
                    ->constrained('customers', 'id', 'rd_customer_fk')
                    ->restrictOnDelete();
                $table->foreignId('supplier_id')
                    ->nullable()
                    ->constrained('suppliers', 'id', 'rd_supplier_fk')
                    ->restrictOnDelete();
                $table->string('currency', 3)->default('IDR');
                $table->decimal('exchange_rate', 18, 6)->nullable();
                $table->unsignedSmallInteger('payment_term_days')->default(30);
                $table->string('frequency', 16)->default('monthly');
                $table->unsignedSmallInteger('interval_count')->default(1);
                $table->date('start_date');
                $table->date('end_date')->nullable();
                $table->date('next_run_date');
                $table->timestamp('last_run_at')->nullable();
                $table->unsignedInteger('max_occurrences')->nullable();
                $table->unsignedInteger('run_count')->default(0);
                $table->string('generation_mode', 16)->default('draft');
                $table->string('status', 16)->default('active');
                $table->text('notes')->nullable();
                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users', 'id', 'rd_created_by_fk')
                    ->nullOnDelete();
                $table->foreignId('updated_by')
                    ->nullable()
                    ->constrained('users', 'id', 'rd_updated_by_fk')
                    ->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'code'], 'rd_company_code_unique');
                $table->index(['status', 'next_run_date'], 'rd_status_next_run_idx');
                $table->index(['company_id', 'status', 'next_run_date'], 'rd_company_status_next_idx');
                $table->index(['company_id', 'document_type', 'status'], 'rd_company_type_status_idx');
            });
        }

        if (! Schema::hasTable('recurring_document_lines')) {
            Schema::create('recurring_document_lines', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('recurring_document_id')
                    ->constrained('recurring_documents', 'id', 'rdl_document_fk')
                    ->cascadeOnDelete();
                $table->unsignedInteger('line_order')->default(1);
                $table->foreignId('product_id')
                    ->nullable()
                    ->constrained('products', 'id', 'rdl_product_fk')
                    ->restrictOnDelete();
                $table->foreignId('account_id')
                    ->nullable()
                    ->constrained('accounts', 'id', 'rdl_account_fk')
                    ->restrictOnDelete();
                $table->foreignId('unit_id')
                    ->nullable()
                    ->constrained('units', 'id', 'rdl_unit_fk')
                    ->restrictOnDelete();
                $table->string('description', 255);
                $table->decimal('quantity', 15, 2)->default(1);
                $table->decimal('unit_price', 15, 2)->default(0);
                $table->decimal('discount_percent', 5, 2)->default(0);
                $table->foreignId('tax_rule_id')
                    ->nullable()
                    ->constrained('tax_rules', 'id', 'rdl_tax_rule_fk')
                    ->restrictOnDelete();
                $table->decimal('tax_percent', 5, 2)->default(0);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['recurring_document_id', 'line_order'], 'rdl_document_order_idx');
            });
        }

        if (! Schema::hasTable('recurring_document_runs')) {
            Schema::create('recurring_document_runs', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('recurring_document_id')
                    ->constrained('recurring_documents', 'id', 'rdr_document_fk')
                    ->restrictOnDelete();
                $table->foreignId('company_id')
                    ->constrained('companies', 'id', 'rdr_company_fk')
                    ->restrictOnDelete();
                $table->date('scheduled_date');
                $table->string('status', 16);
                $table->foreignId('customer_invoice_id')
                    ->nullable()
                    ->constrained('customer_invoices', 'id', 'rdr_customer_invoice_fk')
                    ->restrictOnDelete();
                $table->foreignId('supplier_bill_id')
                    ->nullable()
                    ->constrained('supplier_bills', 'id', 'rdr_supplier_bill_fk')
                    ->restrictOnDelete();
                $table->string('idempotency_key', 120);
                $table->text('error_message')->nullable();
                $table->foreignId('executed_by')
                    ->nullable()
                    ->constrained('users', 'id', 'rdr_executed_by_fk')
                    ->restrictOnDelete();
                $table->timestamp('executed_at')->nullable();
                $table->timestamps();

                $table->unique(['recurring_document_id', 'scheduled_date'], 'rdr_doc_scheduled_unique');
                $table->unique('idempotency_key', 'rdr_idempotency_unique');
                $table->index(['company_id', 'status'], 'rdr_company_status_idx');
                $table->index(['recurring_document_id', 'executed_at'], 'rdr_document_executed_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('recurring_document_runs');
        Schema::dropIfExists('recurring_document_lines');
        Schema::dropIfExists('recurring_documents');
    }
};
