<?php

use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * @return array{wave_ulid: string, task_ulid: string, allocation_ulids: list<string>}
 */
function batchPickCreateReleasedWave(
    int $warehouseId,
    int $stagingBinId,
    array $orderIds,
): array {
    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouseId,
        'picking_mode' => 'batch',
        'staging_bin_id' => $stagingBinId,
        'delivery_order_ids' => $orderIds,
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    $wave = WarehousePickWave::query()->where('ulid', $waveUlid)->with('tasks.allocations')->firstOrFail();

    return [
        'wave_ulid' => $waveUlid,
        'task_ulid' => (string) $wave->tasks->firstOrFail()->ulid,
        'allocation_ulids' => $wave->tasks->firstOrFail()->allocations
            ->pluck('ulid')
            ->map(fn ($ulid): string => (string) $ulid)
            ->all(),
    ];
}

it('menggabungkan kebutuhan identik lintas pesanan menjadi satu tugas batch dengan alokasi sortasi', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-BATCH', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);

    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertCreated();

    expect($response->json('data.picking_mode'))->toBe('batch');

    $tasks = $response->json('data.tasks');

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]['delivery_order_id'])->toBeNull()
        ->and($tasks[0]['requested_qty'])->toBe('10.0000')
        ->and($tasks[0]['source_bin_id'])->toBe($binA->id)
        ->and($tasks[0]['allocations'])->toHaveCount(2);

    $allocationsByOrder = collect($tasks[0]['allocations'])->keyBy('delivery_order_id');

    expect($allocationsByOrder[$orderA->id]['allocated_qty'])->toBe('4.0000')
        ->and($allocationsByOrder[$orderB->id]['allocated_qty'])->toBe('6.0000')
        ->and($allocationsByOrder[$orderA->id]['target_staging_bin_id'])->toBe($binB->id)
        ->and($allocationsByOrder[$orderA->id]['status'])->toBe('pending');
});

it('menyajikan pick-list terstruktur terurut pick_sequence dengan total BCMath', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-LIST', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);

    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertCreated()->json('data.ulid');

    $document = getJson("/api/warehouse-pick-waves/{$waveUlid}/pick-list")->assertOk();

    expect($document->json('data.wave.ulid'))->toBe($waveUlid)
        ->and($document->json('data.wave.picking_mode'))->toBe('batch')
        ->and($document->json('data.tasks'))->toHaveCount(1)
        ->and($document->json('data.tasks.0.pick_sequence'))->toBe($binA->pick_sequence)
        ->and($document->json('data.tasks.0.source_bin.code'))->toBe($binA->code)
        ->and($document->json('data.tasks.0.product.code'))->toBe($product->code)
        ->and($document->json('data.tasks.0.lot.lot_number'))->toBe('LOT-LIST')
        ->and($document->json('data.tasks.0.allocations'))->toHaveCount(2)
        ->and($document->json('data.totals.tasks'))->toBe(1)
        ->and($document->json('data.totals.allocations'))->toBe(2)
        ->and($document->json('data.totals.requested_qty'))->toBe('10.0000')
        ->and($document->json('data.totals.picked_qty'))->toBe('0.0000');
});

it('menyelesaikan wave batch hanya setelah picking dan seluruh sortasi dikonfirmasi', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SORT', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);

    Sanctum::actingAs($user, ['*']);

    ['wave_ulid' => $waveUlid, 'task_ulid' => $taskUlid, 'allocation_ulids' => $allocationUlids] = batchPickCreateReleasedWave(
        $warehouse->id,
        $binB->id,
        [$orderA->id, $orderB->id],
    );

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$taskUlid}/confirm-pick", [
        'picked_qty' => '10.0000',
        'bin_code' => $binA->barcode,
        'product_code' => $product->code,
        'lot_number' => 'LOT-SORT',
    ])
        ->assertOk()
        ->assertJsonPath('data.task.status', 'picked')
        ->assertJsonPath('data.wave.status', 'in_progress');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => array_map(fn (string $ulid): array => ['ulid' => $ulid], $allocationUlids),
    ])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.tasks.0.allocations.0.status', 'sorted')
        ->assertJsonPath('data.tasks.0.allocations.1.status', 'sorted');

    expect(WarehousePickTaskAllocation::query()
        ->whereIn('ulid', $allocationUlids)
        ->where('status', WarehousePickTaskAllocation::STATUS_SORTED)
        ->count())->toBe(2);
});

