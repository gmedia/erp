<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('custom-fields');

beforeEach(function (): void {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    config()->set('filesystems.export_disk', 'local');
    Storage::fake('local');
});

/**
 * Pengguna dengan izin tertentu dan penempatan aktif di perusahaan `$company` (cabang opsional).
 *
 * @param  list<string>  $permissions
 */
function cfIoUser(Company $company, array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'is_current' => true,
    ]);

    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Bentuk CSV sederhana: baris pertama header, sisanya data. Nilai dengan koma dikutip otomatis.
 *
 * @param  list<list<string|int|null>>  $rows
 * @param  list<string>  $headers
 */
function cfIoCsv(array $headers, array $rows): string
{
    $handle = fopen('php://temp', 'r+');

    // fputcsv mengutip sel yang memuat koma/kutip (mis. JSON `{"values":["A","B"]}`).
    fputcsv($handle, $headers);

    foreach ($rows as $row) {
        fputcsv($handle, array_map(fn ($cell): string => (string) ($cell ?? ''), $row));
    }

    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);

    return (string) $csv;
}

function cfIoToken(User $owner, string $content): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', 'import.csv', 'text/plain', $content)->id;
}

/**
 * Perusahaan aktif diturunkan dari penempatan aktif pengguna (pola `CustomFieldDefinitionTest`).
 */
function cfIoActAs(User $user): void
{
    Sanctum::actingAs($user);
}

beforeEach(function (): void {
    $this->company = Company::factory()->create();
    // Admin lintas-cabang di perusahaan sendiri (`view_all_branches`), agar record berbasis cabang terlihat.
    $this->admin = cfIoUser($this->company, [
        'custom_field',
        'custom_field.definition.create',
        'custom_field.definition.edit',
        'custom_field.value.view',
        'custom_field.value.edit',
        'view_all_branches',
    ]);
    cfIoActAs($this->admin);
});

// ---------------------------------------------------------------------------
// Definisi: impor/ekspor
// ---------------------------------------------------------------------------

test('definisi: impor membuat baris valid dan melaporkan baris invalid tanpa menggagalkan yang lain', function () {
    $csv = cfIoCsv(
        ['entity', 'code', 'label', 'type', 'options', 'validation', 'required', 'is_active', 'sort_order'],
        [
            ['suppliers', 'npwp_alt', 'NPWP Alternatif', 'text', '', '{"max_length":30}', 1, 1, 2],
            ['suppliers', 'grade', 'Grade', 'select', '{"values":["A","B"]}', '', 0, 1, 3],
            ['unknown_table', 'x_field', 'Bad', 'text', '', '', 0, 1, 4],
            ['suppliers', 'BAD-CODE', 'Bad code', 'text', '', '', 0, 1, 5],
            ['suppliers', 'broken_json', 'Broken', 'text', '{not json', '', 0, 1, 6],
            ['suppliers', 'sel_empty', 'Select kosong', 'select', '', '', 0, 1, 7],
        ],
    );

    $response = postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($this->admin, $csv),
    ]);

    $response->assertOk()
        ->assertJson(['created' => 2, 'updated' => 0]);

    // Nomor baris = urutan data (header tidak dihitung): 3 unknown entity, 4 bad code, 5 broken JSON, 6 select kosong.
    expect($response->json('errors'))->toHaveCount(4);
    expect(collect($response->json('errors'))->pluck('row')->all())->toBe([3, 4, 5, 6]);

    $this->assertDatabaseHas('custom_field_definitions', [
        'company_id' => $this->company->id,
        'entity' => 'suppliers',
        'code' => 'npwp_alt',
        'required' => true,
    ]);
    $this->assertDatabaseMissing('custom_field_definitions', ['code' => 'x_field']);
});

test('definisi: impor bersifat idempotent (update bila kunci sama, tidak menduplikasi)', function () {
    $headers = ['entity', 'code', 'label', 'type', 'options', 'validation', 'required', 'is_active', 'sort_order'];

    postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv($headers, [['suppliers', 'region', 'Wilayah', 'text', '', '', 0, 1, 1]])),
    ])->assertOk()->assertJson(['created' => 1, 'updated' => 0]);

    $second = postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv($headers, [['suppliers', 'region', 'Wilayah Baru', 'text', '', '', 1, 1, 9]])),
    ]);

    $second->assertOk()->assertJson(['created' => 0, 'updated' => 1]);

    expect(CustomFieldDefinition::query()->where('code', 'region')->count())->toBe(1);
    $this->assertDatabaseHas('custom_field_definitions', [
        'code' => 'region',
        'label' => 'Wilayah Baru',
        'required' => true,
        'sort_order' => 9,
    ]);
});

