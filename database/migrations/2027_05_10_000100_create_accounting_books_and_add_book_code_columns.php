<?php

use App\Models\Permission;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Fondasi buku akuntansi paralel multi-book (T9A-PR1, #1673).
 *
 * Membuat `accounting_books`, menambah `book_code` (default `STATUTORY`) pada tabel
 * transaksi akuntansi, memperluas unique index agar satu perusahaan dapat memiliki
 * beberapa buku untuk periode yang sama, melebarkan `elimination_type` eliminasi
 * konsolidasi agar tipe baru dapat ditambahkan tanpa migrasi ENUM lagi, dan
 * menambahkan izin modul buku akuntansi secara idempoten.
 */
return new class extends Migration
{
    private const DEFAULT_BOOK_CODE = 'STATUTORY';

    /**
     * @var array<string, array{display_name: string, children: array<string, string>}>
     */
    private const PERMISSIONS = [
        'accounting_book' => [
            'display_name' => 'Accounting Book',
            'children' => [
                'accounting_book.create' => 'Create Accounting Book',
                'accounting_book.edit' => 'Edit Accounting Book',
                'accounting_book.delete' => 'Delete Accounting Book',
            ],
        ],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('accounting_books')) {
            Schema::create('accounting_books', function (Blueprint $table): void {
                $table->id();
                $table->char('ulid', 26)->unique();
                $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
                $table->string('code', 24);
                $table->string('name', 120);
                $table->string('standard', 24)->default('PSAK');
                $table->string('ledger_mode', 24)->default('extension');
                $table->string('base_book_code', 24)->nullable();
                $table->boolean('is_active')->default(true);
                $table->text('description')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->unique(['company_id', 'code'], 'accounting_books_company_code_unique');
            });
        }

        $this->seedDefaultStatutoryBooks();
        $this->addJournalEntryBookColumns();
        $this->addPeriodClosingBookColumns();
        $this->addAccountBalanceBookColumns();
        $this->addConsolidationRunBookColumns();
        $this->widenConsolidationEliminationType();
        $this->seedAccountingBooksPermissions();
    }

    public function down(): void
    {
        $this->removeAccountingBooksPermissions();
        $this->restoreConsolidationEliminationType();
        $this->removeConsolidationRunBookColumns();
        $this->removeAccountBalanceBookColumns();
        $this->removePeriodClosingBookColumns();
        $this->removeJournalEntryBookColumns();
        Schema::dropIfExists('accounting_books');
    }

    private function seedDefaultStatutoryBooks(): void
    {
        if (! Schema::hasTable('accounting_books') || ! Schema::hasTable('companies')) {
            return;
        }

        $now = now();

        foreach (DB::table('companies')->orderBy('id')->pluck('id') as $companyId) {
            $companyId = (int) $companyId;

            $exists = DB::table('accounting_books')
                ->where('company_id', $companyId)
                ->where('code', self::DEFAULT_BOOK_CODE)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('accounting_books')->insert([
                'ulid' => strtolower((string) Str::ulid()),
                'company_id' => $companyId,
                'code' => self::DEFAULT_BOOK_CODE,
                'name' => 'Statutory Ledger (PSAK)',
                'standard' => 'PSAK',
                'ledger_mode' => 'leading',
                'base_book_code' => null,
                'is_active' => true,
                'description' => null,
                'created_by' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    private function addJournalEntryBookColumns(): void
    {
        if (! Schema::hasTable('journal_entries')) {
            return;
        }

        if (! Schema::hasColumn('journal_entries', 'book_code')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->string('book_code', 24)->default(self::DEFAULT_BOOK_CODE)->after('company_id');
            });
        }

        if (! Schema::hasIndex('journal_entries', 'je_company_book_status_date_idx')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->index(
                    ['company_id', 'book_code', 'status', 'entry_date', 'id'],
                    'je_company_book_status_date_idx',
                );
            });
        }

        if (! Schema::hasIndex('journal_entries', 'je_company_book_fy_status_idx')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->index(
                    ['company_id', 'book_code', 'fiscal_year_id', 'status'],
                    'je_company_book_fy_status_idx',
                );
            });
        }
    }

    private function addPeriodClosingBookColumns(): void
    {
        if (! Schema::hasTable('period_closings')) {
            return;
        }

        if (! Schema::hasColumn('period_closings', 'book_code')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->string('book_code', 24)->default(self::DEFAULT_BOOK_CODE)->after('company_id');
            });
        }

        if (! Schema::hasIndex('period_closings', ['company_id'])) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->index('company_id', 'period_closings_company_id_index');
            });
        }

        if (! Schema::hasIndex('period_closings', ['fiscal_year_id'])) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->index('fiscal_year_id', 'period_closings_fiscal_year_id_index');
            });
        }

        if (! Schema::hasIndex('period_closings', 'period_closings_company_book_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->unique(
                    ['company_id', 'book_code', 'fiscal_year_id', 'period_month', 'period_year', 'closing_type'],
                    'period_closings_company_book_unique',
                );
            });
        }

        if (Schema::hasIndex('period_closings', 'period_closings_company_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->dropUnique('period_closings_company_unique');
            });
        }
    }

    private function addAccountBalanceBookColumns(): void
    {
        if (! Schema::hasTable('account_balances')) {
            return;
        }

        if (! Schema::hasColumn('account_balances', 'book_code')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->string('book_code', 24)->default(self::DEFAULT_BOOK_CODE)->after('company_id');
            });
        }

        if (! Schema::hasIndex('account_balances', ['company_id'])) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->index('company_id', 'account_balances_company_id_index');
            });
        }

        if (! Schema::hasIndex('account_balances', ['account_id'])) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->index('account_id', 'account_balances_account_id_index');
            });
        }

        if (! Schema::hasIndex('account_balances', 'account_balances_company_book_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->unique(
                    ['company_id', 'book_code', 'account_id', 'fiscal_year_id', 'period_month', 'period_year'],
                    'account_balances_company_book_unique',
                );
            });
        }

        if (Schema::hasIndex('account_balances', 'account_balances_company_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->dropUnique('account_balances_company_unique');
            });
        }
    }

    private function addConsolidationRunBookColumns(): void
    {
        if (! Schema::hasTable('consolidation_runs')) {
            return;
        }

        if (! Schema::hasColumn('consolidation_runs', 'book_code')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->string('book_code', 24)->default(self::DEFAULT_BOOK_CODE)->after('reporting_currency_id');
            });
        }

        if (! Schema::hasIndex('consolidation_runs', ['parent_company_id'])) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->index('parent_company_id', 'cons_runs_parent_company_id_idx');
            });
        }

        if (! Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_book_unique')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->unique(
                    ['parent_company_id', 'fiscal_year_id', 'as_of_date', 'reporting_currency_id', 'book_code'],
                    'consolidation_run_scope_book_unique',
                );
            });
        }

        if (Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_unique')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->dropUnique('consolidation_run_scope_unique');
            });
        }
    }

    private function widenConsolidationEliminationType(): void
    {
        if (! Schema::hasTable('consolidation_eliminations')
            || ! Schema::hasColumn('consolidation_eliminations', 'elimination_type')) {
            return;
        }

        if (Schema::getColumnType('consolidation_eliminations', 'elimination_type') !== 'enum') {
            return;
        }

        Schema::table('consolidation_eliminations', function (Blueprint $table): void {
            $table->string('elimination_type', 48)->change();
        });
    }

    private function restoreConsolidationEliminationType(): void
    {
        if (! Schema::hasTable('consolidation_eliminations')
            || ! Schema::hasColumn('consolidation_eliminations', 'elimination_type')) {
            return;
        }

        if (Schema::getColumnType('consolidation_eliminations', 'elimination_type') === 'enum') {
            return;
        }

        DB::table('consolidation_eliminations')
            ->where('elimination_type', 'auto_ic_unrealized_inventory')
            ->update(['elimination_type' => 'auto_ic_pnl']);

        Schema::table('consolidation_eliminations', function (Blueprint $table): void {
            $table->enum('elimination_type', [
                'auto_ic_balance',
                'auto_ic_pnl',
                'manual_unrealized_profit',
                'manual_investment_equity',
                'manual_other',
            ])->change();
        });
    }

    private function removeJournalEntryBookColumns(): void
    {
        if (! Schema::hasTable('journal_entries')) {
            return;
        }

        if (Schema::hasIndex('journal_entries', 'je_company_book_status_date_idx')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->dropIndex('je_company_book_status_date_idx');
            });
        }

        if (Schema::hasIndex('journal_entries', 'je_company_book_fy_status_idx')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->dropIndex('je_company_book_fy_status_idx');
            });
        }

        if (Schema::hasColumn('journal_entries', 'book_code')) {
            Schema::table('journal_entries', function (Blueprint $table): void {
                $table->dropColumn('book_code');
            });
        }
    }

    private function removePeriodClosingBookColumns(): void
    {
        if (! Schema::hasTable('period_closings')) {
            return;
        }

        if (! Schema::hasIndex('period_closings', 'period_closings_company_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->unique(
                    ['company_id', 'fiscal_year_id', 'period_month', 'period_year', 'closing_type'],
                    'period_closings_company_unique',
                );
            });
        }

        if (Schema::hasIndex('period_closings', 'period_closings_company_book_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->dropUnique('period_closings_company_book_unique');
            });
        }

        if (Schema::hasColumn('period_closings', 'book_code')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->dropColumn('book_code');
            });
        }
    }

    private function removeAccountBalanceBookColumns(): void
    {
        if (! Schema::hasTable('account_balances')) {
            return;
        }

        if (! Schema::hasIndex('account_balances', 'account_balances_company_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->unique(
                    ['company_id', 'account_id', 'fiscal_year_id', 'period_month', 'period_year'],
                    'account_balances_company_unique',
                );
            });
        }

        if (Schema::hasIndex('account_balances', 'account_balances_company_book_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->dropUnique('account_balances_company_book_unique');
            });
        }

        if (Schema::hasColumn('account_balances', 'book_code')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->dropColumn('book_code');
            });
        }
    }

    private function removeConsolidationRunBookColumns(): void
    {
        if (! Schema::hasTable('consolidation_runs')) {
            return;
        }

        if (! Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_unique')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->unique(
                    ['parent_company_id', 'fiscal_year_id', 'as_of_date', 'reporting_currency_id'],
                    'consolidation_run_scope_unique',
                );
            });
        }

        if (Schema::hasIndex('consolidation_runs', 'consolidation_run_scope_book_unique')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->dropUnique('consolidation_run_scope_book_unique');
            });
        }

        if (Schema::hasColumn('consolidation_runs', 'book_code')) {
            Schema::table('consolidation_runs', function (Blueprint $table): void {
                $table->dropColumn('book_code');
            });
        }
    }

    private function seedAccountingBooksPermissions(): void
    {
        foreach (self::PERMISSIONS as $parentName => $definition) {
            $parent = Permission::query()->updateOrCreate(
                ['name' => $parentName],
                ['display_name' => $definition['display_name'], 'parent_id' => null],
            );

            foreach ($definition['children'] as $childName => $childDisplayName) {
                Permission::query()->updateOrCreate(
                    ['name' => $childName],
                    ['display_name' => $childDisplayName, 'parent_id' => $parent->id],
                );
            }
        }
    }

    private function removeAccountingBooksPermissions(): void
    {
        $childNames = [];

        foreach (self::PERMISSIONS as $definition) {
            $childNames = [...$childNames, ...array_keys($definition['children'])];
        }

        Permission::query()->whereIn('name', $childNames)->delete();

        foreach (array_keys(self::PERMISSIONS) as $parentName) {
            $parent = Permission::query()->where('name', $parentName)->first();

            if ($parent === null) {
                continue;
            }

            $hasRemainingChildren = Permission::query()->where('parent_id', $parent->id)->exists();

            if (! $hasRemainingChildren) {
                $parent->delete();
            }
        }
    }
};
