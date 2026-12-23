<?php

use App\Models\Company;
use App\Models\JournalEntry;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class)->group('audit-logs');

// DDL pada MariaDB commit implisit dan keluar dari transaksi test: paksa migrasi ulang untuk berkas berikutnya.
afterAll(fn () => RefreshDatabaseState::$migrated = false);

test('menghapus perusahaan mempertahankan log auditnya tanpa pemilik', function () {
    $company = Company::factory()->create();
    $id = DB::table('activity_log')->insertGetId(['description' => 'Catatan', 'company_id' => $company->id]);

    DB::table('companies')->where('id', $company->id)->delete();

    expect(DB::table('activity_log')->where('id', $id)->value('company_id'))->toBeNull()
        ->and(DB::table('activity_log')->where('id', $id)->exists())->toBeTrue();
});

test('kolom perusahaan log audit bisa dibatalkan, dijalankan ulang, dan tidak menghalangi pencatatan saat belum ada', function () {
    $migration = require database_path('migrations/2027_05_28_000100_add_company_id_to_activity_log_table.php');
    $schema = fn (): array => [
        Schema::hasColumn('activity_log', 'company_id'),
        Schema::hasIndex('activity_log', ['company_id', 'created_at']),
        collect(Schema::getForeignKeys('activity_log'))->contains(
            fn (array $key): bool => $key['columns'] === ['company_id'] && $key['foreign_table'] === 'companies' && $key['on_delete'] === 'set null',
        ),
    ];
    $companyIds = fn (JournalEntry $journal): array => DB::table('activity_log')
        ->where('subject_type', JournalEntry::class)->where('subject_id', $journal->id)->pluck('company_id')->all();

    $company = Company::factory()->create();
    $before = JournalEntry::factory()->create(['company_id' => $company->id]);
    expect($schema())->toBe([true, true, true])
        ->and($companyIds($before))->toBe([$company->id]);

    // Migrator mengirim event ini sebelum setiap migrasi.
    event(new MigrationStarted($migration, 'down'));
    $migration->down();
    $migration->down();
    expect($schema())->toBe([false, false, false]);

    // Seperti migrasi lama yang membuat data ber-audit sebelum kolomnya ada.
    $during = JournalEntry::factory()->create(['company_id' => $company->id]);
    $logs = DB::table('activity_log')->orderBy('id')->get()->all();

    event(new MigrationStarted($migration, 'up'));
    $migration->up();
    $migration->up();
    expect($schema())->toBe([true, true, true])
        ->and($companyIds($before))->toBe([$company->id])
        ->and($companyIds($during))->toBe([$company->id])
        ->and(DB::table('activity_log')->orderBy('id')->get()
            ->map(function (stdClass $row): stdClass {
                unset($row->company_id);

                return $row;
            })->all())->toEqual($logs);

    $after = JournalEntry::factory()->create(['company_id' => $company->id]);
    expect($companyIds($after))->toBe([$company->id]);
});
