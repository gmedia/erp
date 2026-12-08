<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('multi-entity');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

it('migrasi 000007 membuat tabel konsolidasi, rollback menghapusnya, dan up() idempoten', function () {
    $migration = require database_path('migrations/2026_12_30_000007_create_consolidation_tables.php');

    expect(Schema::hasTable('consolidation_runs'))->toBeTrue()
        ->and(Schema::hasTable('consolidation_eliminations'))->toBeTrue()
        ->and(Schema::hasColumns('consolidation_runs', [
            'ulid', 'run_number', 'parent_company_id', 'fiscal_year_id', 'as_of_date', 'reporting_currency_id', 'status',
            'rate_snapshots', 'summary_json', 'report_snapshot_json', 'notes', 'created_by', 'locked_by', 'locked_at',
        ]))->toBeTrue()
        ->and(Schema::hasColumns('consolidation_eliminations', [
            'ulid', 'consolidation_run_id', 'elimination_type', 'source_company_id', 'target_company_id',
            'debit_account_code', 'credit_account_code', 'amount', 'description', 'is_automatic', 'created_by',
        ]))->toBeTrue();

    $migration->up(); // idempoten: tabel sudah ada, tidak error.

    $migration->down();
    expect(Schema::hasTable('consolidation_runs'))->toBeFalse()
        ->and(Schema::hasTable('consolidation_eliminations'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('consolidation_runs'))->toBeTrue()
        ->and(Schema::hasTable('consolidation_eliminations'))->toBeTrue();
});
