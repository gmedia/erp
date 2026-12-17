<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use App\Models\MigrationStagingRow;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\User;
use App\Support\Uploads\UploadPurposePolicy;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('data-migration');

const DATA_MIGRATION_PERMISSION_NAMES = [
    'data_migration',
    'data_migration.create',
    'data_migration.commit',
    'data_migration.rollback',
];

const DATA_MIGRATION_SETTING_KEY = 'migration_opening_clearing_account_id';

const DATA_MIGRATION_UPGRADE_MIGRATION = '2027_03_06_000002_add_data_migration_permissions_and_opening_clearing';

/**
 * Memuat instance migrasi anonim agar up()/down() dapat diuji langsung.
 */
function dataMigrationLoadMigration(string $name): object
{
    return require database_path('migrations/' . $name . '.php');
}

/**
 * @return array{version: CoaVersion, equity: Account}
 */
function dataMigrationExistingCoa(string $name = 'COA 2026 Enhanced', string $status = 'active'): array
{
    $version = CoaVersion::query()->create([
        'name' => $name,
        'status' => $status,
    ]);

    $equity = Account::query()->create([
        'coa_version_id' => $version->id,
        'code' => '30000',
        'name' => 'Equity',
        'type' => 'equity',
        'normal_balance' => 'credit',
        'level' => 1,
        'is_active' => true,
        'is_cash_flow' => false,
    ]);

    return ['version' => $version, 'equity' => $equity];
}

function dataMigrationAccountFor(CoaVersion $version, string $code): ?Account
{
    return Account::query()
        ->where('coa_version_id', $version->id)
        ->where('code', $code)
        ->first();
}