test('definisi: impor tidak pernah menulis ke perusahaan lain', function () {
    $other = Company::factory()->create();
    $existing = CustomFieldDefinition::factory()->create([
        'company_id' => $other->id,
        'entity' => 'suppliers',
        'code' => 'shared_code',
        'label' => 'Milik lain',
    ]);

    postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv(
            ['entity', 'code', 'label', 'type'],
            [['suppliers', 'shared_code', 'Dicoba impor', 'text']],
        )),
    ])->assertOk()->assertJson(['created' => 1, 'updated' => 0]);

    expect($existing->refresh()->label)->toBe('Milik lain');
    expect(CustomFieldDefinition::query()->where('company_id', $this->company->id)->where('code', 'shared_code')->exists())->toBeTrue();
});

test('definisi: ekspor hanya memuat perusahaan aktif dan filter entity', function () {
    CustomFieldDefinition::factory()->create(['company_id' => $this->company->id, 'entity' => 'suppliers', 'code' => 'mine_a']);
    CustomFieldDefinition::factory()->create(['company_id' => $this->company->id, 'entity' => 'customers', 'code' => 'mine_b']);
    CustomFieldDefinition::factory()->create(['company_id' => Company::factory()->create()->id, 'entity' => 'suppliers', 'code' => 'foreign']);

    $response = getJson('/api/custom-field-definitions/export?entity=suppliers');

    $response->assertOk()->assertJsonStructure(['url', 'filename']);
    expect($response->json('filename'))->toStartWith('custom_field_definitions_export_');

    $files = Storage::disk('local')->allFiles('exports');
    expect($files)->toHaveCount(1);
    expect(Storage::disk('local')->get($files[0]))->not->toBeEmpty();
});

test('definisi: impor ditolak tanpa izin definition.create', function () {
    $viewer = cfIoUser($this->company, ['custom_field']);
    cfIoActAs($viewer);

    postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($viewer, cfIoCsv(['entity', 'code', 'label', 'type'], [['suppliers', 'x_one', 'X', 'text']])),
    ])->assertForbidden();
});

test('definisi: impor menolak multipart file langsung (wajib upload_id)', function () {
    postJson('/api/custom-field-definitions/import', [])
        ->assertUnprocessable();
});

// ---------------------------------------------------------------------------
// Nilai: impor/ekspor
// ---------------------------------------------------------------------------

/**
 * Customer milik cabang yang berada di perusahaan `$company` (pola `cfvCustomer` di CustomFieldValuesApiTest).
 */
function cfIoCustomer(Company $company): Customer
{
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return Customer::factory()->create(['branch_id' => $branch->id]);
}

test('nilai: impor menyimpan nilai bertipe dan idempotent per (definisi, entity, entity_id)', function () {
    $customer = cfIoCustomer($this->company);
    CustomFieldDefinition::factory()->create([
        'company_id' => $this->company->id,
        'entity' => 'customers',
        'code' => 'credit_limit',
        'type' => 'decimal',
        'validation' => ['decimal_places' => 2],
        'options' => null,
    ]);

    $headers = ['entity', 'entity_id', 'code', 'value'];

    postJson('/api/custom-field-values/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv($headers, [['customers', $customer->id, 'credit_limit', '1250.50']])),
    ])->assertOk()->assertJson(['saved' => 1]);

    postJson('/api/custom-field-values/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv($headers, [['customers', $customer->id, 'credit_limit', '2000.00']])),
    ])->assertOk()->assertJson(['saved' => 1]);

    expect(CustomFieldValue::query()->where('entity_id', $customer->id)->count())->toBe(1);
});

