<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema Bukti Potong PPh (T1A-PR4, blueprint §3.2-E). Hanya skema: controller dan alokasi
 * kredit potong ke ArReceipt/ApPayment dikerjakan di T1A-PR5.
 * coretax_export_batch_id sengaja tanpa FK: tabel coretax_export_batches dibuat di T1A-PR6.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('withholding_tax_slips', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->default(1)->constrained('companies')->nullOnDelete();
            $table->string('direction', 24);
            $table->string('slip_number', 64);
            $table->date('slip_date');
            $table->unsignedTinyInteger('tax_period_month');
            $table->unsignedSmallInteger('tax_period_year');
            $table->foreignId('tax_rule_id')->constrained('tax_rules')->restrictOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->nullOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->constrained('supplier_bills')->nullOnDelete();
            $table->foreignId('ar_receipt_id')->nullable()->constrained('ar_receipts')->nullOnDelete();
            $table->foreignId('ap_payment_id')->nullable()->constrained('ap_payments')->nullOnDelete();
            $table->string('counterparty_name', 255);
            $table->string('counterparty_npwp_16', 16)->nullable();
            $table->string('counterparty_nik', 16)->nullable();
            $table->string('counterparty_nitku_22', 22)->nullable();
            $table->decimal('dpp_amount', 18, 2);
            $table->decimal('rate_percent_snapshot', 8, 4);
            $table->decimal('withholding_amount', 18, 2);
            $table->string('currency', 3)->default('IDR');
            $table->decimal('tax_exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('withholding_amount_idr', 18, 2);
            $table->string('status', 24)->default('draft');
            $table->unsignedBigInteger('coretax_export_batch_id')->nullable()->index();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['branch_id', 'direction', 'slip_number'], 'withholding_tax_slips_branch_direction_number_unique');
            $table->index(['branch_id', 'tax_period_year', 'tax_period_month', 'direction', 'status'], 'withholding_tax_slips_period_status_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('withholding_tax_slips');
    }
};
