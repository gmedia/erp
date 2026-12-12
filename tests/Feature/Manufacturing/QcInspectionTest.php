<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('manufacturing');

const QC_PERMISSIONS = ['qc_inspection', 'qc_inspection.create', 'qc_inspection.edit', 'qc_inspection.delete'];

/**
 * @return array{0: Company, 1: Branch}
 */
function qcCompanyBranch(): array
{
    // Migrasi menyisipkan perusahaan default; jadikan perusahaan uji ini satu-satunya default
    // agar produk/lot yang memakai default berada di perusahaan aktif user uji.
    Company::query()->where('is_default', true)->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function qcUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branch->id, QC_PERMISSIONS, $extraPermissions);
}

function qcWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function qcProduct(Company $company, array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'status' => 'active',
        'company_id' => $company->id,
        'branch_id' => null,
    ], $overrides));
}

function qcLot(Branch $branch, Product $product, Warehouse $warehouse, array $overrides = []): ProductLot
{
    return ProductLot::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-' . strtoupper(substr(md5((string) random_int(1, PHP_INT_MAX)), 0, 10)),
        'status' => ProductLot::STATUS_ACTIVE,
    ], $overrides));
}

function qcPlan(Company $company, array $overrides = []): QcInspectionPlan
{
    return QcInspectionPlan::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => null,
        'code' => 'QC-' . strtoupper(substr(md5((string) random_int(1, PHP_INT_MAX)), 0, 8)),
        'name' => 'Rencana Inspeksi Bahan Baku',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'criteria' => [['label' => 'Warna sesuai standar']],
        'is_active' => true,
    ], $overrides));
}

function qcGoodsReceipt(Company $company, Warehouse $warehouse): GoodsReceipt
{
    return GoodsReceipt::factory()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
    ]);
}

function qcProductionOrder(Company $company, Branch $branch, Product $product): ProductionOrder
{
    return ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'unit_id' => Unit::factory()->create()->id,
    ]);
}

