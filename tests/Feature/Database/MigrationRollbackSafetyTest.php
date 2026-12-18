<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('migrations');

test('semua migrasi memiliki up() dan down() yang dapat dipanggil', function () {
    $files = glob(database_path('migrations/*.php')) ?: [];
    $legacyWithoutDown = ['0001_01_01_000002_create_activity_log_table.php'];

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $migration = require $file;

        expect($migration)->toBeObject();
        expect(method_exists($migration, 'up'))->toBeTrue();
        expect(is_callable([$migration, 'up']))->toBeTrue();
        if (in_array(basename($file), $legacyWithoutDown, true)) {
            expect(method_exists($migration, 'down'))->toBeFalse();
        } else {
            expect(method_exists($migration, 'down'))->toBeTrue();
            expect(is_callable([$migration, 'down']))->toBeTrue();
        }
    }
});

test('migrasi aditif terbaru dapat di-rollback lalu dijalankan ulang secara idempoten', function () {
    $files = glob(database_path('migrations/*.php')) ?: [];
    sort($files, SORT_STRING);

    $candidate = null;
    $tables = [];

    for ($i = count($files) - 1; $i >= 0; $i--) {
        $content = (string) file_get_contents($files[$i]);
        if (! str_contains($content, 'Schema::create') || ! str_contains($content, 'Schema::dropIfExists')) {
            continue;
        }
        if (preg_match_all("/Schema::create\\(\\s*['\"]([A-Za-z0-9_]+)['\"]/", $content, $matches)) {
            $candidate = $files[$i];
            $tables = $matches[1];

            break;
        }
    }

    expect($candidate)->not->toBeNull();
    expect($tables)->not->toBeEmpty();

    $migration = require $candidate;

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }

    $migration->down();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    $migration->down();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeFalse();
    }

    $migration->up();

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue();
    }
});
