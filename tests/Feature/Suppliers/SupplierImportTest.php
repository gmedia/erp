<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Supplier;
use App\Models\SupplierCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('suppliers');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    // Create user with necessary permissions
    $this->user = createTestUserWithPermissions(['supplier', 'supplier.create']);
    $this->actingAs($this->user);

    $this->category = SupplierCategory::factory()->create(['name' => 'IT Equipment']);
    $this->branch = Branch::factory()->create(['name' => 'Head Office']);
});

/**
 * Impor lewat chunk upload: CSV dijadikan token completed milik pengguna, lalu dikirim sebagai upload_id.
 */
function supplierImportToken(User $owner, string $name, string $csvContent): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', $name, 'text/plain', $csvContent)->id;
}

test('can import suppliers from csv file', function () {
    // Header + 1 row
    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'Tech Supplier,tech@example.com,08123456789,123 Main St,Head Office,IT Equipment,active',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('suppliers', [
        'name' => 'Tech Supplier',
        'email' => 'tech@example.com',
        'category_id' => $this->category->id,
        'branch_id' => $this->branch->id,
    ]);
})->group('suppliers');

test('returns validation errors for invalid rows', function () {
    // Row 1: Valid
    // Row 2: Missing name
    // Row 3: Invalid status
    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'Valid Supplier,valid@example.com,0812345,123 St,Head Office,IT Equipment,active',
        ',no_name@example.com,0812345,123 St,Head Office,IT Equipment,active',
        'Invalid Status Supplier,inv@example.com,0812345,123 St,Head Office,IT Equipment,invalid_status',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers_invalid.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
        ]);

    $this->assertCount(2, $response->json('errors'));

    $errors = collect($response->json('errors'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 3 && $e['field'] == 'Validation'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 4 && $e['field'] == 'Validation'));
})->group('suppliers');

test('returns errors for unknown foreign keys', function () {
    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'Supplier A,test@example.com,0812345,123 St,Head Office,Unknown Category,active',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers_fk.csv', $csvContent),
    ]);

    $response->assertStatus(200);
    $errors = collect($response->json('errors'));

    $this->assertTrue(
        $errors->contains(fn ($e) => $e['field'] == 'category' && str_contains($e['message'], 'Unknown'))
    );
})->group('suppliers');

test('skips/upserts existing supplier by email', function () {
    Supplier::factory()->create([
        'email' => 'exist@example.com',
        'name' => 'Old Name',
        'status' => 'inactive',
    ]);

    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'New Name,exist@example.com,0812345,123 St,Head Office,IT Equipment,active',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers_upsert.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('suppliers', [
        'email' => 'exist@example.com',
        'name' => 'New Name',
        'status' => 'active',
    ]);
})->group('suppliers');

test('upserts existing supplier by name if email is absent', function () {
    Supplier::factory()->create([
        'email' => null,
        'name' => 'Unique Supplier Name',
        'status' => 'inactive',
    ]);

    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'Unique Supplier Name,,0812345,123 St,Head Office,IT Equipment,active',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers_upsert_name.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('suppliers', [
        'name' => 'Unique Supplier Name',
        'status' => 'active',
    ]);
})->group('suppliers');

test('reports duplicate identity key within one file instead of overwriting', function () {
    $csvContent = implode("\n", [
        'name,email,phone,address,branch,category,status',
        'First Supplier,dup@example.com,0812345,123 St,Head Office,IT Equipment,active',
        'Second Supplier,dup@example.com,0899999,456 St,Head Office,IT Equipment,inactive',
    ]);

    $response = $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($this->user, 'suppliers_dup.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors)->toHaveCount(1);
    expect($errors->first())->toMatchArray(['row' => 3, 'field' => 'Duplicate']);

    $this->assertDatabaseHas('suppliers', [
        'email' => 'dup@example.com',
        'name' => 'First Supplier',
        'status' => 'active',
    ]);
})->group('suppliers');

test('rejects a legacy multipart file without upload_id', function () {
    $response = $this->postJson('/api/suppliers/import', [
        'file' => UploadedFile::fake()->create('document.pdf', 100),
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);
})->group('suppliers');

test('import never touches a supplier of another company with the same email or name', function (?string $email) {
    $foreign = Supplier::factory()->create(['email' => $email, 'name' => 'CV Sumber Makmur', 'phone' => '0215550001']);
    $company = Company::factory()->create();
    $user = createCompanyUser($company, ['supplier', 'supplier.create']);
    $this->actingAs($user);
    $import = fn (string $phone) => $this->postJson('/api/suppliers/import', [
        'upload_id' => supplierImportToken($user, 'suppliers.csv', implode("\n", [
            'name,email,phone,address,branch,category,status',
            "CV Sumber Makmur,{$email},{$phone},Jl. Merdeka No. 10,,IT Equipment,active",
        ])),
    ])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    $import('0315550002');
    $import('0315550003');

    expect($foreign->fresh()->only(['phone', 'company_id']))->toBe(['phone' => '0215550001', 'company_id' => $foreign->company_id])
        ->and(Supplier::query()->where('company_id', $company->id)->get(['email', 'phone'])->toArray())
        ->toBe([['email' => $email, 'phone' => '0315550003']]);
})->with(['email' => 'penjualan@perusahaan.contoh', 'nama tanpa email' => null]);
