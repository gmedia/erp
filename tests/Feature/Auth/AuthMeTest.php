<?php

use App\Models\Branch;
use App\Models\Employment;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('auth');

test('me endpoint falls back for menu bootstrap failures in testing', function () {
    $user = createTestUserWithPermissions(['warehouse']);

    Schema::dropIfExists('menu_permission');
    Schema::drop('menus');

    Sanctum::actingAs($user, ['*']);

    $response = $this->getJson('/api/me');

    $response->assertOk()
        ->assertJsonPath('user.id', $user->id)
        ->assertJsonPath('menus', [])
        ->assertJsonStructure([
            'user',
            'employee',
            'companyName',
            'companyLogoUrl',
            'themePreset',
            'regionalSettings',
            'menus',
            'pendingApprovalsCount',
            'translations',
            'locale',
        ]);
});

test('me endpoint exposes the active branch of a branch-bound employee', function () {
    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions([]);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $branch->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    Sanctum::actingAs($user, ['*']);

    $this->getJson('/api/me')
        ->assertOk()
        ->assertJsonPath('employee.current_employment.branch_id', $branch->id)
        ->assertJsonPath('employee.current_employment.employee_id', $user->employee->id);
});

test('me endpoint returns nested recruitment grandchildren with recruitment permission', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(MenuSeeder::class);

    $user = createTestUserWithPermissions(['recruitment']);
    Sanctum::actingAs($user, ['*']);

    $menus = collect($this->getJson('/api/me')->assertOk()->json('menus'));
    $hrPayroll = $menus->firstWhere('name', 'hr_payroll');

    expect($hrPayroll)->not->toBeNull();

    $recruitment = collect($hrPayroll['children'] ?? [])
        ->firstWhere('name', 'hr_recruitment');

    expect($recruitment)->not->toBeNull()
        ->and($recruitment['url'])->toBeNull();

    $grandchildren = collect($recruitment['children'] ?? []);

    expect($grandchildren->pluck('name')->all())->toContain(
        'hr_recruitment_vacancies',
        'hr_recruitment_applicants',
        'hr_recruitment_offers',
    )
        ->and($grandchildren->firstWhere('name', 'hr_recruitment_vacancies')['url'])
        ->toBe('/hr/recruitment/vacancies')
        ->and($grandchildren->firstWhere('name', 'hr_recruitment_applicants')['url'])
        ->toBe('/hr/recruitment/applicants')
        ->and($grandchildren->firstWhere('name', 'hr_recruitment_offers')['url'])
        ->toBe('/hr/recruitment/offers');
});

test('me endpoint hides recruitment menu descendants without recruitment permission', function () {
    $this->seed(PermissionSeeder::class);
    $this->seed(MenuSeeder::class);

    $user = createTestUserWithPermissions(['hr_payroll']);
    Sanctum::actingAs($user, ['*']);

    $menus = collect($this->getJson('/api/me')->assertOk()->json('menus'));
    $hrPayroll = $menus->firstWhere('name', 'hr_payroll');

    expect($hrPayroll)->not->toBeNull();

    $childNames = collect($hrPayroll['children'] ?? [])->pluck('name')->all();

    expect($childNames)->toContain('hr_payroll_runs')
        ->and($childNames)->not->toContain('hr_recruitment');
});

test('public app config exposes branding and theme preset before login', function () {
    $this->getJson('/api/app-config')
        ->assertOk()
        ->assertJsonStructure([
            'companyName',
            'companyLogoUrl',
            'themePreset',
        ])
        ->assertJsonPath('themePreset', 'neutral');
});
