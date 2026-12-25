<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pemakaian uang muka pelanggan untuk faktur (#2097).
 *
 * `amount` = `net_amount` + `tax_amount` adalah turunnya sisa faktur. Baris tidak pernah dihapus: pembatalan mengisi
 * kolom `reversal_*`, dan laporan per tanggal membaca `application_date` serta `reversal_date`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_down_payment_allocations', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique('cust_dp_alloc_ulid_unique');
            $table->foreignId('company_id')->constrained('companies', indexName: 'cust_dp_alloc_company_fk')->restrictOnDelete();
            $table->foreignId('customer_down_payment_id')
                ->constrained('customer_down_payments', indexName: 'cust_dp_alloc_down_payment_fk')
                ->restrictOnDelete();
            $table->foreignId('customer_invoice_id')
                ->constrained('customer_invoices', indexName: 'cust_dp_alloc_invoice_fk')
                ->restrictOnDelete();
            $table->date('application_date');
            $table->decimal('amount', 15, 2);
            $table->decimal('net_amount', 15, 2);
            $table->decimal('tax_amount', 15, 2)->default(0);
            $table->string('status', 20)->default('active');
            $table->foreignId('journal_entry_id')
                ->nullable()
                ->constrained('journal_entries', indexName: 'cust_dp_alloc_journal_fk')
                ->restrictOnDelete();
            $table->date('reversal_date')->nullable();
            $table->foreignId('reversal_journal_entry_id')
                ->nullable()
                ->constrained('journal_entries', indexName: 'cust_dp_alloc_reversal_journal_fk')
                ->restrictOnDelete();
            $table->string('reversal_reason', 500)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users', indexName: 'cust_dp_alloc_created_by_fk')->nullOnDelete();
            $table->foreignId('reversed_by')->nullable()->constrained('users', indexName: 'cust_dp_alloc_reversed_by_fk')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();

            $table->index(['customer_down_payment_id', 'status'], 'cust_dp_alloc_down_payment_status_idx');
            $table->index(['customer_invoice_id', 'status'], 'cust_dp_alloc_invoice_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_down_payment_allocations');
    }
};
