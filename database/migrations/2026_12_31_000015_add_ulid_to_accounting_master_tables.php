<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'accounts',
        'account_mappings',
        'coa_versions',
        'fiscal_years',
        'report_configurations',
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
