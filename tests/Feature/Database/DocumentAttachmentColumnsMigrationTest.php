<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('migrations');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

test('kolom lampiran jurnal dan faktur dapat di-rollback dan dijalankan ulang (#2075)', function () {
    $migration = require database_path('migrations/2027_05_31_000100_add_attachment_columns_to_journal_entries_and_customer_invoices.php');
    $present = fn (): array => array_map(
        fn (string $table): int => count(array_intersect(['attachment_path', 'attachment_original_name'], Schema::getColumnListing($table))),
        ['journal_entries', 'customer_invoices'],
    );

    $migration->up();
    expect($present())->toBe([2, 2]);

    $migration->down();
    $migration->down();
    expect($present())->toBe([0, 0]);

    $migration->up();
    expect($present())->toBe([2, 2]);
});
