<?php

use App\Exports\GoodsReceiptExport;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('goods-receipts');

beforeEach(function () {
    $user = createTestUserWithPermissions(['goods_receipt']);
    Sanctum::actingAs($user, ['*']);
});

/**
 * Penerimaan barang jadi subkontrak: GR tanpa purchase order, hanya terkait subcontract order.
 */
function subcontractGoodsReceipt(): GoodsReceipt
{
    $company = Company::factory()->create();
    $supplier = Supplier::factory()->create(['company_id' => $company->id]);
    $order = SubcontractOrder::query()->create([
        'company_id' => $company->id,
        'supplier_id' => $supplier->id,
        'order_number' => 'SKO-EXPORT-0001',
        'status' => SubcontractOrder::STATUS_IN_PROGRESS,
    ]);

    return GoodsReceipt::factory()->create([
        'purchase_order_id' => null,
        'subcontract_order_id' => $order->id,
    ]);
}

test('it exports subcontract goods receipts without a purchase order', function () {
    Excel::fake();
    Storage::fake('public');

    subcontractGoodsReceipt();

    $response = postJson('/api/goods-receipts/export', [
        'status' => 'draft',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    Excel::assertStored('exports/' . $response->json('filename'), 'public');
});

test('goods receipt export maps subcontract receipts without a purchase order', function () {
    $receipt = subcontractGoodsReceipt();

    $export = new GoodsReceiptExport([]);
    $rows = $export->query()->get()->map(fn (GoodsReceipt $gr) => $export->map($gr));

    expect($rows)->toHaveCount(1);
    expect($rows->first()[0])->toBe($receipt->id);
    expect($rows->first()[2])->toBeNull(); // PO Number
    expect($rows->first()[3])->toBeNull(); // Supplier
});

test('it exports goods receipts and returns file url', function () {
    Excel::fake();
    Storage::fake('public');
    GoodsReceipt::factory()->create();

    $response = postJson('/api/goods-receipts/export', [
        'status' => 'draft',
    ]);

    $response->assertOk()
        ->assertJsonStructure(['url', 'filename']);

    $filename = $response->json('filename');
    expect($filename)->toContain('goods_receipts_export_');
    Excel::assertStored('exports/' . $filename, 'public');
});
