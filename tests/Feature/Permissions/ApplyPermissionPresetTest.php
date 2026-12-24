<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PermissionPreset;
use App\Models\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('permissions');

const APP_ACTOR_PERMISSIONS = ['user', 'user.edit', 'sales_order', 'sales_order.create', 'customer'];

/**
 * @param  list<string>  $names
 * @return list<int>
 */
function appPermissionIds(array $names): array
{
    return array_map(fn (string $name): int => Permission::query()->firstOrCreate(
        ['name' => $name],
        ['display_name' => Str::headline($name)],
    )->id, $names);
}

function appEmployee(Company $company, ?Branch $branch = null): Employee
{
    $employee = Employee::factory()->create();
    Employment::factory()->create([
        'employee_id' => $employee->id, 'company_id' => $company->id, 'branch_id' => $branch?->id, 'is_current' => true,
    ]);

    return $employee;
}

/**
 * @param  list<string>  $names
 */
function appPreset(array $names, array $attributes = []): PermissionPreset
{
    $preset = PermissionPreset::factory()->create($attributes);
    $preset->permissions()->sync(appPermissionIds($names));

    return $preset;
}

/**
 * @return list<string>
 */
function appHeld(Employee $employee): array
{
    return $employee->permissions()->orderBy('name')->pluck('name')->all();
}

beforeEach(function () {
    $this->company = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->employee = appEmployee($this->company, $this->branchA);
    $this->employee->permissions()->sync(appPermissionIds(['customer', 'stock_monitor']));
    $this->preset = appPreset(['sales_order', 'sales_order.create', 'customer'], ['company_id' => $this->company->id, 'code' => 'admin_penjualan']);
    $this->url = "/api/employees/{$this->employee->ulid}/apply-permission-preset";

    Sanctum::actingAs(createCompanyUser($this->company, APP_ACTOR_PERMISSIONS));
});

test('merge menambah izin tanpa mencabut yang sudah ada', function () {
    postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'merge'])
        ->assertOk()
        ->assertJsonPath('data.added_count', 2)
        ->assertJsonPath('data.removed_count', 0)
        ->assertJsonCount(4, 'data.permission_ids');

    expect(appHeld($this->employee))->toBe(['customer', 'sales_order', 'sales_order.create', 'stock_monitor']);
});

test('replace menjadikan izin karyawan sama dengan isi paket', function () {
    postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'replace'])
        ->assertOk()
        ->assertJsonPath('data.added_count', 2)
        ->assertJsonPath('data.removed_count', 1);

    expect(appHeld($this->employee))->toBe(['customer', 'sales_order', 'sales_order.create']);
});

test('perubahan tercatat di log keamanan dan log aktivitas, sekali saja', function () {
    foreach (range(1, 2) as $ignored) {
        postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'replace'])->assertOk();
    }

    $added = appPermissionIds(['sales_order', 'sales_order.create']);
    $removed = appPermissionIds(['stock_monitor']);
    $security = SecurityLog::query()->where('event', SecurityLog::EVENT_ROLE_CHANGED)->sole();
    $activity = Activity::query()->where('description', 'permission_preset.applied')->sole();

    expect($security->metadata)->toMatchArray([
        'employee_id' => $this->employee->id,
        'permission_preset_id' => $this->preset->id,
        'permission_preset_code' => 'admin_penjualan',
        'mode' => 'replace',
        'removed' => $removed,
    ])
        ->and($security->metadata['added'])->toEqualCanonicalizing($added)
        ->and($activity->causer_id)->toBe(auth()->id())
        ->and($activity->subject_type)->toBe(Employee::class)
        ->and($activity->subject_id)->toBe($this->employee->id)
        ->and($activity->getAttribute('company_id'))->toBe($this->company->id)
        ->and($activity->properties['added'])->toEqualCanonicalizing($added)
        ->and($activity->properties['removed'])->toBe($removed);
});

