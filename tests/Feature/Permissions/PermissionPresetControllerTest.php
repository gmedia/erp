<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Permission;
use App\Models\PermissionPreset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('permissions');

const PPC_PERMISSIONS = ['permission', 'user', 'user.edit'];

/**
 * @param  list<string>  $names
 * @return list<int>
 */
function ppcPermissionIds(array $names): array
{
    return array_map(fn (string $name): int => Permission::query()->firstOrCreate(
        ['name' => $name],
        ['display_name' => Str::headline($name)],
    )->id, $names);
}

/**
 * @return array<string, mixed>
 */
function ppcPayload(array $overrides = []): array
{
    return [
        'code' => 'kasir_toko',
        'name' => 'Kasir Toko',
        'description' => 'Kas masuk dan nota penjualan harian.',
        'permissions' => ppcPermissionIds(['ar_receipt', 'ar_receipt.create']),
        ...$overrides,
    ];
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->otherCompany = Company::factory()->create();
    $this->system = PermissionPreset::factory()->system()->create(['code' => 'finance', 'name' => 'Keuangan']);
    $this->system->permissions()->sync(ppcPermissionIds(['journal_entry', 'journal_entry.create']));
    $this->own = PermissionPreset::factory()->create(['company_id' => $this->company->id, 'code' => 'admin_piutang', 'name' => 'Admin Piutang']);
    $this->own->permissions()->sync(ppcPermissionIds(['ar_receipt']));
    $this->foreign = PermissionPreset::factory()->create(['company_id' => $this->otherCompany->id, 'code' => 'admin_hutang', 'name' => 'Admin Hutang']);

    Sanctum::actingAs(createCompanyUser($this->company, PPC_PERMISSIONS));
});

test('daftar memuat paket bawaan dan paket perusahaan aktif saja', function () {
    getJson('/api/permission-presets')
        ->assertOk()
        ->assertJsonPath('data.*.code', ['finance', 'admin_piutang'])
        ->assertJsonPath('data.0.is_system', true)
        ->assertJsonPath('data.0.permission_count', 2)
        ->assertJsonPath('data.0.permissions.*.name', ['journal_entry', 'journal_entry.create'])
        ->assertJsonStructure(['data' => ['*' => ['id', 'ulid', 'company_id', 'code', 'name', 'description', 'is_system', 'permission_count', 'permissions']]]);
});

test('detail hanya dibuka lewat ulid', function () {
    getJson("/api/permission-presets/{$this->system->ulid}")->assertOk()->assertJsonPath('data.code', 'finance');
    getJson("/api/permission-presets/{$this->own->ulid}")->assertOk()->assertJsonPath('data.code', 'admin_piutang');

    getJson("/api/permission-presets/{$this->own->id}")->assertNotFound();
    getJson('/api/permission-presets/' . Str::ulid())->assertNotFound();
});

test('paket perusahaan lain dijawab 404 di semua endpoint dan tidak berubah', function () {
    $before = $this->foreign->fresh()->getAttributes();

    getJson("/api/permission-presets/{$this->foreign->ulid}")->assertNotFound();
    putJson("/api/permission-presets/{$this->foreign->ulid}", ppcPayload())->assertNotFound();
    // Tanpa payload pun 404, bukan 422 yang membocorkan keberadaannya.
    putJson("/api/permission-presets/{$this->foreign->ulid}", [])->assertNotFound();
    deleteJson("/api/permission-presets/{$this->foreign->ulid}")->assertNotFound();

    expect($this->foreign->fresh()->getAttributes())->toBe($before);
});

test('paket baru menjadi milik perusahaan aktif dan tidak bisa mengaku bawaan', function () {
    postJson('/api/permission-presets', ppcPayload(['is_system' => true]))
        ->assertCreated()
        ->assertJsonPath('data.company_id', $this->company->id)
        ->assertJsonPath('data.is_system', false)
        ->assertJsonPath('data.permission_count', 2);

    postJson('/api/permission-presets', ppcPayload(['code' => 'kasir_dua', 'company_id' => $this->otherCompany->id]))
        ->assertForbidden();

    $created = PermissionPreset::query()->where('code', 'kasir_toko')->firstOrFail();
    $activity = Activity::query()->where('description', 'permission_preset.created')->firstOrFail();

    expect($activity->subject_id)->toBe($created->id)
        ->and($activity->causer_id)->toBe(auth()->id())
        ->and($activity->getAttribute('company_id'))->toBe($this->company->id);
});

