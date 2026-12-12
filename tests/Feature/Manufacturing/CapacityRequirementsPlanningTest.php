<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('manufacturing');

function t6bCrpActor(): User
{
    $user = createTestUserWithPermissions(['manufacturing_crp_report']);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Workspace CRP: perusahaan default + cabang + BOM aktif + routing + satu work center.
 *
 * @return array<string, mixed>
 */
function t6bCrpWorkspace(?Company $company = null, ?Branch $branch = null, array $centerOverrides = [], array $operationOverrides = []): array
{
    $company ??= Company::query()->orderByDesc('is_default')->orderBy('id')->first() ?? Company::factory()->create();
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    $finished = Product::factory()->finishedGood()->create();
    $material = Product::factory()->rawMaterial()->create();
    $unit = Unit::factory()->create();

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'status' => BomVersion::STATUS_ACTIVE,
        'standard_batch_size' => '1.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '1',
        'waste_percentage' => '0',
        'unit_id' => $unit->id,
    ]);

    $workCenter = WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => 'WC-CRP',
        'name' => 'Perakitan CRP',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        ...$centerOverrides,
    ]);

    $routing = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $line->id,
        'code' => 'RT-CRP-' . strtoupper(substr(uniqid(), -6)),
        'name' => 'Routing CRP',
        'is_default' => true,
        'is_active' => true,
    ]);

    $operation = BomRoutingOperation::query()->create([
        'bom_routing_id' => $routing->id,
        'sequence' => 1,
        'work_center_id' => $workCenter->id,
        'operation_name' => 'Operasi CRP',
        'setup_minutes' => '60.00',
        'run_minutes_per_unit' => '30.0000',
        ...$operationOverrides,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'finished' => $finished,
        'unit' => $unit,
        'version' => $version,
        'line' => $line,
        'work_center' => $workCenter,
        'routing' => $routing,
        'operation' => $operation,
    ];
}

/**
 * @param  array<string, mixed>  $workspace
 */
function t6bCrpOrder(array $workspace, array $overrides = []): ProductionOrder
{
    return ProductionOrder::factory()->create([
        'product_id' => $workspace['finished']->id,
        'branch_id' => $workspace['branch']->id,
        'company_id' => $workspace['company']->id,
        'bom_version_id' => $workspace['version']->id,
        'quantity' => '10',
        'quantity_completed' => '4',
        'unit_id' => $workspace['unit']->id,
        'status' => ProductionOrder::STATUS_RELEASED,
        'planned_start_date' => '2026-03-03',
        'planned_end_date' => '2026-03-05',
        ...$overrides,
    ]);
}

const T6B_CRP_PERIOD = 'start_date=2026-03-02&end_date=2026-03-08';

it('computes available capacity, planned load, utilization, and evidence with BCMath', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    $order = t6bCrpOrder($workspace);

    $response = getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk();

    // 2026-03-02 (Senin) .. 2026-03-08 (Minggu) = 5 hari kerja * 8 jam * 100% = 40 jam.
    $response->assertJsonPath('data.period.days', 7)
        ->assertJsonPath('data.summary.total_work_centers', 1)
        ->assertJsonPath('data.summary.overloaded_work_centers', 0)
        ->assertJsonPath('data.summary.total_available_hours', '40.00')
        // remaining 10 - 4 = 6 unit: 60 menit setup + 6 * 30 menit = 4 jam.
        ->assertJsonPath('data.summary.total_planned_load_hours', '4.00')
        ->assertJsonPath('data.summary.overall_utilization_pct', '10.00')
        ->assertJsonPath('data.work_centers.0.work_center_ulid', $workspace['work_center']->ulid)
        ->assertJsonPath('data.work_centers.0.available_hours', '40.00')
        ->assertJsonPath('data.work_centers.0.planned_load_hours', '4.00')
        ->assertJsonPath('data.work_centers.0.utilization_pct', '10.00')
        ->assertJsonPath('data.work_centers.0.is_overloaded', false)
        ->assertJsonPath('data.work_centers.0.overload_hours', '0.00')
        ->assertJsonPath('data.work_centers.0.orders.0.production_order_ulid', $order->ulid)
        ->assertJsonPath('data.work_centers.0.orders.0.order_number', $order->order_number)
        ->assertJsonPath('data.work_centers.0.orders.0.hours', '4.00');
});

it('flags overloaded work centers and sums overload hours', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    // 100 unit - 4 = 96 * 30 menit = 48 jam + 1 jam setup = 49 jam vs 40 jam tersedia.
    t6bCrpOrder($workspace, ['quantity' => '100']);

    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.overloaded_work_centers', 1)
        ->assertJsonPath('data.summary.total_planned_load_hours', '49.00')
        ->assertJsonPath('data.summary.overall_utilization_pct', '122.50')
        ->assertJsonPath('data.work_centers.0.is_overloaded', true)
        ->assertJsonPath('data.work_centers.0.overload_hours', '9.00');
});

it('excludes completed and cancelled production orders from planned load', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    t6bCrpOrder($workspace, ['quantity' => '10']);
    t6bCrpOrder($workspace, ['quantity' => '500', 'status' => ProductionOrder::STATUS_COMPLETED]);
    t6bCrpOrder($workspace, ['quantity' => '500', 'status' => ProductionOrder::STATUS_CANCELLED]);

    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_planned_load_hours', '4.00')
        ->assertJsonCount(1, 'data.work_centers.0.orders');
});

