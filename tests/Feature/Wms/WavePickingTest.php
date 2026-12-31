<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickWave;
use App\Services\StockPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

it('menyediakan skema wave picking aditif dengan ULID sebagai route key', function () {
    foreach (['warehouse_pick_waves', 'warehouse_pick_tasks'] as $table) {
        $ulid = collect(Schema::getColumns($table))->firstWhere('name', 'ulid');

        expect($ulid)->not->toBeNull()
            ->and($ulid['nullable'])->toBeFalse()
            ->and(Schema::hasIndex($table, ['ulid'], 'unique'))->toBeTrue();
    }

    expect((new WarehousePickWave)->getRouteKeyName())->toBe('ulid')
        ->and((new WarehousePickTask)->getRouteKeyName())->toBe('ulid');
});

it('membuat wave dengan tugas urut pick_sequence dan alokasi lot FIFO', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct();
    $oldLot = wmsPickLot($product, $warehouse, 'LOT-OLD', '5.00', null, Carbon::today()->subDays(10));
    $newLot = wmsPickLot($product, $warehouse, 'LOT-NEW', '5.00', null, Carbon::today()->subDay());
    wmsPickInbound($warehouse, $binA, $product, $oldLot, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $newLot, '5.00');
    // Fixture menulis `balance_after` 5 di kedua baris. Saldo gudang sebenarnya 10, dan kini ikut diperiksa (#2261).
    app(StockPostingService::class)->rebuildBalances([[$product->id, $warehouse->id]]);

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '8.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);

    Sanctum::actingAs($user, ['*']);

    $response = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'picking_mode' => 'wave',
        'staging_bin_id' => $binA->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertCreated();

    expect($response->json('data.wave_number'))->toStartWith('WAVE-' . Carbon::now()->format('Y') . '-');

    $tasks = $response->json('data.tasks');

    expect($tasks)->toHaveCount(3)
        ->and(array_column($tasks, 'pick_sequence'))->toBe([10, 20, 20])
        ->and($tasks[0]['source_bin_id'])->toBe($binA->id)
        ->and($tasks[0]['product_lot_id'])->toBe($oldLot->id)
        ->and($tasks[0]['requested_qty'])->toBe('5.0000')
        ->and($tasks[1]['product_lot_id'])->toBe($newLot->id)
        ->and($tasks[1]['requested_qty'])->toBe('3.0000')
        ->and($tasks[2]['requested_qty'])->toBe('2.0000')
        ->and($tasks[0]['target_staging_bin_id'])->toBe($binA->id);

    $totalRequested = array_reduce(
        $tasks,
        fn (string $carry, array $task): string => bcadd($carry, (string) $task['requested_qty'], 4),
        '0.0000',
    );

    expect($totalRequested)->toBe('10.0000');
});

it('mengalokasikan lot FEFO lebih dulu untuk produk berstrategi fefo', function () {
    [$company, $branch, $user, $warehouse, $binA, $binB] = wmsPickFixture();
    $product = wmsPickProduct(['picking_strategy' => Product::PICKING_FEFO]);
    $laterExpiry = wmsPickLot($product, $warehouse, 'LOT-LATER', '5.00', Carbon::today()->addYear()->toDateString(), Carbon::today()->subDays(10));
    $soonerExpiry = wmsPickLot($product, $warehouse, 'LOT-SOON', '5.00', Carbon::today()->addMonth()->toDateString(), Carbon::today()->subDay());
    wmsPickInbound($warehouse, $binA, $product, $laterExpiry, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $soonerExpiry, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $tasks = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.tasks');

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]['product_lot_id'])->toBe($soonerExpiry->id)
        ->and($tasks[0]['source_bin_id'])->toBe($binB->id);
});

