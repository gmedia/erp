<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('employees');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->user = createTestUserWithPermissions(['employee', 'employee.create']);
    $this->tempDir = storage_path('framework/testing/employee-import-structure-' . uniqid());
    config(['employee_import.structure_check.temp_dir' => $this->tempDir]);
});

afterEach(function () {
    if (isset($this->tempDir) && File::isDirectory($this->tempDir)) {
        File::deleteDirectory($this->tempDir);
    }
});

/**
 * Structure check memakai chunk upload (upload_id). Token dibuat per pemanggilan agar test mandiri.
 */
function structureCheckToken(User $owner, string $name, string $csvContent): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', $name, 'text/plain', $csvContent)->id;
}

test('requires authentication', function () {
    $response = $this->postJson('/api/employees/import/structure-check', [
        'upload_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0',
    ]);

    $response->assertUnauthorized();
});

test('forbids users without the employee create permission', function () {
    $limited = createTestUserWithPermissions(['employee']);
    Sanctum::actingAs($limited);

    $response = $this->postJson('/api/employees/import/structure-check', [
        'upload_id' => structureCheckToken(
            $limited,
            'employees.csv',
            "employee_id,name,email,department,position,branch,hire_date,employment_status\n"
        ),
    ]);

    $response->assertForbidden();
});

test('validates that an upload_id is present', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/employees/import/structure-check', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);
});

test('rejects a legacy multipart file without upload_id', function () {
    Sanctum::actingAs($this->user);

    $this->postJson('/api/employees/import/structure-check', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', 'employee_id,name'),
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);
});

test('reports a valid csv as ok and does not consume the token', function () {
    Sanctum::actingAs($this->user);

    $content = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status,termination_date',
        'EMP-001,John Doe,john@example.com,0812,IT,Developer,Head Office,5000000,2023-01-01,regular,',
        'EMP-002,Jane Doe,jane@example.com,0813,IT,Developer,Head Office,6000000,2023-02-01,regular,',
    ]);
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $content);

    $response = $this->postJson('/api/employees/import/structure-check', [
        'upload_id' => $token->id,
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

    expect($token->fresh()->used_at)->toBeNull();
    expect(File::isDirectory($this->tempDir) ? File::files($this->tempDir) : [])->toBeEmpty();
});

test('returns advisory warnings for header mismatch and malformed rows', function () {
    Sanctum::actingAs($this->user);

    $content = implode("\n", [
        'employee_id,name,department,position,branch,hire_date,employment_status,notes',
        'EMP-001,John Doe,IT,Developer,Head Office,2023-01-01,regular,extra',
        'EMP-002,Jane Doe,IT,Developer,Head Office,2023-02-01',
    ]);

    $response = $this->postJson('/api/employees/import/structure-check', [
        'upload_id' => structureCheckToken($this->user, 'employees.csv', $content),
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
        'upload_id' => structureCheckToken($this->user, 'employees.csv', implode("\n", $lines)),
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
            'upload_id' => structureCheckToken($this->user, "employees-{$i}.csv", $header),
        ])->assertOk();
    }

    $this->postJson('/api/employees/import/structure-check', [
        'upload_id' => structureCheckToken($this->user, 'employees-11.csv', $header),
    ])->assertStatus(429);
});
