<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Uang muka karyawan (T3B-PR2, #1049). Dokumen kas muka `CA`.
 *
 * - amount: nilai dalam mata uang dokumen; base_amount: nilai IDR pada kurs pencairan (R1).
 * - settled_amount / returned_amount: akumulasi penyelesaian via klaim beban dan pengembalian sisa kas.
 *   Diubah atomik di bawah lockForUpdate oleh aksi settlement, return-excess, dan cancel.
 * - Tiga referensi jurnal: pencairan, penyelesaian/pengembalian, dan jurnal balik saat cancel.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_advances', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('advance_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->date('request_date');
            $table->date('needed_date')->nullable();
            $table->char('currency', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('amount', 15, 2);
            $table->decimal('base_amount', 18, 2);
            $table->decimal('settled_amount', 15, 2)->default(0.00);
            $table->decimal('returned_amount', 15, 2)->default(0.00);
            $table->text('purpose');
            $table->foreignId('payment_account_id')->nullable()->constrained('accounts')->nullOnDelete();
            $table->string('status', 24)->default('draft');
            $table->foreignId('disbursement_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('settlement_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('disbursed_at')->nullable();
            $table->dateTime('settled_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'request_date']);
            $table->index(['employee_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_advances');
    }
};