it('menolak baris surat jalan yang sudah ditugaskan ke wave aktif', function () {
    [$company, $branch, $user, $warehouse] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-DUP', '10.00');
    wmsPickInbound($warehouse, WarehouseBin::query()->where('warehouse_id', $warehouse->id)->firstOrFail(), $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated();

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_task_already_assigned');
});

it('merilis wave dan menyelesaikannya saat semua tugas dikonfirmasi', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-CONFIRM', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")
        ->assertOk()
        ->assertJsonPath('data.status', 'released');

    $task = WarehousePickTask::query()
        ->where('warehouse_pick_wave_id', WarehousePickWave::query()->where('ulid', $waveUlid)->value('id'))
        ->firstOrFail();

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$task->ulid}/confirm-pick", [
        'picked_qty' => '5.0000',
        'bin_code' => 'bc-a0101',
        'product_code' => $product->code,
        'lot_number' => 'LOT-CONFIRM',
    ])
        ->assertOk()
        ->assertJsonPath('data.task.status', 'picked')
        ->assertJsonPath('data.wave.status', 'completed');

    expect(WarehousePickWave::query()->where('ulid', $waveUlid)->value('completed_at'))->not->toBeNull();
});

it('mendukung short pick dan menolak hasil pindai yang tidak cocok', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SHORT', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '5.00']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/release")->assertOk();

    $taskUlid = WarehousePickTask::query()
        ->where('warehouse_pick_wave_id', WarehousePickWave::query()->where('ulid', $waveUlid)->value('id'))
        ->value('ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$taskUlid}/confirm-pick", [
        'picked_qty' => '2.0000',
        'bin_code' => 'BIN-SALAH',
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_scan_bin_mismatch');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$taskUlid}/confirm-pick", [
        'picked_qty' => '2.0000',
        'bin_code' => 'BC-A0101',
    ])
        ->assertOk()
        ->assertJsonPath('data.task.status', 'short_picked')
        ->assertJsonPath('data.task.picked_qty', '2.0000')
        ->assertJsonPath('data.wave.status', 'completed');
});

it('membatalkan wave aktif sehingga baris surat jalan dapat direncanakan ulang', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-CANCEL', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    $payload = [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ];

    $waveUlid = postJson('/api/warehouse-pick-waves', $payload)->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    expect(WarehousePickTask::query()
        ->where('warehouse_pick_wave_id', WarehousePickWave::query()->where('ulid', $waveUlid)->value('id'))
        ->where('status', '!=', WarehousePickTask::STATUS_CANCELLED)
        ->exists())->toBeFalse();

    postJson('/api/warehouse-pick-waves', $payload)->assertCreated();
});

it('mengembalikan 404 untuk wave milik perusahaan lain dan tugas dari wave berbeda', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-SCOPE', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);

    $otherCompany = Company::factory()->create();
    $otherWave = WarehousePickWave::query()->create([
        'company_id' => $otherCompany->id,
        'warehouse_id' => $warehouse->id,
        'wave_number' => 'WAVE-FOREIGN-1',
        'status' => WarehousePickWave::STATUS_DRAFT,
        'picking_mode' => WarehousePickWave::PICKING_MODE_WAVE,
        'created_by_user_id' => $user->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    getJson("/api/warehouse-pick-waves/{$otherWave->ulid}")->assertNotFound();

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderA->id],
    ])->assertCreated()->json('data.ulid');

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderB->id],
    ])->assertCreated();

    $foreignTaskUlid = WarehousePickTask::query()
        ->where('delivery_order_id', $orderB->id)
        ->value('ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/tasks/{$foreignTaskUlid}/confirm-pick", [
        'picked_qty' => '1.0000',
    ])->assertNotFound();
});

it('menampilkan surat jalan draft yang belum masuk wave aktif', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ELIGIBLE', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '3.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderA->id],
    ])->assertCreated();

    getJson('/api/warehouse-pick-waves/eligible-delivery-orders?warehouse_id=' . $warehouse->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $orderB->id)
        ->assertJsonPath('data.0.item_count', 1);
});