it('menyediakan skema rencana & catatan inspeksi dengan ULID dan FK RESTRICT', function () {
    foreach (['qc_inspection_plans', 'qc_inspections'] as $table) {
        $ulid = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($ulid)->not->toBeNull()
            ->and($ulid['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();
    }

    expect((new QcInspectionPlan)->getRouteKeyName())->toBe('ulid')
        ->and((new QcInspection)->getRouteKeyName())->toBe('ulid');

    $planRestricted = collect(Schema::getForeignKeys('qc_inspection_plans'))
        ->filter(fn (array $fk): bool => in_array($fk['on_delete'], ['restrict', 'RESTRICT'], true))
        ->pluck('columns')
        ->flatten()
        ->all();

    expect($planRestricted)->toContain('company_id', 'branch_id', 'product_id', 'product_category_id');

    $inspectionRestricted = collect(Schema::getForeignKeys('qc_inspections'))
        ->filter(fn (array $fk): bool => in_array($fk['on_delete'], ['restrict', 'RESTRICT'], true))
        ->pluck('columns')
        ->flatten()
        ->all();

    expect($inspectionRestricted)->toContain('company_id', 'branch_id', 'qc_inspection_plan_id', 'product_id', 'product_lot_id', 'inspector_user_id')
        ->and(Schema::hasIndex('qc_inspection_plans', ['company_id', 'code'], 'unique'))->toBeTrue()
        ->and(Schema::hasIndex('qc_inspections', ['company_id', 'inspection_number'], 'unique'))->toBeTrue();
});

it('CRUD rencana inspeksi memakai ULID, menyimpan kriteria, dan memuat relasi', function () {
    [$company, $branch] = qcCompanyBranch();
    $category = ProductCategory::factory()->create();
    $product = qcProduct($company, ['product_category_id' => $category->id]);
    Sanctum::actingAs(qcUser($branch));

    $response = $this->postJson('/api/qc-inspection-plans', [
        'branch_id' => $branch->id,
        'code' => 'QC-IN-001',
        'name' => 'Pemeriksaan Bahan Baku Masuk',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'product_id' => $product->id,
        'product_category_id' => $category->id,
        'criteria' => [
            ['label' => 'Suhu sesuai spesifikasi', 'required' => true],
            ['label' => 'Tidak ada kerusakan kemasan', 'required' => true],
        ],
        'is_active' => true,
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.code', 'QC-IN-001')
        ->assertJsonPath('data.stage', 'incoming')
        ->assertJsonPath('data.product_id', $product->id)
        ->assertJsonPath('data.criteria.0.label', 'Suhu sesuai spesifikasi')
        ->assertJsonStructure(['data' => ['id', 'ulid', 'branch' => ['id', 'ulid'], 'product' => ['id', 'ulid'], 'product_category' => ['id', 'ulid']]]);

    $ulid = $response->json('data.ulid');
    expect($ulid)->toHaveLength(26)
        ->and($ulid)->toBe(strtolower($ulid));

    $this->getJson("/api/qc-inspection-plans/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid)
        ->assertJsonPath('data.product_id', $product->id);

    $this->putJson("/api/qc-inspection-plans/{$ulid}", [
        'name' => 'Pemeriksaan Bahan Baku Masuk (Revisi)',
        'is_active' => false,
    ])->assertOk()
        ->assertJsonPath('data.name', 'Pemeriksaan Bahan Baku Masuk (Revisi)')
        ->assertJsonPath('data.is_active', false);

    $this->deleteJson("/api/qc-inspection-plans/{$ulid}")->assertNoContent();

    expect(QcInspectionPlan::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

it('CRUD catatan inspeksi menghitung compliance_pct dan memuat relasi', function () {
    [$company, $branch] = qcCompanyBranch();
    $warehouse = qcWarehouse($branch);
    $product = qcProduct($company);
    $lot = qcLot($branch, $product, $warehouse);
    $plan = qcPlan($company, [
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'stage' => QcInspectionPlan::STAGE_FINAL,
    ]);
    $receipt = qcGoodsReceipt($company, $warehouse);
    Sanctum::actingAs(qcUser($branch));

    $response = $this->postJson('/api/qc-inspections', [
        'qc_inspection_plan_id' => $plan->id,
        'inspection_number' => 'INS-2027-0001',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'product_lot_id' => $lot->id,
        'inspected_qty' => '10.0000',
        'passed_qty' => '8.0000',
        'failed_qty' => '2.0000',
        'results' => [['label' => 'Suhu sesuai spesifikasi', 'passed' => true]],
        'notes' => 'Pemeriksaan tahap akhir sebelum barang jadi dilepas.',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.status', QcInspection::STATUS_DRAFT)
        ->assertJsonPath('data.compliance_pct', '80.00')
        ->assertJsonPath('data.plan.ulid', $plan->ulid)
        ->assertJsonPath('data.product.ulid', $product->ulid)
        ->assertJsonPath('data.product_lot.ulid', $lot->ulid)
        ->assertJsonStructure(['data' => ['id', 'ulid', 'plan' => ['id', 'ulid'], 'product' => ['id', 'ulid'], 'product_lot' => ['id', 'ulid']]]);

    $ulid = $response->json('data.ulid');

    $this->getJson("/api/qc-inspections/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $ulid)
        ->assertJsonPath('data.inspected_qty', '10.0000');

    $this->putJson("/api/qc-inspections/{$ulid}", [
        'passed_qty' => '9.0000',
        'failed_qty' => '1.0000',
        'notes' => 'Hasil akhir diperbarui.',
    ])->assertOk()
        ->assertJsonPath('data.passed_qty', '9.0000')
        ->assertJsonPath('data.compliance_pct', '90.00');

    $this->deleteJson("/api/qc-inspections/{$ulid}")->assertNoContent();

    expect(QcInspection::query()->where('ulid', $ulid)->exists())->toBeFalse();
});

it('merekam hasil dengan invariant kuantitas dan matriks transisi status', function () {
    [$company, $branch] = qcCompanyBranch();
    $warehouse = qcWarehouse($branch);
    $product = qcProduct($company);
    $receipt = qcGoodsReceipt($company, $warehouse);
    $user = qcUser($branch);
    Sanctum::actingAs($user);

    $inspection = QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'inspection_number' => 'INS-2027-0002',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'inspected_qty' => '10.0000',
        'status' => QcInspection::STATUS_DRAFT,
    ]);

    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_IN_PROGRESS,
        'results' => [['label' => 'Suhu sesuai spesifikasi', 'passed' => true]],
    ])->assertOk()
        ->assertJsonPath('data.status', QcInspection::STATUS_IN_PROGRESS)
        ->assertJsonPath('data.inspector_user_id', $user->id);

    expect($inspection->fresh()->inspected_at)->not->toBeNull();

    // Invariant: 8 + 3 > 10 -> 422.
    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_PASSED,
        'passed_qty' => '8.0000',
        'failed_qty' => '3.0000',
    ])->assertStatus(422)->assertJsonValidationErrors('passed_qty');

    // Transisi in_progress -> passed sah.
    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_PASSED,
        'passed_qty' => '8.0000',
        'failed_qty' => '2.0000',
    ])->assertOk()
        ->assertJsonPath('data.status', QcInspection::STATUS_PASSED)
        ->assertJsonPath('data.compliance_pct', '80.00');

    // Status terminal immutable.
    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_FAILED,
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.invalid_status_transition');

    // draft -> draft juga bukan transisi sah.
    $draft = QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'inspection_number' => 'INS-2027-0003',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'inspected_qty' => '4.0000',
        'status' => QcInspection::STATUS_DRAFT,
    ]);

    $this->postJson("/api/qc-inspections/{$draft->ulid}/record", [
        'status' => QcInspection::STATUS_DRAFT,
    ])->assertStatus(422)->assertJsonPath('error_code', 'qc.invalid_status_transition');
});

it('menegakkan invariant kuantitas pada PUT parsial', function () {
    [$company, $branch] = qcCompanyBranch();
    $warehouse = qcWarehouse($branch);
    $product = qcProduct($company);
    $receipt = qcGoodsReceipt($company, $warehouse);
    Sanctum::actingAs(qcUser($branch));

    $inspection = QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'inspection_number' => 'INS-2027-0004',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'inspected_qty' => '10.0000',
        'passed_qty' => '6.0000',
        'failed_qty' => '1.0000',
        'status' => QcInspection::STATUS_DRAFT,
    ]);

    // Hanya failed_qty dikirim; inspected_qty efektif = 10 -> 6 + 5 > 10 ditolak.
    $this->putJson("/api/qc-inspections/{$inspection->ulid}", ['failed_qty' => '5.0000'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('passed_qty');

    $this->putJson("/api/qc-inspections/{$inspection->ulid}", ['failed_qty' => '4.0000'])
        ->assertOk()
        ->assertJsonPath('data.failed_qty', '4.0000')
        ->assertJsonPath('data.compliance_pct', '60.00');
});

it('menyembunyikan record lintas perusahaan dan lintas cabang dengan 404', function () {
    [$company, $branch] = qcCompanyBranch();
    $plan = qcPlan($company, ['branch_id' => $branch->id]);

    [$otherCompany, $otherBranch] = qcCompanyBranch();
    $otherPlan = qcPlan($otherCompany, ['branch_id' => $otherBranch->id]);

    $sameCompanyBranch = Branch::factory()->create(['company_id' => $company->id]);
    $sameCompanyOtherPlan = qcPlan($company, ['branch_id' => $sameCompanyBranch->id]);

    Sanctum::actingAs(qcUser($branch));

    $this->getJson("/api/qc-inspection-plans/{$otherPlan->ulid}")->assertNotFound();
    $this->putJson("/api/qc-inspection-plans/{$otherPlan->ulid}", ['name' => 'Bocor'])->assertNotFound();
    $this->deleteJson("/api/qc-inspection-plans/{$otherPlan->ulid}")->assertNotFound();

    $this->getJson("/api/qc-inspection-plans/{$sameCompanyOtherPlan->ulid}")->assertNotFound();
    $this->putJson("/api/qc-inspection-plans/{$sameCompanyOtherPlan->ulid}", ['name' => 'Bocor'])->assertNotFound();

    $this->getJson("/api/qc-inspection-plans/{$plan->ulid}")->assertOk();

    // Record route-bound cabang lain tetap 404 walau payload tidak valid (validasi belum jalan).
    $this->putJson("/api/qc-inspection-plans/{$sameCompanyOtherPlan->ulid}", ['branch_id' => 'bukan-angka'])
        ->assertNotFound();

    // ULID acak juga 404 (tidak ada fallback ke record lain).
    $this->getJson('/api/qc-inspection-plans/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

    // Daftar menyembunyikan cabang lain.
    $this->getJson('/api/qc-inspection-plans?per_page=100')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $plan->ulid);
});

it('memberi 422 seragam untuk FK payload yang tidak ada maupun milik perusahaan lain', function () {
    [$company, $branch] = qcCompanyBranch();
    $warehouse = qcWarehouse($branch);
    $product = qcProduct($company);
    $receipt = qcGoodsReceipt($company, $warehouse);
    [$otherCompany, $otherBranch] = qcCompanyBranch();
    $foreignProduct = qcProduct($otherCompany);
    $foreignWarehouse = qcWarehouse($otherBranch);
    $foreignReceipt = qcGoodsReceipt($otherCompany, $foreignWarehouse);
    Sanctum::actingAs(qcUser($branch));

    $missingPlan = $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-MISSING-1',
        'name' => 'Produk Hilang',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'criteria' => [],
        'product_id' => 999999,
    ]);

    $foreignPlan = $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-FOREIGN-1',
        'name' => 'Produk Lintas',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'criteria' => [],
        'product_id' => $foreignProduct->id,
    ]);

    expect($missingPlan->status())->toBe(422)
        ->and($foreignPlan->status())->toBe(422)
        ->and($missingPlan->json('error_code'))->toBe('qc.scope_mismatch')
        ->and($foreignPlan->json('error_code'))->toBe('qc.scope_mismatch');

    $missingBranch = $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-BRANCH-1',
        'name' => 'Cabang Hilang',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'criteria' => [],
        'branch_id' => 999999,
    ]);

    $foreignBranch = $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-BRANCH-2',
        'name' => 'Cabang Lintas',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
        'criteria' => [],
        'branch_id' => $otherBranch->id,
    ]);

    expect($missingBranch->status())->toBe(422)
        ->and($foreignBranch->status())->toBe(422)
        ->and($missingBranch->json('error_code'))->toBe('qc.scope_mismatch')
        ->and($foreignBranch->json('error_code'))->toBe('qc.scope_mismatch');

    $missingSource = $this->postJson('/api/qc-inspections', [
        'inspection_number' => 'INS-MISSING-1',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => 999999,
        'product_id' => $product->id,
    ]);

    $foreignSource = $this->postJson('/api/qc-inspections', [
        'inspection_number' => 'INS-FOREIGN-1',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $foreignReceipt->id,
        'product_id' => $product->id,
    ]);

    expect($missingSource->status())->toBe(422)
        ->and($foreignSource->status())->toBe(422)
        ->and($missingSource->json('error_code'))->toBe('qc.source_mismatch')
        ->and($foreignSource->json('error_code'))->toBe('qc.source_mismatch');

    $missingLot = $this->postJson('/api/qc-inspections', [
        'inspection_number' => 'INS-MISSING-2',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'product_lot_id' => 999999,
    ]);

    expect($missingLot->status())->toBe(422)
        ->and($missingLot->json('error_code'))->toBe('qc.scope_mismatch');
});

