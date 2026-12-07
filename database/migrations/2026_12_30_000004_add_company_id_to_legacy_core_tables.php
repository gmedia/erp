<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom `company_id` aditif pada 20 tabel inti legacy (T4D-PR2, #1077).
 *
 * Nullable + FK `restrictOnDelete()` + indeks komposit; kolom lama tidak berubah. Idempoten:
 * kolom dan indeks yang sudah ada dilewati. Pengisian nilai ada di migrasi `000005`.
 */
return new class extends Migration
{
    /**
     * Tabel => kolom indeks komposit (awalan `company_id`). Kolom pendamping diverifikasi terhadap
     * migrasi pembuat tabel (mis. `purchase_orders` hanya punya `warehouse_id`, bukan `branch_id`).
     *
     * @var array<string, list<string>>
     */
    private const TABLES = [
        'journal_entries' => ['company_id', 'entry_date'],
        'account_balances' => ['company_id', 'fiscal_year_id'],
        'customer_invoices' => ['company_id', 'invoice_date'],
        'ar_receipts' => ['company_id', 'receipt_date'],
        'credit_notes' => ['company_id', 'credit_note_date'],
        'purchase_requests' => ['company_id', 'branch_id'],
        'purchase_orders' => ['company_id', 'warehouse_id'],
        'goods_receipts' => ['company_id', 'warehouse_id'],
        'supplier_bills' => ['company_id', 'branch_id'],
        'supplier_returns' => ['company_id', 'warehouse_id'],
        'ap_payments' => ['company_id', 'branch_id'],
        'stock_movements' => ['company_id', 'warehouse_id', 'product_id'],
        'stock_adjustments' => ['company_id', 'warehouse_id'],
        'stock_transfers' => ['company_id', 'from_warehouse_id'],
        'warehouses' => ['company_id', 'branch_id'],
        'customers' => ['company_id', 'branch_id'],
        'suppliers' => ['company_id', 'branch_id'],
        'products' => ['company_id', 'code'],
        'assets' => ['company_id', 'branch_id'],
        'period_closings' => ['company_id', 'fiscal_year_id'],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $tableName => $indexColumns) {
            if (! Schema::hasColumn($tableName, 'company_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->unsignedBigInteger('company_id')->nullable()->after('id');
                    $table->foreign('company_id')->references('id')->on('companies')->restrictOnDelete();
                });
            }

            if (! Schema::hasIndex($tableName, $indexColumns)) {
                Schema::table($tableName, function (Blueprint $table) use ($indexColumns): void {
                    $table->index($indexColumns);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            foreach (self::TABLES as $tableName => $indexColumns) {
                if (! Schema::hasColumn($tableName, 'company_id')) {
                    continue;
                }

                Schema::table($tableName, function (Blueprint $table) use ($tableName, $indexColumns): void {
                    if ($this->hasCompanyForeignKey($tableName)) {
                        $table->dropForeign(['company_id']);
                    }

                    if (Schema::hasIndex($tableName, $indexColumns)) {
                        $table->dropIndex($indexColumns);
                    }
                });

                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropColumn('company_id');
                });
            }
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }

    private function hasCompanyForeignKey(string $tableName): bool
    {
        foreach (Schema::getForeignKeys($tableName) as $foreignKey) {
            if ($foreignKey['columns'] === ['company_id']) {
                return true;
            }
        }

        return false;
    }
};