it('respects calendar working days per week', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace(null, null, ['working_days_per_week' => 7]);
    t6bCrpOrder($workspace);

    // Tujuh hari * 8 jam * 100% = 56 jam.
    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_available_hours', '56.00')
        ->assertJsonPath('data.work_centers.0.utilization_pct', '7.14');
});

it('scopes results by company without leaking foreign work centers or orders', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    t6bCrpOrder($workspace);

    $foreign = t6bCrpWorkspace(
        Company::factory()->create(['is_default' => false]),
        null,
        ['code' => 'WC-FOREIGN', 'name' => 'Perakitan Asing'],
    );
    t6bCrpOrder($foreign, ['quantity' => '900']);

    $response = getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk();

    $response->assertJsonPath('data.summary.total_work_centers', 1)
        ->assertJsonPath('data.summary.total_planned_load_hours', '4.00')
        ->assertJsonPath('data.work_centers.0.work_center_ulid', $workspace['work_center']->ulid);

    // Filter work center perusahaan lain -> hasil kosong seragam, bukan 403/422.
    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD . '&work_center_id=' . $foreign['work_center']->id)->assertOk()
        ->assertJsonPath('data.summary.total_work_centers', 0)
        ->assertJsonPath('data.summary.total_available_hours', '0.00')
        ->assertJsonPath('data.work_centers', []);
});

it('scopes results by branch and returns empty for foreign branch filters', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    t6bCrpOrder($workspace);

    $otherBranch = Branch::factory()->create(['company_id' => $workspace['company']->id]);
    $other = t6bCrpWorkspace($workspace['company'], $otherBranch, ['code' => 'WC-BRANCH-2', 'name' => 'Perakitan Cabang 2']);
    t6bCrpOrder($other);

    // Admin tanpa batasan cabang melihat dua work center.
    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_work_centers', 2);

    // Filter cabang milik perusahaan lain -> kosong.
    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create(['is_default' => false])->id]);

    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD . '&branch_id=' . $foreignBranch->id)->assertOk()
        ->assertJsonPath('data.summary.total_work_centers', 0)
        ->assertJsonPath('data.work_centers', []);
});

it('aggregates routing load from every BOM line in the version', function () {
    t6bCrpActor();
    $workspace = t6bCrpWorkspace();
    t6bCrpOrder($workspace);

    // Baris komponen kedua pada versi yang sama membawa routing sendiri di work center terpisah.
    $secondMaterial = Product::factory()->rawMaterial()->create();
    $secondLine = BillOfMaterial::factory()->create([
        'company_id' => $workspace['company']->id,
        'bom_version_id' => $workspace['version']->id,
        'finished_product_id' => $workspace['finished']->id,
        'raw_material_id' => $secondMaterial->id,
        'quantity' => '1',
        'waste_percentage' => '0',
        'unit_id' => $workspace['unit']->id,
    ]);

    $secondCenter = WorkCenter::query()->create([
        'company_id' => $workspace['company']->id,
        'branch_id' => $workspace['branch']->id,
        'code' => 'WC-CRP-2',
        'name' => 'Perakitan CRP Kedua',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
    ]);

    $secondRouting = BomRouting::query()->create([
        'company_id' => $workspace['company']->id,
        'bill_of_material_id' => $secondLine->id,
        'code' => 'RT-CRP-2',
        'name' => 'Routing CRP Kedua',
        'is_default' => true,
        'is_active' => true,
    ]);

    BomRoutingOperation::query()->create([
        'bom_routing_id' => $secondRouting->id,
        'sequence' => 1,
        'work_center_id' => $secondCenter->id,
        'operation_name' => 'Operasi CRP Kedua',
        'setup_minutes' => '0.00',
        'run_minutes_per_unit' => '60.0000',
    ]);

    // Baris pertama: setup 60 menit + 6 unit * 30 menit = 4 jam.
    // Baris kedua: 6 unit * 60 menit = 6 jam. Total 10 jam (bukan 4 jam saja).
    getJson('/api/manufacturing/crp?' . T6B_CRP_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_work_centers', 2)
        ->assertJsonPath('data.summary.total_planned_load_hours', '10.00')
        ->assertJsonPath('data.work_centers.0.planned_load_hours', '4.00')
        ->assertJsonPath('data.work_centers.1.work_center_ulid', $secondCenter->ulid)
        ->assertJsonPath('data.work_centers.1.planned_load_hours', '6.00');
});

it('validates date order, range cap, and date format', function () {
    t6bCrpActor();

    getJson('/api/manufacturing/crp?start_date=2026-03-08&end_date=2026-03-02')->assertStatus(422);
    getJson('/api/manufacturing/crp?start_date=2025-01-01&end_date=2026-03-02')->assertStatus(422);
    getJson('/api/manufacturing/crp?start_date=2026-03-02&end_date=2026-03-08&work_center_id=0')->assertStatus(422);
    getJson('/api/manufacturing/crp?start_date=03-02-2026&end_date=2026-03-08')->assertStatus(422);
});
