<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const T6B_PR1_PERMISSIONS = [
    'work_center', 'work_center.create', 'work_center.edit', 'work_center.delete',
    'bom_routing', 'bom_routing.create', 'bom_routing.edit', 'bom_routing.delete',
];

function t6bActor(array $extra = [], ?Branch $branch = null): User
{
    $user = createTestUserWithPermissions([...T6B_PR1_PERMISSIONS, ...$extra]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $user->employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
        ]);
    }

    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Perusahaan + cabang deterministik. Perusahaan pertama menjadi default (id terkecil).
 *
 * @return array{company: Company, branch: Branch}
 */
function t6bCompanyBranch(): array
{
    // Migrasi multi-entity membuat satu perusahaan default; seluruh aktor tanpa employment jatuh ke sana.
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first() ?? Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return ['company' => $company, 'branch' => $branch];
}

/**
 * Perusahaan kedua (bukan default) untuk skenario anti-IDOR lintas perusahaan.
 *
 * @return array{company: Company, branch: Branch}
 */
function t6bOtherCompany(): array
{
    $company = Company::factory()->create(['name' => 'Perusahaan Lain', 'is_default' => false]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return ['company' => $company, 'branch' => $branch];
}

/**
 * @return array<string, mixed>
 */
function t6bWorkCenterPayload(array $extra = []): array
{
    return [
        'code' => 'WC-01',
        'name' => 'Perakitan Utama',
        'description' => 'Lini perakitan utama',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '30.00',
        'run_rate_per_hour' => '120.00',
        'overhead_rate_per_hour' => '60.00',
        'is_active' => true,
        ...$extra,
    ];
}

/**
 * BOM aktif dengan satu baris untuk perusahaan tertentu.
 *
 * @return array{header: BomHeader, version: BomVersion, line: BillOfMaterial}
 */
function t6bBom(Company $company, ?Branch $branch = null): array
{
    $finished = Product::factory()->finishedGood()->create();
    $material = Product::factory()->rawMaterial()->create();
    $unit = Unit::factory()->create();

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'status' => BomVersion::STATUS_ACTIVE,
        'standard_batch_size' => '10.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '2',
        'waste_percentage' => '0',
        'unit_id' => $unit->id,
    ]);

    return ['header' => $header, 'version' => $version, 'line' => $line];
}

/**
 * @return array<string, mixed>
 */
function t6bRoutingPayload(int $billOfMaterialId, array $operations, array $extra = []): array
{
    return [
        'bill_of_material_id' => $billOfMaterialId,
        'code' => 'RT-01',
        'name' => 'Routing Utama',
        'is_default' => true,
        'is_active' => true,
        'operations' => $operations,
        ...$extra,
    ];
}

/**
 * @return array<string, mixed>
 */
function t6bOperation(int $workCenterId, int $sequence = 1, array $extra = []): array
{
    return [
        'sequence' => $sequence,
        'work_center_id' => $workCenterId,
        'operation_name' => 'Operasi ' . $sequence,
        'setup_minutes' => '30.00',
        'run_minutes_per_unit' => '1.5000',
        ...$extra,
    ];
}

it('creates and lists work centers with ULID and decimal defaults', function () {
    ['company' => $company, 'branch' => $branch] = t6bCompanyBranch();
    t6bActor();

    $response = postJson('/api/work-centers', t6bWorkCenterPayload(['branch_id' => $branch->id]))->assertCreated();

    $response->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.code', 'WC-01')
        ->assertJsonPath('data.capacity_hours_per_day', '8.00')
        ->assertJsonPath('data.working_days_per_week', 5)
        ->assertJsonPath('data.efficiency_pct', '100.00')
        ->assertJsonPath('data.setup_rate_per_hour', '30.00')
        ->assertJsonPath('data.run_rate_per_hour', '120.00')
        ->assertJsonPath('data.overhead_rate_per_hour', '60.00')
        ->assertJsonPath('data.is_active', true);

    $ulid = (string) $response->json('data.ulid');
    expect($ulid)->toHaveLength(26);
    expect($response->json('data.id'))->toBeInt();

    getJson("/api/work-centers/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);
    getJson('/api/work-centers?search=Perakitan')->assertOk()->assertJsonPath('data.0.ulid', $ulid);
});

it('rejects scientific notation and decimal overflow for work center rates', function () {
    t6bCompanyBranch();
    t6bActor();

    postJson('/api/work-centers', t6bWorkCenterPayload(['run_rate_per_hour' => '1e5']))->assertStatus(422);
    postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-02', 'run_rate_per_hour' => '12345678901234567']))->assertStatus(422);
    postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-03', 'capacity_hours_per_day' => '10000']))->assertStatus(422);
    postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-04', 'efficiency_pct' => '101']))->assertStatus(422);
    postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-05', 'working_days_per_week' => 8]))->assertStatus(422);
});

it('creates a routing with atomic operations and computes BCMath standard cost', function () {
    ['company' => $company] = t6bCompanyBranch();
    $bom = t6bBom($company);
    t6bActor();

    $workCenter = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-COST']),
        'company_id' => $company->id,
    ]);

    $response = postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($workCenter->id, 1),
        t6bOperation($workCenter->id, 2, ['operation_name' => 'Inspeksi', 'setup_minutes' => '0', 'run_minutes_per_unit' => '0.5']),
    ]))->assertCreated();

    $response->assertJsonPath('data.operations.0.sequence', 1)
        ->assertJsonPath('data.operations.1.sequence', 2)
        ->assertJsonPath('data.standard_batch_size', '10.0000')
        // Per unit: op1 1.5 menit * ((120+60)/60) = 4.50; op2 0.5 menit * 3 = 1.50 => 6.00
        ->assertJsonPath('data.standard_cost_per_unit', '6.00')
        // Setup: 30 menit * 30/60 = 15.00; batch: 15 + 6 * 10 = 75.00
        ->assertJsonPath('data.standard_setup_cost', '15.00')
        ->assertJsonPath('data.standard_cost_for_batch', '75.00');

    $ulid = (string) $response->json('data.ulid');
    getJson("/api/bom-routings/{$ulid}")->assertOk()->assertJsonPath('data.operations.0.work_center.ulid', $workCenter->ulid);
    getJson('/api/bom-routings')->assertOk()->assertJsonPath('data.0.ulid', $ulid);
});