it('menampilkan DO draft legacy tanpa company_id dan 404 seragam untuk gudang yang tidak ada', function () {
    [$company, $branch, $user, $warehouse] = wmsPickFixture();

    // Perusahaan fixture harus menjadi satu-satunya default agar baris legacy (company_id null)
    // dianggap miliknya oleh CompanyQueryScope.
    Company::query()->where('id', '!=', $company->id)->update(['is_default' => false]);

    $product = wmsPickProduct();
    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    DB::table('delivery_orders')->where('id', $order->id)->update(['company_id' => null]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/warehouse-pick-waves/eligible-delivery-orders?warehouse_id=' . $warehouse->id)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $order->id);

    getJson('/api/warehouse-pick-waves/eligible-delivery-orders?warehouse_id=999999')
        ->assertNotFound();
});

it('menolak pembuatan wave tanpa izin aksi create', function () {
    [$company, $branch, , $warehouse] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-PERM', '5.00');
    wmsPickInbound($warehouse, WarehouseBin::query()->where('warehouse_id', $warehouse->id)->firstOrFail(), $product, $lot, '5.00');
    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '1.00']);

    Sanctum::actingAs(wmsPickUser($branch, ['warehouse_pick_wave']), ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertForbidden();
});

it('merencanakan kuantitas kirim partial surat jalan draft, bukan sisa SO', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-PARTIAL', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    [$order, $soItems] = wmsPickSalesOrder($company, $branch, $warehouse, [$product->id => '10.00']);

    Sanctum::actingAs(wmsPickUser($branch, [
        ...WMS_PICK_PERMISSIONS,
        'delivery_order',
        'delivery_order.create',
    ]), ['*']);

    $deliveryId = postJson('/api/delivery-orders', [
        'sales_order_id' => $order->id,
        'warehouse_id' => $warehouse->id,
        'delivery_date' => '2026-01-15',
        'items' => [[
            'sales_order_item_id' => $soItems[$product->id]->id,
            'quantity_delivered' => '3.00',
        ]],
    ])->assertCreated()->json('data.id');

    $tasks = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$deliveryId],
    ])->assertCreated()->json('data.tasks');

    expect($tasks)->toHaveCount(1)
        ->and($tasks[0]['requested_qty'])->toBe('3.0000');
});

it('menolak wave saat stok produk non-lot di gudang nol', function () {
    [$company, $branch, $user, $warehouse] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_NONE]);

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_insufficient_stock');
});

it('menolak wave saat stok produk serial di gudang nol', function () {
    [$company, $branch, $user, $warehouse] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_SERIAL]);

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_insufficient_stock');
});

it('tidak mengalokasikan stok yang sama ke dua wave aktif pada DO draft berbeda', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_NONE]);
    wmsPickUnlotInbound($warehouse, $binA, $product, '5.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderA->id],
    ])->assertCreated()->assertJsonPath('data.tasks.0.requested_qty', '4.0000');

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderB->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_insufficient_stock');
});

it('mengembalikan 404 (bukan 422) untuk confirm-pick wave perusahaan lain tanpa payload', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-FOREIGN-EMPTY', '10.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '10.00');

    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);

    $otherCompany = Company::factory()->create();
    $otherWave = WarehousePickWave::query()->create([
        'company_id' => $otherCompany->id,
        'warehouse_id' => $warehouse->id,
        'wave_number' => 'WAVE-FOREIGN-EMPTY',
        'status' => WarehousePickWave::STATUS_DRAFT,
        'picking_mode' => WarehousePickWave::PICKING_MODE_WAVE,
        'created_by_user_id' => $user->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated();

    $taskUlid = WarehousePickTask::query()
        ->where('delivery_order_id', $order->id)
        ->value('ulid');

    postJson("/api/warehouse-pick-waves/{$otherWave->ulid}/tasks/{$taskUlid}/confirm-pick", [])
        ->assertNotFound();
});

