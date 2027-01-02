<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('migrations');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

test('wave 5 composite indexes migration is idempotent and rollback-safe', function () {
    $migration = require database_path('migrations/2027_06_30_000100_add_wave5_composite_indexes.php');

    $indexes = [
        ['intercompany_auto_doc_links', 'ic_adl_source_company_generated_idx'],
        ['intercompany_auto_doc_links', 'ic_adl_target_company_generated_idx'],
        ['support_tickets', 'st_company_branch_status_idx'],
        ['personal_data_requests', 'pdr_company_branch_status_due_idx'],
        ['personal_data_incidents', 'pdi_company_branch_status_deadline_idx'],
        ['purchase_rfqs', 'purchase_rfqs_company_branch_status_idx'],
        ['supplier_bills', 'supplier_bills_company_status_bill_date_idx'],
    ];

    foreach ($indexes as [$table, $index]) {
        expect(Schema::hasIndex($table, $index))->toBeTrue("missing {$table}.{$index}");
    }

    $migration->up();
    $migration->down();

    foreach ($indexes as [$table, $index]) {
        expect(Schema::hasIndex($table, $index))->toBeFalse("still present {$table}.{$index}");
    }

    expect(Schema::hasIndex('intercompany_auto_doc_links', ['source_company_id']))->toBeTrue()
        ->and(Schema::hasIndex('intercompany_auto_doc_links', ['target_company_id']))->toBeTrue();

    $migration->down();
    $migration->up();
    $migration->up();

    foreach ($indexes as [$table, $index]) {
        expect(Schema::hasIndex($table, $index))->toBeTrue("not restored {$table}.{$index}");
    }
});
