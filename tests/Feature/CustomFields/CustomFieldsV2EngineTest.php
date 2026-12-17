<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\CrmLead;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomFieldDefinition;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\ProductionOrder;
use App\Models\Project;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('custom-fields');

beforeEach(function (): void {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    config()->set('filesystems.export_disk', 'local');
    Storage::fake('local');
});

/**
 * @param  list<string>  $permissions
 */
function cfv2User(Company $company, ?Branch $branch, array $permissions): User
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

/** @return list<string> */
function cfv2ValuePermissions(): array
{
    return ['custom_field', 'custom_field.value.view', 'custom_field.value.edit'];
}

/** @return list<string> */
function cfv2DefinitionPermissions(): array
{
    return ['custom_field', 'custom_field.definition.create', 'custom_field.definition.edit'];
}

function cfv2Csv(array $headers, array $rows): string
{
    $handle = fopen('php://temp', 'r+');
    fputcsv($handle, $headers);

    foreach ($rows as $row) {
        fputcsv($handle, array_map(fn ($cell): string => (string) ($cell ?? ''), $row));
    }

    rewind($handle);
    $csv = stream_get_contents($handle);
    fclose($handle);

    return (string) $csv;
}

function cfv2Token(User $owner, string $content): string
{
    return completedChunkedUpload($owner, 'import_spreadsheet', 'import.csv', 'text/plain', $content)->id;
}

/**
 * @param  array<string, mixed>  $overrides
 */
function cfv2Definition(Company $company, string $entity, string $type, string $code, array $overrides = []): CustomFieldDefinition
{
    return CustomFieldDefinition::factory()->create(array_merge([
        'company_id' => $company->id,
        'entity' => $entity,
        'code' => $code,
        'type' => $type,
        'options' => null,
        'validation' => null,
        'visibility_rule' => null,
        'required' => false,
        'is_active' => true,
    ], $overrides));
}

describe('enam entity baru dan keamanan cabang company-wide', function () {
    test('PUT/GET nilai berfungsi untuk customer_invoices, supplier_bills, projects, production_orders, crm_leads, journal_entries', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = cfv2User($company, $branch, [...cfv2ValuePermissions(), 'view_all_branches']);
        Sanctum::actingAs($user);

        $records = [
            'customer_invoices' => CustomerInvoice::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
            'supplier_bills' => SupplierBill::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
            'projects' => Project::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
            'production_orders' => ProductionOrder::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
            'crm_leads' => CrmLead::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
            'journal_entries' => JournalEntry::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]),
        ];

        foreach ($records as $entity => $record) {
            cfv2Definition($company, $entity, 'text', 'catatan');

            putJson("/api/custom-field-values/{$entity}/{$record->id}", [
                'values' => [['code' => 'catatan', 'value' => 'Nilai ' . $entity]],
            ])->assertOk()->assertJsonPath('data.values.catatan', 'Nilai ' . $entity);

            getJson("/api/custom-field-values/{$entity}/{$record->id}")
                ->assertOk()
                ->assertJsonPath('data.values.catatan', 'Nilai ' . $entity);
        }
    });

    test('record branch_id NULL ditolak 404 untuk pengguna terbatas cabang dan diizinkan untuk view_all_branches', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $restricted = cfv2User($company, $branch, cfv2ValuePermissions());
        $wide = cfv2User($company, $branch, [...cfv2ValuePermissions(), 'view_all_branches']);

        $journal = JournalEntry::factory()->create(['branch_id' => null, 'company_id' => $company->id]);
        $production = ProductionOrder::factory()->create(['branch_id' => null, 'company_id' => $company->id]);

        cfv2Definition($company, 'journal_entries', 'text', 'memo');
        cfv2Definition($company, 'production_orders', 'text', 'memo');

        Sanctum::actingAs($restricted);

        foreach (['journal_entries' => $journal, 'production_orders' => $production] as $entity => $record) {
            getJson("/api/custom-field-values/{$entity}/{$record->id}")->assertNotFound();
            putJson("/api/custom-field-values/{$entity}/{$record->id}", [
                'values' => [['code' => 'memo', 'value' => 'rahasia']],
            ])->assertNotFound();
        }

        Sanctum::actingAs($wide);

        foreach (['journal_entries' => $journal, 'production_orders' => $production] as $entity => $record) {
            putJson("/api/custom-field-values/{$entity}/{$record->id}", [
                'values' => [['code' => 'memo', 'value' => 'company wide']],
            ])->assertOk()->assertJsonPath('data.values.memo', 'company wide');
        }
    });
});

