<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'vehicle_units',
        'vehicle_drivers',
        'vehicle_loans',
        'vehicle_loan_pickups',
        'vehicle_loan_returns',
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
        foreach (array_reverse(self::TABLES) as $table) {
            PublicUlidColumn::drop($table);
        }
    }
};
