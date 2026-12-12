<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const T6B9_PERMISSIONS = [
    'work_center', 'work_center.create', 'work_center.edit', 'work_center.delete',
    'bom_routing', 'bom_routing.create', 'bom_routing.edit', 'bom_routing.delete',
    'manufacturing_crp_report',
    'qc_inspection', 'qc_inspection.create', 'qc_inspection.edit', 'qc_inspection.delete',
    'qc_lot_disposition',
    'subcontract_order', 'subcontract_order.create', 'subcontract_order.edit', 'subcontract_order.delete',
    'subcontract_component_issue', 'subcontract_goods_receipt',
    'production_cost_variance_report',
];

function t6b9User(?Branch $branch, array $extraPermissions = []): User
{
    $user = createTestUserWithPermissions([...T6B9_PERMISSIONS, ...$extraPermissions]);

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
 * Dua perusahaan, dua cabang pada perusahaan pertama, dan seluruh master minimum.
 *
 * @return array<string, mixed>
 */
function t6b9World(): array
{
    $companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branchA1 = Branch::factory()->create(['company_id' => $companyA->id]);
    $branchA2 = Branch::factory()->create(['company_id' => $companyA->id]);
    $companyB = Company::factory()->create(['name' => 'PT Mitra Produksi Nusantara', 'is_default' => false]);
    $branchB1 = Branch::factory()->create(['company_id' => $companyB->id]);

    $warehouseA1 = Warehouse::factory()->create(['branch_id' => $branchA1->id]);
    $warehouseA2 = Warehouse::factory()->create(['branch_id' => $branchA2->id]);
    $warehouseB1 = Warehouse::factory()->create(['branch_id' => $branchB1->id]);

    $productA1 = Product::factory()->finishedGood()->create(['branch_id' => $branchA1->id]);
    $productA2 = Product::factory()->finishedGood()->create(['branch_id' => $branchA2->id]);
    $productB1 = Product::factory()->finishedGood()->create(['branch_id' => $branchB1->id]);

    $supplierA1 = Supplier::factory()->create(['branch_id' => $branchA1->id]);
    $supplierA2 = Supplier::factory()->create(['branch_id' => $branchA2->id]);
    $supplierB1 = Supplier::factory()->create(['branch_id' => $branchB1->id]);

    return [
        'companyA' => $companyA,
        'branchA1' => $branchA1,
        'branchA2' => $branchA2,
        'companyB' => $companyB,
        'branchB1' => $branchB1,
        'warehouseA1' => $warehouseA1,
        'warehouseA2' => $warehouseA2,
        'warehouseB1' => $warehouseB1,
        'productA1' => $productA1,
        'productA2' => $productA2,
        'productB1' => $productB1,
        'supplierA1' => $supplierA1,
        'supplierA2' => $supplierA2,
        'supplierB1' => $supplierB1,
    ];
}

/**
 * @return array{header: BomHeader, version: BomVersion, line: BillOfMaterial, finished: Product, material: Product}
 */
function t6b9Bom(Company $company, Branch $branch): array
{
    $finished = Product::factory()->finishedGood()->create(['branch_id' => $branch->id]);
    $material = Product::factory()->rawMaterial()->create(['branch_id' => $branch->id]);

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->active()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'standard_batch_size' => '1.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'unit_id' => $material->unit_id,
        'quantity' => '1.0000',
        'waste_percentage' => '0.00',
    ]);

    return [
        'header' => $header,
        'version' => $version,
        'line' => $line,
        'finished' => $finished,
        'material' => $material,
    ];
}

function t6b9WorkCenter(Company $company, ?Branch $branch, string $code): WorkCenter
{
    return WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'code' => $code,
        'name' => 'Pusat Kerja ' . $code,
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '10.00',
        'run_rate_per_hour' => '20.00',
        'overhead_rate_per_hour' => '5.00',
        'is_active' => true,
    ]);
}

function t6b9Routing(Company $company, BillOfMaterial $line, WorkCenter $center, string $code): BomRouting
{
    $routing = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $line->id,
        'code' => $code,
        'name' => 'Routing ' . $code,
        'is_default' => true,
        'is_active' => true,
    ]);

    BomRoutingOperation::query()->create([
        'bom_routing_id' => $routing->id,
        'sequence' => 1,
        'work_center_id' => $center->id,
        'operation_name' => 'Operasi ' . $code,
        'setup_minutes' => '10.00',
        'run_minutes_per_unit' => '5.0000',
    ]);

    return $routing;
}