describe('TYPE_RELATION tenant/branch check', function () {
    test('menolak target relasi milik perusahaan lain atau cabang yang tidak diizinkan dengan 422', function () {
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $other = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $other->id]);

        $customer = Customer::factory()->create(['branch_id' => $branchA->id]);
        $foreignSupplier = Supplier::factory()->create(['branch_id' => $otherBranch->id]);
        $otherBranchSupplier = Supplier::factory()->create(['branch_id' => $branchB->id]);
        $visibleSupplier = Supplier::factory()->create(['branch_id' => $branchA->id]);

        cfv2Definition($company, 'customers', 'relation', 'supplier_ref', [
            'options' => ['entity' => 'suppliers'],
        ]);

        Sanctum::actingAs(cfv2User($company, $branchA, cfv2ValuePermissions()));

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'supplier_ref', 'value' => $foreignSupplier->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['values.supplier_ref']);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'supplier_ref', 'value' => $otherBranchSupplier->id]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['values.supplier_ref']);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'supplier_ref', 'value' => $visibleSupplier->id]],
        ])->assertOk()->assertJsonPath('data.values.supplier_ref', $visibleSupplier->id);
    });
});

describe('TYPE_MULTI_SELECT', function () {
    test('menyimpan array unik, menolak duplikat/opsi asing, dan mendukung impor pipa', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = cfv2User($company, $branch, [...cfv2ValuePermissions(), ...cfv2DefinitionPermissions(), 'view_all_branches']);
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs($user);

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers',
            'code' => 'tags',
            'label' => 'Tag',
            'type' => 'multi_select',
            'options' => ['values' => ['A', 'B', 'C']],
        ])->assertCreated()->assertJsonPath('data.visibility_rule', null);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'tags', 'value' => ['A', 'C']]],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.tags', ['A', 'C']);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'tags', 'value' => ['A', 'A']]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['values.tags']);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'tags', 'value' => ['Z']]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['values.tags']);

        $second = Customer::factory()->create(['branch_id' => $branch->id]);

        postJson('/api/custom-field-values/import', [
            'upload_id' => cfv2Token($user, cfv2Csv(
                ['entity', 'entity_id', 'code', 'value'],
                [['customers', $second->id, 'tags', 'B|C']],
            )),
        ])->assertOk()->assertJson(['saved' => 1]);

        getJson("/api/custom-field-values/customers/{$second->id}")
            ->assertOk()
            ->assertJsonPath('data.values.tags', ['B', 'C']);

        getJson('/api/custom-field-values/export?entity=customers')->assertOk();
    });
});

describe('TYPE_LOOKUP', function () {
    test('menolak atribut terlarang, menyelesaikan nama target, dan menutupi target lintas cabang', function () {
        $company = Company::factory()->create();
        $branchA = Branch::factory()->create(['company_id' => $company->id]);
        $branchB = Branch::factory()->create(['company_id' => $company->id]);
        $admin = cfv2User($company, $branchA, [...cfv2ValuePermissions(), ...cfv2DefinitionPermissions(), 'view_all_branches']);
        $reader = cfv2User($company, $branchA, cfv2ValuePermissions());
        $customer = Customer::factory()->create(['branch_id' => $branchA->id]);
        $visible = Supplier::factory()->create(['branch_id' => $branchA->id, 'name' => 'PT Sumber Makmur']);
        $hidden = Supplier::factory()->create(['branch_id' => $branchB->id, 'name' => 'PT Cabang Lain']);
        Sanctum::actingAs($admin);

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers',
            'code' => 'supplier_ref',
            'label' => 'Pemasok',
            'type' => 'relation',
            'options' => ['entity' => 'suppliers'],
        ])->assertCreated();

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers',
            'code' => 'supplier_npwp',
            'label' => 'NPWP Pemasok',
            'type' => 'lookup',
            'options' => ['source_field_code' => 'supplier_ref', 'target_attribute' => 'npwp_16'],
        ])->assertUnprocessable()->assertJsonPath('error_code', 'custom_fields.disallowed_lookup_attribute');

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers',
            'code' => 'supplier_name',
            'label' => 'Nama Pemasok',
            'type' => 'lookup',
            'options' => ['source_field_code' => 'supplier_ref', 'target_attribute' => 'name'],
        ])->assertCreated();

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'supplier_ref', 'value' => $visible->id]],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.supplier_name', 'PT Sumber Makmur');

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'supplier_ref', 'value' => $hidden->id]],
        ])->assertOk();

        Sanctum::actingAs($reader);

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.supplier_name', null);
    });
});

