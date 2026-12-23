<?php

use App\Models\Asset;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\TaxGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('company-scope');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

const MUM_COLUMNS = [
    ['products', Product::class, 'code'],
    ['assets', Asset::class, 'asset_code'],
    ['assets', Asset::class, 'barcode'],
    ['customers', Customer::class, 'email'],
    ['suppliers', Supplier::class, 'email'],
    ['tax_groups', TaxGroup::class, 'code'],
];

/**
 * @return array{bool, bool, bool} kunci unik lama, kunci unik per perusahaan, kolom pembantu
 */
function mumSchema(string $table, string $column): array
{
    return [
        Schema::hasIndex($table, "{$table}_{$column}_unique", 'unique'),
        Schema::hasIndex($table, "{$table}_company_{$column}_unique", 'unique'),
        Schema::hasColumn($table, 'company_scope_key'),
    ];
}

/**
 * @param  class-string<Model>  $model
 */
function mumCreate(string $model, string $column, ?Company $company): Model
{
    $record = $model::factory()->create([$column => 'temp-' . fake()->unique()->uuid(), 'company_id' => $company?->id ?? test()->companyA->id]);
    DB::table($record->getTable())->where('id', $record->getKey())->update(['company_id' => $company?->id, $column => 'nilai-sama']);

    return $record;
}

test('kunci unik data master pindah ke per perusahaan tanpa mengubah data dan bisa dibatalkan', function () {
    $migration = require database_path('migrations/2027_05_21_000100_scope_master_uniques_per_company.php');
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $companyB = Company::factory()->create();
    $snapshot = fn (): array => array_map(
        fn (string $table): array => DB::table($table)->orderBy('id')->get()
            ->map(fn (object $row): array => array_diff_key((array) $row, ['company_scope_key' => true]))->all(),
        ['products', 'assets', 'customers', 'suppliers', 'tax_groups'],
    );

    // Keadaan sebelum migrasi: satu baris milik perusahaan, satu baris tanpa perusahaan, dan nilai kosong berulang.
    $migration->down();
    $migration->down();
    foreach (MUM_COLUMNS as [$table, $model, $column]) {
        expect(mumSchema($table, $column))->toBe([true, false, false]);
        $legacy = $model::factory()->create();
        DB::table($table)->where('id', $legacy->id)->update(['company_id' => null]);
        mumCreate($model, $column, $this->companyA);
        expect(fn () => mumCreate($model, $column, $companyB))->toThrow(UniqueConstraintViolationException::class);
    }
    Asset::factory()->count(2)->create(['barcode' => null]);
    Supplier::factory()->count(2)->create(['email' => null]);
    $before = $snapshot();

    $migration->up();
    $migration->up();
    expect($snapshot())->toEqual($before);

    foreach (MUM_COLUMNS as [$table, $model, $column]) {
        expect(mumSchema($table, $column))->toBe([false, true, true]);
        mumCreate($model, $column, $companyB);
        mumCreate($model, $column, null);

        foreach ([$this->companyA, $companyB, null] as $owner) {
            expect(fn () => mumCreate($model, $column, $owner))->toThrow(UniqueConstraintViolationException::class);
        }
    }

    // Kunci lama tidak muat untuk nilai yang sudah dipakai beberapa perusahaan: rollback ditolak sebelum mengubah apa pun.
    expect(fn () => $migration->down())->toThrow(RuntimeException::class, 'products.code');
    foreach (MUM_COLUMNS as [$table, , $column]) {
        expect(mumSchema($table, $column))->toBe([false, true, true]);
    }

    foreach (MUM_COLUMNS as [$table, , $column]) {
        DB::table($table)->where($column, 'nilai-sama')
            ->where(fn ($query) => $query->whereNull('company_id')->orWhere('company_id', $companyB->id))
            ->update([$column => DB::raw("CONCAT('nilai-', id)")]);
    }
    $beforeRollback = $snapshot();
    $migration->down();
    foreach (MUM_COLUMNS as [$table, , $column]) {
        expect(mumSchema($table, $column))->toBe([true, false, false]);
    }
    expect($snapshot())->toEqual($beforeRollback);

    $migration->up();
});
