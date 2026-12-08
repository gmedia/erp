<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('multi-entity');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

it('migrasi 000006 membuat tabel intercompany, rollback menghapusnya, dan up() idempoten', function () {
    $migration = require database_path('migrations/2026_12_30_000006_create_intercompany_tables.php');

    expect(Schema::hasTable('intercompany_transactions'))->toBeTrue()
        ->and(Schema::hasTable('intercompany_elimination_rules'))->toBeTrue()
        ->and(Schema::hasColumns('intercompany_transactions', [
            'ulid', 'transaction_number', 'source_company_id', 'target_company_id', 'source_branch_id', 'target_branch_id',
            'transaction_type', 'transaction_date', 'currency_id', 'exchange_rate', 'amount',
            'source_counterpart_account_id', 'target_counterpart_account_id', 'status',
            'source_journal_entry_id', 'target_journal_entry_id', 'source_reversal_journal_entry_id', 'target_reversal_journal_entry_id',
            'submitted_at', 'approved_at', 'posted_at', 'reversed_at', 'reversal_reason', 'created_by',
        ]))->toBeTrue();

    $migration->up(); // idempoten: tabel sudah ada, tidak error.

    $migration->down();
    expect(Schema::hasTable('intercompany_transactions'))->toBeFalse()
        ->and(Schema::hasTable('intercompany_elimination_rules'))->toBeFalse();

    $migration->up();
    expect(Schema::hasTable('intercompany_transactions'))->toBeTrue()
        ->and(Schema::hasTable('intercompany_elimination_rules'))->toBeTrue();
});
