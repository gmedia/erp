<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kolom additive untuk preset mapping & streaming staging cutover (T7A-PR2, #1588).
 *
 * - migration_batches: source_system, entity_type, column_mapping, detected_headers, promoted_disk.
 * - migration_staging_rows: normalized_payload, validation_errors.
 *
 * Idempoten: aman dipanggil ulang pada instalasi yang sudah memiliki kolom.
 */
return new class extends Migration
{
    /**
     * @var list<string>
     */
    private const BATCH_COLUMNS = [
        'source_system',
        'entity_type',
        'column_mapping',
        'detected_headers',
        'promoted_disk',
    ];

    /**
     * @var list<string>
     */
    private const STAGING_COLUMNS = [
        'normalized_payload',
        'validation_errors',
    ];

    public function up(): void
    {
        if (Schema::hasTable('migration_batches')) {
            $missing = array_values(array_filter(
                self::BATCH_COLUMNS,
                static fn (string $column): bool => ! Schema::hasColumn('migration_batches', $column),
            ));

            if ($missing !== []) {
                Schema::table('migration_batches', function (Blueprint $table) use ($missing): void {
                    if (in_array('source_system', $missing, true)) {
                        $table->string('source_system', 40)->nullable();
                    }

                    if (in_array('entity_type', $missing, true)) {
                        $table->string('entity_type', 60)->nullable();
                    }

                    if (in_array('column_mapping', $missing, true)) {
                        $table->json('column_mapping')->nullable();
                    }

                    if (in_array('detected_headers', $missing, true)) {
                        $table->json('detected_headers')->nullable();
                    }

                    if (in_array('promoted_disk', $missing, true)) {
                        $table->string('promoted_disk', 40)->nullable();
                    }
                });
            }
        }

        if (Schema::hasTable('migration_staging_rows')) {
            $missing = array_values(array_filter(
                self::STAGING_COLUMNS,
                static fn (string $column): bool => ! Schema::hasColumn('migration_staging_rows', $column),
            ));

            if ($missing !== []) {
                Schema::table('migration_staging_rows', function (Blueprint $table) use ($missing): void {
                    if (in_array('normalized_payload', $missing, true)) {
                        $table->json('normalized_payload')->nullable();
                    }

                    if (in_array('validation_errors', $missing, true)) {
                        $table->json('validation_errors')->nullable();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('migration_staging_rows')) {
            $existing = array_values(array_filter(
                self::STAGING_COLUMNS,
                static fn (string $column): bool => Schema::hasColumn('migration_staging_rows', $column),
            ));

            if ($existing !== []) {
                Schema::table('migration_staging_rows', function (Blueprint $table) use ($existing): void {
                    $table->dropColumn($existing);
                });
            }
        }

        if (Schema::hasTable('migration_batches')) {
            $existing = array_values(array_filter(
                self::BATCH_COLUMNS,
                static fn (string $column): bool => Schema::hasColumn('migration_batches', $column),
            ));

            if ($existing !== []) {
                Schema::table('migration_batches', function (Blueprint $table) use ($existing): void {
                    $table->dropColumn($existing);
                });
            }
        }
    }
};
