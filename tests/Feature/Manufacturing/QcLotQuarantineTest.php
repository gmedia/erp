<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcLotDisposition;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Wms\AllocateStockLotsService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

uses(RefreshDatabase::class)->group('manufacturing');

const QCD_PERMISSIONS = ['qc_lot_disposition', 'qc_inspection', 'qc_inspection.edit', 'qc_inspection.delete'];

/**
 * @return array{0: Company, 1: Branch}
 */
function qcdCompanyBranch(): array
{
    Company::query()->where('is_default', true)->update(['is_default' => false]);
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function qcdUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make($branch->id, QCD_PERMISSIONS, $extraPermissions);
}

function qcdWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

function qcdProduct(Company $company, Branch $branch, array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'status' => 'active',
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'tracking_mode' => Product::TRACKING_LOT,
        'picking_strategy' => Product::PICKING_FEFO,
    ], $overrides));
}

function qcdLot(
    Branch $branch,
    Product $product,
    Warehouse $warehouse,
    string $status = ProductLot::STATUS_ACTIVE,
    array $overrides = [],
): ProductLot {
    return ProductLot::query()->create(array_merge([
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => 'LOT-' . strtoupper(substr(md5((string) random_int(1, PHP_INT_MAX)), 0, 10)),
        'qty_on_hand' => '10.0000',
        'qty_reserved' => '0.0000',
        'unit_cost' => '1000.0000',
        'status' => $status,
        'expiry_date' => '2027-12-31',
    ], $overrides));
}

function qcdReceipt(Company $company, Warehouse $warehouse): GoodsReceipt
{
    return GoodsReceipt::factory()->create([
        'company_id' => $company->id,
        'warehouse_id' => $warehouse->id,
    ]);
}

function qcdInspection(Company $company, Branch $branch, Product $product, ?ProductLot $lot, string $number): QcInspection
{
    return QcInspection::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'inspection_number' => $number,
        'source_type' => QcInspection::SOURCE_GOODS_RECEIPT,
        'source_id' => qcdReceipt($company, Warehouse::query()->where('branch_id', $branch->id)->firstOrFail())->id,
        'product_id' => $product->id,
        'product_lot_id' => $lot?->id,
        'inspected_qty' => '10.0000',
        'passed_qty' => '0.0000',
        'failed_qty' => '0.0000',
        'status' => QcInspection::STATUS_DRAFT,
    ]);
}

it('menyediakan skema disposisi lot dengan ULID, status rejected, dan FK RESTRICT', function () {
    $ulid = collect(Schema::getColumns('qc_lot_dispositions'))->firstWhere('name', 'ulid');

    expect($ulid)->not->toBeNull()
        ->and($ulid['nullable'])->toBeFalse()
        ->and(Schema::hasIndex('qc_lot_dispositions', ['ulid'], 'unique'))->toBeTrue()
        ->and((new QcLotDisposition)->getRouteKeyName())->toBe('ulid')
        ->and(ProductLot::STATUS_REJECTED)->toBe('rejected')
        ->and(Schema::hasIndex('qc_lot_dispositions', ['company_id', 'product_lot_id', 'disposed_at']))->toBeTrue();

    $restricted = collect(Schema::getForeignKeys('qc_lot_dispositions'))
        ->filter(fn (array $fk): bool => in_array($fk['on_delete'], ['restrict', 'RESTRICT'], true))
        ->pluck('columns')
        ->flatten()
        ->all();

    expect($restricted)->toContain('company_id', 'product_lot_id', 'qc_inspection_id', 'disposed_by_user_id');
});

it('menegakkan matriks transisi karantina, rilis, dan tolak dengan riwayat disposisi', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);
    Sanctum::actingAs(qcdUser($branch));

    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", [
        'reason' => 'Kadar air melebihi batas spesifikasi.',
    ])->assertOk()
        ->assertJsonPath('data.status', ProductLot::STATUS_QUARANTINE)
        ->assertJsonPath('data.ulid', $lot->ulid);

    $this->assertDatabaseHas('qc_lot_dispositions', [
        'product_lot_id' => $lot->id,
        'from_status' => ProductLot::STATUS_ACTIVE,
        'to_status' => ProductLot::STATUS_QUARANTINE,
    ]);

    // Active -> release bukan transisi sah.
    $this->postJson("/api/product-lots/{$lot->ulid}/release", [
        'reason' => 'Rilis setelah verifikasi ulang mutu.',
    ])->assertOk()
        ->assertJsonPath('data.status', ProductLot::STATUS_ACTIVE);

    // Active -> release lagi tetap 422.
    $this->postJson("/api/product-lots/{$lot->ulid}/release", [
        'reason' => 'Rilis kedua tidak sah.',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.invalid_lot_transition');

    // Active -> reject tidak sah; harus melalui karantina.
    $this->postJson("/api/product-lots/{$lot->ulid}/reject", [
        'reason' => 'Lot rusak dan tidak dapat dipakai.',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.invalid_lot_transition');

    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", [
        'reason' => 'Lot rusak ditemukan saat inspeksi akhir.',
    ])->assertOk();

    $this->postJson("/api/product-lots/{$lot->ulid}/reject", [
        'reason' => 'Lot rusak dan tidak dapat dipakai.',
    ])->assertOk()
        ->assertJsonPath('data.status', ProductLot::STATUS_REJECTED);

    // rejected terminal: semua transisi ditolak 422.
    foreach (['quarantine', 'release', 'reject'] as $action) {
        $this->postJson("/api/product-lots/{$lot->ulid}/{$action}", [
            'reason' => 'Transisi setelah status terminal.',
        ])->assertStatus(422)->assertJsonPath('error_code', 'qc.invalid_lot_transition');
    }

    // Reason wajib 5..500 karakter.
    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", ['reason' => 'x'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    $this->getJson("/api/product-lots/{$lot->ulid}/dispositions")
        ->assertOk()
        ->assertJsonCount(4, 'data')
        ->assertJsonPath('data.0.to_status', ProductLot::STATUS_REJECTED)
        ->assertJsonPath('data.3.to_status', ProductLot::STATUS_QUARANTINE);
});