describe('TYPE_CALCULATED dan DAG', function () {
    test('menghitung formula BCMath, null untuk pembagian nol/overflow, dan menolak tulis langsung', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = cfv2User($company, $branch, [...cfv2ValuePermissions(), ...cfv2DefinitionPermissions(), 'view_all_branches']);
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs($user);

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'harga', 'label' => 'Harga', 'type' => 'decimal',
            'options' => [], 'validation' => ['decimal_places' => 2],
        ])->assertCreated();
        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'qty', 'label' => 'Qty', 'type' => 'number',
        ])->assertCreated();
        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'total', 'label' => 'Total', 'type' => 'calculated',
            'options' => ['formula' => 'ROUND({harga} * {qty}, 2)', 'scale' => 2],
        ])->assertCreated()->assertJsonPath('data.visibility_rule', null);

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [
                ['code' => 'harga', 'value' => '12.50'],
                ['code' => 'qty', 'value' => 3],
            ],
        ])->assertOk();

        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.total', '37.50');

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'total', 'value' => '1.00']],
        ])->assertUnprocessable()->assertJsonPath('error_code', 'custom_fields.read_only_derived_field');

        cfv2Definition($company, 'customers', 'calculated', 'rasio', [
            'options' => ['formula' => '{harga} / {qty}', 'scale' => 2],
        ]);
        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'qty', 'value' => 0]],
        ])->assertOk();
        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.rasio', null);

        cfv2Definition($company, 'customers', 'number', 'besar', []);
        cfv2Definition($company, 'customers', 'calculated', 'melimpah', [
            'options' => ['formula' => '{besar} * {besar}', 'scale' => 2],
        ]);
        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'besar', 'value' => 999999999999]],
        ])->assertOk();
        getJson("/api/custom-field-values/customers/{$customer->id}")
            ->assertOk()
            ->assertJsonPath('data.values.melimpah', null);
    });

    test('formula host attribute dan DAG cycle/invalid formula ditolak 422', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = cfv2User($company, $branch, [...cfv2ValuePermissions(), ...cfv2DefinitionPermissions(), 'view_all_branches']);
        $order = ProductionOrder::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'quantity' => 10,
        ]);
        Sanctum::actingAs($user);

        postJson('/api/custom-field-definitions', [
            'entity' => 'production_orders', 'code' => 'double_qty', 'label' => 'Qty x2',
            'type' => 'calculated', 'options' => ['formula' => '{quantity} * 2', 'scale' => 2],
        ])->assertCreated();

        getJson("/api/custom-field-values/production_orders/{$order->id}")
            ->assertOk()
            ->assertJsonPath('data.values.double_qty', '20.00');

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'bad_formula', 'label' => 'Bad',
            'type' => 'calculated', 'options' => ['formula' => '1 +'],
        ])->assertUnprocessable()->assertJsonPath('error_code', 'custom_fields.invalid_formula');

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'a_cycle', 'label' => 'A',
            'type' => 'calculated', 'options' => ['formula' => '{b_cycle} + 1'],
        ])->assertCreated();

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'b_cycle', 'label' => 'B',
            'type' => 'calculated', 'options' => ['formula' => '{a_cycle} + 1'],
        ])->assertUnprocessable()->assertJsonPath('error_code', 'custom_fields.circular_dependency');
    });
});

describe('visibility_rule', function () {
    test('required tidak gagal saat aturan false pada API dan impor spreadsheet', function () {
        $company = Company::factory()->create();
        $branch = Branch::factory()->create(['company_id' => $company->id]);
        $user = cfv2User($company, $branch, [...cfv2ValuePermissions(), ...cfv2DefinitionPermissions(), 'view_all_branches']);
        $customer = Customer::factory()->create(['branch_id' => $branch->id]);
        $imported = Customer::factory()->create(['branch_id' => $branch->id]);
        Sanctum::actingAs($user);

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'mode', 'label' => 'Mode', 'type' => 'select',
            'options' => ['values' => ['draft', 'final']],
        ])->assertCreated();

        postJson('/api/custom-field-definitions', [
            'entity' => 'customers', 'code' => 'note', 'label' => 'Catatan', 'type' => 'text',
            'required' => true,
            'visibility_rule' => ['field_code' => 'mode', 'operator' => 'eq', 'value' => 'final'],
        ])->assertCreated()
            ->assertJsonPath('data.visibility_rule.field_code', 'mode')
            ->assertJsonPath('data.visibility_rule.operator', 'eq');

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [
                ['code' => 'mode', 'value' => 'draft'],
                ['code' => 'note', 'value' => null],
            ],
        ])->assertOk();

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'mode', 'value' => 'final']],
        ])->assertOk();

        putJson("/api/custom-field-values/customers/{$customer->id}", [
            'values' => [['code' => 'note', 'value' => null]],
        ])->assertUnprocessable()->assertJsonValidationErrors(['values.note']);

        putJson("/api/custom-field-values/customers/{$imported->id}", [
            'values' => [['code' => 'mode', 'value' => 'draft']],
        ])->assertOk();

        postJson('/api/custom-field-values/import', [
            'upload_id' => cfv2Token($user, cfv2Csv(
                ['entity', 'entity_id', 'code', 'value'],
                [['customers', $imported->id, 'note', '']],
            )),
        ])->assertOk()->assertJson(['saved' => 1])->assertJsonCount(0, 'errors');
    });
});