it('rejects duplicate sequence and inactive work centers in a routing', function () {
    ['company' => $company] = t6bCompanyBranch();
    $bom = t6bBom($company);
    t6bActor();

    $active = WorkCenter::query()->create([...t6bWorkCenterPayload(['code' => 'WC-ACT']), 'company_id' => $company->id]);
    $inactive = WorkCenter::query()->create([...t6bWorkCenterPayload(['code' => 'WC-OFF', 'is_active' => false]), 'company_id' => $company->id]);

    postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($active->id, 1),
        t6bOperation($active->id, 1),
    ]))->assertStatus(422);

    postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($inactive->id, 1),
    ]))->assertStatus(422)->assertJsonPath('message', 'The selected work center is inactive and cannot be used in a routing.');
});

it('returns uniform 422 for foreign and non-existent payload work centers (zero existence oracle)', function () {
    ['company' => $company] = t6bCompanyBranch();
    $foreign = t6bOtherCompany();
    $bom = t6bBom($company);
    t6bActor();

    $foreignCenter = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-FOREIGN']),
        'company_id' => $foreign['company']->id,
    ]);

    $foreignResponse = postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($foreignCenter->id, 1),
    ]))->assertStatus(422);

    $missingResponse = postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation(999999, 1),
    ]))->assertStatus(422);

    expect($foreignResponse->json('errors'))->toBe($missingResponse->json('errors'));
    expect($foreignResponse->json('message'))->toBe('The selected work center was not found in this company.');
});

it('returns uniform 422 for foreign and non-existent payload BOM lines (zero existence oracle)', function () {
    ['company' => $company] = t6bCompanyBranch();
    $foreign = t6bOtherCompany();
    $foreignBom = t6bBom($foreign['company']);
    t6bActor();

    $center = WorkCenter::query()->create([...t6bWorkCenterPayload(['code' => 'WC-LINE']), 'company_id' => $company->id]);

    $foreignResponse = postJson('/api/bom-routings', t6bRoutingPayload($foreignBom['line']->id, [
        t6bOperation($center->id, 1),
    ]))->assertStatus(422);

    $missingResponse = postJson('/api/bom-routings', t6bRoutingPayload(999999, [
        t6bOperation($center->id, 1),
    ]))->assertStatus(422);

    expect($foreignResponse->json('errors'))->toBe($missingResponse->json('errors'));
    expect($foreignResponse->json('message'))->toBe('The selected BOM line was not found in this company.');
});

it('hides foreign company work centers and routings with uniform 404', function () {
    ['company' => $company] = t6bCompanyBranch();
    $foreign = t6bOtherCompany();
    t6bActor();

    $foreignCenter = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-HIDDEN']),
        'company_id' => $foreign['company']->id,
    ]);
    $foreignBom = t6bBom($foreign['company']);
    $foreignRouting = BomRouting::query()->create([
        'company_id' => $foreign['company']->id,
        'bill_of_material_id' => $foreignBom['line']->id,
        'code' => 'RT-HIDDEN',
        'name' => 'Routing Hidden',
    ]);

    getJson("/api/work-centers/{$foreignCenter->ulid}")->assertNotFound();
    getJson("/api/bom-routings/{$foreignRouting->ulid}")->assertNotFound();
    putJson("/api/work-centers/{$foreignCenter->ulid}", ['name' => 'Hijack'])->assertNotFound();
    deleteJson("/api/work-centers/{$foreignCenter->ulid}")->assertNotFound();

    // Index tidak membocorkan record perusahaan lain.
    expect(getJson('/api/work-centers')->json('data'))->toBe([]);
    expect(getJson('/api/bom-routings')->json('data'))->toBe([]);
});

