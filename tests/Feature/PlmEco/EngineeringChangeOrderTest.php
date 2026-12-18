<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\Unit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('plm-eco');

beforeEach(function (): void {
    Carbon::setTestNow('2026-12-18 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{0: Company, 1: Branch, 2: Unit}
 */
function plmEcoTenant(): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $unit = Unit::factory()->create();

    return [$company, $branch, $unit];
}

/**
 * @param  list<string>  $permissions
 */
function plmEcoUser(array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * @return array{header: BomHeader, source: BomVersion, target: BomVersion, finished: Product, rawA: Product, rawB: Product, rawC: Product, unit: Unit}
 */
function plmEcoBomFixture(Company $company, Branch $branch, Unit $unit): array
{
    $finished = Product::factory()->create([
        'type' => 'finished_good',
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $rawA = Product::factory()->rawMaterial()->create([
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $rawB = Product::factory()->rawMaterial()->create([
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $rawC = Product::factory()->rawMaterial()->create([
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
        'code' => 'BOM-' . $finished->code,
        'name' => 'BOM ' . $finished->name,
    ]);

    $source = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'status' => BomVersion::STATUS_ACTIVE,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);

    $target = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 2,
        'status' => BomVersion::STATUS_DRAFT,
        'effective_from' => null,
        'effective_to' => null,
    ]);

    foreach ([
        [$source, $rawA, '2.0000', 0],
        [$source, $rawC, '1.0000', 1],
        [$target, $rawA, '3.0000', 0],
        [$target, $rawB, '1.0000', 1],
    ] as [$version, $rawMaterial, $quantity, $sequence]) {
        BillOfMaterial::factory()->create([
            'bom_version_id' => $version->id,
            'company_id' => $company->id,
            'finished_product_id' => $finished->id,
            'raw_material_id' => $rawMaterial->id,
            'quantity' => $quantity,
            'waste_percentage' => '0.00',
            'unit_id' => $unit->id,
            'sequence' => $sequence,
        ]);
    }

    return [
        'header' => $header,
        'source' => $source,
        'target' => $target,
        'finished' => $finished,
        'rawA' => $rawA,
        'rawB' => $rawB,
        'rawC' => $rawC,
        'unit' => $unit,
    ];
}

/**
 * @param  array{header: BomHeader, source: BomVersion, target: BomVersion}  $fixture
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function plmEcoPayload(array $fixture, array $overrides = []): array
{
    return array_merge([
        'eco_number' => 'ECO-2026-0001',
        'bom_header_id' => $fixture['header']->id,
        'source_bom_version_id' => $fixture['source']->id,
        'target_bom_version_id' => $fixture['target']->id,
        'title' => 'Substitusi material A dengan B',
        'change_reason' => 'cost_reduction',
        'impact_summary' => 'Penurunan biaya bahan per unit',
        'effective_date' => '2026-12-18',
        'in_flight_wo_policy' => 'keep_snapshot',
    ], $overrides);
}

/**
 * @param  array{header: BomHeader, source: BomVersion, target: BomVersion}  $fixture
 * @param  array<string, mixed>  $overrides
 */
function plmEcoCreateApproved(array $fixture, User $requester, User $approver, array $overrides = []): string
{
    Sanctum::actingAs($requester, ['*']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, $overrides))
        ->assertCreated()
        ->json('data.ulid');

    postJson("/api/plm-eco/{$ulid}/submit")->assertOk();

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$ulid}/approve")->assertOk();

    return $ulid;
}

test('full lifecycle archives previous active BOM version and activates target with component diff', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit', 'plm_eco.delete']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    Sanctum::actingAs($requester, ['*']);
    $response = postJson('/api/plm-eco', plmEcoPayload($fixture))
        ->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.eco_number', 'ECO-2026-0001');

    $ulid = (string) $response->json('data.ulid');
    expect($ulid)->toHaveLength(26);

    postJson("/api/plm-eco/{$ulid}/submit")
        ->assertOk()
        ->assertJsonPath('data.status', 'submitted');

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$ulid}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.approved_by', $approver->id);

    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertOk()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.applied_by', $approver->id);

    $source = $fixture['source']->refresh();
    $target = $fixture['target']->refresh();

    expect($source->status)->toBe(BomVersion::STATUS_ARCHIVED)
        ->and($source->effective_to?->toDateString())->toBe('2026-12-17')
        ->and($target->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($target->effective_from?->toDateString())->toBe('2026-12-18')
        ->and($target->effective_to)->toBeNull()
        ->and(BomVersion::query()->where('bom_header_id', $fixture['header']->id)->where('status', BomVersion::STATUS_ACTIVE)->count())->toBe(1);

    getJson("/api/plm-eco/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.diff.added.0.raw_material_id', $fixture['rawB']->id)
        ->assertJsonPath('data.diff.removed.0.raw_material_id', $fixture['rawC']->id)
        ->assertJsonPath('data.diff.changed.0.raw_material_id', $fixture['rawA']->id)
        ->assertJsonPath('data.bom_diff.added.0.raw_material_id', $fixture['rawB']->id)
        ->assertJsonStructure(['data' => ['impacts']]);
});

test('future-dated ECO stays approved and cannot be applied early', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    $ulid = plmEcoCreateApproved($fixture, $requester, $approver, [
        'eco_number' => 'ECO-2026-0002',
        'effective_date' => '2026-12-19',
    ]);

    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.effective_date_in_future');

    expect(EngineeringChangeOrder::query()->where('ulid', $ulid)->firstOrFail()->status)->toBe(EngineeringChangeOrder::STATUS_APPROVED)
        ->and($fixture['source']->refresh()->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($fixture['target']->refresh()->status)->toBe(BomVersion::STATUS_DRAFT);
});

test('BOM cycle in target version is rejected without archiving the existing active version', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    BillOfMaterial::query()->where('bom_version_id', $fixture['target']->id)->delete();
    BillOfMaterial::factory()->create([
        'bom_version_id' => $fixture['target']->id,
        'company_id' => $company->id,
        'finished_product_id' => $fixture['finished']->id,
        'raw_material_id' => $fixture['finished']->id,
        'quantity' => '1.0000',
        'waste_percentage' => '0.00',
        'unit_id' => $unit->id,
        'sequence' => 0,
    ]);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    $ulid = plmEcoCreateApproved($fixture, $requester, $approver, [
        'eco_number' => 'ECO-2026-0003',
    ]);

    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.bom_cycle_detected');

    expect($fixture['source']->refresh()->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($fixture['target']->refresh()->status)->toBe(BomVersion::STATUS_DRAFT)
        ->and(EngineeringChangeOrder::query()->where('ulid', $ulid)->firstOrFail()->status)->toBe(EngineeringChangeOrder::STATUS_APPROVED)
        ->and(EngineeringChangeOrderImpact::query()->count())->toBe(0);
});

test('in-flight production order keeps immutable item snapshot while recording impact disposition', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $inFlight = ProductionOrder::factory()->inProgress()->create([
        'product_id' => $fixture['finished']->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'quantity' => '10.00',
    ]);
    $item = ProductionOrderItem::factory()->create([
        'production_order_id' => $inFlight->id,
        'product_id' => $fixture['rawA']->id,
        'quantity_planned' => '2.0000',
        'unit_id' => $unit->id,
        'quantity_used' => '0.0000',
        'unit_cost' => '10.00',
        'cost' => '0.00',
    ]);
    $completed = ProductionOrder::factory()->completed()->create([
        'product_id' => $fixture['finished']->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'quantity' => '5.00',
    ]);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    $ulid = plmEcoCreateApproved($fixture, $requester, $approver, [
        'eco_number' => 'ECO-2026-0004',
        'in_flight_wo_policy' => 'hold_for_review',
    ]);

    postJson("/api/plm-eco/{$ulid}/apply")->assertOk();

    $eco = EngineeringChangeOrder::query()->where('ulid', $ulid)->firstOrFail();
    $impact = EngineeringChangeOrderImpact::query()
        ->where('engineering_change_order_id', $eco->id)
        ->where('production_order_id', $inFlight->id)
        ->first();

    expect($impact)->not->toBeNull()
        ->and($impact->eco->id)->toBe($eco->id)
        ->and($impact->disposition)->toBe('hold_for_review')
        ->and($impact->company_id)->toBe($company->id)
        ->and($inFlight->refresh()->status)->toBe(ProductionOrder::STATUS_IN_PROGRESS)
        ->and($item->refresh()->product_id)->toBe($fixture['rawA']->id)
        ->and((string) $item->quantity_planned)->toBe('2.0000')
        ->and((string) $item->unit_cost)->toBe('10.00')
        ->and((string) $item->cost)->toBe('0.00')
        ->and(EngineeringChangeOrderImpact::query()->where('production_order_id', $completed->id)->exists())->toBeFalse();

    getJson("/api/plm-eco/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.impacts.0.production_order_id', $inFlight->id)
        ->assertJsonPath('data.impacts.0.disposition', 'hold_for_review');
});

test('enforces multi-company isolation, non-draft edit/delete rejection, and self-approval SoD', function () {
    [$companyA, $branchA, $unitA] = plmEcoTenant();
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $fixtureB = plmEcoBomFixture($companyB, $branchB, $unitA);

    $foreign = EngineeringChangeOrder::query()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
        'eco_number' => 'ECO-2026-9001',
        'bom_header_id' => $fixtureB['header']->id,
        'source_bom_version_id' => $fixtureB['source']->id,
        'target_bom_version_id' => $fixtureB['target']->id,
        'title' => 'Foreign ECO',
        'change_reason' => 'quality_fix',
        'effective_date' => '2026-12-18',
        'in_flight_wo_policy' => 'keep_snapshot',
        'status' => EngineeringChangeOrder::STATUS_DRAFT,
    ]);

    $user = plmEcoUser([
        'plm_eco',
        'plm_eco.create',
        'plm_eco.edit',
        'plm_eco.delete',
        'plm_eco.approve',
        'plm_eco.apply',
    ]);

    getJson("/api/plm-eco/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/plm-eco/{$foreign->ulid}", ['title' => 'Diubah'])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    deleteJson("/api/plm-eco/{$foreign->ulid}")->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson('/api/plm-eco')->assertOk()->assertJsonPath('meta.total', 0);

    $fixtureA = plmEcoBomFixture($companyA, $branchA, $unitA);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixtureA, ['eco_number' => 'ECO-2026-9002']))
        ->assertCreated()
        ->json('data.ulid');

    postJson("/api/plm-eco/{$ulid}/submit")->assertOk();
    postJson("/api/plm-eco/{$ulid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'approval.self_approval_forbidden');

    putJson("/api/plm-eco/{$ulid}", ['title' => 'Tidak boleh'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.not_draft');
    deleteJson("/api/plm-eco/{$ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.not_draft');
});

test('index filters by branch, status, change reason, bom header, search term, and sorts results', function () {
    [$company, $branchA, $unit] = plmEcoTenant();
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $fixtureA = plmEcoBomFixture($company, $branchA, $unit);
    $fixtureB = plmEcoBomFixture($company, $branchB, $unit);

    plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);

    $ecoA = (string) postJson('/api/plm-eco', plmEcoPayload($fixtureA, [
        'eco_number' => 'ECO-2026-0101',
        'title' => 'Substitusi resin A',
        'change_reason' => 'cost_reduction',
        'branch_id' => $branchA->id,
    ]))->assertCreated()->json('data.ulid');

    $ecoB = (string) postJson('/api/plm-eco', plmEcoPayload($fixtureB, [
        'eco_number' => 'ECO-2026-0102',
        'title' => 'Perbaikan kualitas pelapis',
        'change_reason' => 'quality_fix',
        'branch_id' => $branchB->id,
    ]))->assertCreated()->json('data.ulid');

    $ecoC = (string) postJson('/api/plm-eco', plmEcoPayload($fixtureA, [
        'eco_number' => 'ECO-2026-0103',
        'title' => 'Regulasi kemasan',
        'change_reason' => 'regulatory',
        'branch_id' => $branchB->id,
    ]))->assertCreated()->json('data.ulid');

    postJson("/api/plm-eco/{$ecoB}/submit")->assertOk();

    $byBranchA = getJson('/api/plm-eco?branch_id=' . $branchA->id)->assertOk();
    expect($byBranchA->json('meta.total'))->toBe(1)
        ->and($byBranchA->json('data.0.ulid'))->toBe($ecoA);

    $byBranchB = getJson('/api/plm-eco?branch_id=' . $branchB->id)->assertOk();
    expect(collect($byBranchB->json('data'))->pluck('ulid')->sort()->values()->all())
        ->toBe(collect([$ecoB, $ecoC])->sort()->values()->all());

    $searchByNumber = getJson('/api/plm-eco?search=ECO-2026-0101')->assertOk();
    expect($searchByNumber->json('meta.total'))->toBe(1)
        ->and($searchByNumber->json('data.0.ulid'))->toBe($ecoA);

    $searchByTitle = getJson('/api/plm-eco?search=kualitas')->assertOk();
    expect($searchByTitle->json('meta.total'))->toBe(1)
        ->and($searchByTitle->json('data.0.ulid'))->toBe($ecoB);

    $byStatus = getJson('/api/plm-eco?status=submitted')->assertOk();
    expect($byStatus->json('meta.total'))->toBe(1)
        ->and($byStatus->json('data.0.ulid'))->toBe($ecoB);

    $byReason = getJson('/api/plm-eco?change_reason=regulatory')->assertOk();
    expect($byReason->json('meta.total'))->toBe(1)
        ->and($byReason->json('data.0.ulid'))->toBe($ecoC);

    $byHeader = getJson('/api/plm-eco?bom_header_id=' . $fixtureA['header']->id)->assertOk();
    expect(collect($byHeader->json('data'))->pluck('ulid')->sort()->values()->all())
        ->toBe(collect([$ecoA, $ecoC])->sort()->values()->all());

    $sorted = getJson('/api/plm-eco?sort=eco_number&direction=asc&per_page=2')->assertOk();
    expect($sorted->json('meta.total'))->toBe(3)
        ->and($sorted->json('meta.per_page'))->toBe(2)
        ->and($sorted->json('meta.last_page'))->toBe(2)
        ->and(collect($sorted->json('data'))->pluck('eco_number')->all())
        ->toBe(['ECO-2026-0101', 'ECO-2026-0102']);

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    getJson('/api/plm-eco?branch_id=' . $foreignBranch->id)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('updates draft ECO fields, computes unchanged BOM diff, and supports clearing optional references', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);

    $targetRawBLine = BillOfMaterial::query()
        ->where('bom_version_id', $fixture['target']->id)
        ->where('raw_material_id', $fixture['rawB']->id)
        ->firstOrFail();
    BillOfMaterial::factory()->create([
        'bom_version_id' => $fixture['source']->id,
        'company_id' => $company->id,
        'finished_product_id' => $fixture['finished']->id,
        'raw_material_id' => $fixture['rawB']->id,
        'quantity' => $targetRawBLine->quantity,
        'waste_percentage' => $targetRawBLine->waste_percentage,
        'unit_id' => $targetRawBLine->unit_id,
        'sequence' => $targetRawBLine->sequence,
        'notes' => $targetRawBLine->notes,
    ]);

    plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0110']))
        ->assertCreated()
        ->json('data.ulid');

    putJson("/api/plm-eco/{$ulid}", [
        'eco_number' => 'ECO-2026-0111',
        'branch_id' => $otherBranch->id,
        'bom_header_id' => $fixture['header']->id,
        'source_bom_version_id' => $fixture['source']->id,
        'target_bom_version_id' => $fixture['target']->id,
        'title' => 'Substitusi penuh material',
        'change_reason' => 'material_substitution',
        'impact_summary' => 'Ringkasan dampak diperbarui',
        'effective_date' => '2026-12-17',
        'in_flight_wo_policy' => 'hold_for_review',
    ])
        ->assertOk()
        ->assertJsonPath('data.eco_number', 'ECO-2026-0111')
        ->assertJsonPath('data.branch_id', $otherBranch->id)
        ->assertJsonPath('data.bom_header.id', $fixture['header']->id)
        ->assertJsonPath('data.source_version.id', $fixture['source']->id)
        ->assertJsonPath('data.target_version.id', $fixture['target']->id)
        ->assertJsonPath('data.title', 'Substitusi penuh material')
        ->assertJsonPath('data.change_reason', 'material_substitution')
        ->assertJsonPath('data.impact_summary', 'Ringkasan dampak diperbarui')
        ->assertJsonPath('data.effective_date', '2026-12-17')
        ->assertJsonPath('data.in_flight_wo_policy', 'hold_for_review')
        ->assertJsonPath('data.status', 'draft');

    getJson("/api/plm-eco/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.diff.unchanged.0.raw_material_id', $fixture['rawB']->id)
        ->assertJsonPath('data.diff.changed.0.raw_material_id', $fixture['rawA']->id)
        ->assertJsonPath('data.diff.removed.0.raw_material_id', $fixture['rawC']->id);

    putJson("/api/plm-eco/{$ulid}", [
        'title' => 'Judul ringkas',
        'impact_summary' => null,
        'branch_id' => null,
    ])
        ->assertOk()
        ->assertJsonPath('data.title', 'Judul ringkas')
        ->assertJsonPath('data.impact_summary', null)
        ->assertJsonPath('data.branch_id', null)
        ->assertJsonPath('data.source_version.id', $fixture['source']->id);

    putJson("/api/plm-eco/{$ulid}", ['source_bom_version_id' => null])
        ->assertOk()
        ->assertJsonPath('data.source_bom_version_id', null)
        ->assertJsonPath('data.source_version', null);

    getJson("/api/plm-eco/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.source_version', null)
        ->assertJsonPath('data.diff.source_bom_version_id', null)
        ->assertJsonPath('data.bom_diff.source_bom_version_id', null)
        ->assertJsonPath('data.diff.added.0.raw_material_id', $fixture['rawA']->id);
});

test('rejects invalid BOM references and duplicate eco number on write', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignFixture = plmEcoBomFixture($foreignCompany, $foreignBranch, $unit);

    plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0201']))
        ->assertCreated()
        ->json('data.ulid');
    postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0202']))->assertCreated();

    putJson("/api/plm-eco/{$ulid}", ['bom_header_id' => $foreignFixture['header']->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('bom_header_id');

    putJson("/api/plm-eco/{$ulid}", ['source_bom_version_id' => $foreignFixture['source']->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('source_bom_version_id');

    putJson("/api/plm-eco/{$ulid}", ['target_bom_version_id' => $foreignFixture['target']->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors('target_bom_version_id');

    putJson("/api/plm-eco/{$ulid}", ['eco_number' => 'ECO-2026-0202'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('eco_number');

    postJson('/api/plm-eco', plmEcoPayload($fixture, [
        'eco_number' => 'ECO-2026-0203',
        'bom_header_id' => $foreignFixture['header']->id,
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('bom_header_id');

    postJson('/api/plm-eco', plmEcoPayload($fixture, [
        'eco_number' => 'ECO-2026-0204',
        'target_bom_version_id' => $foreignFixture['target']->id,
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors('target_bom_version_id');
});

test('rejects submitted ECO with reason and enforces submitted state for approval', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    Sanctum::actingAs($requester, ['*']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0301']))
        ->assertCreated()
        ->json('data.ulid');
    postJson("/api/plm-eco/{$ulid}/submit")->assertOk();

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$ulid}/reject", ['rejection_reason' => 'Harga bahan belum final'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'Harga bahan belum final')
        ->assertJsonPath('data.approved_by', null)
        ->assertJsonPath('data.approved_at', null);

    postJson("/api/plm-eco/{$ulid}/approve")
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');

    postJson("/api/plm-eco/{$ulid}/reject")
        ->assertStatus(422)
        ->assertJsonValidationErrors('status');

    Sanctum::actingAs($requester, ['*']);
    $secondUlid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0302']))
        ->assertCreated()
        ->json('data.ulid');
    postJson("/api/plm-eco/{$secondUlid}/submit")->assertOk();

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$secondUlid}/reject")
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', null);

    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.not_approved');
});

test('deletes draft ECO and returns not found afterwards', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit', 'plm_eco.delete']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0401']))
        ->assertCreated()
        ->json('data.ulid');

    deleteJson("/api/plm-eco/{$ulid}")->assertNoContent();

    expect(EngineeringChangeOrder::query()->where('ulid', $ulid)->exists())->toBeFalse();
    getJson("/api/plm-eco/{$ulid}")->assertNotFound();
});

test('apply requires approved status and a non-empty target BOM version', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    $requester = plmEcoUser(['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $approver = plmEcoUser(['plm_eco', 'plm_eco.approve', 'plm_eco.apply']);

    Sanctum::actingAs($requester, ['*']);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0501']))
        ->assertCreated()
        ->json('data.ulid');

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'plm_eco.not_approved');

    Sanctum::actingAs($requester, ['*']);
    postJson("/api/plm-eco/{$ulid}/submit")->assertOk();

    Sanctum::actingAs($approver, ['*']);
    postJson("/api/plm-eco/{$ulid}/approve")->assertOk();

    BillOfMaterial::query()->where('bom_version_id', $fixture['target']->id)->delete();

    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'manufacturing.bom_version_empty');

    expect($fixture['source']->refresh()->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($fixture['target']->refresh()->status)->toBe(BomVersion::STATUS_DRAFT)
        ->and(EngineeringChangeOrder::query()->where('ulid', $ulid)->firstOrFail()->status)->toBe(EngineeringChangeOrder::STATUS_APPROVED)
        ->and(EngineeringChangeOrderImpact::query()->count())->toBe(0);
});

test('enforces child permissions and ULID route binding', function () {
    [$company, $branch, $unit] = plmEcoTenant();
    $fixture = plmEcoBomFixture($company, $branch, $unit);

    plmEcoUser([
        'plm_eco',
        'plm_eco.create',
        'plm_eco.edit',
        'plm_eco.delete',
        'plm_eco.approve',
        'plm_eco.apply',
    ]);
    $ulid = (string) postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0601']))
        ->assertCreated()
        ->json('data.ulid');

    plmEcoUser(['plm_eco']);
    getJson('/api/plm-eco')->assertOk()->assertJsonPath('meta.total', 1);
    getJson("/api/plm-eco/{$ulid}")->assertOk();
    getJson('/api/plm-eco/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

    postJson('/api/plm-eco', plmEcoPayload($fixture, ['eco_number' => 'ECO-2026-0602']))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    putJson("/api/plm-eco/{$ulid}", ['title' => 'Tidak boleh'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    deleteJson("/api/plm-eco/{$ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    postJson("/api/plm-eco/{$ulid}/submit")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    postJson("/api/plm-eco/{$ulid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    postJson("/api/plm-eco/{$ulid}/reject")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    postJson("/api/plm-eco/{$ulid}/apply")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
});

test('returns forbidden when no active company can be resolved', function () {
    plmEcoUser(['plm_eco']);

    DB::statement('SET FOREIGN_KEY_CHECKS=0');
    DB::table('companies')->delete();
    DB::statement('SET FOREIGN_KEY_CHECKS=1');

    getJson('/api/plm-eco')
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});