it('mendukung short sort dan menolak sortasi berlebih atau ganda', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SHORT-SORT', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    Sanctum::actingAs($user, ['*']);

    ['wave_ulid' => $waveUlid, 'task_ulid' => $taskUlid, 'allocation_ulids' => $allocationUlids] = batchPickCreateReleasedWave(
        $warehouse->id,
        $binB->id,
        [$orderA->id, $orderB->id],
    );

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$taskUlid}/confirm-pick", [
        'picked_qty' => '10.0000',
    ])->assertOk();

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[0], 'sorted_qty' => '6.0000']],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.sortation_qty_exceeds_allocated');

    $sortedResponse = postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[0]]],
    ])->assertOk()->assertJsonPath('data.status', 'in_progress');

    $sortedAllocations = collect($sortedResponse->json('data.tasks.0.allocations'))->keyBy('ulid');

    expect($sortedAllocations[$allocationUlids[0]]['status'])->toBe('sorted');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[0]]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.sortation_already_confirmed');

    $shortResponse = postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[1], 'sorted_qty' => '2.0000']],
    ])->assertOk()->assertJsonPath('data.status', 'completed');

    $shortAllocations = collect($shortResponse->json('data.tasks.0.allocations'))->keyBy('ulid');

    expect($shortAllocations[$allocationUlids[1]]['status'])->toBe('short');
});

it('mewajibkan staging bin untuk wave batch', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-NO-STAGE', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'delivery_order_ids' => [$order->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_staging_bin_required');

    expect(WarehousePickWave::query()->count())->toBe(0);
});

it('mendeteksi duplikasi wave aktif lewat alokasi batch dan mengizinkan rencana ulang setelah batal', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-BATCH-DUP', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $payload = [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$order->id],
    ];

    $waveUlid = postJson('/api/warehouse-pick-waves', $payload)->assertCreated()->json('data.ulid');

    postJson('/api/warehouse-pick-waves', [
        ...$payload,
        'picking_mode' => 'wave',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_task_already_assigned');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/cancel")->assertOk();

    expect(WarehousePickTaskAllocation::query()
        ->where('status', WarehousePickTaskAllocation::STATUS_CANCELLED)
        ->exists())->toBeTrue();

    postJson('/api/warehouse-pick-waves', $payload)->assertCreated();
});

it('mengembalikan 404 saat sortasi memakai alokasi dari wave lain', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-FOREIGN-ALLOC', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs($user, ['*']);

    ['wave_ulid' => $waveAUlid] = batchPickCreateReleasedWave($warehouse->id, $binB->id, [$orderA->id]);
    ['allocation_ulids' => $foreignAllocations] = batchPickCreateReleasedWave($warehouse->id, $binB->id, [$orderB->id]);

    postJson("/api/warehouse-pick-waves/{$waveAUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $foreignAllocations[0]]],
    ])->assertNotFound();
});

it('mewajibkan tugas selesai dipicking sebelum sortasi dan membatasi total sorted_qty ke picked_qty', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SORT-GUARD', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);
    Sanctum::actingAs($user, ['*']);

    ['wave_ulid' => $waveUlid, 'task_ulid' => $taskUlid, 'allocation_ulids' => $allocationUlids] = batchPickCreateReleasedWave(
        $warehouse->id,
        $binB->id,
        [$orderA->id, $orderB->id],
    );

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[0]]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.sortation_task_not_picked');

    // Picked 5 dari total alokasi 10: sortasi tetap tidak boleh melebihi kuantitas picked.
    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$taskUlid}/confirm-pick", [
        'picked_qty' => '5.0000',
    ])->assertOk();

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[0], 'sorted_qty' => '2.0000']],
    ])->assertOk();

    expect(WarehousePickTaskAllocation::query()->where('ulid', $allocationUlids[0])->value('status'))
        ->toBe(WarehousePickTaskAllocation::STATUS_SHORT);

    postJson("/api/warehouse-pick-waves/{$waveUlid}/confirm-sortation", [
        'allocations' => [['ulid' => $allocationUlids[1], 'sorted_qty' => '4.0000']],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.sortation_qty_exceeds_picked');
});

it('memakai foreign key non-nullable dan menolak hapus bin staging yang masih dipakai', function () {
    foreach (['delivery_order_id', 'delivery_order_item_id'] as $column) {
        $definition = collect(Schema::getColumns('warehouse_pick_task_allocations'))->firstWhere('name', $column);

        expect($definition)->not->toBeNull()->and($definition['nullable'])->toBeFalse();
    }

    [$company, $branch, , $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-BIN-GUARD', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs(wmsPickUser($branch, [...WMS_PICK_PERMISSIONS, 'warehouse_location', 'warehouse_location.delete']), ['*']);

    batchPickCreateReleasedWave($warehouse->id, $binB->id, [$order->id]);

    $this->deleteJson("/api/warehouse-bins/{$binB->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_in_use');
});

it('menolak staging bin staging yang tidak aktif saat membuat wave batch', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-INACTIVE-STAGE', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    WarehouseBin::query()->whereKey($binB->id)->update(['is_active' => false]);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$order->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_staging_bin_inactive');
});

