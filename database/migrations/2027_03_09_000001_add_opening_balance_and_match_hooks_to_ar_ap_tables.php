<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hook aditif cutover commit & 3-way match masa depan (T7A-PR4, #1600).
 *
 * - customer_invoices / supplier_bills / supplier_bill_items: `is_opening_balance` (default false) menandai
 *   dokumen saldo awal hasil cutover agar laporan, pelunasan, dan rollback dapat membedakannya.
 * - supplier_bill_items: `match_status` (string 32, nullable) disiapkan untuk 3-way match Track 8A;
 *   baris saldo awal diisi `not_required`.
 * - supplier_bill_items.purchase_order_item_id: kolom sudah ada sejak portal vendor (T5B-PR4, #1295) dengan
 *   `nullOnDelete`. Migrasi ini memastikan FK-nya `restrictOnDelete` agar baris PO yang sudah ditagih tidak
 *   dapat dihapus diam-diam (jejak 3-way match tidak boleh hilang), dan menambahkannya bila belum ada.
 *
 * Idempoten: aman dipanggil ulang pada instalasi yang sudah memiliki kolom/FK.
 */
return new class extends Migration
{
    private const ITEMS_TABLE = 'supplier_bill_items';

    private const PO_ITEM_COLUMN = 'purchase_order_item_id';

    public function up(): void
    {
        foreach (['customer_invoices', 'supplier_bills'] as $tableName) {
            $this->addOpeningBalanceFlag($tableName, 'status');
        }

        if (! Schema::hasTable(self::ITEMS_TABLE)) {
            return;
        }

        $this->addOpeningBalanceFlag(self::ITEMS_TABLE, 'line_total');

        if (! Schema::hasColumn(self::ITEMS_TABLE, 'match_status')) {
            Schema::table(self::ITEMS_TABLE, function (Blueprint $table): void {
                $table->string('match_status', 32)->nullable()->after('is_opening_balance');
                $table->index('match_status', 'supplier_bill_items_match_status_index');
            });
        }

        $this->ensurePurchaseOrderItemForeignKey(restrict: true);
    }

    public function down(): void
    {
        if (Schema::hasTable(self::ITEMS_TABLE)) {
            if (Schema::hasColumn(self::ITEMS_TABLE, 'match_status')) {
                Schema::table(self::ITEMS_TABLE, function (Blueprint $table): void {
                    $table->dropIndex('supplier_bill_items_match_status_index');
                    $table->dropColumn('match_status');
                });
            }

            $this->dropOpeningBalanceFlag(self::ITEMS_TABLE);
            $this->ensurePurchaseOrderItemForeignKey(restrict: false);
        }

        foreach (['supplier_bills', 'customer_invoices'] as $tableName) {
            $this->dropOpeningBalanceFlag($tableName);
        }
    }

    private function addOpeningBalanceFlag(string $tableName, string $afterColumn): void
    {
        if (! Schema::hasTable($tableName) || Schema::hasColumn($tableName, 'is_opening_balance')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($afterColumn): void {
            $table->boolean('is_opening_balance')->default(false)->after($afterColumn);
        });
    }

    private function dropOpeningBalanceFlag(string $tableName): void
    {
        if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'is_opening_balance')) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table): void {
            $table->dropColumn('is_opening_balance');
        });
    }

    /**
     * Menjamin FK `supplier_bill_items.purchase_order_item_id` -> `purchase_order_items.id`
     * dengan aturan hapus yang diminta (`restrict` untuk hook 3-way match, `set null` saat down).
     */
    private function ensurePurchaseOrderItemForeignKey(bool $restrict): void
    {
        if (! Schema::hasTable('purchase_order_items')) {
            return;
        }

        if (! Schema::hasColumn(self::ITEMS_TABLE, self::PO_ITEM_COLUMN)) {
            if (! $restrict) {
                return;
            }

            Schema::table(self::ITEMS_TABLE, function (Blueprint $table): void {
                $table->foreignId(self::PO_ITEM_COLUMN)
                    ->nullable()
                    ->after('supplier_bill_id')
                    ->constrained('purchase_order_items')
                    ->restrictOnDelete();
            });

            return;
        }

        $existing = null;

        foreach (Schema::getForeignKeys(self::ITEMS_TABLE) as $foreignKey) {
            if ($foreignKey['columns'] === [self::PO_ITEM_COLUMN]) {
                $existing = $foreignKey;

                break;
            }
        }

        $onDelete = $existing !== null ? strtolower((string) $existing['on_delete']) : null;
        $alreadyDesired = $restrict
            ? in_array($onDelete, ['restrict', 'no action'], true)
            : $onDelete === 'set null';

        if ($alreadyDesired) {
            return;
        }

        Schema::table(self::ITEMS_TABLE, function (Blueprint $table) use ($existing, $restrict): void {
            if ($existing !== null) {
                $table->dropForeign($existing['name']);
            }

            $foreign = $table->foreign(self::PO_ITEM_COLUMN)
                ->references('id')
                ->on('purchase_order_items');

            if ($restrict) {
                $foreign->restrictOnDelete();
            } else {
                $foreign->nullOnDelete();
            }
        });
    }
};
