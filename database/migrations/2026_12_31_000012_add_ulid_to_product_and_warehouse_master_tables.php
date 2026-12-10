<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'products',
        'product_categories',
        'product_prices',
        'units',
        'warehouses',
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
