<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Impor mutasi bank (T5B-PR8, #1300): header impor + baris statement.
 *
 * Baris disimpan terpisah dari `bank_reconciliation_items` agar impor mentah tidak
 * mengubah item rekonsiliasi sebelum proses pencocokan. `line_hash` deterministik
 * (SHA-256) dengan unique `(company_id, bank_account_id, line_hash)` membuat impor
 * ulang file yang tumpang tindih idempoten per rekening bank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statement_imports', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bank_reconciliation_id')->constrained('bank_reconciliations')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->string('driver')->default('standard_csv');
            $table->string('file_path');
            $table->string('original_filename');
            $table->unsignedInteger('imported_rows_count')->default(0);
            $table->unsignedInteger('skipped_duplicates_count')->default(0);
            $table->decimal('total_debit', 18, 2)->default('0.00');
            $table->decimal('total_credit', 18, 2)->default('0.00');
            $table->foreignId('imported_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['company_id', 'bank_reconciliation_id'], 'bank_statement_imports_company_recon_index');
            $table->index('bank_account_id');
        });

        Schema::create('bank_statement_lines', function (Blueprint $table): void {
            $table->id();
            $table->ulid('ulid')->unique();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('bank_reconciliation_id')->constrained('bank_reconciliations')->restrictOnDelete();
            $table->foreignId('bank_statement_import_id')->constrained('bank_statement_imports')->restrictOnDelete();
            $table->foreignId('bank_account_id')->constrained('accounts')->restrictOnDelete();
            $table->date('transaction_date');
            $table->date('value_date')->nullable();
            $table->string('reference_number', 120)->nullable();
            $table->text('description')->nullable();
            $table->decimal('debit_amount', 18, 2)->default('0.00');
            $table->decimal('credit_amount', 18, 2)->default('0.00');
            $table->decimal('net_amount', 18, 2)->default('0.00');
            $table->decimal('running_balance', 18, 2)->nullable();
            $table->char('line_hash', 64);
            $table->string('match_status', 20)->default('unmatched');
            $table->foreignId('matched_journal_entry_line_id')
                ->nullable()
                ->constrained('journal_entry_lines')
                ->nullOnDelete();
            $table->timestamps();

            // Idempotensi impor ulang per rekening bank (bukan per dokumen rekonsiliasi).
            $table->unique(
                ['company_id', 'bank_account_id', 'line_hash'],
                'bank_statement_lines_idempotency_unique',
            );
            $table->index(['bank_reconciliation_id', 'transaction_date'], 'bank_statement_lines_recon_date_index');
            $table->index('match_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statement_imports');
    }
};
