<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Skema dokumen subledger Kontrabon / Tukar Faktur (T7B1-PR3, #1582).
 *
 * Kontrabon murni dokumen subledger tanpa jurnal GL. Kolom `original_due_date` dan
 * `active_kontrabon_id` pada customer_invoices/supplier_bills memungkinkan pengakuan
 * menggeser jatuh tempo untuk laporan Aging & proyeksi arus kas lalu mengembalikannya
 * saat dibatalkan. Semua FK memakai restrictOnDelete (zero-rework guard #1128).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kontrabons', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('kontrabon_number', 64)->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->string('type', 20);
            $table->foreignId('customer_id')->nullable()->constrained('customers')->restrictOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained('suppliers')->restrictOnDelete();
            $table->string('status', 20)->default('draft');
            $table->date('receipt_date')->nullable();
            $table->date('agreed_due_date')->nullable();
            $table->string('recipient_name')->nullable();
            $table->string('reference_number')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('acknowledged_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'branch_id', 'type', 'status'], 'kontrabons_scope_status_index');
            $table->index('customer_id');
            $table->index('supplier_id');
            $table->index('status');
        });

        Schema::create('kontrabon_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('kontrabon_id')->constrained('kontrabons')->restrictOnDelete();
            $table->foreignId('customer_invoice_id')->nullable()->constrained('customer_invoices')->restrictOnDelete();
            $table->foreignId('supplier_bill_id')->nullable()->constrained('supplier_bills')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['kontrabon_id', 'customer_invoice_id'], 'kontrabon_items_invoice_unique');
            $table->unique(['kontrabon_id', 'supplier_bill_id'], 'kontrabon_items_bill_unique');
            $table->index('customer_invoice_id');
            $table->index('supplier_bill_id');
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->date('original_due_date')->nullable()->after('due_date');
            $table->foreignId('active_kontrabon_id')
                ->nullable()
                ->after('original_due_date')
                ->constrained('kontrabons')
                ->restrictOnDelete();
        });

        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->date('original_due_date')->nullable()->after('due_date');
            $table->foreignId('active_kontrabon_id')
                ->nullable()
                ->after('original_due_date')
                ->constrained('kontrabons')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('supplier_bills', function (Blueprint $table): void {
            $table->dropForeign(['active_kontrabon_id']);
            $table->dropColumn(['original_due_date', 'active_kontrabon_id']);
        });

        Schema::table('customer_invoices', function (Blueprint $table): void {
            $table->dropForeign(['active_kontrabon_id']);
            $table->dropColumn(['original_due_date', 'active_kontrabon_id']);
        });

        Schema::dropIfExists('kontrabon_items');
        Schema::dropIfExists('kontrabons');
    }
};
