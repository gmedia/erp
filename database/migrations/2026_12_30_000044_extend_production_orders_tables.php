<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Perintah produksi (Phase 4, T4B-PR3a, #1084). Murni aditif di atas skema aktual pasca-V2
 * (`2026_01_29_*` + `2026_05_02_000001`): tabel tidak pernah dibuang atau dibuat ulang.
 *
 * - `production_orders`: `ulid` (backfill lalu unique + NOT NULL), perusahaan, versi BOM, gudang sumber/target,
 *   departemen, sales order, kuantitas selesai/scrap, biaya, jurnal WIP/penyelesaian, dan jejak submit/approve/release.
 * - `status` diperluas menjadi draft, released, in_progress, completed, cancelled.
 * - `production_order_items`: gudang, lot, stock movement, `waste_percentage` (snapshot BOM), dan `quantity_planned`
 *   dilebarkan ke 4 desimal agar hasil ledakan BOM (BCMath, 4 digit) tidak terpotong.
 *
 * down(): FK dilepas SEBELUM kolom/index (MariaDB error 1553), status `released` dikembalikan ke `draft` agar
 * ENUM sempit tidak gagal validasi.
 */
return new class extends Migration
{
    private const ORDERS = 'production_orders';

    private const ITEMS = 'production_order_items';

    private const ORDER_UNIQUE = 'production_orders_ulid_unique';

    private const STATUSES = ['draft', 'released', 'in_progress', 'completed', 'cancelled'];

    private const LEGACY_STATUSES = ['draft', 'in_progress', 'completed', 'cancelled'];

    /**
     * Kolom FK nullable pada production_orders => tabel referensi.
     *
     * @var array<string, string>
     */
    private const ORDER_FOREIGN_KEYS = [
        'company_id' => 'companies',
        'bom_version_id' => 'bom_versions',
        'source_warehouse_id' => 'warehouses',
        'target_warehouse_id' => 'warehouses',
        'department_id' => 'departments',
        'sales_order_id' => 'sales_orders',
        'wip_journal_entry_id' => 'journal_entries',
        'completion_journal_entry_id' => 'journal_entries',
        'submitted_by' => 'users',
        'approved_by' => 'users',
        'released_by' => 'users',
    ];

    /**
     * @var array<string, string>
     */
    private const ITEM_FOREIGN_KEYS = [
        'warehouse_id' => 'warehouses',
        'product_lot_id' => 'product_lots',
        'stock_movement_id' => 'stock_movements',
    ];

    /**
     * @var list<string>
     */
    private const ORDER_PLAIN_COLUMNS = [
        'quantity_completed',
        'quantity_scrapped',
        'material_cost',
        'overhead_cost',
        'variance_cost',
        'submitted_at',
        'approved_at',
        'released_at',
    ];

    public function up(): void
    {
        $this->extendOrders();
        $this->backfillOrders();
        $this->finalizeUlid();
        $this->setStatusEnum(self::STATUSES);
        $this->extendItems();
    }

    public function down(): void
    {
        $this->shrinkItems();
        $this->shrinkOrders();
    }

    private function extendOrders(): void
    {
        Schema::table(self::ORDERS, function (Blueprint $table): void {
            if (! Schema::hasColumn(self::ORDERS, 'ulid')) {
                $table->char('ulid', 26)->nullable()->after('id');
            }

            foreach (self::ORDER_FOREIGN_KEYS as $column => $referenced) {
                if (! Schema::hasColumn(self::ORDERS, $column)) {
                    $table->foreignId($column)->nullable()->constrained($referenced)->nullOnDelete();
                }
            }

            $this->addDecimal($table, 'quantity_completed', 15, 4);
            $this->addDecimal($table, 'quantity_scrapped', 15, 4);
            $this->addDecimal($table, 'material_cost', 15, 2);
            $this->addDecimal($table, 'overhead_cost', 15, 2);
            $this->addDecimal($table, 'variance_cost', 15, 2);

            foreach (['submitted_at', 'approved_at', 'released_at'] as $column) {
                if (! Schema::hasColumn(self::ORDERS, $column)) {
                    $table->dateTime($column)->nullable();
                }
            }
        });
    }

    private function addDecimal(Blueprint $table, string $column, int $total, int $places): void
    {
        if (! Schema::hasColumn(self::ORDERS, $column)) {
            $table->decimal($column, $total, $places)->default(0);
        }
    }

    private function backfillOrders(): void
    {
        foreach (DB::table(self::ORDERS)->whereNull('ulid')->orderBy('id')->pluck('id') as $id) {
            DB::table(self::ORDERS)->where('id', $id)->update(['ulid' => strtolower((string) Str::ulid())]);
        }

        // Perusahaan diturunkan dari cabang bila ada (bukan default buta).
        DB::table(self::ORDERS)
            ->whereNull('company_id')
            ->whereNotNull('branch_id')
            ->update(['company_id' => DB::raw('(SELECT branches.company_id FROM branches WHERE branches.id = production_orders.branch_id)')]);
    }

    private function finalizeUlid(): void
    {
        Schema::table(self::ORDERS, function (Blueprint $table): void {
            $table->char('ulid', 26)->nullable(false)->change();
        });

        if (! Schema::hasIndex(self::ORDERS, self::ORDER_UNIQUE)) {
            Schema::table(self::ORDERS, function (Blueprint $table): void {
                $table->unique('ulid', self::ORDER_UNIQUE);
            });
        }
    }

    private function extendItems(): void
    {
        Schema::table(self::ITEMS, function (Blueprint $table): void {
            foreach (self::ITEM_FOREIGN_KEYS as $column => $referenced) {
                if (! Schema::hasColumn(self::ITEMS, $column)) {
                    $table->foreignId($column)->nullable()->constrained($referenced)->nullOnDelete();
                }
            }

            if (! Schema::hasColumn(self::ITEMS, 'waste_percentage')) {
                $table->decimal('waste_percentage', 5, 2)->default(0);
            }
        });

        Schema::table(self::ITEMS, function (Blueprint $table): void {
            $table->decimal('quantity_planned', 15, 4)->default(0)->change();
        });
    }

    private function shrinkItems(): void
    {
        Schema::table(self::ITEMS, function (Blueprint $table): void {
            $table->decimal('quantity_planned', 15, 2)->default(0)->change();
        });

        foreach (array_keys(self::ITEM_FOREIGN_KEYS) as $column) {
            $this->dropForeignIfExists(self::ITEMS, $column);
        }

        $this->dropColumnsIfExist(self::ITEMS, [...array_keys(self::ITEM_FOREIGN_KEYS), 'waste_percentage']);
    }

    private function shrinkOrders(): void
    {
        DB::table(self::ORDERS)->where('status', 'released')->update(['status' => 'draft']);
        $this->setStatusEnum(self::LEGACY_STATUSES);

        foreach (array_keys(self::ORDER_FOREIGN_KEYS) as $column) {
            $this->dropForeignIfExists(self::ORDERS, $column);
        }

        if (Schema::hasIndex(self::ORDERS, self::ORDER_UNIQUE)) {
            Schema::table(self::ORDERS, function (Blueprint $table): void {
                $table->dropUnique(self::ORDER_UNIQUE);
            });
        }

        $this->dropColumnsIfExist(self::ORDERS, [
            'ulid',
            ...array_keys(self::ORDER_FOREIGN_KEYS),
            ...self::ORDER_PLAIN_COLUMNS,
        ]);
    }

    /**
     * @param  list<string>  $columns
     */
    private function dropColumnsIfExist(string $table, array $columns): void
    {
        $existing = array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn($table, $column)));

        if ($existing === []) {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($existing): void {
            $blueprint->dropColumn($existing);
        });
    }

    private function dropForeignIfExists(string $table, string $column): void
    {
        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            if (($foreignKey['columns'] ?? []) === [$column]) {
                Schema::table($table, function (Blueprint $blueprint) use ($column): void {
                    $blueprint->dropForeign([$column]);
                });

                return;
            }
        }
    }

    /**
     * @param  list<string>  $statuses
     */
    private function setStatusEnum(array $statuses): void
    {
        // SQLite tidak mengenal ENUM/MODIFY; kolom diperlakukan sebagai teks bebas di sana.
        if (DB::getDriverName() === 'sqlite') {
            return;
        }

        $list = implode(',', array_map(fn (string $status): string => "'{$status}'", $statuses));

        DB::statement("ALTER TABLE production_orders MODIFY COLUMN status ENUM({$list}) NOT NULL DEFAULT 'draft'");
    }
};
