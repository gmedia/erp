<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks covering skala GL (50M baris) dan kolom rollup per lapis buku (T9C-PR1, #1685).
 *
 * Aditif dan idempoten: indeks `journal_entry_lines` mempercepat agregasi trial balance/
 * neraca/laba-rugi (join `journal_entries` -> `journal_entry_lines`) serta detail GL per
 * akun; indeks `stock_movements` mempercepat cursor keyset `(moved_at, id)`; kolom rollup
 * di `account_balances` memisahkan total jurnal reguler dan jurnal penutup tahunan per
 * lapis `book_code`.
 */
return new class extends Migration
{
    private const JOURNAL_LINE_ENTRY_COVERING_INDEX = 'jel_entry_branch_acct_dc_cov_idx';

    private const JOURNAL_LINE_ACCOUNT_COVERING_INDEX = 'jel_acct_entry_id_branch_dc_cov_idx';

    private const STOCK_MOVEMENT_CURSOR_INDEX = 'sm_company_prod_date_id_cursor_idx';

    /**
     * @var list<string>
     */
    private const ROLLUP_COLUMNS = [
        'regular_debit_total',
        'regular_credit_total',
        'closing_debit_total',
        'closing_credit_total',
    ];

    public function up(): void
    {
        $this->addJournalLineCoveringIndexes();
        $this->addStockMovementCursorIndex();
        $this->addAccountBalanceRollupColumns();
    }

    public function down(): void
    {
        $this->removeAccountBalanceRollupColumns();
        $this->removeStockMovementCursorIndex();
        $this->removeJournalLineCoveringIndexes();
    }

    private function addJournalLineCoveringIndexes(): void
    {
        if (! Schema::hasTable('journal_entry_lines')) {
            return;
        }

        if (! Schema::hasIndex('journal_entry_lines', self::JOURNAL_LINE_ENTRY_COVERING_INDEX)) {
            Schema::table('journal_entry_lines', function (Blueprint $table): void {
                $table->index(
                    ['journal_entry_id', 'branch_id', 'account_id', 'debit', 'credit'],
                    self::JOURNAL_LINE_ENTRY_COVERING_INDEX,
                );
            });
        }

        if (! Schema::hasIndex('journal_entry_lines', self::JOURNAL_LINE_ACCOUNT_COVERING_INDEX)) {
            Schema::table('journal_entry_lines', function (Blueprint $table): void {
                $table->index(
                    ['account_id', 'journal_entry_id', 'id', 'branch_id', 'debit', 'credit'],
                    self::JOURNAL_LINE_ACCOUNT_COVERING_INDEX,
                );
            });
        }
    }

    private function addStockMovementCursorIndex(): void
    {
        if (! Schema::hasTable('stock_movements')) {
            return;
        }

        if (! Schema::hasIndex('stock_movements', self::STOCK_MOVEMENT_CURSOR_INDEX)) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->index(
                    ['company_id', 'product_id', 'moved_at', 'id'],
                    self::STOCK_MOVEMENT_CURSOR_INDEX,
                );
            });
        }
    }

    private function addAccountBalanceRollupColumns(): void
    {
        if (! Schema::hasTable('account_balances')) {
            return;
        }

        $missingColumns = array_values(array_filter(
            self::ROLLUP_COLUMNS,
            static fn (string $column): bool => ! Schema::hasColumn('account_balances', $column),
        ));

        if ($missingColumns === []) {
            return;
        }

        Schema::table('account_balances', function (Blueprint $table) use ($missingColumns): void {
            foreach ($missingColumns as $column) {
                $table->decimal($column, 15, 2)->default(0);
            }
        });
    }

    private function removeJournalLineCoveringIndexes(): void
    {
        if (! Schema::hasTable('journal_entry_lines')) {
            return;
        }

        if (Schema::hasIndex('journal_entry_lines', self::JOURNAL_LINE_ACCOUNT_COVERING_INDEX)) {
            Schema::table('journal_entry_lines', function (Blueprint $table): void {
                $table->dropIndex(self::JOURNAL_LINE_ACCOUNT_COVERING_INDEX);
            });
        }

        if (Schema::hasIndex('journal_entry_lines', self::JOURNAL_LINE_ENTRY_COVERING_INDEX)) {
            Schema::table('journal_entry_lines', function (Blueprint $table): void {
                $table->dropIndex(self::JOURNAL_LINE_ENTRY_COVERING_INDEX);
            });
        }
    }

    private function removeStockMovementCursorIndex(): void
    {
        if (! Schema::hasTable('stock_movements')) {
            return;
        }

        if (Schema::hasIndex('stock_movements', self::STOCK_MOVEMENT_CURSOR_INDEX)) {
            Schema::table('stock_movements', function (Blueprint $table): void {
                $table->dropIndex(self::STOCK_MOVEMENT_CURSOR_INDEX);
            });
        }
    }

    private function removeAccountBalanceRollupColumns(): void
    {
        if (! Schema::hasTable('account_balances')) {
            return;
        }

        $existingColumns = array_values(array_filter(
            self::ROLLUP_COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('account_balances', $column),
        ));

        if ($existingColumns === []) {
            return;
        }

        Schema::table('account_balances', function (Blueprint $table) use ($existingColumns): void {
            $table->dropColumn($existingColumns);
        });
    }
};
