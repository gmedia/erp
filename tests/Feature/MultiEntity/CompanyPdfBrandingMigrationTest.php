<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('multi-entity');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

it('kolom kontak dan penanda tangan PDF aman di-rollback dan dilanjutkan dari keadaan setengah jadi', function () {
    $migration = require database_path('migrations/2027_05_30_000100_add_pdf_branding_fields_to_companies_table.php');
    $columns = ['address', 'phone', 'email', 'website', 'pdf_signer_name', 'pdf_signer_title', 'pdf_signature_path'];
    $present = fn (): array => array_values(array_filter($columns, fn (string $column): bool => Schema::hasColumn('companies', $column)));

    $migration->up();
    expect($present())->toBe($columns);

    $migration->down();
    $migration->down();
    expect($present())->toBe([])
        ->and(Schema::hasColumns('companies', ['logo_path', 'legal_name', 'tax_id']))->toBeTrue();

    $migration->up();
    Schema::dropColumns('companies', ['phone', 'pdf_signature_path']);
    $migration->up();
    expect($present())->toBe($columns);

    foreach (Schema::getColumns('companies') as $column) {
        if (in_array($column['name'], $columns, true)) {
            expect($column['nullable'])->toBeTrue($column['name']);
        }
    }
});