function t6b9Plan(Company $company, ?Branch $branch, Product $product, string $code): QcInspectionPlan
{
    return QcInspectionPlan::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'code' => $code,
        'name' => 'Rencana ' . $code,
        'stage' => QcInspectionPlan::STAGE_FINAL,
        'product_id' => $product->id,
        'criteria' => [['label' => 'Pemeriksaan visual', 'required' => true]],
        'is_active' => true,
    ]);
}

function t6b9Order(Company $company, Branch $branch, Product $product, BomVersion $version, string $number): ProductionOrder
{
    return ProductionOrder::query()->create([
        'order_number' => $number,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'bom_version_id' => $version->id,
        'unit_id' => $product->unit_id,
        'quantity' => '10.00',
        'quantity_completed' => '10.0000',
        'quantity_scrapped' => '0.0000',
        'material_cost' => '100.00',
        'overhead_cost' => '10.00',
        'variance_cost' => '0.00',
        'total_cost' => '110.00',
        'status' => ProductionOrder::STATUS_COMPLETED,
        'planned_start_date' => now()->startOfMonth()->toDateString(),
        'planned_end_date' => now()->startOfMonth()->addDays(5)->toDateString(),
    ]);
}

function t6b9Inspection(
    Company $company,
    ?Branch $branch,
    Product $product,
    string $number,
    ?QcInspectionPlan $plan = null,
    ?ProductionOrder $order = null,
    ?ProductLot $lot = null,
): QcInspection {
    return QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'qc_inspection_plan_id' => $plan?->id,
        'inspection_number' => $number,
        'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
        'source_id' => $order?->id ?? 1,
        'product_id' => $product->id,
        'product_lot_id' => $lot?->id,
        'inspected_qty' => '10.0000',
        'passed_qty' => '0.0000',
        'failed_qty' => '0.0000',
        'status' => QcInspection::STATUS_DRAFT,
    ]);
}

function t6b9SubcontractOrder(
    Company $company,
    Branch $branch,
    Supplier $supplier,
    Product $product,
    string $number,
    string $status = SubcontractOrder::STATUS_DRAFT,
): SubcontractOrder {
    $order = SubcontractOrder::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'order_number' => $number,
        'status' => $status,
    ]);

    $order->items()->create([
        'product_id' => $product->id,
        'quantity_sent' => '10.0000',
        'quantity_returned' => '0.0000',
        'quantity_scrap' => '0.0000',
        'unit_cost' => '25.0000',
    ]);

    return $order->refresh()->load('items');
}