it('menyediakan pick-list mode wave tanpa alokasi sortasi', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-WAVE-LIST', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    getJson("/api/warehouse-pick-waves/{$waveUlid}/pick-list")
        ->assertOk()
        ->assertJsonPath('data.wave.picking_mode', 'wave')
        ->assertJsonPath('data.tasks.0.allocations', [])
        ->assertJsonPath('data.totals.requested_qty', '3.0000');
});

it('menyertakan porsi per pesanan pada resource wave batch', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-RESOURCE', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '6.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertCreated()->json('data.ulid');

    getJson("/api/warehouse-pick-waves/{$waveUlid}")
        ->assertOk()
        ->assertJsonCount(1, 'data.tasks')
        ->assertJsonCount(2, 'data.tasks.0.allocations')
        ->assertJsonStructure([
            'data' => [
                'ulid',
                'wave_number',
                'picking_mode',
                'tasks' => [
                    ['ulid', 'requested_qty', 'allocations' => [['ulid', 'allocated_qty', 'delivery_order']]],
                ],
            ],
        ]);

    expect(WarehousePickTask::query()->where('warehouse_pick_wave_id', WarehousePickWave::query()->where('ulid', $waveUlid)->value('id'))->count())->toBe(1);
});

it('menolak ubah atau hapus DO yang dialokasikan ke wave batch aktif', function () {
    [$company, $branch, , $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-DO-LOCK', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order, $items] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs(
        wmsPickUser($branch, [...WMS_PICK_PERMISSIONS, 'delivery_order', 'delivery_order.delete', 'delivery_order.edit']),
        ['*'],
    );

    batchPickCreateReleasedWave($warehouse->id, $binB->id, [$order->id]);

    // Ganti baris (`items`) tanpa ubah gudang: FK RESTRICT alokasi harus menjadi 422, bukan 500.
    $this->putJson("/api/delivery-orders/{$order->ulid}", [
        'items' => [[
            'sales_order_item_id' => $items[0]->sales_order_item_id,
            'quantity_delivered' => '3.00',
        ]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_in_use');

    // Ubah gudang tanpa baris: mutasi warehouse_id tidak boleh lolos diam-diam.
    $otherWarehouse = wmsPickWarehouse($branch);

    $this->putJson("/api/delivery-orders/{$order->ulid}", [
        'warehouse_id' => $otherWarehouse->id,
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_in_use');

    $this->deleteJson("/api/delivery-orders/{$order->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_in_use');
});

it('menolak wave kedua saat stok sudah dikomit wave batch aktif', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-BATCH-COMMIT', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $payload = fn (int $orderId): array => [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$orderId],
    ];

    // Wave batch pertama mengomit 3 dari 5 unit.
    postJson('/api/warehouse-pick-waves', $payload($orderA->id))->assertCreated();

    // Wave kedua butuh 3 unit, sisa hanya 2 -> 422 (komitmen batch aktif ikut dihitung).
    postJson('/api/warehouse-pick-waves', $payload($orderB->id))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_insufficient_stock');

    expect(WarehousePickWave::query()->count())->toBe(1);
});

it('menolak konfirmasi sortasi pada wave draft dan cancelled', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SORT-STATE', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $payload = fn (int $orderId): array => [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'batch',
        'staging_bin_id' => $binB->id,
        'delivery_order_ids' => [$orderId],
    ];

    $draftWaveUlid = postJson('/api/warehouse-pick-waves', $payload($orderA->id))
        ->assertCreated()->json('data.ulid');

    $draftAllocations = WarehousePickWave::query()
        ->where('ulid', $draftWaveUlid)
        ->with('tasks.allocations')
        ->firstOrFail()
        ->tasks
        ->flatMap(fn (WarehousePickTask $task) => $task->allocations)
        ->pluck('ulid')
        ->map(fn ($ulid): string => (string) $ulid)
        ->all();

    postJson("/api/warehouse-pick-waves/{$draftWaveUlid}/confirm-sortation", [
        'allocations' => array_map(fn (string $ulid): array => ['ulid' => $ulid], $draftAllocations),
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_not_released');

    $cancelledWaveUlid = postJson('/api/warehouse-pick-waves', $payload($orderB->id))
        ->assertCreated()->json('data.ulid');

    $cancelledAllocations = WarehousePickWave::query()
        ->where('ulid', $cancelledWaveUlid)
        ->with('tasks.allocations')
        ->firstOrFail()
        ->tasks
        ->flatMap(fn (WarehousePickTask $task) => $task->allocations)
        ->pluck('ulid')
        ->map(fn ($ulid): string => (string) $ulid)
        ->all();

    postJson("/api/warehouse-pick-waves/{$cancelledWaveUlid}/cancel")->assertOk();

    postJson("/api/warehouse-pick-waves/{$cancelledWaveUlid}/confirm-sortation", [
        'allocations' => array_map(fn (string $ulid): array => ['ulid' => $ulid], $cancelledAllocations),
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_not_released');
});
