<?php

use App\Models\Branch;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('employees');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    // Create user with necessary permissions using the helper function
    $this->user = createTestUserWithPermissions(['employee', 'employee.create']);
    $this->actingAs($this->user);

    $this->department = Department::factory()->create(['name' => 'IT']);
    $this->position = Position::factory()->create(['name' => 'Developer']);
    $this->branch = Branch::factory()->create(['name' => 'Head Office']);
});

/**
 * Impor lewat chunk upload: CSV dijadikan token completed milik pengguna, lalu dikirim sebagai upload_id.
 */
function employeeImportToken(User $owner, string $name, string $csvContent): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', $name, 'text/plain', $csvContent)->id;
}

test('can import employees from csv file', function () {
    // Header + 1 row
    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-001,John Doe,john@example.com,08123456789,IT,Developer,Head Office,10000000,2023-01-01,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'upload_id' => employeeImportToken($this->user, 'employees.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('employees', [
        'email' => 'john@example.com',
    ]);

    $this->assertDatabaseHas('employments', [
        'department_id' => $this->department->id,
        'position_id' => $this->position->id,
        'branch_id' => $this->branch->id,
    ]);
})->group('employees');

test('returns validation errors for invalid rows', function () {
    // Row 1: Valid
    // Row 2: Missing email
    // Row 3: Invalid Date
    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-002,Valid User,valid@example.com,0812345,IT,Developer,Head Office,5000000,2023-01-01,regular',
        'EMP-003,No Email,,0812345,IT,Developer,Head Office,5000000,2023-01-01,regular',
        'EMP-004,Invalid Date,inv@example.com,0812345,IT,Developer,Head Office,5000000,not-a-date,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'upload_id' => employeeImportToken($this->user, 'employees_invalid.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
        ]);

    $this->assertCount(2, $response->json('errors'));

    // Check specific errors
    $errors = collect($response->json('errors'));
    $this->assertTrue(
        $errors->contains(fn ($e) => $e['row'] == 3 && $e['field'] == 'Validation')
    ); // Row 3 is "No Email" (Header=1, Valid=2, NoEmail=3)
    $this->assertTrue(
        $errors->contains(fn ($e) => $e['row'] == 4 && $e['field'] == 'Validation')
    ); // Row 4 is "Invalid Date"
})->group('employees');

test('returns errors for unknown foreign keys', function () {
    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-005,Unknown Dept,test@example.com,0812345,Unknown,Developer,Head Office,5000000,2023-01-01,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'upload_id' => employeeImportToken($this->user, 'employees_fk.csv', $csvContent),
    ]);

    $response->assertStatus(200);
    $errors = collect($response->json('errors'));

    $this->assertTrue(
        $errors->contains(fn ($e) => $e['field'] == 'department' && str_contains($e['message'], 'Unknown'))
    );
})->group('employees');

test('skips/upserts existing email', function () {
    // Create existing employee
    Employee::factory()->create([
        'email' => 'exist@example.com',
        'name' => 'Old Name',
    ]);

    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-123,New Name,exist@example.com,0812345,IT,Developer,Head Office,9000000,2023-01-01,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'upload_id' => employeeImportToken($this->user, 'employees_upsert.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1, // Upsert counts as imported/processed
            'errors' => [],
        ]);

    // Assert data updated
    $this->assertDatabaseHas('employees', [
        'email' => 'exist@example.com',
        'name' => 'New Name',
    ]);
})->group('employees');

test('reports duplicate email within one file instead of overwriting', function () {
    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-010,First Person,dup@example.com,0812345,IT,Developer,Head Office,5000000,2023-01-01,regular',
        'EMP-011,Second Person,dup@example.com,0812345,IT,Developer,Head Office,6000000,2023-01-01,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'upload_id' => employeeImportToken($this->user, 'employees_dup.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors)->toHaveCount(1);
    expect($errors->first())->toMatchArray(['row' => 3, 'field' => 'Duplicate']);

    $this->assertDatabaseHas('employees', [
        'email' => 'dup@example.com',
        'name' => 'First Person',
    ]);
})->group('employees');

test('rejects a legacy multipart file without upload_id', function () {
    $csvContent = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-020,Legacy Person,legacy@example.com,0812345,IT,Developer,Head Office,5000000,2023-01-01,regular',
    ]);

    $response = $this->postJson('/api/employees/import', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', $csvContent),
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);

    $this->assertDatabaseMissing('employees', ['email' => 'legacy@example.com']);
})->group('employees');