it('menolak hapus dan ganti baris DO yang masih direferensikan tugas picking wave cancelled', function () {
    [$company, $branch, , $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-CANCEL-GUARD', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');
    [$order, $items] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    $user = wmsPickUser($branch, [...WMS_PICK_PERMISSIONS, 'delivery_order', 'delivery_order.delete', 'delivery_order.edit']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    postJson("/api/warehouse-pick-waves/{$waveUlid}/cancel")->assertOk();

    $this->deleteJson("/api/delivery-orders/{$order->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_in_use');

    $this->putJson("/api/delivery-orders/{$order->ulid}", [
        'items' => [[
            'sales_order_item_id' => $items[0]->sales_order_item_id,
            'quantity_delivered' => '1.00',
        ]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_in_use');
});

it('menolak hapus dan ganti baris DO yang masih direferensikan tugas picking wave completed', function () {
    [$company, $branch, , $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-COMPLETE-GUARD', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');
    [$order, $items] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '2.00']);
    $user = wmsPickUser($branch, [...WMS_PICK_PERMISSIONS, 'delivery_order', 'delivery_order.delete', 'delivery_order.edit']);
    Sanctum::actingAs($user, ['*']);

    $waveUlid = postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated()->json('data.ulid');

    WarehousePickWave::query()->where('ulid', $waveUlid)->update(['status' => WarehousePickWave::STATUS_COMPLETED]);

    $this->deleteJson("/api/delivery-orders/{$order->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_in_use');

    $this->putJson("/api/delivery-orders/{$order->ulid}", [
        'items' => [[
            'sales_order_item_id' => $items[0]->sales_order_item_id,
            'quantity_delivered' => '1.00',
        ]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_in_use');
});

it('menolak alokasi stok non-lot melebihi saldo dalam satu wave (4 + 4 saat stok 5)', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_NONE]);
    wmsPickUnlotInbound($warehouse, $binA, $product, '5.00');

    [$orderA] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    [$orderB] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '4.00']);
    Sanctum::actingAs($user, ['*']);

    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$orderA->id, $orderB->id],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.pick_wave_insufficient_stock');

    expect(WarehousePickTask::query()->where('warehouse_pick_wave_id', '!=', 0)->exists())->toBeFalse();
});

it('menyamakan 422 tersamar untuk warehouse_id perusahaan lain dan warehouse_id yang tidak ada', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ORACLE-WH', '5.00');
    wmsPickInbound($warehouse, $binA, $product, $lot, '5.00');
    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '1.00']);

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignWarehouse = wmsPickWarehouse($foreignBranch);

    // Gudang di perusahaan lain tidak boleh bocor lewat 404/403: harus 422 identik dengan gudang yang tidak ada.
    $missingWarehouseId = (int) Warehouse::query()->max('id') + 1000;

    Sanctum::actingAs($user, ['*']);

    $payload = fn (int $warehouseId): array => [
        'warehouse_id' => $warehouseId,
        'delivery_order_ids' => [$order->id],
    ];

    $foreignResponse = postJson('/api/warehouse-pick-waves', $payload($foreignWarehouse->id))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_scope_mismatch');

    $missingResponse = postJson('/api/warehouse-pick-waves', $payload($missingWarehouseId))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.pick_wave_scope_mismatch');

    expect($foreignResponse->json())->toBe($missingResponse->json());
});

it('mengembalikan daftar kosong seragam untuk warehouse_id perusahaan lain dan yang tidak ada', function () {
    [$company, $branch, $user, $warehouse] = wmsPickFixture();
    $product = wmsPickProduct();
    $lot = wmsPickLot($product, $warehouse, 'LOT-ORACLE-LIST', '5.00');
    wmsPickInbound($warehouse, WarehouseBin::query()->where('warehouse_id', $warehouse->id)->firstOrFail(), $product, $lot, '5.00');
    [$order] = wmsPickDeliveryOrder($company, $branch, $warehouse, [$product->id => '1.00']);

    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignWarehouse = wmsPickWarehouse($foreignBranch);

    $missingWarehouseId = (int) Warehouse::query()->max('id') + 1000;

    Sanctum::actingAs($user, ['*']);

    // Wave lokal agar daftar tidak kosong secara default, membuktikan filter warehouse_id yang mengosongkan.
    postJson('/api/warehouse-pick-waves', [
        'warehouse_id' => $warehouse->id,
        'delivery_order_ids' => [$order->id],
    ])->assertCreated();

    $foreign = getJson('/api/warehouse-pick-waves?warehouse_id=' . $foreignWarehouse->id)->assertOk();
    $missing = getJson('/api/warehouse-pick-waves?warehouse_id=' . $missingWarehouseId)->assertOk();

    expect($foreign->json('data'))->toBe([])
        ->and($missing->json('data'))->toBe([]);
});