it('menyembunyikan work center dan routing lintas perusahaan/cabang dengan 404 seragam', function () {
    $world = t6b9World();
    $centerOwn = t6b9WorkCenter($world['companyA'], $world['branchA1'], 'WC-ISO-OWN');
    $centerSibling = t6b9WorkCenter($world['companyA'], $world['branchA2'], 'WC-ISO-SIB');
    $centerForeign = t6b9WorkCenter($world['companyB'], $world['branchB1'], 'WC-ISO-FOR');
    $centerShared = t6b9WorkCenter($world['companyA'], null, 'WC-ISO-SHR');

    $bomOwn = t6b9Bom($world['companyA'], $world['branchA1']);
    $bomSibling = t6b9Bom($world['companyA'], $world['branchA2']);
    $bomForeign = t6b9Bom($world['companyB'], $world['branchB1']);
    $routingOwn = t6b9Routing($world['companyA'], $bomOwn['line'], $centerOwn, 'RT-ISO-OWN');
    $routingSibling = t6b9Routing($world['companyA'], $bomSibling['line'], $centerSibling, 'RT-ISO-SIB');
    $routingForeign = t6b9Routing($world['companyB'], $bomForeign['line'], $centerForeign, 'RT-ISO-FOR');

    t6b9User($world['branchA1']);

    getJson("/api/work-centers/{$centerOwn->ulid}")->assertOk();
    getJson("/api/work-centers/{$centerShared->ulid}")->assertOk();
    getJson("/api/work-centers/{$centerSibling->ulid}")->assertNotFound();
    getJson("/api/work-centers/{$centerForeign->ulid}")->assertNotFound();
    putJson("/api/work-centers/{$centerForeign->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/work-centers/{$centerForeign->ulid}")->assertNotFound();
    putJson("/api/work-centers/{$centerSibling->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/work-centers/{$centerSibling->ulid}")->assertNotFound();
    // Data bersama hanya boleh diubah pengguna tanpa batasan cabang.
    putJson("/api/work-centers/{$centerShared->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/work-centers/{$centerShared->ulid}")->assertNotFound();

    getJson("/api/bom-routings/{$routingOwn->ulid}")->assertOk();
    getJson("/api/bom-routings/{$routingSibling->ulid}")->assertNotFound();
    getJson("/api/bom-routings/{$routingForeign->ulid}")->assertNotFound();
    putJson("/api/bom-routings/{$routingForeign->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/bom-routings/{$routingForeign->ulid}")->assertNotFound();
    putJson("/api/bom-routings/{$routingSibling->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/bom-routings/{$routingSibling->ulid}")->assertNotFound();

    // ULID acak juga 404: tidak ada fallback ke record lain.
    getJson('/api/work-centers/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();
    getJson('/api/bom-routings/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

    // Payload branch lintas cabang tetap dijaga guard cabang (403), bukan oracle keberadaan record.
    postJson('/api/work-centers', [
        'code' => 'WC-ISO-NEW',
        'name' => 'Pusat Kerja Baru',
        'branch_id' => $world['branchA2']->id,
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
    ])->assertForbidden();

    putJson("/api/work-centers/{$centerOwn->ulid}", [
        'name' => 'Pindah Cabang',
        'branch_id' => $world['branchA2']->id,
    ])->assertForbidden();

    // Filter FK asing pada daftar menghasilkan 200 kosong.
    getJson('/api/bom-routings?bill_of_material_id=' . $bomForeign['line']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('menolak FK payload routing lintas tenant dengan 422 seragam tanpa oracle', function () {
    $world = t6b9World();
    $centerOwn = t6b9WorkCenter($world['companyA'], $world['branchA1'], 'WC-ISO-PAY');
    $centerForeign = t6b9WorkCenter($world['companyB'], $world['branchB1'], 'WC-ISO-PAY-FOR');
    $bomOwn = t6b9Bom($world['companyA'], $world['branchA1']);
    $bomForeign = t6b9Bom($world['companyB'], $world['branchB1']);

    t6b9User($world['branchA1']);

    $foreignBom = postJson('/api/bom-routings', [
        'bill_of_material_id' => $bomForeign['line']->id,
        'code' => 'RT-ISO-PAY-1',
        'name' => 'Routing Lintas',
        'operations' => [[
            'sequence' => 1,
            'work_center_id' => $centerOwn->id,
            'operation_name' => 'Operasi',
        ]],
    ]);
    $missingBom = postJson('/api/bom-routings', [
        'bill_of_material_id' => 999999,
        'code' => 'RT-ISO-PAY-2',
        'name' => 'Routing Hilang',
        'operations' => [[
            'sequence' => 1,
            'work_center_id' => $centerOwn->id,
            'operation_name' => 'Operasi',
        ]],
    ]);
    $foreignCenter = postJson('/api/bom-routings', [
        'bill_of_material_id' => $bomOwn['line']->id,
        'code' => 'RT-ISO-PAY-3',
        'name' => 'Routing Pusat Asing',
        'operations' => [[
            'sequence' => 1,
            'work_center_id' => $centerForeign->id,
            'operation_name' => 'Operasi',
        ]],
    ]);
    $missingCenter = postJson('/api/bom-routings', [
        'bill_of_material_id' => $bomOwn['line']->id,
        'code' => 'RT-ISO-PAY-4',
        'name' => 'Routing Pusat Hilang',
        'operations' => [[
            'sequence' => 1,
            'work_center_id' => 999999,
            'operation_name' => 'Operasi',
        ]],
    ]);

    expect($foreignBom->status())->toBe(422)
        ->and($missingBom->status())->toBe(422)
        ->and($foreignBom->json('errors.bill_of_material_id'))->toBe($missingBom->json('errors.bill_of_material_id'))
        ->and($foreignCenter->status())->toBe(422)
        ->and($missingCenter->status())->toBe(422)
        ->and($foreignCenter->json('errors.operations.0.work_center_id'))->toBe($missingCenter->json('errors.operations.0.work_center_id'));
});

it('mengisolasi rencana dan inspeksi QC lintas perusahaan/cabang dengan 404/422', function () {
    $world = t6b9World();
    $bomA1 = t6b9Bom($world['companyA'], $world['branchA1']);
    $bomA2 = t6b9Bom($world['companyA'], $world['branchA2']);
    $bomB1 = t6b9Bom($world['companyB'], $world['branchB1']);
    $orderA1 = t6b9Order($world['companyA'], $world['branchA1'], $bomA1['finished'], $bomA1['version'], 'PRD-ISO-QC-1');
    $orderA2 = t6b9Order($world['companyA'], $world['branchA2'], $bomA2['finished'], $bomA2['version'], 'PRD-ISO-QC-2');
    $orderB1 = t6b9Order($world['companyB'], $world['branchB1'], $bomB1['finished'], $bomB1['version'], 'PRD-ISO-QC-3');

    $planOwn = t6b9Plan($world['companyA'], $world['branchA1'], $bomA1['finished'], 'QCP-ISO-OWN');
    $planSibling = t6b9Plan($world['companyA'], $world['branchA2'], $bomA2['finished'], 'QCP-ISO-SIB');
    $planForeign = t6b9Plan($world['companyB'], $world['branchB1'], $bomB1['finished'], 'QCP-ISO-FOR');
    $planShared = t6b9Plan($world['companyA'], null, $bomA1['finished'], 'QCP-ISO-SHR');

    $lotOwn = ProductLot::factory()->create([
        'branch_id' => $world['branchA1']->id,
        'company_id' => $world['companyA']->id,
        'product_id' => $bomA1['finished']->id,
        'warehouse_id' => $world['warehouseA1']->id,
    ]);
    $inspectionOwn = t6b9Inspection($world['companyA'], $world['branchA1'], $bomA1['finished'], 'QCI-ISO-OWN', $planOwn, $orderA1, $lotOwn);
    $inspectionSibling = t6b9Inspection($world['companyA'], $world['branchA2'], $bomA2['finished'], 'QCI-ISO-SIB', $planSibling, $orderA2);
    $inspectionForeign = t6b9Inspection($world['companyB'], $world['branchB1'], $bomB1['finished'], 'QCI-ISO-FOR', $planForeign, $orderB1);

    t6b9User($world['branchA1']);

    getJson("/api/qc-inspection-plans/{$planOwn->ulid}")->assertOk();
    getJson("/api/qc-inspection-plans/{$planShared->ulid}")->assertOk();
    getJson("/api/qc-inspection-plans/{$planSibling->ulid}")->assertNotFound();
    getJson("/api/qc-inspection-plans/{$planForeign->ulid}")->assertNotFound();
    putJson("/api/qc-inspection-plans/{$planForeign->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/qc-inspection-plans/{$planForeign->ulid}")->assertNotFound();
    putJson("/api/qc-inspection-plans/{$planSibling->ulid}", ['name' => 'Bocor'])->assertNotFound();
    deleteJson("/api/qc-inspection-plans/{$planSibling->ulid}")->assertNotFound();

    getJson("/api/qc-inspections/{$inspectionOwn->ulid}")->assertOk();
    getJson("/api/qc-inspections/{$inspectionSibling->ulid}")->assertNotFound();
    getJson("/api/qc-inspections/{$inspectionForeign->ulid}")->assertNotFound();
    putJson("/api/qc-inspections/{$inspectionForeign->ulid}", ['notes' => 'Bocor'])->assertNotFound();
    deleteJson("/api/qc-inspections/{$inspectionForeign->ulid}")->assertNotFound();
    putJson("/api/qc-inspections/{$inspectionSibling->ulid}", ['notes' => 'Bocor'])->assertNotFound();
    deleteJson("/api/qc-inspections/{$inspectionSibling->ulid}")->assertNotFound();
    postJson("/api/qc-inspections/{$inspectionForeign->ulid}/record", ['status' => QcInspection::STATUS_PASSED])->assertNotFound();
    postJson("/api/qc-inspections/{$inspectionSibling->ulid}/record", ['status' => QcInspection::STATUS_PASSED])->assertNotFound();

    $foreignProduct = postJson('/api/qc-inspection-plans', [
        'code' => 'QCP-ISO-PAY-1',
        'name' => 'Produk Lintas',
        'stage' => QcInspectionPlan::STAGE_FINAL,
        'criteria' => [],
        'product_id' => $bomB1['finished']->id,
    ]);
    $missingProduct = postJson('/api/qc-inspection-plans', [
        'code' => 'QCP-ISO-PAY-2',
        'name' => 'Produk Hilang',
        'stage' => QcInspectionPlan::STAGE_FINAL,
        'criteria' => [],
        'product_id' => 999999,
    ]);
    $siblingBranch = postJson('/api/qc-inspection-plans', [
        'code' => 'QCP-ISO-PAY-3',
        'name' => 'Cabang Sibling',
        'stage' => QcInspectionPlan::STAGE_FINAL,
        'criteria' => [],
        'branch_id' => $world['branchA2']->id,
    ]);

    expect($foreignProduct->status())->toBe(422)
        ->and($missingProduct->status())->toBe(422)
        ->and($foreignProduct->json('error_code'))->toBe('qc.scope_mismatch')
        ->and($missingProduct->json('error_code'))->toBe('qc.scope_mismatch')
        ->and($siblingBranch->status())->toBe(422)
        ->and($siblingBranch->json('error_code'))->toBe('qc.scope_mismatch');

    $foreignPlanPayload = postJson('/api/qc-inspections', [
        'inspection_number' => 'QCI-ISO-PAY-1',
        'qc_inspection_plan_id' => $planForeign->id,
        'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
        'source_id' => $orderA1->id,
        'product_id' => $bomA1['finished']->id,
    ]);
    $foreignSourcePayload = postJson('/api/qc-inspections', [
        'inspection_number' => 'QCI-ISO-PAY-2',
        'qc_inspection_plan_id' => $planOwn->id,
        'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
        'source_id' => $orderB1->id,
        'product_id' => $bomA1['finished']->id,
    ]);

    expect($foreignPlanPayload->status())->toBe(422)
        ->and($foreignPlanPayload->json('error_code'))->toBe('qc.scope_mismatch')
        ->and($foreignSourcePayload->status())->toBe(422)
        ->and($foreignSourcePayload->json('error_code'))->toBe('qc.source_mismatch');

    getJson('/api/qc-inspection-plans?product_id=' . $bomB1['finished']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
    getJson('/api/qc-inspections?product_id=' . $bomA2['finished']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('mengisolasi disposisi lot QC lintas perusahaan/cabang dengan 404', function () {
    $world = t6b9World();
    $lotOwn = ProductLot::factory()->create([
        'branch_id' => $world['branchA1']->id,
        'company_id' => $world['companyA']->id,
        'product_id' => $world['productA1']->id,
        'warehouse_id' => $world['warehouseA1']->id,
    ]);
    $lotSibling = ProductLot::factory()->create([
        'branch_id' => $world['branchA2']->id,
        'company_id' => $world['companyA']->id,
        'product_id' => $world['productA2']->id,
        'warehouse_id' => $world['warehouseA2']->id,
    ]);
    $lotForeign = ProductLot::factory()->create([
        'branch_id' => $world['branchB1']->id,
        'company_id' => $world['companyB']->id,
        'product_id' => $world['productB1']->id,
        'warehouse_id' => $world['warehouseB1']->id,
    ]);

    t6b9User($world['branchA1']);

    getJson("/api/product-lots/{$lotOwn->ulid}/dispositions")->assertOk();
    getJson("/api/product-lots/{$lotSibling->ulid}/dispositions")->assertNotFound();
    getJson("/api/product-lots/{$lotForeign->ulid}/dispositions")->assertNotFound();

    postJson("/api/product-lots/{$lotSibling->ulid}/quarantine", ['reason' => 'Bocor'])->assertNotFound();
    postJson("/api/product-lots/{$lotForeign->ulid}/quarantine", ['reason' => 'Bocor'])->assertNotFound();
    postJson("/api/product-lots/{$lotForeign->ulid}/release", ['reason' => 'Bocor'])->assertNotFound();
    postJson("/api/product-lots/{$lotForeign->ulid}/reject", ['reason' => 'Bocor'])->assertNotFound();
    postJson('/api/product-lots/01JZZZZZZZZZZZZZZZZZZZZZZZ/quarantine', ['reason' => 'Hilang'])->assertNotFound();

    postJson("/api/product-lots/{$lotOwn->ulid}/quarantine", ['reason' => 'Hasil uji mutu tidak memenuhi standar'])
        ->assertOk()
        ->assertJsonPath('data.status', ProductLot::STATUS_QUARANTINE);
});

it('mengisolasi pesanan subkontrak dan seluruh aksinya dengan 404/422', function () {
    $world = t6b9World();
    $bomA1 = t6b9Bom($world['companyA'], $world['branchA1']);
    $bomA2 = t6b9Bom($world['companyA'], $world['branchA2']);
    $bomB1 = t6b9Bom($world['companyB'], $world['branchB1']);
    $orderA1 = t6b9SubcontractOrder($world['companyA'], $world['branchA1'], $world['supplierA1'], $bomA1['finished'], 'SCO-ISO-OWN', SubcontractOrder::STATUS_IN_PROGRESS);
    $orderA2 = t6b9SubcontractOrder($world['companyA'], $world['branchA2'], $world['supplierA2'], $bomA2['finished'], 'SCO-ISO-SIB', SubcontractOrder::STATUS_IN_PROGRESS);
    $orderB1 = t6b9SubcontractOrder($world['companyB'], $world['branchB1'], $world['supplierB1'], $bomB1['finished'], 'SCO-ISO-FOR', SubcontractOrder::STATUS_IN_PROGRESS);

    t6b9User($world['branchA1']);

    getJson("/api/subcontract-orders/{$orderA1->ulid}")->assertOk();
    getJson("/api/subcontract-orders/{$orderA2->ulid}")->assertNotFound();
    getJson("/api/subcontract-orders/{$orderB1->ulid}")->assertNotFound();
    putJson("/api/subcontract-orders/{$orderB1->ulid}", ['notes' => 'Bocor'])->assertNotFound();
    deleteJson("/api/subcontract-orders/{$orderB1->ulid}")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderB1->ulid}/release")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderB1->ulid}/issue", ['components' => []])->assertNotFound();
    postJson("/api/subcontract-orders/{$orderB1->ulid}/cancel")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderB1->ulid}/receive", ['warehouse_id' => $world['warehouseA1']->id, 'conversion_cost' => '1.00', 'items' => []])->assertNotFound();
    putJson("/api/subcontract-orders/{$orderA2->ulid}", ['notes' => 'Bocor'])->assertNotFound();
    deleteJson("/api/subcontract-orders/{$orderA2->ulid}")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderA2->ulid}/release")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderA2->ulid}/issue", ['components' => []])->assertNotFound();
    postJson("/api/subcontract-orders/{$orderA2->ulid}/cancel")->assertNotFound();
    postJson("/api/subcontract-orders/{$orderA2->ulid}/receive", ['warehouse_id' => $world['warehouseA1']->id, 'conversion_cost' => '1.00', 'items' => []])->assertNotFound();

    $foreignSupplier = postJson('/api/subcontract-orders', [
        'supplier_id' => $world['supplierB1']->id,
        'branch_id' => $world['branchA1']->id,
        'items' => [['product_id' => $bomA1['finished']->id, 'quantity_sent' => '1.0000']],
    ]);
    $missingSupplier = postJson('/api/subcontract-orders', [
        'supplier_id' => 999999,
        'branch_id' => $world['branchA1']->id,
        'items' => [['product_id' => $bomA1['finished']->id, 'quantity_sent' => '1.0000']],
    ]);
    $foreignProduct = postJson('/api/subcontract-orders', [
        'supplier_id' => $world['supplierA1']->id,
        'branch_id' => $world['branchA1']->id,
        'items' => [['product_id' => $bomB1['finished']->id, 'quantity_sent' => '1.0000']],
    ]);
    $foreignBom = postJson('/api/subcontract-orders', [
        'supplier_id' => $world['supplierA1']->id,
        'branch_id' => $world['branchA1']->id,
        'bill_of_material_id' => $bomB1['line']->id,
        'items' => [['product_id' => $bomA1['finished']->id, 'quantity_sent' => '1.0000']],
    ]);

    expect($foreignSupplier->status())->toBe(422)
        ->and($missingSupplier->status())->toBe(422)
        ->and($foreignSupplier->json('errors.supplier_id'))->toBe($missingSupplier->json('errors.supplier_id'))
        ->and($foreignProduct->status())->toBe(422)
        ->and($foreignBom->status())->toBe(422);

    // Pengeluaran komponen: produk/gudang di luar cakupan 422, tanpa efek stok.
    $foreignWarehouse = postJson("/api/subcontract-orders/{$orderA1->ulid}/issue", [
        'components' => [[
            'product_id' => $bomA1['material']->id,
            'warehouse_id' => $world['warehouseB1']->id,
            'quantity' => '1.0000',
        ]],
    ]);
    $foreignComponent = postJson("/api/subcontract-orders/{$orderA1->ulid}/issue", [
        'components' => [[
            'product_id' => $bomB1['material']->id,
            'warehouse_id' => $world['warehouseA1']->id,
            'quantity' => '1.0000',
        ]],
    ]);
    $siblingWarehouse = postJson("/api/subcontract-orders/{$orderA1->ulid}/issue", [
        'components' => [[
            'product_id' => $bomA1['material']->id,
            'warehouse_id' => $world['warehouseA2']->id,
            'quantity' => '1.0000',
        ]],
    ]);

    expect($foreignWarehouse->status())->toBe(422)
        ->and($foreignComponent->status())->toBe(422)
        ->and($foreignWarehouse->json('errors.components'))->toBe($foreignComponent->json('errors.components'))
        ->and($siblingWarehouse->status())->toBe(422)
        ->and($siblingWarehouse->json('errors.components'))->toBe($foreignWarehouse->json('errors.components'));

    // Penerimaan barang jadi: gudang/item pesanan asing 422 seragam.
    $foreignReceiptWarehouse = postJson("/api/subcontract-orders/{$orderA1->ulid}/receive", [
        'warehouse_id' => $world['warehouseB1']->id,
        'conversion_cost' => '10.00',
        'items' => [[
            'subcontract_order_item_id' => $orderA1->items->first()->id,
            'product_id' => $bomA1['finished']->id,
            'received_qty' => '1.0000',
            'unit_cost' => '25.00',
        ]],
    ]);
    $foreignReceiptItem = postJson("/api/subcontract-orders/{$orderA1->ulid}/receive", [
        'warehouse_id' => $world['warehouseA1']->id,
        'conversion_cost' => '10.00',
        'items' => [[
            'subcontract_order_item_id' => $orderB1->items->first()->id,
            'product_id' => $bomA1['finished']->id,
            'received_qty' => '1.0000',
            'unit_cost' => '25.00',
        ]],
    ]);
    $siblingReceiptWarehouse = postJson("/api/subcontract-orders/{$orderA1->ulid}/receive", [
        'warehouse_id' => $world['warehouseA2']->id,
        'conversion_cost' => '10.00',
        'items' => [[
            'subcontract_order_item_id' => $orderA1->items->first()->id,
            'product_id' => $bomA1['finished']->id,
            'received_qty' => '1.0000',
            'unit_cost' => '25.00',
        ]],
    ]);

    expect($foreignReceiptWarehouse->status())->toBe(422)
        ->and($foreignReceiptItem->status())->toBe(422)
        ->and($foreignReceiptWarehouse->json('errors'))->toBe($foreignReceiptItem->json('errors'))
        ->and($siblingReceiptWarehouse->status())->toBe(422)
        ->and($siblingReceiptWarehouse->json('errors'))->toBe($foreignReceiptWarehouse->json('errors'));

    $issueOwn = SubcontractComponentIssue::query()->create([
        'company_id' => $world['companyA']->id,
        'subcontract_order_id' => $orderA1->id,
        'product_id' => $bomA1['material']->id,
        'warehouse_id' => $world['warehouseA1']->id,
        'quantity' => '1.0000',
        'unit_cost' => '25.0000',
        'issued_at' => now(),
    ]);
    $issueSibling = SubcontractComponentIssue::query()->create([
        'company_id' => $world['companyA']->id,
        'subcontract_order_id' => $orderA2->id,
        'product_id' => $bomA2['material']->id,
        'warehouse_id' => $world['warehouseA2']->id,
        'quantity' => '1.0000',
        'unit_cost' => '25.0000',
        'issued_at' => now(),
    ]);
    $issueForeign = SubcontractComponentIssue::query()->create([
        'company_id' => $world['companyB']->id,
        'subcontract_order_id' => $orderB1->id,
        'product_id' => $bomB1['material']->id,
        'warehouse_id' => $world['warehouseB1']->id,
        'quantity' => '1.0000',
        'unit_cost' => '25.0000',
        'issued_at' => now(),
    ]);

    getJson("/api/subcontract-component-issues/{$issueOwn->ulid}")->assertOk();
    getJson("/api/subcontract-component-issues/{$issueSibling->ulid}")->assertNotFound();
    getJson("/api/subcontract-component-issues/{$issueForeign->ulid}")->assertNotFound();
    getJson('/api/subcontract-component-issues/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

    getJson('/api/subcontract-component-issues?warehouse_id=' . $world['warehouseB1']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
    getJson('/api/subcontract-component-issues?subcontract_order_id=' . $orderA2->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');

    getJson('/api/subcontract-orders?supplier_id=' . $world['supplierB1']->id)
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('membatasi laporan CRP dan varians biaya ke perusahaan/cabang dengan 200 kosong', function () {
    $world = t6b9World();
    $centerA1 = t6b9WorkCenter($world['companyA'], $world['branchA1'], 'WC-ISO-RPT-A1');
    $centerA2 = t6b9WorkCenter($world['companyA'], $world['branchA2'], 'WC-ISO-RPT-A2');
    $centerB1 = t6b9WorkCenter($world['companyB'], $world['branchB1'], 'WC-ISO-RPT-B1');
    $centerShared = t6b9WorkCenter($world['companyA'], null, 'WC-ISO-RPT-SHR');

    $bomA1 = t6b9Bom($world['companyA'], $world['branchA1']);
    $bomA2 = t6b9Bom($world['companyA'], $world['branchA2']);
    $bomB1 = t6b9Bom($world['companyB'], $world['branchB1']);
    $orderA1 = t6b9Order($world['companyA'], $world['branchA1'], $bomA1['finished'], $bomA1['version'], 'PRD-ISO-RPT-A1');
    t6b9Order($world['companyA'], $world['branchA2'], $bomA2['finished'], $bomA2['version'], 'PRD-ISO-RPT-A2');
    t6b9Order($world['companyB'], $world['branchB1'], $bomB1['finished'], $bomB1['version'], 'PRD-ISO-RPT-B1');

    $period = 'start_date=' . now()->startOfMonth()->toDateString() . '&end_date=' . now()->endOfMonth()->toDateString();

    t6b9User($world['branchA1']);

    $crp = getJson('/api/manufacturing/crp?' . $period)->assertOk();
    $crpCodes = collect($crp->json('data.work_centers'))->pluck('code')->all();

    expect($crpCodes)->toContain($centerA1->code)
        ->and($crpCodes)->toContain($centerShared->code)
        ->and($crpCodes)->not->toContain($centerA2->code)
        ->and($crpCodes)->not->toContain($centerB1->code);

    getJson('/api/manufacturing/crp?' . $period . '&work_center_id=' . $centerA2->id)
        ->assertOk()
        ->assertJsonCount(0, 'data.work_centers')
        ->assertJsonPath('data.summary.total_work_centers', 0);
    getJson('/api/manufacturing/crp?' . $period . '&work_center_id=' . $centerB1->id)
        ->assertOk()
        ->assertJsonCount(0, 'data.work_centers');

    $variance = getJson('/api/manufacturing/production-cost-variance?' . $period)->assertOk();
    $orderNumbers = collect($variance->json('data.production_orders'))->pluck('order_number')->all();

    expect($orderNumbers)->toContain($orderA1->order_number)
        ->and($orderNumbers)->not->toContain('PRD-ISO-RPT-A2')
        ->and($orderNumbers)->not->toContain('PRD-ISO-RPT-B1');

    getJson('/api/manufacturing/production-cost-variance?' . $period . '&production_order_id=' . 999999)
        ->assertOk()
        ->assertJsonCount(0, 'data.production_orders')
        ->assertJsonPath('data.summary.total_orders', 0);
});
