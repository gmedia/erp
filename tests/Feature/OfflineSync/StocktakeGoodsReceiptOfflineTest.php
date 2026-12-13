<?php

use App\Models\GoodsReceipt;
use App\Models\InventoryStocktake;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Support\Concurrency\StaleRecordGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('offline-sync');

/*
 * Operasi offline stocktake + goods receipt (T5C2-PR2, #1369).
 *
 * - Idempotensi: kunci `Idempotency-Key` yang sama dengan payload sama me-replay respons tersimpan
 *   tanpa menjalankan controller ulang (tidak ada hitungan/posting ganda).
 * - Konflik versi: `expected_updated_at` yang sudah usang ditolak 409 `stale_record.conflict` sebelum
 *   efek samping apa pun, dan payload klien tidak menimpa perubahan orang lain.
 */

beforeEach(function () {
    Sanctum::actingAs(createTestUserWithPermissions([
        'inventory_stocktake',
        'inventory_stocktake.create',
        'inventory_stocktake.edit',
        'goods_receipt',
        'goods_receipt.create',
        'goods_receipt.edit',
    ]));
});

/** Kunci idempotensi ULID 26 karakter (sama seperti dikirim klien). */
function offlineKey(): string
{
    return strtolower((string) Str::ulid());
}

test('stocktake update replays the stored response for the same Idempotency-Key without re-executing', function () {
    $stocktake = InventoryStocktake::factory()->create(['status' => 'draft', 'stocktake_number' => 'STK-OFF-0001']);
    $stocktake->refresh();
    $key = offlineKey();
    $payload = ['notes' => 'Hitungan gudang A', StaleRecordGuard::FIELD => $stocktake->updated_at->toIso8601String()];

    $first = putJson("/api/inventory-stocktakes/{$stocktake->id}", $payload, ['Idempotency-Key' => $key]);
    $first->assertOk();
    expect($first->headers->get('Idempotent-Replayed'))->toBe('false');

    // Replay dari antrean: kunci dan payload sama. Controller tidak boleh jalan lagi.
    $replay = putJson("/api/inventory-stocktakes/{$stocktake->id}", $payload, ['Idempotency-Key' => $key]);
    $replay->assertOk();
    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true');
    expect($replay->json('id'))->toBe($first->json('id'));
});

test('stocktake update with the same Idempotency-Key but a different payload is rejected with idempotency.payload_mismatch', function () {
    $stocktake = InventoryStocktake::factory()->create(['status' => 'draft']);
    $key = offlineKey();

    putJson("/api/inventory-stocktakes/{$stocktake->id}", ['notes' => 'A'], ['Idempotency-Key' => $key])->assertOk();

    putJson("/api/inventory-stocktakes/{$stocktake->id}", ['notes' => 'B'], ['Idempotency-Key' => $key])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'idempotency.payload_mismatch');
});

