<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Snapshot dry-run reconciliation cutover (T7A-PR3, #1589).
 *
 * - migration_batches.dry_run_report: JSON hasil simulasi & gerbang rekonsiliasi 39900.
 * - migration_batches.dry_run_at: waktu terakhir dry-run dijalankan.
 *
 * Idempoten: aman dipanggil ulang pada instalasi yang sudah memiliki kolom.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const COLUMNS = [
        'dry_run_report',
        'dry_run_at',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('migration_batches')) {
            return;
        }

        $missing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => ! Schema::hasColumn('migration_batches', $column),
        ));

        if ($missing === []) {
            return;
        }

        Schema::table('migration_batches', function (Blueprint $table) use ($missing): void {
            if (in_array('dry_run_report', $missing, true)) {
                $table->json('dry_run_report')->nullable();
            }

            if (in_array('dry_run_at', $missing, true)) {
                $table->timestamp('dry_run_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('migration_batches')) {
            return;
        }

        $existing = array_values(array_filter(
            self::COLUMNS,
            static fn (string $column): bool => Schema::hasColumn('migration_batches', $column),
        ));

        if ($existing === []) {
            return;
        }

        Schema::table('migration_batches', function (Blueprint $table) use ($existing): void {
            $table->dropColumn($existing);
        });
    }
};
