<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema Giro Mundur / Post-Dated Check (T7B1-PR4, #1585).
 *
 * Dokumen subledger 3 tahap (terima/terbit, cair, tolak) dengan tautan jurnal GL
 * multi-book lewat `post_dated_check_journals` (bukan kolom FK jurnal tunggal di
 * `post_dated_checks`). Semua FK finansial/tenant memakai restrictOnDelete; hanya
 * `created_by` opsional yang memakai nullOnDelete dan alokasi anak memakai cascadeOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_dated_checks', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('document_number', 64);
            $table->string('direction', 20);
            $table->string('check_number', 64);
            $table->string('issuer_bank_name', 120);
            $table->foreignId('bank_account_id')->nullable()->constrained('accounts')->restrictOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->date('issue_date');
            $table->date('maturity_date');
            $table->date('deposited_at')->nullable();
            $table->date('cleared_date')->nullable();
            $table->date('bounced_date')->nullable();
            $table->string('bounce_reason', 500)->nullable();
            $table->char('currency_code', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default(1);
            $table->decimal('amount', 18, 2);
            $table->decimal('base_amount', 18, 2);
            $table->string('status', 20)->default('received');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'document_number'], 'post_dated_checks_company_document_unique');
            $table->index(
                ['company_id', 'direction', 'status', 'maturity_date'],
                'post_dated_checks_scope_status_maturity_index',
            );
            $table->index(['company_id', 'customer_id', 'status'], 'post_dated_checks_customer_status_index');
            $table->index('branch_id');
            $table->index('supplier_id');
            $table->index('bank_account_id');
        });

        Schema::create('post_dated_check_allocations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_dated_check_id')->constrained('post_dated_checks')->cascadeOnDelete();
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->constrained('supplier_bills')->restrictOnDelete();
            $table->decimal('allocated_amount', 18, 2);
            $table->decimal('allocated_base_amount', 18, 2);
            $table->timestamps();

            $table->index('customer_invoice_id');
            $table->index('supplier_bill_id');
        });

        Schema::create('post_dated_check_journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('post_dated_check_id')->constrained('post_dated_checks')->restrictOnDelete();
            $table->string('stage', 20);
            $table->string('book_code', 32)->default('STATUTORY');
            $table->foreignId('journal_entry_id')->constrained('journal_entries')->restrictOnDelete();
            $table->timestamps();

            $table->unique(
                ['post_dated_check_id', 'stage', 'book_code'],
                'post_dated_check_journals_stage_book_unique',
            );
            $table->index('journal_entry_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_dated_check_journals');
        Schema::dropIfExists('post_dated_check_allocations');
        Schema::dropIfExists('post_dated_checks');
    }
};