describe('COA 39900 pada CoaSeeder', function () {
    test('membuat akun equity leaf 39900 di bawah grup 30000 dan mengisi setting bila kosong', function () {
        seed(CoaSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $account = dataMigrationAccountFor($version, '39900');

        expect($account)->not->toBeNull()
            ->and($account->parent_id)->toBe(dataMigrationAccountFor($version, '30000')?->id)
            ->and($account->type)->toBe('equity')
            ->and($account->sub_type)->toBeNull()
            ->and($account->normal_balance)->toBe('credit')
            ->and($account->level)->toBe(2)
            ->and($account->is_active)->toBeTrue()
            ->and($account->is_cash_flow)->toBeFalse()
            ->and($account->name)->toBe('Opening Balance Clearing')
            ->and(Str::isUlid($account->ulid))->toBeTrue();

        $setting = Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->first();

        expect($setting)->not->toBeNull()
            ->and((string) $setting->value)->toBe((string) $account->id)
            ->and($setting->group)->toBe('accounting')
            ->and($setting->type)->toBe('string');
    });

    test('idempoten saat seeder dijalankan ulang dan tidak menimpa setting admin', function () {
        seed(CoaSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $account = dataMigrationAccountFor($version, '39900');
        $otherAccount = dataMigrationAccountFor($version, '31000');

        Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->update([
            'value' => (string) $otherAccount?->id,
        ]);

        seed(CoaSeeder::class);

        expect(Account::query()->where('coa_version_id', $version->id)->where('code', '39900')->count())->toBe(1)
            ->and(Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->count())->toBe(1)
            ->and((string) Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->value('value'))
            ->toBe((string) $otherAccount?->id)
            ->and($account)->not->toBeNull();
    });
});

describe('Migrasi additive data migration pada instalasi existing', function () {
    test('membuat izin, akun 39900 di semua COA ber-parent 30000, dan menautkan setting secara idempoten', function () {
        Permission::query()->whereIn('name', DATA_MIGRATION_PERMISSION_NAMES)->delete();
        Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->delete();

        $current = dataMigrationExistingCoa('COA 2026 Enhanced', 'active');
        $legacy = dataMigrationExistingCoa('COA 2025 Standard', 'archived');

        $migration = dataMigrationLoadMigration(DATA_MIGRATION_UPGRADE_MIGRATION);
        $migration->up();
        $migration->up();

        foreach ([$current['version'], $legacy['version']] as $version) {
            $account = dataMigrationAccountFor($version, '39900');

            expect($account)->not->toBeNull()
                ->and($account->parent_id)->toBe(dataMigrationAccountFor($version, '30000')?->id)
                ->and($account->type)->toBe('equity')
                ->and($account->normal_balance)->toBe('credit')
                ->and($account->level)->toBe(2)
                ->and($account->is_active)->toBeTrue()
                ->and($account->is_cash_flow)->toBeFalse()
                ->and(Str::isUlid($account->ulid))->toBeTrue();
        }

        $currentAccount = dataMigrationAccountFor($current['version'], '39900');

        expect((string) Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->value('value'))
            ->toBe((string) $currentAccount?->id);

        $parent = Permission::query()->where('name', 'data_migration')->firstOrFail();

        expect($parent->parent_id)->toBeNull()
            ->and($parent->display_name)->not->toBeEmpty();

        foreach (array_slice(DATA_MIGRATION_PERMISSION_NAMES, 1) as $childName) {
            $child = Permission::query()->where('name', $childName)->firstOrFail();

            expect($child->parent_id)->toBe($parent->id)
                ->and($child->display_name)->not->toBeEmpty();
        }

        expect(Permission::query()->whereIn('name', DATA_MIGRATION_PERMISSION_NAMES)->count())->toBe(4);
    });

    test('tidak menimpa setting yang sudah diatur admin dan melewati COA tanpa parent 30000', function () {
        $current = dataMigrationExistingCoa('COA 2026 Enhanced', 'active');
        $custom = dataMigrationExistingCoa('COA Custom Tanpa Equity', 'active');

        Account::query()
            ->where('coa_version_id', $custom['version']->id)
            ->where('code', '30000')
            ->delete();

        Setting::query()->updateOrCreate(
            ['key' => DATA_MIGRATION_SETTING_KEY],
            ['group' => 'accounting', 'value' => '999999', 'type' => 'string'],
        );

        $migration = dataMigrationLoadMigration(DATA_MIGRATION_UPGRADE_MIGRATION);
        $migration->up();

        expect(dataMigrationAccountFor($current['version'], '39900'))->not->toBeNull()
            ->and(dataMigrationAccountFor($custom['version'], '39900'))->toBeNull()
            ->and((string) Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->value('value'))->toBe('999999');
    });

    test('down() menghapus izin, setting, dan akun 39900 yang belum dipakai jurnal', function () {
        $current = dataMigrationExistingCoa();
        Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->delete();

        $migration = dataMigrationLoadMigration(DATA_MIGRATION_UPGRADE_MIGRATION);
        $migration->up();
        $migration->down();

        expect(Permission::query()->whereIn('name', DATA_MIGRATION_PERMISSION_NAMES)->count())->toBe(0)
            ->and(Setting::query()->where('key', DATA_MIGRATION_SETTING_KEY)->exists())->toBeFalse()
            ->and(dataMigrationAccountFor($current['version'], '39900'))->toBeNull();
    });
});

describe('Izin modular data_migration pada PermissionSeeder', function () {
    test('PermissionSeeder memuat induk dan seluruh anak data_migration secara idempoten', function () {
        seed(PermissionSeeder::class);
        seed(PermissionSeeder::class);

        $parent = Permission::query()->where('name', 'data_migration')->firstOrFail();

        expect($parent->parent_id)->toBeNull()
            ->and($parent->display_name)->not->toBeEmpty();

        foreach (array_slice(DATA_MIGRATION_PERMISSION_NAMES, 1) as $childName) {
            $child = Permission::query()->where('name', $childName)->firstOrFail();

            expect($child->parent_id)->toBe($parent->id)
                ->and($child->display_name)->not->toBeEmpty();
        }

        expect(Permission::query()->whereIn('name', DATA_MIGRATION_PERMISSION_NAMES)->count())->toBe(4);
    });
});

describe('Skema dan model cutover', function () {
    test('tabel cutover memiliki kolom inti, ulid, morph record, book_code default, dan tanpa journal_entry_id', function () {
        foreach (['migration_batches', 'migration_staging_rows', 'migration_batch_records'] as $table) {
            expect(Schema::hasTable($table))->toBeTrue()
                ->and(Schema::hasColumn($table, 'ulid'))->toBeTrue()
                ->and(Schema::hasColumn($table, 'company_id'))->toBeTrue();
        }

        $expectedColumns = [
            'migration_batches' => [
                'created_by', 'name', 'status', 'source_filename', 'source_path', 'source_hash',
                'total_rows', 'valid_rows', 'invalid_rows', 'committed_at', 'rolled_back_at', 'metadata',
            ],
            'migration_staging_rows' => [
                'migration_batch_id', 'row_number', 'entity_type', 'status', 'payload', 'errors',
                'validated_at', 'committed_at',
            ],
            'migration_batch_records' => [
                'migration_batch_id', 'record_type', 'record_id', 'book_code', 'action', 'metadata', 'created_by',
            ],
        ];

        foreach ($expectedColumns as $table => $columns) {
            foreach ($columns as $column) {
                expect(Schema::hasColumn($table, $column))->toBeTrue("{$table}.{$column} harus ada");
            }
        }

        expect(Schema::hasColumn('migration_batch_records', 'journal_entry_id'))->toBeFalse();
    });

    test('model memakai ULID, relasi, morph record, dan book_code default STATUTORY', function () {
        $company = Company::factory()->create();
        $creator = User::factory()->create();

        $batch = MigrationBatch::query()->create([
            'company_id' => $company->id,
            'created_by' => $creator->id,
            'name' => 'Cutover Saldo Awal 2027',
            'source_filename' => 'saldo-awal-2027.xlsx',
        ]);

        $row = MigrationStagingRow::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $company->id,
            'row_number' => 1,
            'entity_type' => 'accounts',
            'payload' => ['code' => '11110', 'debit' => '12500.50'],
        ]);

        $record = MigrationBatchRecord::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $company->id,
            'record_type' => Company::class,
            'record_id' => $company->id,
            'created_by' => $creator->id,
        ]);

        expect($batch->status)->toBe('draft')
            ->and($batch->total_rows)->toBe(0)
            ->and(Str::isUlid($batch->ulid))->toBeTrue()
            ->and($batch->getRouteKeyName())->toBe('ulid')
            ->and((new MigrationBatch)->resolveRouteBinding($batch->ulid)?->is($batch))->toBeTrue()
            ->and($row->status)->toBe('pending')
            ->and(Str::isUlid($row->ulid))->toBeTrue()
            ->and($row->getRouteKeyName())->toBe('ulid')
            ->and($record->book_code)->toBe('STATUTORY')
            ->and($record->action)->toBe('created')
            ->and(Str::isUlid($record->ulid))->toBeTrue()
            ->and($record->getRouteKeyName())->toBe('ulid');

        expect($batch->company->is($company))->toBeTrue()
            ->and($batch->creator?->is($creator))->toBeTrue()
            ->and($batch->createdBy?->is($creator))->toBeTrue()
            ->and($batch->stagingRows->first()?->is($row))->toBeTrue()
            ->and($batch->records->first()?->is($record))->toBeTrue()
            ->and($row->batch->is($batch))->toBeTrue()
            ->and($row->migrationBatch->is($batch))->toBeTrue()
            ->and($row->company->is($company))->toBeTrue()
            ->and($record->batch->is($batch))->toBeTrue()
            ->and($record->migrationBatch->is($batch))->toBeTrue()
            ->and($record->company->is($company))->toBeTrue()
            ->and($record->creator?->is($creator))->toBeTrue()
            ->and($record->record->is($company))->toBeTrue();

        expect((string) DB::table('migration_batch_records')->where('id', $record->id)->value('book_code'))
            ->toBe('STATUTORY');
    });

    test('FK tenant dan induk memakai restrictOnDelete, sedangkan created_by user audit nullOnDelete', function () {
        $company = Company::factory()->create();
        $creator = User::factory()->create();

        $batch = MigrationBatch::query()->create([
            'company_id' => $company->id,
            'created_by' => $creator->id,
        ]);

        $row = MigrationStagingRow::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $company->id,
            'row_number' => 1,
        ]);

        $record = MigrationBatchRecord::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $company->id,
            'record_type' => Company::class,
            'record_id' => $company->id,
            'created_by' => $creator->id,
        ]);

        expect(fn () => DB::table('companies')->where('id', $company->id)->delete())
            ->toThrow(QueryException::class)
            ->and(fn () => DB::table('migration_batches')->where('id', $batch->id)->delete())
            ->toThrow(QueryException::class);

        $creator->delete();

        expect($batch->fresh()->created_by)->toBeNull()
            ->and($row->fresh())->not->toBeNull()
            ->and($record->fresh()->created_by)->toBeNull();
    });

    test('migrasi tabel cutover idempoten saat up() dipanggil ulang', function () {
        $migration = dataMigrationLoadMigration('2027_03_06_000001_create_migration_cutover_tables');
        $migration->up();

        expect(Schema::hasTable('migration_batches'))->toBeTrue()
            ->and(Schema::hasTable('migration_staging_rows'))->toBeTrue()
            ->and(Schema::hasTable('migration_batch_records'))->toBeTrue();
    });
});

