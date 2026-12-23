<?php

use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('users');

/**
 * Karyawan dengan akun login di perusahaan $company.
 */
function ucsAccount(Company $company, string $email): User
{
    $user = User::factory()->create(['email' => $email]);
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $company->id, 'branch_id' => null]);

    return $user;
}

function ucsIds(string $url): Collection
{
    return collect(getJson($url)->assertOk()->json('data'))->pluck('id');
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->userA = ucsAccount($this->companyA, 'sari.wulandari@example.com');
    $this->userB = ucsAccount($this->companyB, 'budi.santoso@example.com');
    $this->withoutEmployee = User::factory()->create(['email' => 'integrasi@example.com']);
});

test('daftar, tabel, dan detail akun hanya memuat perusahaan aktif', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['user']));

    foreach (['/api/users', '/api/users/table?per_page=100'] as $url) {
        expect(ucsIds($url))->toContain($this->userA->id, $this->withoutEmployee->id)->not->toContain($this->userB->id);
    }

    expect(ucsIds('/api/users?search=budi.santoso'))->toBeEmpty()
        ->and(ucsIds('/api/users?id=' . $this->userB->id))->toBeEmpty();

    getJson("/api/users/{$this->userA->getRouteKey()}")->assertOk()->assertJsonPath('data.id', $this->userA->id);
    getJson("/api/users/{$this->userB->getRouteKey()}")->assertNotFound();
});

test('akun tanpa karyawan hanya terlihat dari perusahaan default', function () {
    Sanctum::actingAs(createCompanyUser($this->companyB, ['user']));

    expect(ucsIds('/api/users/table?per_page=100'))->toContain($this->userB->id)
        ->not->toContain($this->withoutEmployee->id)
        ->not->toContain($this->userA->id);
    getJson("/api/users/{$this->withoutEmployee->getRouteKey()}")->assertNotFound();
});

test('pemegang view_all_companies melihat semua akun', function () {
    Sanctum::actingAs(createCompanyUser($this->companyA, ['user', 'view_all_companies']));

    expect(ucsIds('/api/users/table?per_page=100'))->toContain($this->userA->id, $this->userB->id, $this->withoutEmployee->id);
    getJson("/api/users/{$this->userB->getRouteKey()}")->assertOk();
});

test('akun login karyawan perusahaan lain tidak bisa dibaca atau diambil alih', function () {
    $before = $this->userB->fresh()->getAttributes();
    $path = "/api/employees/{$this->userB->employee->getRouteKey()}/user";
    Sanctum::actingAs(createCompanyUser($this->companyA, ['user', 'user.edit']));

    getJson($path)->assertNotFound();
    postJson($path, [])->assertNotFound();
    postJson($path, [
        'name' => 'Diambil Alih',
        'email' => 'ambil.alih@example.com',
        'password' => 'kata-sandi-baru-123',
    ])->assertNotFound();

    expect($this->userB->fresh()->getAttributes())->toBe($before);
});

test('akun baru tidak bisa dibuat untuk karyawan perusahaan lain', function () {
    $employee = Employee::factory()->create(['user_id' => null]);
    Employment::factory()->create(['employee_id' => $employee->id, 'company_id' => $this->companyB->id, 'branch_id' => null]);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['user', 'user.edit']));

    postJson("/api/employees/{$employee->getRouteKey()}/user", [
        'name' => 'Akun Titipan',
        'email' => 'titipan@example.com',
        'password' => 'kata-sandi-baru-123',
    ])->assertNotFound();

    expect($employee->fresh()->user_id)->toBeNull()
        ->and(User::query()->where('email', 'titipan@example.com')->exists())->toBeFalse();
});

test('akun perusahaan sendiri dan perusahaan yang dipilih tetap bisa dikelola', function () {
    $payload = ['name' => 'Budi Santoso', 'email' => 'budi.s@example.com'];
    $path = "/api/employees/{$this->userB->employee->getRouteKey()}/user";

    Sanctum::actingAs(createCompanyUser($this->companyB, ['user', 'user.edit']));
    postJson($path, $payload)->assertOk();
    expect($this->userB->fresh()->email)->toBe('budi.s@example.com');

    Sanctum::actingAs(createCompanyUser($this->companyA, ['user', 'user.edit', 'view_all_companies']));
    postJson($path, [...$payload, 'email' => 'budi.santoso@example.com'], ['X-Company-Id' => (string) $this->companyB->id])
        ->assertOk();
    expect($this->userB->fresh()->email)->toBe('budi.santoso@example.com');
});