it('mengarantina lot otomatis saat inspeksi gagal atau conditional dengan qty gagal', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);
    $user = qcdUser($branch);
    Sanctum::actingAs($user);

    $failed = qcdInspection($company, $branch, $product, $lot, 'INS-QCD-0001');

    $this->postJson("/api/qc-inspections/{$failed->ulid}/record", [
        'status' => QcInspection::STATUS_FAILED,
        'passed_qty' => '7.0000',
        'failed_qty' => '3.0000',
    ])->assertOk();

    expect((string) $lot->fresh()->status)->toBe(ProductLot::STATUS_QUARANTINE)
        ->and(QcLotDisposition::query()->where('qc_inspection_id', $failed->id)->where('to_status', ProductLot::STATUS_QUARANTINE)->exists())->toBeTrue();

    // Inspeksi lain yang lulus tidak melepas karantina yang dibuat inspeksi berbeda.
    $otherLot = qcdLot($branch, $product, $warehouse);
    $conditional = qcdInspection($company, $branch, $product, $otherLot, 'INS-QCD-0002');

    $this->postJson("/api/qc-inspections/{$conditional->ulid}/record", [
        'status' => QcInspection::STATUS_CONDITIONAL,
        'passed_qty' => '9.0000',
        'failed_qty' => '1.0000',
    ])->assertOk();

    expect((string) $otherLot->fresh()->status)->toBe(ProductLot::STATUS_QUARANTINE);

    $passed = qcdInspection($company, $branch, $product, $lot, 'INS-QCD-0003');

    $this->postJson("/api/qc-inspections/{$passed->ulid}/record", [
        'status' => QcInspection::STATUS_PASSED,
        'passed_qty' => '10.0000',
    ])->assertOk();

    // Karantina milik inspeksi gagal sebelumnya tidak dilepas oleh inspeksi lain.
    expect((string) $lot->fresh()->status)->toBe(ProductLot::STATUS_QUARANTINE);
});

it('merilis lot saat inspeksi yang mengarantinanya lulus', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);
    Sanctum::actingAs(qcdUser($branch));

    $inspection = qcdInspection($company, $branch, $product, $lot, 'INS-QCD-0004');

    // Simulasikan karantina tahap sebelumnya yang ditautkan ke inspeksi ini (mis. hasil antar-tahap),
    // lalu inspeksi final lulus dan harus melepas lot tersebut.
    $lot->forceFill(['status' => ProductLot::STATUS_QUARANTINE])->save();
    QcLotDisposition::query()->create([
        'company_id' => $company->id,
        'product_lot_id' => $lot->id,
        'qc_inspection_id' => $inspection->id,
        'from_status' => ProductLot::STATUS_ACTIVE,
        'to_status' => ProductLot::STATUS_QUARANTINE,
        'reason' => 'Karantina sementara menunggu hasil inspeksi final.',
        'disposed_at' => now()->subHour(),
    ]);

    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_PASSED,
        'passed_qty' => '10.0000',
    ])->assertOk();

    expect((string) $lot->fresh()->status)->toBe(ProductLot::STATUS_ACTIVE)
        ->and(QcLotDisposition::query()->where('qc_inspection_id', $inspection->id)->where('to_status', ProductLot::STATUS_ACTIVE)->exists())->toBeTrue();
});

