<?php

use App\Support\Database\NotificationTargetUrlUlidMigrator;
use App\Support\Database\PublicUlidColumn;
use Illuminate\Database\Migrations\Migration;

/**
 * Kunci URL publik ULID untuk sub-domain Aset Tetap Gelombang 4 (#1276, Refs #817).
 *
 * Keenam tabel legacy ini belum memiliki halaman detail SPA (modal di halaman daftar),
 * sehingga tidak ada entri baru di `NotificationTargetUrlUlidMigrator::PATH_TABLES`;
 * pemanggilan `migrate()` tetap dilakukan agar idempoten dengan gelombang lain.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const TABLES = [
        'asset_categories',
        'asset_locations',
        'asset_models',
        'asset_movements',
        'asset_maintenances',
        'asset_depreciation_runs',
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
