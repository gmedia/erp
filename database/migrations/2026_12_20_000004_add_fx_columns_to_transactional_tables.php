<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * T2A-PR3 (#1008): kolom FX aditif pada dokumen transaksi dan tabel alokasi.
 *
 * Semua kolom baru bersifat aditif dengan default/nullable sehingga data IDR-only yang sudah
 * ada tetap valid. `exchange_rate` default 1 berarti dokumen IDR tidak berubah perilakunya.
 * Migrasi idempoten: setiap kolom dicek dengan Schema::hasColumn sebelum ditambahkan/dihapus.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach ($this->columnsByTable() as $table => $columns) {
            $missing = array_filter(
                array_keys($columns),
                fn (string $column): bool => ! Schema::hasColumn($table, $column),
            );

            if ($missing === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $missing): void {
                foreach ($missing as $column) {
                    $columns[$column]($blueprint);
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->columnsByTable() as $table => $columns) {
            $present = array_values(array_filter(
                array_keys($columns),
                fn (string $column): bool => Schema::hasColumn($table, $column),
            ));

            if ($present === []) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($present): void {
                $blueprint->dropColumn($present);
            });
        }
    }

    /**
     * Definisi kolom per tabel: nama => callback pembuat kolom.
     *
     * @return array<string, array<string, callable(Blueprint): mixed>>
     */
    private function columnsByTable(): array
    {
        $headerColumns = [
            'exchange_rate' => fn (Blueprint $table) => $table->decimal('exchange_rate', 18, 6)->default(1),
            'base_subtotal' => fn (Blueprint $table) => $table->decimal('base_subtotal', 18, 2)->nullable(),
            'base_tax_amount' => fn (Blueprint $table) => $table->decimal('base_tax_amount', 18, 2)->nullable(),
            'base_grand_total' => fn (Blueprint $table) => $table->decimal('base_grand_total', 18, 2)->nullable(),
        ];

        $paymentColumns = [
            'exchange_rate' => fn (Blueprint $table) => $table->decimal('exchange_rate', 18, 6)->default(1),
            'base_amount' => fn (Blueprint $table) => $table->decimal('base_amount', 18, 2)->nullable(),
        ];

        return [
            'purchase_orders' => $headerColumns,
            'supplier_bills' => $headerColumns,
            'customer_invoices' => $headerColumns,
            'credit_notes' => $headerColumns,
            'sales_quotations' => $headerColumns,
            'sales_orders' => $headerColumns,
            'sales_returns' => $headerColumns,
            'ap_payments' => $paymentColumns,
            'ar_receipts' => $paymentColumns,
            'assets' => [
                'exchange_rate' => fn (Blueprint $table) => $table->decimal('exchange_rate', 18, 6)->default(1),
                'base_purchase_cost' => fn (Blueprint $table) => $table->decimal('base_purchase_cost', 18, 2)->nullable(),
            ],
            'goods_receipts' => [
                'currency' => fn (Blueprint $table) => $table->char('currency', 3)->default('IDR'),
                'exchange_rate' => fn (Blueprint $table) => $table->decimal('exchange_rate', 18, 6)->default(1),
                'base_total_cost' => fn (Blueprint $table) => $table->decimal('base_total_cost', 18, 2)->nullable(),
            ],
            'ar_receipt_allocations' => $this->allocationColumns(),
            'ap_payment_allocations' => $this->allocationColumns(),
        ];
    }

    /**
     * @return array<string, callable(Blueprint): mixed>
     */
    private function allocationColumns(): array
    {
        return [
            'settled_base_amount' => fn (Blueprint $table) => $table->decimal('settled_base_amount', 18, 2)->nullable(),
            'realized_fx_gain_loss' => fn (Blueprint $table) => $table->decimal('realized_fx_gain_loss', 18, 2)->default(0),
        ];
    }
};