it('mengecualikan lot karantina dan rejected dari alokasi FEFO/FIFO', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch, ['picking_strategy' => Product::PICKING_FEFO]);

    $active = qcdLot($branch, $product, $warehouse, ProductLot::STATUS_ACTIVE, [
        'qty_on_hand' => '10.0000',
        'expiry_date' => '2027-12-31',
    ]);
    qcdLot($branch, $product, $warehouse, ProductLot::STATUS_QUARANTINE, [
        'qty_on_hand' => '5.0000',
        'expiry_date' => '2026-06-30',
    ]);
    qcdLot($branch, $product, $warehouse, ProductLot::STATUS_REJECTED, [
        'qty_on_hand' => '5.0000',
        'expiry_date' => '2026-01-31',
    ]);

    $movement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => '0.0000',
        'quantity_out' => '6.0000',
        'unit_cost' => '1000.0000',
        'moved_at' => now(),
    ]);

    app(AllocateStockLotsService::class)->allocateOutbound($movement, $product, 'delivery_order_items', 999999);

    $allocatedLotIds = StockMovementLot::query()
        ->where('stock_movement_id', $movement->id)
        ->pluck('product_lot_id')
        ->unique()
        ->all();

    expect($allocatedLotIds)->toBe([$active->id])
        ->and(bccomp((string) $active->fresh()->qty_on_hand, '4.0000', 4))->toBe(0);

    // Hanya 4 unit aktif tersisa: permintaan berikutnya tidak boleh mengambil lot karantina/rejected.
    $second = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'quantity_in' => '0.0000',
        'quantity_out' => '5.0000',
        'unit_cost' => '1000.0000',
        'moved_at' => now(),
    ]);

    expect(fn () => app(AllocateStockLotsService::class)->allocateOutbound($second, $product, 'delivery_order_items', 999998))
        ->toThrow(ApiErrorException::class);
});

it('menolak disposisi lot lintas perusahaan dan lintas cabang dengan 404', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);

    [$otherCompany, $otherBranch] = qcdCompanyBranch();
    $otherWarehouse = qcdWarehouse($otherBranch);
    $otherProduct = qcdProduct($otherCompany, $otherBranch);
    $foreignLot = qcdLot($otherBranch, $otherProduct, $otherWarehouse);

    $sameCompanyBranch = Branch::factory()->create(['company_id' => $company->id]);
    $sameCompanyWarehouse = qcdWarehouse($sameCompanyBranch);
    $sameCompanyLot = qcdLot($sameCompanyBranch, $product, $sameCompanyWarehouse);

    Sanctum::actingAs(qcdUser($branch));

    foreach (['quarantine', 'release', 'reject'] as $action) {
        $this->postJson("/api/product-lots/{$foreignLot->ulid}/{$action}", ['reason' => 'Lintas perusahaan.'])
            ->assertNotFound();
        $this->postJson("/api/product-lots/{$sameCompanyLot->ulid}/{$action}", ['reason' => 'Lintas cabang.'])
            ->assertNotFound();
    }

    $this->getJson("/api/product-lots/{$foreignLot->ulid}/dispositions")->assertNotFound();
    $this->getJson("/api/product-lots/{$sameCompanyLot->ulid}/dispositions")->assertNotFound();
    $this->getJson("/api/product-lots/{$lot->ulid}/dispositions")->assertOk();

    // Payload tidak valid pada lot cabang lain tetap 404 (otorisasi sebelum validasi).
    $this->postJson("/api/product-lots/{$sameCompanyLot->ulid}/quarantine", ['reason' => 'x'])
        ->assertNotFound();
});

it('menolak hapus inspeksi yang masih dirujuk disposisi lot', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);
    Sanctum::actingAs(qcdUser($branch));

    $inspection = qcdInspection($company, $branch, $product, $lot, 'INS-QCD-0005');

    $this->postJson("/api/qc-inspections/{$inspection->ulid}/record", [
        'status' => QcInspection::STATUS_FAILED,
        'failed_qty' => '10.0000',
    ])->assertOk();

    $this->deleteJson("/api/qc-inspections/{$inspection->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'qc.inspection_in_use');

    expect(QcInspection::query()->whereKey($inspection->id)->exists())->toBeTrue();
});

it('mencegah hapus lot yang masih dirujuk disposisi lewat FK RESTRICT', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);
    Sanctum::actingAs(qcdUser($branch));

    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", [
        'reason' => 'Karantina menunggu keputusan mutu.',
    ])->assertOk();

    expect(fn () => ProductLot::query()->whereKey($lot->id)->delete())
        ->toThrow(QueryException::class);

    expect(ProductLot::query()->whereKey($lot->id)->exists())->toBeTrue();
});

it('mewajibkan permission qc_lot_disposition untuk disposisi dan riwayat', function () {
    [$company, $branch] = qcdCompanyBranch();
    $warehouse = qcdWarehouse($branch);
    $product = qcdProduct($company, $branch);
    $lot = qcdLot($branch, $product, $warehouse);

    Sanctum::actingAs(createTestUserWithPermissions([]));

    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", ['reason' => 'Tanpa izin disposisi.'])
        ->assertForbidden();
    $this->getJson("/api/product-lots/{$lot->ulid}/dispositions")->assertForbidden();

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['qc_lot_disposition']));

    $this->getJson("/api/product-lots/{$lot->ulid}/dispositions")->assertOk();
    $this->postJson("/api/product-lots/{$lot->ulid}/quarantine", ['reason' => 'Tanpa izin tulis inspeksi.'])
        ->assertOk();
});