it('enforces branch scope for branch-bound users (404 cross-branch, 403 move)', function () {
    ['company' => $company, 'branch' => $branchA] = t6bCompanyBranch();
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    t6bActor([], $branchA);

    $own = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-OWN', 'branch_id' => $branchA->id]),
        'company_id' => $company->id,
    ]);
    $other = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-OTHER', 'branch_id' => $branchB->id]),
        'company_id' => $company->id,
    ]);

    getJson("/api/work-centers/{$own->ulid}")->assertOk();
    getJson("/api/work-centers/{$other->ulid}")->assertNotFound();

    putJson("/api/work-centers/{$own->ulid}", ['branch_id' => $branchB->id])->assertForbidden();

    // Pengguna ber-cabang tidak boleh membuat work center di cabang lain; tanpa payload mengikuti cabangnya.
    postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-SCOPED', 'branch_id' => $branchB->id]))->assertForbidden();
    $created = postJson('/api/work-centers', t6bWorkCenterPayload(['code' => 'WC-SCOPED']))->assertCreated();
    expect($created->json('data.branch_id'))->toBe($branchA->id);
});

it('synchronizes routing operations atomically and preserves fields on partial PUT', function () {
    ['company' => $company] = t6bCompanyBranch();
    $bom = t6bBom($company);
    t6bActor();

    $first = WorkCenter::query()->create([...t6bWorkCenterPayload(['code' => 'WC-SYNC-1']), 'company_id' => $company->id]);
    $second = WorkCenter::query()->create([...t6bWorkCenterPayload(['code' => 'WC-SYNC-2']), 'company_id' => $company->id]);

    $response = postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($first->id, 1),
    ]))->assertCreated();
    $ulid = (string) $response->json('data.ulid');

    putJson("/api/bom-routings/{$ulid}", ['name' => 'Routing Diubah'])->assertOk()
        ->assertJsonPath('data.name', 'Routing Diubah')
        ->assertJsonPath('data.code', 'RT-01')
        ->assertJsonCount(1, 'data.operations');

    putJson("/api/bom-routings/{$ulid}", [
        'operations' => [
            t6bOperation($second->id, 3),
            t6bOperation($second->id, 2, ['operation_name' => 'Operasi Dua']),
        ],
    ])->assertOk()
        ->assertJsonPath('data.operations.0.sequence', 2)
        ->assertJsonPath('data.operations.1.sequence', 3)
        ->assertJsonPath('data.operations.1.work_center_id', $second->id);

    expect(BomRouting::query()->whereKey($response->json('data.id'))->first()->operations()->count())->toBe(2);
});

it('applies partial PUT invariants to work centers', function () {
    ['company' => $company, 'branch' => $branch] = t6bCompanyBranch();
    t6bActor();

    $created = postJson('/api/work-centers', t6bWorkCenterPayload(['branch_id' => $branch->id]))->assertCreated();
    $ulid = (string) $created->json('data.ulid');

    putJson("/api/work-centers/{$ulid}", ['name' => 'Nama Baru'])->assertOk()
        ->assertJsonPath('data.name', 'Nama Baru')
        ->assertJsonPath('data.code', 'WC-01')
        ->assertJsonPath('data.run_rate_per_hour', '120.00')
        ->assertJsonPath('data.working_days_per_week', 5);
});

it('guards deletion of in-use work centers, BOMs, companies, and branches', function () {
    ['company' => $company, 'branch' => $branch] = t6bCompanyBranch();
    t6bActor(['bom', 'bom.delete', 'company', 'company.delete', 'branch', 'branch.delete', 'view_all_companies']);

    $center = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-GUARD', 'branch_id' => $branch->id]),
        'company_id' => $company->id,
    ]);
    $bom = t6bBom($company, $branch);

    $routing = postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($center->id, 1),
    ]))->assertCreated();

    deleteJson("/api/work-centers/{$center->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.work_center_in_use');

    deleteJson("/api/boms/{$bom['header']->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.bom_routing_in_use');

    deleteJson("/api/branches/{$branch->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'branch.has_work_centers');

    // Perusahaan tanpa cabang tetapi memiliki work center: guard work center (bukan has_branches).
    $bareCompany = Company::factory()->create();
    WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-BARE']),
        'company_id' => $bareCompany->id,
        'branch_id' => null,
    ]);

    deleteJson("/api/companies/{$bareCompany->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'company.has_work_centers');

    deleteJson("/api/bom-routings/{$routing->json('data.ulid')}")->assertNoContent();
    deleteJson("/api/work-centers/{$center->ulid}")->assertNoContent();
});

