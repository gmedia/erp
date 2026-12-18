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
