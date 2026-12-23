<?php

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\AssetLocation;
use App\Models\AssetModel;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('assets');

beforeEach(function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');

    // Create user with necessary permissions
    $this->user = createTestUserWithPermissions(['asset', 'asset.create']);
    Sanctum::actingAs($this->user, ['*']);

    $this->category = AssetCategory::factory()->create(['name' => 'IT Equipment']);
    $this->model = AssetModel::factory()->create([
        'model_name' => 'MacBook Pro',
        'asset_category_id' => $this->category->id,
    ]);
    $this->branch = Branch::factory()->create(['name' => 'Head Office']);
    $this->location = AssetLocation::factory()->create(['name' => 'Room 101', 'branch_id' => $this->branch->id]);
    $this->department = Department::factory()->create(['name' => 'IT Support']);
    $this->employee = Employee::factory()->create(['name' => 'John Doe']);
    $this->supplier = Supplier::factory()->create(['name' => 'Apple Store']);

    $this->csvHeader = implode('', [
        'asset_code,name,asset_category,asset_model,branch,location,department,employee,supplier,',
        'serial_number,barcode,purchase_date,purchase_cost,currency,warranty_end_date,status,condition,notes',
    ]);

    $this->csvRowValid = implode('', [
        'AST-001,Laptop Mac,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
        'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
    ]);
});

/**
 * Impor lewat chunk upload: CSV dijadikan token completed milik pengguna, lalu dikirim sebagai upload_id.
 */
function assetImportToken(User $owner, string $name, string $csvContent): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', $name, 'text/plain', $csvContent)->id;
}

test('can import assets from csv file', function () {
    // Header + 1 row
    $csvContent = implode("\n", [
        $this->csvHeader,
        $this->csvRowValid,
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 0,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-001',
        'name' => 'Laptop Mac',
        'asset_category_id' => $this->category->id,
        'asset_model_id' => $this->model->id,
        'branch_id' => $this->branch->id,
        'status' => 'active',
        'condition' => 'good',
    ]);
})->group('assets');

test('returns validation errors for invalid rows', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        str_replace('AST-001', 'AST-002', $this->csvRowValid),
        implode('', [
            ',No Code,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
        implode('', [
            'AST-004,Invalid Status,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,invalid_status,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_invalid.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 2,
        ]);

    $this->assertCount(2, $response->json('errors'));

    $errors = collect($response->json('errors'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 3 && $e['field'] == 'Validation'));
    $this->assertTrue($errors->contains(fn ($e) => $e['row'] == 4 && $e['field'] == 'Validation'));
})->group('assets');

test('returns errors for unknown foreign keys', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        implode('', [
            'AST-005,Laptop Mac,Unknown Category,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_fk.csv', $csvContent),
    ]);

    $response->assertStatus(200);
    $errors = collect($response->json('errors'));

    $this->assertTrue($errors->contains(
        fn ($e) => $e['field'] == 'asset_category' && str_contains($e['message'], 'not found')
    ));
})->group('assets');

test('upserts existing asset by asset code', function () {
    Asset::factory()->create([
        'asset_code' => 'AST-EXIST',
        'name' => 'Old Name',
        'status' => 'draft',
    ]);

    $csvContent = implode("\n", [
        $this->csvHeader,
        implode('', [
            'AST-EXIST,New Name,IT Equipment,MacBook Pro,Head Office,Room 101,IT Support,John Doe,',
            'Apple Store,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,Good condition',
        ]),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_upsert.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'errors' => [],
        ]);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-EXIST',
        'name' => 'New Name',
        'status' => 'active',
    ]);
})->group('assets');

test('reports duplicate asset code within one file instead of overwriting', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        $this->csvRowValid,
        str_replace('Laptop Mac', 'Second Laptop', $this->csvRowValid),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_dup.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 1,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors)->toHaveCount(1);
    expect($errors->first())->toMatchArray(['row' => 3, 'field' => 'Duplicate']);

    $this->assertDatabaseHas('assets', [
        'asset_code' => 'AST-001',
        'name' => 'Laptop Mac',
    ]);
})->group('assets');

test('rejects a legacy multipart file without upload_id', function () {
    $response = $this->postJson('/api/assets/import', [
        'file' => UploadedFile::fake()->create('document.pdf', 100),
    ]);

    $response->assertStatus(422)
        ->assertJsonValidationErrors(['upload_id']);
})->group('assets');

test('rejects rows with unsupported currency', function () {
    $csvContent = implode("\n", [
        $this->csvHeader,
        str_replace(',IDR,', ',USD,', $this->csvRowValid),
    ]);

    $response = $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($this->user, 'assets_usd.csv', $csvContent),
    ]);

    $response->assertStatus(200)
        ->assertJson([
            'imported' => 0,
            'skipped' => 1,
        ]);

    $errors = collect($response->json('errors'));
    expect($errors->contains(fn ($e) => $e['field'] === 'Validation'))->toBeTrue();
    $this->assertDatabaseMissing('assets', ['asset_code' => 'AST-001']);
})->group('assets');

test('import never touches an asset of another company that uses the same code', function () {
    $foreign = Asset::factory()->create(['asset_code' => 'AST-001', 'barcode' => 'BC123', 'name' => 'Laptop Perusahaan Lain']);
    $company = Company::factory()->create();
    Branch::factory()->create(['name' => 'Kantor Surabaya', 'company_id' => $company->id]);
    $user = createCompanyUser($company, ['asset', 'asset.create']);
    Sanctum::actingAs($user, ['*']);
    $import = fn (string $name) => $this->postJson('/api/assets/import', [
        'upload_id' => assetImportToken($user, 'assets.csv', implode("\n", [
            $this->csvHeader,
            "AST-001,{$name},IT Equipment,MacBook Pro,Kantor Surabaya,,IT Support,,,SN12345,BC123,2023-01-01,15000000,IDR,2024-01-01,active,good,",
        ])),
    ])->assertOk()->assertJson(['imported' => 1, 'errors' => []]);

    $import('Laptop Surabaya');
    $import('Laptop Surabaya Baru');

    expect($foreign->fresh()->only(['name', 'company_id']))->toBe(['name' => 'Laptop Perusahaan Lain', 'company_id' => $foreign->company_id])
        ->and(Asset::query()->where('asset_code', 'AST-001')->where('company_id', $company->id)->pluck('name')->all())->toBe(['Laptop Surabaya Baru'])
        ->and(Asset::query()->where('asset_code', 'AST-001')->count())->toBe(2);
});
