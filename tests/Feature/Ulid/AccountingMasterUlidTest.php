<?php

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\ReportConfiguration;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ulid');

function accountingUlidMasterRecord(string $model): Model
{
    if ($model === AccountMapping::class) {
        $source = Account::factory()->create();
        $target = Account::factory()->create();

        return AccountMapping::query()->create([
            'source_account_id' => $source->id,
            'target_account_id' => $target->id,
            'type' => 'rename',
            'notes' => 'Pemetaan akun COA lama ke COA baru',
        ]);
    }

    if ($model === Account::class) {
        // Index akun hanya menawarkan akun dari COA aktif.
        $active = CoaVersion::query()->where('status', 'active')->first()
            ?? CoaVersion::factory()->create(['status' => 'active']);

        return Account::factory()->create(['coa_version_id' => $active->id]);
    }

    return $model::factory()->create();
}

/**
 * @return array<string, mixed>
 */
function accountingUlidUpdatePayload(string $model, Model $record): array
{
    return match ($model) {
        Account::class => [
            'coa_version_id' => $record->coa_version_id,
            'code' => $record->code,
            'name' => 'Kas Besar Diperbarui',
            'type' => $record->type,
            'normal_balance' => $record->normal_balance,
            'level' => 1,
        ],
        AccountMapping::class => [
            'source_account_id' => $record->source_account_id,
            'target_account_id' => $record->target_account_id,
            'type' => 'rename',
            'notes' => 'Catatan Diperbarui',
        ],
        CoaVersion::class => ['name' => 'COA Diperbarui'],
        FiscalYear::class => ['name' => 'Tahun Buku Diperbarui'],
        ReportConfiguration::class => [
            'code' => $record->code,
            'name' => 'Laporan Diperbarui',
            'report_type' => $record->report_type,
        ],
    };
}

function accountingUlidUpdatedField(string $model): array
{
    return match ($model) {
        Account::class => ['name', 'Kas Besar Diperbarui'],
        AccountMapping::class => ['notes', 'Catatan Diperbarui'],
        CoaVersion::class => ['name', 'COA Diperbarui'],
        FiscalYear::class => ['name', 'Tahun Buku Diperbarui'],
        ReportConfiguration::class => ['name', 'Laporan Diperbarui'],
    };
}

function accountingUlidActor(string $permission): void
{
    Sanctum::actingAs(createTestUserWithPermissions([$permission, "{$permission}.create", "{$permission}.edit", "{$permission}.delete"]), ['*']);
}

/**
 * @return array<string, array{0: class-string<Model>, 1: string, 2: string, 3: string}>
 */
function accountingUlidCases(): array
{
    return [
        'accounts' => [Account::class, 'accounts', 'accounts', 'account'],
        'account-mappings' => [AccountMapping::class, 'account_mappings', 'account-mappings', 'account_mapping'],
        'coa-versions' => [CoaVersion::class, 'coa_versions', 'coa-versions', 'coa_version'],
        'fiscal-years' => [FiscalYear::class, 'fiscal_years', 'fiscal-years', 'fiscal_year'],
        'report-configurations' => [ReportConfiguration::class, 'report_configurations', 'report-configurations', 'report_configuration'],
    ];
}

foreach (accountingUlidCases() as $label => [$model, $table, $path, $permission]) {
    describe("ULID publik {$label}", function () use ($model, $table, $path, $permission) {
        test('kolom ulid NOT NULL + UNIQUE dan terisi 26 karakter lowercase saat dibuat', function () use ($model, $table) {
            $column = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

            expect($column)->not->toBeNull()
                ->and($column['nullable'])->toBeFalse()
                ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();

            $record = accountingUlidMasterRecord($model);

            expect($record->ulid)->toBeString()->toHaveLength(26)
                ->and($record->ulid)->toBe(strtolower($record->ulid))
                ->and((new $model)->getRouteKeyName())->toBe('ulid');
        });

        test('show update destroy menerima ulid dan JSON memuat id + ulid', function () use ($model, $path, $permission) {
            accountingUlidActor($permission);
            $record = accountingUlidMasterRecord($model);
            [$field, $expected] = accountingUlidUpdatedField($model);

            getJson("/api/{$path}/{$record->ulid}")
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid);

            putJson("/api/{$path}/{$record->ulid}", accountingUlidUpdatePayload($model, $record))
                ->assertOk()
                ->assertJsonPath('data.id', $record->id)
                ->assertJsonPath('data.ulid', $record->ulid)
                ->assertJsonPath("data.{$field}", $expected);

            deleteJson("/api/{$path}/{$record->ulid}")->assertSuccessful();

            expect($model::query()->whereKey($record->id)->exists())->toBeFalse();
        });

        test('fallback numerik nonaktif menolak id numerik 404 sedangkan ulid 200', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            accountingUlidActor($permission);
            $record = accountingUlidMasterRecord($model);

            getJson("/api/{$path}/{$record->id}")->assertNotFound();
            putJson("/api/{$path}/{$record->id}", accountingUlidUpdatePayload($model, $record))->assertNotFound();
            deleteJson("/api/{$path}/{$record->id}")->assertNotFound();
            getJson("/api/{$path}/{$record->ulid}")->assertOk();

            expect($model::query()->whereKey($record->id)->exists())->toBeTrue();
        });

        test('fallback numerik aktif tetap melayani id numerik selama transisi', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => true]);
            accountingUlidActor($permission);
            $record = accountingUlidMasterRecord($model);

            getJson("/api/{$path}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.ulid', $record->ulid);
        });

        test('ulid yang tidak dikenal mengembalikan 404', function () use ($path, $permission) {
            accountingUlidActor($permission);

            getJson('/api/' . $path . '/' . strtolower((string) Str::ulid()))->assertNotFound();
        });

        test('index memuat id dan ulid pada setiap baris', function () use ($model, $path, $permission) {
            accountingUlidActor($permission);
            $record = accountingUlidMasterRecord($model);

            getJson("/api/{$path}?per_page=100")
                ->assertOk()
                ->assertJsonFragment(['id' => $record->id, 'ulid' => $record->ulid]);
        });

        test('lookup koleksi ?id= tanpa path numerik (fallback nonaktif)', function () use ($model, $path, $permission) {
            config(['ulid.numeric_route_fallback' => false]);
            accountingUlidActor($permission);
            $record = accountingUlidMasterRecord($model);
            $other = accountingUlidMasterRecord($model);

            getJson("/api/{$path}/{$record->id}")->assertNotFound();

            $response = getJson("/api/{$path}?id={$record->id}&per_page=50")->assertOk();
            $ids = collect($response->json('data'))->pluck('id');

            expect($ids->all())->toBe([$record->id])
                ->and($ids->contains($other->id))->toBeFalse();
        });

        test('user tanpa permission ditolak 403 pada index dan show ulid', function () use ($model, $path) {
            Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
            $record = accountingUlidMasterRecord($model);

            getJson("/api/{$path}")->assertForbidden();
            getJson("/api/{$path}?id={$record->id}&per_page=50")->assertForbidden();
            getJson("/api/{$path}/{$record->ulid}")->assertForbidden();
        });

        test('user hanya dengan izin lihat ditolak 403 untuk update dan hapus via ulid', function () use ($model, $path, $permission) {
            Sanctum::actingAs(createTestUserWithPermissions([$permission]), ['*']);
            $record = accountingUlidMasterRecord($model);

            putJson("/api/{$path}/{$record->ulid}", accountingUlidUpdatePayload($model, $record))->assertForbidden();
            deleteJson("/api/{$path}/{$record->ulid}")->assertForbidden();

            expect($model::query()->whereKey($record->id)->exists())->toBeTrue();
        });
    });
}