describe('Purpose upload migration_cutover_spreadsheet', function () {
    test('terdaftar privat di export_private dengan xlsx/csv/txt saja dan batas 50 MB', function () {
        $config = config('uploads.purposes.migration_cutover_spreadsheet');

        expect($config)->toBeArray()
            ->and($config['disk'])->toBe('export_private')
            ->and($config['folder'])->toBe('migration-cutover')
            ->and($config['extensions'])->toBe(['xlsx', 'csv', 'txt'])
            ->and((int) $config['max_kb'])->toBe(51200);

        foreach (['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2', 'application/octet-stream'] as $mime) {
            expect($config['mimes'])->not->toContain($mime);
        }

        expect($config['mimes'])->toContain(
            'application/zip',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/csv',
            'text/plain',
        );

        expect(UploadPurposePolicy::availablePurposes())->toContain('migration_cutover_spreadsheet');

        foreach (['xlsx', 'csv', 'txt'] as $extension) {
            expect(UploadPurposePolicy::isExtensionAllowed('migration_cutover_spreadsheet', "cutover.{$extension}"))->toBeTrue();
        }

        foreach (['xls', 'xlsm', 'exe', 'php'] as $extension) {
            expect(UploadPurposePolicy::isExtensionAllowed('migration_cutover_spreadsheet', "cutover.{$extension}"))->toBeFalse();
        }
    });
});
