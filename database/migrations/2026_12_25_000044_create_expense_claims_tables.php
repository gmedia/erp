<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Klaim beban karyawan (T3B-PR2, #1049). Dokumen `EXP` dengan baris per kategori beban.
 *
 * - cash_advance_id terisi = klaim menyelesaikan uang muka; kosong = klaim standalone (reimburse).
 * - excess_return_amount: sisa uang muka yang dikembalikan karyawan ke kas/bank.
 * - excess_reimburse_amount: kelebihan belanja di atas sisa uang muka yang harus dibayar perusahaan.
 * - Izin `ess` (self-service karyawan) ditambahkan idempoten di sini dan di PermissionSeeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_claims', function (Blueprint $table): void {
            $table->id();
            $table->char('ulid', 26)->unique();
            $table->string('claim_number', 40)->unique();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->foreignId('cash_advance_id')->nullable()->constrained('cash_advances')->restrictOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->restrictOnDelete();
            $table->foreignId('company_id')->nullable()->constrained('companies')->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->date('claim_date');
            $table->char('currency', 3)->default('IDR');
            $table->decimal('exchange_rate', 18, 6)->default(1.000000);
            $table->decimal('total_amount', 15, 2);
            $table->decimal('base_total_amount', 18, 2);
            $table->decimal('excess_return_amount', 15, 2)->default(0.00);
            $table->decimal('excess_reimburse_amount', 15, 2)->default(0.00);
            $table->text('notes')->nullable();
            $table->string('status', 24)->default('draft');
            $table->foreignId('journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('payment_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('reversal_journal_entry_id')->nullable()->constrained('journal_entries')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('posted_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamps();

            $table->index(['branch_id', 'claim_date']);
            $table->index(['employee_id', 'status']);
        });

        Schema::create('expense_claim_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('expense_claim_id')->constrained('expense_claims')->cascadeOnDelete();
            $table->foreignId('expense_category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
            $table->date('expense_date');
            $table->string('description', 255);
            $table->decimal('amount', 15, 2);
            $table->decimal('base_amount', 18, 2);
            $table->string('receipt_path', 255)->nullable();
            $table->timestamps();
        });

        // Izin self-service karyawan (ESS). Idempoten; tidak diberikan otomatis ke siapa pun.
        Permission::query()->updateOrCreate(
            ['name' => 'ess'],
            ['display_name' => 'Self-Service Karyawan', 'parent_id' => null],
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('expense_claim_lines');
        Schema::dropIfExists('expense_claims');
    }
};