it('menolak hapus rencana, kategori, produk, dan cabang yang masih dirujuk inspeksi', function () {
    [$company, $branch] = qcCompanyBranch();
    $warehouse = qcWarehouse($branch);
    $category = ProductCategory::factory()->create();
    $product = qcProduct($company, ['product_category_id' => $category->id]);
    $receipt = qcGoodsReceipt($company, $warehouse);
    $plan = qcPlan($company, [
        'branch_id' => $branch->id,
        'product_id' => $product->id,
        'product_category_id' => $category->id,
    ]);

    QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'qc_inspection_plan_id' => $plan->id,
        'inspection_number' => 'INS-2027-0005',
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => $receipt->id,
        'product_id' => $product->id,
        'status' => QcInspection::STATUS_DRAFT,
    ]);

    Sanctum::actingAs(qcUser($branch, ['product', 'product.delete', 'product_category', 'product_category.delete']));

    $this->deleteJson("/api/qc-inspection-plans/{$plan->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.plan_in_use');

    $this->deleteJson("/api/products/{$product->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.product_in_use');

    $this->deleteJson("/api/product-categories/{$category->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.product_category_in_use');

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['branch', 'branch.delete']));

    $this->deleteJson("/api/branches/{$branch->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.branch_in_use');
});

it('mewajibkan permission qc_inspection untuk baca dan tulis', function () {
    [$company, $branch] = qcCompanyBranch();
    Sanctum::actingAs(createTestUserWithPermissions([]));

    $this->getJson('/api/qc-inspection-plans')->assertForbidden();
    $this->getJson('/api/qc-inspections')->assertForbidden();
    $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-NOPERM',
        'name' => 'Tanpa Izin',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
    ])->assertForbidden();

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['qc_inspection']));

    $this->getJson('/api/qc-inspection-plans')->assertOk();
    $this->getJson('/api/qc-inspections')->assertOk();

    $this->postJson('/api/qc-inspection-plans', [
        'code' => 'QC-NOPERM',
        'name' => 'Tanpa Izin Tulis',
        'stage' => QcInspectionPlan::STAGE_INCOMING,
    ])->assertForbidden();
});