it('blocks replacing BOM lines that are referenced by a routing', function () {
    ['company' => $company] = t6bCompanyBranch();
    $bom = t6bBom($company);
    t6bActor(['bom', 'bom.edit']);

    // Versi draft kedua pada header yang sama; barisnya sudah dirujuk routing warisan.
    $draft = BomVersion::factory()->create([
        'bom_header_id' => $bom['header']->id,
        'version_number' => 2,
        'status' => BomVersion::STATUS_DRAFT,
    ]);
    $draftLine = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $draft->id,
        'finished_product_id' => $bom['header']->finished_product_id,
        'raw_material_id' => $bom['line']->raw_material_id,
        'quantity' => '1',
        'waste_percentage' => '0',
        'unit_id' => $bom['line']->unit_id,
    ]);
    BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $draftLine->id,
        'code' => 'RT-LEGACY',
        'name' => 'Routing Warisan',
    ]);

    putJson("/api/boms/{$bom['header']->ulid}", [
        'version_ulid' => $draft->ulid,
        'lines' => [[
            'raw_material_id' => $bom['line']->raw_material_id,
            'quantity' => '5',
            'waste_percentage' => '0',
            'unit_id' => $bom['line']->unit_id,
        ]],
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.bom_routing_in_use');

    // Baris tidak terhapus saat guard menolak: 422, bukan 500 dari FK restrict.
    expect(BillOfMaterial::query()->whereKey($draftLine->id)->exists())->toBeTrue();
});

it('rejects routing creation on a non-active BOM version', function () {
    ['company' => $company] = t6bCompanyBranch();
    $bom = t6bBom($company);
    $bom['version']->update(['status' => BomVersion::STATUS_DRAFT]);
    t6bActor();

    $center = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-DRAFT']),
        'company_id' => $company->id,
    ]);

    postJson('/api/bom-routings', t6bRoutingPayload($bom['line']->id, [
        t6bOperation($center->id, 1),
    ]))->assertStatus(422)
        ->assertJsonPath('message', 'Only an active BOM version can have a routing.');
});

it('rejects update and delete of shared work centers for branch-scoped users', function () {
    ['company' => $company, 'branch' => $branch] = t6bCompanyBranch();
    t6bActor([], $branch);

    $shared = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-SHARED', 'branch_id' => null]),
        'company_id' => $company->id,
    ]);

    // Baca tetap boleh: work center bersama terlihat semua cabang.
    getJson("/api/work-centers/{$shared->ulid}")->assertOk()->assertJsonPath('data.branch_id', null);

    putJson("/api/work-centers/{$shared->ulid}", ['name' => 'Nama Baru'])->assertNotFound();
    deleteJson("/api/work-centers/{$shared->ulid}")->assertNotFound();

    expect(WorkCenter::query()->whereKey($shared->id)->exists())->toBeTrue();
});

it('isolates routings by BOM header branch for branch-scoped users', function () {
    ['company' => $company, 'branch' => $branchA] = t6bCompanyBranch();
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    t6bActor([], $branchA);

    $centerA = WorkCenter::query()->create([
        ...t6bWorkCenterPayload(['code' => 'WC-BRANCH-A', 'branch_id' => $branchA->id]),
        'company_id' => $company->id,
    ]);
    $bomB = t6bBom($company, $branchB);

    // Membuat routing pada BOM cabang lain ditolak 422 seragam.
    postJson('/api/bom-routings', t6bRoutingPayload($bomB['line']->id, [
        t6bOperation($centerA->id, 1),
    ]))->assertStatus(422)
        ->assertJsonPath('message', 'The selected record does not belong to your branch.');

    // Routing yang sudah ada pada BOM cabang lain tidak terlihat dan tidak dapat diubah/dihapus.
    $foreignRouting = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $bomB['line']->id,
        'code' => 'RT-BRANCH-B',
        'name' => 'Routing Cabang B',
    ]);

    getJson("/api/bom-routings/{$foreignRouting->ulid}")->assertNotFound();
    putJson("/api/bom-routings/{$foreignRouting->ulid}", ['name' => 'Hijack'])->assertNotFound();
    deleteJson("/api/bom-routings/{$foreignRouting->ulid}")->assertNotFound();

    // Index menyembunyikan routing cabang lain (hasil kosong seragam).
    expect(getJson('/api/bom-routings')->json('data'))->toBe([]);
});
