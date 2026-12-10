<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'purchase_requests',
        'purchase_orders',
        'goods_receipts',
        'supplier_bills',
        'supplier_returns',
        'ap_payments',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            PublicUlidColumn::add($table);
        }

        NotificationTargetUrlUlidMigrator::migrate();
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            PublicUlidColumn::drop($table);
        }
    }
};