test('stocktake update is rejected with stale_record.conflict when expected_updated_at is outdated', function () {
    $stocktake = InventoryStocktake::factory()->create(['status' => 'draft', 'notes' => 'Asli']);
    $seenAt = $stocktake->fresh()->updated_at->copy();

    // Perubahan dari pengguna lain setelah klien memuat stocktake.
    $stocktake->forceFill(['notes' => 'Diubah orang lain', 'updated_at' => $seenAt->copy()->addMinute()])->saveQuietly();

    putJson("/api/inventory-stocktakes/{$stocktake->id}", [
        'notes' => 'Ubahan klien offline',
        StaleRecordGuard::FIELD => $seenAt->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'stale_record.conflict');

    expect($stocktake->fresh()->notes)->toBe('Diubah orang lain');
});

test('stocktake items sync bumps the parent version so a stale count-line save is rejected', function () {
    $stocktake = InventoryStocktake::factory()->create(['status' => 'draft']);
    // Klien memuat stocktake beberapa menit lalu; jadikan versi awal jelas di masa lalu agar
    // perbandingan presisi detik tidak bergantung pada waktu eksekusi test.
    $stocktake->forceFill(['updated_at' => now()->subMinutes(5)])->saveQuietly();
    $product = Product::factory()->create();
    $unit = Unit::factory()->create();
    $seenAt = $stocktake->fresh()->updated_at->copy();

    $line = [
        'items' => [[
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'system_quantity' => 10,
            'counted_quantity' => 9,
        ]],
    ];

    // Hitungan pertama (versi klien masih valid) berhasil dan menaikkan versi induk.
    $response = postJson("/api/inventory-stocktakes/{$stocktake->id}/items", $line + [
        StaleRecordGuard::FIELD => $seenAt->toIso8601String(),
    ])->assertOk();

    expect($stocktake->fresh()->updated_at->greaterThan($seenAt))->toBeTrue();
    // Respons membawa versi induk terbaru agar klien memakainya sebagai expected_updated_at berikutnya.
    expect($response->json('updated_at'))
        ->toBe($stocktake->fresh()->updated_at->toIso8601String());

    // Klien kedua yang masih memegang versi lama harus ditolak, bukan menimpa hitungan.
    postJson("/api/inventory-stocktakes/{$stocktake->id}/items", $line + [
        StaleRecordGuard::FIELD => $seenAt->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'stale_record.conflict');
});

test('stocktake create replays the stored response for the same Idempotency-Key without a second row', function () {
    $warehouse = Warehouse::factory()->create();
    $key = offlineKey();
    $payload = [
        'warehouse_id' => $warehouse->id,
        'stocktake_date' => now()->toDateString(),
        'status' => 'draft',
    ];

    $first = postJson('/api/inventory-stocktakes', $payload, ['Idempotency-Key' => $key]);
    $first->assertCreated();

    $replay = postJson('/api/inventory-stocktakes', $payload, ['Idempotency-Key' => $key]);
    $replay->assertSuccessful();
    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true');
    expect(InventoryStocktake::query()->where('warehouse_id', $warehouse->id)->count())->toBe(1);
});

test('goods receipt create replays the stored response for the same Idempotency-Key without a second row', function () {
    $purchaseOrder = PurchaseOrder::factory()->create();
    $poItem = PurchaseOrderItem::factory()->create(['purchase_order_id' => $purchaseOrder->id]);
    $warehouse = Warehouse::factory()->create();
    $key = offlineKey();
    $payload = [
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $warehouse->id,
        'receipt_date' => now()->toDateString(),
        'status' => 'draft',
        'items' => [[
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $poItem->product_id,
            'unit_id' => $poItem->unit_id,
            'quantity_received' => '1',
            'quantity_accepted' => '1',
            'unit_price' => '1000',
        ]],
    ];

    $first = postJson('/api/goods-receipts', $payload, ['Idempotency-Key' => $key]);
    $first->assertCreated();

    $replay = postJson('/api/goods-receipts', $payload, ['Idempotency-Key' => $key]);
    $replay->assertSuccessful();
    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true');
    expect(GoodsReceipt::query()->where('warehouse_id', $warehouse->id)->count())->toBe(1);
});

test('goods receipt update replays the stored response for the same Idempotency-Key', function () {
    $goodsReceipt = GoodsReceipt::factory()->create(['status' => 'draft']);
    $goodsReceipt->refresh();
    $key = offlineKey();
    $payload = ['notes' => 'Draft dari perangkat lapangan', StaleRecordGuard::FIELD => $goodsReceipt->updated_at->toIso8601String()];

    $first = putJson("/api/goods-receipts/{$goodsReceipt->id}", $payload, ['Idempotency-Key' => $key]);
    $first->assertOk();

    $replay = putJson("/api/goods-receipts/{$goodsReceipt->id}", $payload, ['Idempotency-Key' => $key]);
    $replay->assertOk();
    expect($replay->headers->get('Idempotent-Replayed'))->toBe('true');
});

test('goods receipt update is rejected with stale_record.conflict before any stock or journal effect', function () {
    $goodsReceipt = GoodsReceipt::factory()->create(['status' => 'draft', 'notes' => 'Asli']);
    $seenAt = $goodsReceipt->fresh()->updated_at->copy();

    $goodsReceipt->forceFill(['notes' => 'Diubah orang lain', 'updated_at' => $seenAt->copy()->addMinute()])->saveQuietly();

    putJson("/api/goods-receipts/{$goodsReceipt->id}", [
        'status' => 'confirmed',
        StaleRecordGuard::FIELD => $seenAt->toIso8601String(),
    ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'stale_record.conflict');

    $fresh = $goodsReceipt->fresh();
    expect($fresh->status)->toBe('draft')
        ->and($fresh->journal_entry_id)->toBeNull()
        ->and($fresh->notes)->toBe('Diubah orang lain');
});
