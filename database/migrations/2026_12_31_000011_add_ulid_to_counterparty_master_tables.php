<?php

use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'customer_categories',
        'customers',
        'supplier_categories',
        'suppliers',
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            PublicUlidColumn::add($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'ulid')) {
                Schema::table($table, function ($blueprint): void {
                    $blueprint->dropUnique(['ulid']);
                    $blueprint->dropColumn('ulid');
                });
            }
        }
    }
};
