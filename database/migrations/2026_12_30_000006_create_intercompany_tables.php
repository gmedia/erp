<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transaksi antar perusahaan dan aturan eliminasi (T4D-PR4, #1093).
 *
 * `intercompany_transactions` menyimpan satu dokumen yang diposting sebagai DUA jurnal (cermin)
 * di dua perusahaan berbeda. `intercompany_elimination_rules` adalah konfigurasi akun eliminasi
 * untuk laporan konsolidasi. Seluruh FK finansial/tenant (perusahaan, cabang, mata uang, akun, jurnal) memakai
 * restrictOnDelete agar riwayat dokumen tidak hilang; hanya FK audit ke pengguna yang nullOnDelete.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('intercompany_transactions')) {
            Schema::create('intercompany_transactions', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->string('transaction_number', 50)->unique();
                $table->foreignId('source_company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('target_company_id')->constrained('companies')->restrictOnDelete();
                $table->foreignId('source_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->foreignId('target_branch_id')->nullable()->constrained('branches')->restrictOnDelete();
                $table->enum('transaction_type', ['sale', 'recharge', 'loan', 'transfer']);
                $table->date('transaction_date');
                $table->foreignId('currency_id')->constrained('currencies')->restrictOnDelete();
                $table->decimal('exchange_rate', 18, 6)->default(1);
                $table->decimal('amount', 15, 2);
                $table->foreignId('source_counterpart_account_id')->nullable()->constrained('accounts', 'id', 'ic_tx_src_cp_account_fk')->restrictOnDelete();
                $table->foreignId('target_counterpart_account_id')->nullable()->constrained('accounts', 'id', 'ic_tx_tgt_cp_account_fk')->restrictOnDelete();
                $table->enum('status', ['draft', 'pending_approval', 'approved', 'posted', 'reversed', 'cancelled'])->default('draft');
                $table->foreignId('source_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'ic_tx_src_je_fk')->restrictOnDelete();
                $table->foreignId('target_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'ic_tx_tgt_je_fk')->restrictOnDelete();
                $table->foreignId('source_reversal_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'ic_tx_src_rev_je_fk')->restrictOnDelete();
                $table->foreignId('target_reversal_journal_entry_id')->nullable()->constrained('journal_entries', 'id', 'ic_tx_tgt_rev_je_fk')->restrictOnDelete();
                $table->text('description')->nullable();
                $table->string('reference', 120)->nullable();
                $table->foreignId('submitted_by')->nullable()->constrained('users', 'id', 'ic_tx_submitted_by_fk')->nullOnDelete();
                $table->dateTime('submitted_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users', 'id', 'ic_tx_approved_by_fk')->nullOnDelete();
                $table->dateTime('approved_at')->nullable();
                $table->foreignId('posted_by')->nullable()->constrained('users', 'id', 'ic_tx_posted_by_fk')->nullOnDelete();
                $table->dateTime('posted_at')->nullable();
                $table->foreignId('reversed_by')->nullable()->constrained('users', 'id', 'ic_tx_reversed_by_fk')->nullOnDelete();
                $table->dateTime('reversed_at')->nullable();
                $table->text('reversal_reason')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'ic_tx_created_by_fk')->nullOnDelete();
                $table->timestamps();

                $table->index(['source_company_id', 'status', 'transaction_date'], 'ic_tx_source_status_date_idx');
                $table->index(['target_company_id', 'status', 'transaction_date'], 'ic_tx_target_status_date_idx');
            });
        }

        if (! Schema::hasTable('intercompany_elimination_rules')) {
            Schema::create('intercompany_elimination_rules', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->string('name', 120);
                $table->enum('rule_type', ['receivable_payable', 'revenue_expense', 'unrealized_profit', 'investment_equity']);
                $table->string('source_account_code', 30);
                $table->string('target_account_code', 30);
                $table->boolean('is_active')->default(true);
                $table->text('notes')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users', 'id', 'ic_elim_rule_created_by_fk')->nullOnDelete();
                $table->timestamps();

                $table->unique(['source_account_code', 'target_account_code', 'rule_type'], 'ic_elim_rule_accounts_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            Schema::dropIfExists('intercompany_elimination_rules');
            Schema::dropIfExists('intercompany_transactions');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
