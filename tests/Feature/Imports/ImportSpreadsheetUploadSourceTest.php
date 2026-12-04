<?php

use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('import');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    $this->user = createTestUserWithPermissions(['employee', 'employee.create', 'supplier', 'supplier.create']);
    Sanctum::actingAs($this->user, ['*']);
});

/**
 * CSV karyawan minimal yang valid untuk ImportEmployeesAction. Dibuat per test agar mandiri.
 */
function importSourceEmployeeCsv(string $employeeId, string $email): string
{
    Department::factory()->create(['name' => 'IT']);
    Position::factory()->create(['name' => 'Developer']);
    Branch::factory()->create(['name' => 'Head Office']);

    return implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        "{$employeeId},Upload Person,{$email},08123456789,IT,Developer,Head Office,10000000,2023-01-01,regular",
    ]);
}

test('import accepts a completed upload_id and imports the rows', function () {
    $csv = importSourceEmployeeCsv('EMP-100', 'token@example.com');
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertOk();

    expect(Employee::query()->where('email', 'token@example.com')->exists())->toBeTrue();
});

test('import with upload_id consumes the token and the promoted file is removed', function () {
    $csv = importSourceEmployeeCsv('EMP-101', 'consume@example.com');
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', ['upload_id' => $token->id])->assertOk();

    expect($token->fresh()->used_at)->not->toBeNull();
    expect(Storage::disk('local')->allFiles('imports/spreadsheets'))->toBe([]);
});

test('import rejects an upload_id that does not exist', function () {
    postJson('/api/employees/import', ['upload_id' => '01JABCDEFGHJKMNPQRSTVWXYZ0'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('import rejects an upload_id that is not completed', function () {
    $token = ChunkedUpload::factory()->create([
        'user_id' => $this->user->id,
        'purpose' => 'import_spreadsheet',
        'status' => ChunkedUpload::STATUS_UPLOADING,
    ]);

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('import rejects an expired upload_id', function () {
    $csv = importSourceEmployeeCsv('EMP-102', 'expired@example.com');
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);
    $token->update(['expires_at' => now()->subMinute()]);

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('import rejects an upload_id owned by another user', function () {
    $other = User::factory()->create();
    $csv = importSourceEmployeeCsv('EMP-103', 'other@example.com');
    $token = completedChunkedUpload($other, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);

    expect(Employee::query()->where('email', 'other@example.com')->exists())->toBeFalse();
});

test('import rejects an upload_id with a different purpose', function () {
    $csv = importSourceEmployeeCsv('EMP-104', 'purpose@example.com');
    $token = completedChunkedUpload($this->user, 'company_logo', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('import rejects an upload_id that was already consumed', function () {
    $csv = importSourceEmployeeCsv('EMP-105', 'replay2@example.com');
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', ['upload_id' => $token->id])->assertOk();

    postJson('/api/employees/import', ['upload_id' => $token->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('import with both file and upload_id returns 422', function () {
    $csv = importSourceEmployeeCsv('EMP-106', 'both@example.com');
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import', [
        'file' => UploadedFile::fake()->createWithContent('employees.csv', $csv),
        'upload_id' => $token->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['upload_id']);

    expect($token->fresh()->used_at)->toBeNull();
});

test('import with neither file nor upload_id returns 422', function () {
    postJson('/api/employees/import', [])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['file']);
});

test('import with upload_id never accepts a file whose MIME failed the whitelist at complete', function () {
    $init = postJson('/api/uploads', [
        'purpose' => 'import_spreadsheet',
        'file_name' => 'data.xlsx',
        'file_size' => 8,
    ])->assertCreated();
    $uploadId = $init->json('data.upload_id');

    putJson("/api/uploads/{$uploadId}/chunks/0", [
        'chunk' => UploadedFile::fake()->createWithContent('chunk-0', "\x89PNG\r\n\x1a\n"),
    ])->assertOk();

    postJson("/api/uploads/{$uploadId}/complete")->assertUnprocessable();

    postJson('/api/employees/import', ['upload_id' => $uploadId])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['upload_id']);
});

test('structure check accepts upload_id and does not consume the token', function () {
    $csv = implode("\n", [
        'employee_id,name,email,phone,department,position,branch,salary,hire_date,employment_status',
        'EMP-107,Check Person,check@example.com,08123456789,IT,Developer,Head Office,10000000,2023-01-01,regular',
    ]);
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'employees.csv', 'text/plain', $csv);

    postJson('/api/employees/import/structure-check', ['upload_id' => $token->id])
        ->assertOk();

    expect($token->fresh()->used_at)->toBeNull();
});

test('supplier import accepts upload_id and imports the rows', function () {
    SupplierCategory::factory()->create(['name' => 'IT Equipment']);
    Branch::factory()->create(['name' => 'Head Office']);
    $csv = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'Token Supplier,supplier-token@example.com,08123456789,Jl. Contoh 1,Head Office,IT Equipment,active',
    ]);
    $token = completedChunkedUpload($this->user, 'import_spreadsheet', 'suppliers.csv', 'text/plain', $csv);

    postJson('/api/suppliers/import', ['upload_id' => $token->id])
        ->assertOk()
        ->assertJson(['imported' => 1, 'skipped' => 0, 'errors' => []]);

    expect(Supplier::query()->where('email', 'supplier-token@example.com')->exists())->toBeTrue();
});
