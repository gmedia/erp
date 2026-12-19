<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scope unique lot IC inventory per perusahaan induk (#1749, SEC-05).
 *
 * Unique lama `(buyer_company_id, product_id, lot_code)` memungkinkan tabrakan lintas tenant;
 * unique baru menyertakan `parent_company_id`. Idempoten dan aman untuk MariaDB/SQLite: indeks
 * penopang FK `buyer_company_id` dibuat lebih dulu sebelum unique lama dilepas.
 */
return new class extends Migration
{
    private const TABLE = 'intercompany_inventory_lot_ledgers';

    private const OLD_UNIQUE = 'ic_inv_lot_buyer_product_lot_unique';

    private const NEW_UNIQUE = 'ic_inv_lot_parent_buyer_product_lot_unique';

    private const BUYER_INDEX = 'ic_inv_lot_buyer_company_idx';

    public function up(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasIndex(self::TABLE, ['buyer_company_id']) && ! Schema::hasIndex(self::TABLE, self::BUYER_INDEX)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->index('buyer_company_id', self::BUYER_INDEX);
            });
        }

        if (! Schema::hasIndex(self::TABLE, self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(
                    ['parent_company_id', 'buyer_company_id', 'product_id', 'lot_code'],
                    self::NEW_UNIQUE,
                );
            });
        }

        if (Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropUnique(self::OLD_UNIQUE);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable(self::TABLE)) {
            return;
        }

        if (! Schema::hasIndex(self::TABLE, self::OLD_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->unique(['buyer_company_id', 'product_id', 'lot_code'], self::OLD_UNIQUE);
            });
        }

        if (Schema::hasIndex(self::TABLE, self::NEW_UNIQUE)) {
            Schema::table(self::TABLE, function (Blueprint $table): void {
                $table->dropUnique(self::NEW_UNIQUE);
            });
        }
    }
};