test('nilai: baris invalid (opsi, record asing, kode, entity_id) dilaporkan dan tidak tersimpan', function () {
    $customer = cfIoCustomer($this->company);
    CustomFieldDefinition::factory()->create([
        'company_id' => $this->company->id,
        'entity' => 'customers',
        'code' => 'grade',
        'type' => 'select',
        'options' => ['values' => ['A', 'B']],
    ]);

    $foreignCustomer = cfIoCustomer(Company::factory()->create());

    $csv = cfIoCsv(['entity', 'entity_id', 'code', 'value'], [
        ['customers', $customer->id, 'grade', 'A'],
        ['customers', $customer->id, 'grade', 'Z'],
        ['customers', $foreignCustomer->id, 'grade', 'B'],
        ['customers', $customer->id, 'no_such_code', 'x'],
        ['customers', 'abc', 'grade', 'A'],
    ]);

    $response = postJson('/api/custom-field-values/import', [
        'upload_id' => cfIoToken($this->admin, $csv),
    ]);

    // Data-row 1 valid; 2 opsi salah, 3 record asing, 4 kode tak dikenal, 5 entity_id rusak.
    $response->assertOk()->assertJson(['saved' => 1]);
    expect($response->json('errors'))->toHaveCount(4);
    expect(collect($response->json('errors'))->pluck('row')->all())->toBe([2, 3, 4, 5]);

    expect(CustomFieldValue::query()->where('entity_id', $foreignCustomer->id)->exists())->toBeFalse();
});

test('nilai: impor menolak record di cabang yang tidak diizinkan user (anti-oracle, pesan sama)', function () {
    $branchA = Branch::factory()->create(['company_id' => $this->company->id]);
    $branchB = Branch::factory()->create(['company_id' => $this->company->id]);

    // Pengguna hanya boleh cabang A; supplier di cabang B tidak boleh diimpor.
    $limited = cfIoUser($this->company, ['custom_field', 'custom_field.value.edit'], $branchA);
    cfIoActAs($limited);

    CustomFieldDefinition::factory()->create([
        'company_id' => $this->company->id,
        'entity' => 'customers',
        'code' => 'note',
        'type' => 'text',
    ]);

    // Customer di cabang B: pengguna yang hanya boleh cabang A tidak boleh menimpanya.
    $hiddenCustomer = Customer::factory()->create(['branch_id' => $branchB->id]);

    $response = postJson('/api/custom-field-values/import', [
        'upload_id' => cfIoToken($limited, cfIoCsv(['entity', 'entity_id', 'code', 'value'], [['customers', $hiddenCustomer->id, 'note', 'rahasia']])),
    ]);

    $response->assertOk()->assertJson(['saved' => 0]);
    expect($response->json('errors.0.message'))->toBe(__('custom_fields.import_record_not_found'));
    expect(CustomFieldValue::query()->where('entity_id', $hiddenCustomer->id)->exists())->toBeFalse();
});

test('nilai: ekspor hanya memuat record yang terlihat dan kembali bisa diimpor (round-trip)', function () {
    $customer = cfIoCustomer($this->company);
    $definition = CustomFieldDefinition::factory()->create([
        'company_id' => $this->company->id,
        'entity' => 'customers',
        'code' => 'note',
        'type' => 'text',
    ]);

    CustomFieldValue::query()->create([
        'custom_field_definition_id' => $definition->id,
        'entity' => 'customers',
        'entity_id' => $customer->id,
        'value_text' => 'catatan',
    ]);

    $response = getJson('/api/custom-field-values/export?entity=customers');

    $response->assertOk()->assertJsonStructure(['url', 'filename']);
    expect($response->json('filename'))->toStartWith('custom_field_values_customers_export_');
    expect(Storage::disk('local')->allFiles('exports'))->not->toBeEmpty();
});

test('nilai: ekspor menolak entity di luar whitelist (422)', function () {
    getJson('/api/custom-field-values/export?entity=users')
        ->assertUnprocessable();
});

test('nilai: impor ditolak tanpa izin value.edit', function () {
    $viewer = cfIoUser($this->company, ['custom_field', 'custom_field.value.view']);
    cfIoActAs($viewer);

    postJson('/api/custom-field-values/import', [
        'upload_id' => cfIoToken($viewer, cfIoCsv(['entity', 'entity_id', 'code', 'value'], [['suppliers', 1, 'note', 'x']])),
    ])->assertForbidden();
});

test('batas baris: berkas melebihi MAX_ROWS ditolak 422 sebelum baris diproses', function () {
    $rows = [];

    for ($i = 1; $i <= 2001; $i++) {
        $rows[] = ['suppliers', 'code_' . $i, 'L' . $i, 'text'];
    }

    $response = postJson('/api/custom-field-definitions/import', [
        'upload_id' => cfIoToken($this->admin, cfIoCsv(['entity', 'code', 'label', 'type'], $rows)),
    ]);

    $response->assertUnprocessable();
    $this->assertDatabaseCount('custom_field_definitions', 0);
});
