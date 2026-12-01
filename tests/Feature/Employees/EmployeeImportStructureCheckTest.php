<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('employees');

beforeEach(function () {
    $this->user = createTestUserWithPermissions(['employee', 'employee.create']);
    $this->tempDir = storage_path('framework/testing/employee-import-structure-' . uniqid());
    config(['employee_import.structure_check.temp_dir' => $this->tempDir]);
});

afterEach(function () {
    if (isset($this->tempDir) && File::isDirectory($this->tempDir)) {
        File::deleteDirectory($this->tempDir);
    }
});

test('requires authentication', function () {
    $response = $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', 'employee_id,name'),
    ]);

    $response->assertUnauthorized();
});

test('forbids users without the employee create permission', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['employee']));

    $response = $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent(
            'employees.csv',
            "employee_id,name,email,department,position,branch,hire_date,employment_status\n"
        ),
    ]);

    $response->assertForbidden();
});

test('validates that a file is present', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/employees/import/structure-check', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['file']);
});

test('rejects unsupported upload types', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->create('document.pdf', 100),
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['file']);
});

test('reports a valid csv as ok and cleans up the staged file', function () {
    Sanctum::actingAs($this->user);

    $content = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status,termination_date',
        'EMP-001,John Doe,john@example.com,0812,IT,Developer,Head Office,5000000,2023-01-01,regular,',
        'EMP-002,Jane Doe,jane@example.com,0813,IT,Developer,Head Office,6000000,2023-02-01,regular,',
    ]);

    $response = $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', $content),
    ]);

    $response->assertOk()
        ->assertJson([
            'available' => true,
            'engine' => 'php',
            'supported' => true,
            'ok' => true,
            'format' => 'csv',
            'delimiter' => ',',
        ])
        ->assertJsonPath('header.missing', [])
        ->assertJsonPath('header.unexpected', [])
        ->assertJsonPath('header.order_matches', true)
        ->assertJsonPath('rows.data_rows', 2)
        ->assertJsonPath('rows.columns_consistent', true)
        ->assertJsonPath('issues', []);

    expect(File::files($this->tempDir))->toBeEmpty();
});

test('returns advisory warnings for header mismatch and malformed rows', function () {
    Sanctum::actingAs($this->user);

    $content = implode("\n", [
        'employee_id,name,department,position,branch,hire_date,employment_status,notes',
        'EMP-001,John Doe,IT,Developer,Head Office,2023-01-01,regular,extra',
        'EMP-002,Jane Doe,IT,Developer,Head Office,2023-02-01',
    ]);

    $response = $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', $content),
    ]);

    $response->assertOk()
        ->assertJsonPath('ok', false)
        ->assertJsonPath('header.missing', ['email'])
        ->assertJsonPath('header.unexpected', ['notes'])
        ->assertJsonPath('rows.columns_consistent', false);

    $codes = collect($response->json('issues'))->pluck('code');

    expect($codes)
        ->toContain('missing_required_column')
        ->toContain('unexpected_column')
        ->toContain('ragged_row');
});

test('reports truncation when the row limit is reached', function () {
    Sanctum::actingAs($this->user);
    config(['employee_import.structure_check.max_rows' => 2]);

    $lines = ['employee_id,name,email,department,position,branch,hire_date,employment_status'];

    for ($i = 1; $i <= 5; $i++) {
        $lines[] = "EMP-{$i},User {$i},user{$i}@example.com,IT,Developer,Head Office,2023-01-01,regular";
    }

    $response = $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', implode("\n", $lines)),
    ]);

    $response->assertOk()
        ->assertJsonPath('limits.max_rows', 2)
        ->assertJsonPath('limits.truncated', true)
        ->assertJsonPath('rows.data_rows', 2);

    expect(collect($response->json('issues'))->pluck('code'))->toContain('row_limit_reached');
});

test('throttles structure check requests per user', function () {
    Sanctum::actingAs($this->user);

    $header = "employee_id,name,email,department,position,branch,hire_date,employment_status\n";

    for ($i = 0; $i < 10; $i++) {
        $this->postJson('/api/employees/import/structure-check', [
            'file' => UploadedFile::fake()->createWithContent("employees-{$i}.csv", $header),
        ])->assertOk();
    }

    $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees-11.csv', $header),
    ])->assertStatus(429);
});