test('paket sendiri bisa diubah dan dihapus tanpa mengubah izin karyawan', function () {
    $employee = Employee::factory()->create();
    $employee->permissions()->sync(ppcPermissionIds(['ar_receipt']));

    putJson("/api/permission-presets/{$this->own->ulid}", ppcPayload(['code' => 'admin_piutang', 'description' => null]))
        ->assertOk()
        ->assertJsonPath('data.name', 'Kasir Toko')
        ->assertJsonPath('data.description', null)
        ->assertJsonPath('data.permissions.*.name', ['ar_receipt', 'ar_receipt.create']);
    deleteJson("/api/permission-presets/{$this->own->ulid}")->assertNoContent();

    expect(PermissionPreset::query()->find($this->own->id))->toBeNull()
        ->and($employee->permissions()->pluck('name')->all())->toBe(['ar_receipt'])
        ->and(Activity::query()->where('log_name', 'permission_preset')->pluck('description')->all())
        ->toBe(['permission_preset.updated', 'permission_preset.deleted']);
});

test('paket bawaan tidak bisa diubah atau dihapus', function () {
    putJson("/api/permission-presets/{$this->system->ulid}", ppcPayload())
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'permission_preset.system_read_only');
    deleteJson("/api/permission-presets/{$this->system->ulid}")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'permission_preset.system_read_only');

    expect($this->system->fresh()->name)->toBe('Keuangan')
        ->and($this->system->permissions()->count())->toBe(2);
});

test('kode cukup unik di dalam perusahaan', function () {
    postJson('/api/permission-presets', ppcPayload(['code' => 'admin_piutang']))
        ->assertUnprocessable()->assertJsonValidationErrors('code');
    postJson('/api/permission-presets', ppcPayload(['code' => 'admin_hutang']))->assertCreated();
});

test('isian yang salah ditolak 422', function (array $overrides, string $field) {
    postJson('/api/permission-presets', ppcPayload($overrides))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'kode berspasi' => [['code' => 'Kasir Toko'], 'code'],
    'tanpa nama' => [['name' => ''], 'name'],
    'tanpa izin' => [['permissions' => []], 'permissions'],
    'izin tidak ada' => [['permissions' => [999999999]], 'permissions'],
    'izin bukan angka' => [['permissions' => [['id' => 1]]], 'permissions.0'],
]);

test('hanya pengelola izin yang bisa membuka dan mengubah paket', function () {
    Sanctum::actingAs(createCompanyUser($this->company, ['user', 'user.edit']));
    getJson('/api/permission-presets')->assertForbidden();
    postJson('/api/permission-presets', ppcPayload())->assertForbidden();

    Sanctum::actingAs(createCompanyUser($this->company, ['permission', 'user']));
    getJson('/api/permission-presets')->assertOk();
    postJson('/api/permission-presets', ppcPayload())->assertForbidden();
    putJson("/api/permission-presets/{$this->own->ulid}", ppcPayload())->assertForbidden();
    deleteJson("/api/permission-presets/{$this->own->ulid}")->assertForbidden();
});

test('paket milik perusahaan yang dihapus tidak menjadi paket bersama dan tidak bentrok dengan paket bawaan', function () {
    $orphan = PermissionPreset::factory()->create(['company_id' => $this->otherCompany->id, 'code' => 'finance']);

    $this->otherCompany->delete();

    expect($orphan->fresh()->company_id)->toBeNull();
    getJson('/api/permission-presets')->assertOk()->assertJsonPath('data.*.code', ['finance', 'admin_piutang']);
    getJson("/api/permission-presets/{$orphan->ulid}")->assertNotFound();
});
