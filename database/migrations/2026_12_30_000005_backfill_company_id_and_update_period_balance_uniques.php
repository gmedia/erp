<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill `company_id` pada 20 tabel inti legacy dan unique per perusahaan (T4D-PR2, #1077).
 *
 * Backfill idempoten dan berbatch (1.000 baris): hanya baris `company_id IS NULL` yang disentuh.
 * Urutan sumber: `branch_id` -> `branches.company_id`; `warehouse_id` -> `warehouses.company_id`
 * (lalu cabang gudang); jurnal -> cabang header, lalu cabang baris; sisanya perusahaan default.
 * Unique `period_closings` & `account_balances` diperluas dengan `company_id` secara FK-safe:
 * indeks pendukung FK dibuat dulu sebelum unique lama dilepas.
 */
return new class extends Migration
{
    private const CHUNK_SIZE = 1000;

    /**
     * Urutan penting: `warehouses` lebih dulu agar tabel berbasis gudang bisa membaca company_id-nya.
     *
     * @var array<string, string>
     */
    private const SOURCES = [
        'warehouses' => 'branch_id',
        'journal_entries' => 'journal',
        'account_balances' => 'default',
        'customer_invoices' => 'branch_id',
        'ar_receipts' => 'branch_id',
        'credit_notes' => 'branch_id',
        'purchase_requests' => 'branch_id',
        'purchase_orders' => 'warehouse_id',
        'goods_receipts' => 'warehouse_id',
        'supplier_bills' => 'branch_id',
        'supplier_returns' => 'warehouse_id',
        'ap_payments' => 'branch_id',
        'stock_movements' => 'warehouse_id',
        'stock_adjustments' => 'warehouse_id',
        'stock_transfers' => 'from_warehouse_id',
        'customers' => 'branch_id',
        'suppliers' => 'branch_id',
        'products' => 'branch_id',
        'assets' => 'branch_id',
        'period_closings' => 'default',
    ];

    public function up(): void
    {
        $defaultCompanyId = DB::table('companies')
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->value('id');

        if ($defaultCompanyId !== null) {
            foreach (self::SOURCES as $table => $source) {
                if (Schema::hasColumn($table, 'company_id')) {
                    $this->backfillTable($table, $source, (int) $defaultCompanyId);
                }
            }
        }

        $this->replacePeriodClosingsUnique();
        $this->replaceAccountBalancesUnique();
    }

    public function down(): void
    {
        $this->restorePeriodClosingsUnique();
        $this->restoreAccountBalancesUnique();
        // Nilai `company_id` sengaja dibiarkan: kolom dilepas oleh migrasi `000004`.
    }

    private function backfillTable(string $table, string $source, int $defaultCompanyId): void
    {
        $expression = DB::raw($this->companyExpression($table, $source, $defaultCompanyId));

        do {
            $ids = DB::table($table)
                ->whereNull('company_id')
                ->orderBy('id')
                ->limit(self::CHUNK_SIZE)
                ->pluck('id')
                ->all();

            if ($ids === []) {
                break;
            }

            DB::table($table)->whereIn('id', $ids)->update(['company_id' => $expression]);
        } while (count($ids) === self::CHUNK_SIZE);
    }

    private function companyExpression(string $table, string $source, int $defaultCompanyId): string
    {
        $fromBranch = fn (string $column): string => "(SELECT b.company_id FROM branches b WHERE b.id = {$table}.{$column})";
        $fromWarehouse = fn (string $column): string => "(SELECT w.company_id FROM warehouses w WHERE w.id = {$table}.{$column})";
        $fromWarehouseBranch = fn (string $column): string => "(SELECT b.company_id FROM warehouses w JOIN branches b ON b.id = w.branch_id WHERE w.id = {$table}.{$column})";

        $candidates = match ($source) {
            'branch_id' => [$fromBranch('branch_id')],
            'warehouse_id', 'from_warehouse_id' => [$fromWarehouse($source), $fromWarehouseBranch($source)],
            'journal' => [
                $fromBranch('branch_id'),
                '(SELECT b.company_id FROM journal_entry_lines l JOIN branches b ON b.id = l.branch_id '
                . "WHERE l.journal_entry_id = {$table}.id AND l.branch_id IS NOT NULL AND b.company_id IS NOT NULL ORDER BY l.id LIMIT 1)",
            ],
            default => [],
        };

        $candidates[] = (string) $defaultCompanyId;

        return 'COALESCE(' . implode(', ', $candidates) . ')';
    }

    private function replacePeriodClosingsUnique(): void
    {
        if (Schema::hasIndex('period_closings', 'period_closings_company_unique')) {
            return;
        }

        // FK fiscal_year_id sebelumnya ditopang unique lama; beri indeks sendiri sebelum unique lama dilepas.
        if (! Schema::hasIndex('period_closings', ['fiscal_year_id'])) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->index('fiscal_year_id', 'period_closings_fiscal_year_id_index');
            });
        }

        Schema::table('period_closings', function (Blueprint $table): void {
            $table->unique(
                ['company_id', 'fiscal_year_id', 'period_month', 'period_year', 'closing_type'],
                'period_closings_company_unique',
            );
        });

        if (Schema::hasIndex('period_closings', 'period_closings_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->dropUnique('period_closings_unique');
            });
        }
    }

    private function replaceAccountBalancesUnique(): void
    {
        if (Schema::hasIndex('account_balances', 'account_balances_company_unique')) {
            return;
        }

        if (! Schema::hasIndex('account_balances', ['account_id'])) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->index('account_id', 'account_balances_account_id_index');
            });
        }

        Schema::table('account_balances', function (Blueprint $table): void {
            $table->unique(
                ['company_id', 'account_id', 'fiscal_year_id', 'period_month', 'period_year'],
                'account_balances_company_unique',
            );
        });

        if (Schema::hasIndex('account_balances', 'account_balances_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->dropUnique('account_balances_unique');
            });
        }
    }

    private function restorePeriodClosingsUnique(): void
    {
        if (! Schema::hasIndex('period_closings', 'period_closings_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->unique(['fiscal_year_id', 'period_month', 'period_year', 'closing_type'], 'period_closings_unique');
            });
        }

        if (Schema::hasIndex('period_closings', 'period_closings_company_unique')) {
            Schema::table('period_closings', function (Blueprint $table): void {
                $table->dropUnique('period_closings_company_unique');
            });
        }
    }

    private function restoreAccountBalancesUnique(): void
    {
        if (! Schema::hasIndex('account_balances', 'account_balances_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->unique(['account_id', 'fiscal_year_id', 'period_month', 'period_year'], 'account_balances_unique');
            });
        }

        if (Schema::hasIndex('account_balances', 'account_balances_company_unique')) {
            Schema::table('account_balances', function (Blueprint $table): void {
                $table->dropUnique('account_balances_company_unique');
            });
        }
    }
};