test('izin yang tidak dimiliki pelaku tidak bisa diberikan lewat paket', function (string $mode) {
    $preset = appPreset(['sales_order', 'period_closing.edit'], ['company_id' => $this->company->id]);

    $response = postJson($this->url, ['preset_id' => $preset->id, 'mode' => $mode])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission_preset.escalation_forbidden');

    expect($response->json('message'))->toContain('Period Closing')
        ->and(appHeld($this->employee))->toBe(['customer', 'stock_monitor'])
        ->and(SecurityLog::query()->count())->toBe(0)
        ->and(Activity::query()->where('log_name', 'permission_preset')->count())->toBe(0);
})->with(['merge', 'replace']);

test('pelaku tidak bisa menaikkan izinnya sendiri lewat paket bawaan', function () {
    $system = PermissionPreset::factory()->system()->create();
    $system->permissions()->sync(appPermissionIds(['journal_entry']));
    $actor = auth()->user()->employee;

    postJson("/api/employees/{$actor->ulid}/apply-permission-preset", ['preset_id' => $system->id, 'mode' => 'merge'])
        ->assertForbidden();

    expect($actor->hasPermission('journal_entry'))->toBeFalse();
});

test('izin yang sudah dipegang karyawan tidak dihitung sebagai pemberian baru', function () {
    // Pelaku tidak punya `stock_monitor`, tetapi karyawan sudah memegangnya.
    $preset = appPreset(['stock_monitor', 'sales_order'], ['company_id' => $this->company->id]);

    postJson($this->url, ['preset_id' => $preset->id, 'mode' => 'merge'])->assertOk()->assertJsonPath('data.added_count', 1);

    expect(appHeld($this->employee))->toBe(['customer', 'sales_order', 'stock_monitor']);
});

test('paket kosong ditolak supaya replace tidak mencabut semua izin', function () {
    $preset = appPreset([], ['company_id' => $this->company->id]);

    postJson($this->url, ['preset_id' => $preset->id, 'mode' => 'replace'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'permission_preset.empty');

    expect(appHeld($this->employee))->toBe(['customer', 'stock_monitor']);
});

test('paket perusahaan lain ditolak 403 dan paket yang tidak ada 422', function () {
    $foreign = appPreset(['customer'], ['company_id' => Company::factory()->create()->id]);

    postJson($this->url, ['preset_id' => $foreign->id, 'mode' => 'merge'])
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson($this->url, ['preset_id' => $this->preset->id + 100000, 'mode' => 'merge'])
        ->assertUnprocessable()->assertJsonValidationErrors('preset_id');
    postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'append'])
        ->assertUnprocessable()->assertJsonValidationErrors('mode');

    expect(appHeld($this->employee))->toBe(['customer', 'stock_monitor']);
});

test('karyawan cabang lain dan perusahaan lain dijawab 404', function () {
    $otherBranch = appEmployee($this->company, $this->branchB);
    $otherCompany = appEmployee(Company::factory()->create());
    $payload = ['preset_id' => $this->preset->id, 'mode' => 'merge'];

    postJson("/api/employees/{$otherCompany->ulid}/apply-permission-preset", $payload)->assertNotFound();

    Sanctum::actingAs(CreatesBranchScopedUser::make($this->branchA->id, APP_ACTOR_PERMISSIONS));
    postJson("/api/employees/{$otherBranch->ulid}/apply-permission-preset", $payload)->assertNotFound();
    postJson($this->url, $payload)->assertOk();

    expect(appHeld($otherBranch))->toBe([])->and(appHeld($otherCompany))->toBe([]);
});

test('menerapkan paket memerlukan izin yang sama dengan menyimpan izin karyawan', function (array $permissions) {
    Sanctum::actingAs(createCompanyUser($this->company, [...$permissions, 'sales_order', 'sales_order.create', 'customer']));

    postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'merge'])
        ->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
})->with(['tanpa user.edit' => [['permission', 'user']], 'tanpa user' => [['permission', 'user.edit']]]);

test('baris izin ganda dari data lama tidak ikut digandakan', function () {
    $id = appPermissionIds(['customer'])[0];
    DB::table('employee_permission')->insert(['employee_id' => $this->employee->id, 'permission_id' => $id]);

    postJson($this->url, ['preset_id' => $this->preset->id, 'mode' => 'merge'])->assertOk()->assertJsonCount(4, 'data.permission_ids');
});