test('update akun via ulid mengabaikan PK sendiri pada aturan unik kode', function () {
    accountingUlidActor('account');
    $account = Account::factory()->create();
    $other = Account::factory()->create(['coa_version_id' => $account->coa_version_id]);

    putJson("/api/accounts/{$account->ulid}", [
        ...accountingUlidUpdatePayload(Account::class, $account),
        'name' => 'Nama Sama Kode Sama',
    ])->assertOk();

    putJson("/api/accounts/{$account->ulid}", [
        ...accountingUlidUpdatePayload(Account::class, $account),
        'code' => $other->code,
    ])->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('update tahun buku dan versi COA via ulid mengabaikan PK sendiri pada aturan unik', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['fiscal_year', 'fiscal_year.edit', 'coa_version', 'coa_version.edit']), ['*']);

    $fiscalYear = FiscalYear::factory()->create();
    $coaVersion = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id]);

    putJson("/api/fiscal-years/{$fiscalYear->ulid}", ['name' => $fiscalYear->name, 'status' => 'closed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'closed');

    putJson("/api/coa-versions/{$coaVersion->ulid}", ['name' => $coaVersion->name, 'fiscal_year_id' => $fiscalYear->id])
        ->assertOk()
        ->assertJsonPath('data.ulid', $coaVersion->ulid);
});

test('update konfigurasi laporan via ulid mengabaikan PK sendiri pada aturan unik kode', function () {
    accountingUlidActor('report_configuration');
    $config = ReportConfiguration::factory()->create();

    putJson("/api/report-configurations/{$config->ulid}", [
        'code' => $config->code,
        'name' => 'Laporan Posisi Keuangan',
        'report_type' => $config->report_type,
    ])->assertOk()->assertJsonPath('data.ulid', $config->ulid);
});

test('FK pada payload tetap id numerik sedangkan path memakai ulid', function () {
    accountingUlidActor('account_mapping');
    $source = Account::factory()->create();
    $target = Account::factory()->create();

    $response = getJson('/api/account-mappings?per_page=50');
    $response->assertOk();

    $mapping = AccountMapping::query()->create([
        'source_account_id' => $source->id,
        'target_account_id' => $target->id,
        'type' => 'merge',
    ]);

    getJson("/api/account-mappings/{$mapping->ulid}")
        ->assertOk()
        ->assertJsonPath('data.source_account_id', $source->id)
        ->assertJsonPath('data.target_account_id', $target->id)
        ->assertJsonPath('data.source_account.id', $source->id);
});

test('lookup accounts?id= (opsional-paginasi) mengembalikan akun ke-60+ secara tepat', function () {
    accountingUlidActor('account');
    $version = CoaVersion::query()->where('status', 'active')->first()
        ?? CoaVersion::factory()->create(['status' => 'active']);
    $accounts = Account::factory()->count(60)->create(['coa_version_id' => $version->id]);
    $target = $accounts->last();

    $response = getJson("/api/accounts?id={$target->id}&per_page=50")->assertOk();

    expect(collect($response->json('data'))->pluck('id')->all())->toBe([$target->id]);
});

test('baris lama tanpa ulid di-backfill idempoten oleh PublicUlidColumn::add pada tabel master akuntansi', function () {
    $fiscalYear = FiscalYear::factory()->create();
    $legacyUlid = $fiscalYear->ulid;

    $migration = require base_path('database/migrations/2026_12_31_000015_add_ulid_to_accounting_master_tables.php');
    $migration->up();

    expect(FiscalYear::query()->whereKey($fiscalYear->id)->value('ulid'))->toBe($legacyUlid)
        ->and(FiscalYear::query()->whereNull('ulid')->count())->toBe(0);
});
