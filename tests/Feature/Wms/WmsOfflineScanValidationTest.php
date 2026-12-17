<?php

use App\Actions\Wms\ExecuteWmsOfflineScanAction;
use App\Exceptions\ApiErrorException;
use App\Http\Controllers\Wms\WmsOfflineScanController;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Models\WmsOfflineScanOperation;
use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('wms');

it('reports field-level validation errors for incomplete or inconsistent scans', function (string $case, string $field) {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-VALIDATION', '10.00');

    Sanctum::actingAs($user, ['*']);

    $base = offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000');

    $payload = match ($case) {
        'missing operation type' => array_diff_key($base, ['operation_type' => true]),
        'missing warehouse' => array_diff_key($base, ['warehouse_id' => true]),
        'missing bin' => array_diff_key($base, ['warehouse_bin_id' => true]),
        'missing product' => array_diff_key($base, ['product_id' => true]),
        'missing quantity' => array_diff_key($base, ['quantity' => true]),
        'quantity that rounds to zero' => [...$base, 'quantity' => '0.0004'],
        'putaway quantity that rounds to zero' => [
            ...$base,
            'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
            'quantity' => '0.0004',
        ],
        'unknown superseded operation' => [...$base, 'supersedes_operation_id' => 'missing-operation'],
        'alternate resolution without alternates' => [
            ...$base,
            'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_USE_ALTERNATE,
        ],
        'bin transfer without destination' => [
            ...$base,
            'operation_type' => WmsOfflineScanOperation::OPERATION_BIN_TRANSFER,
        ],
        'identifier of the wrong type' => [...$base, 'pick_task_id' => true],
        'identifier with forbidden characters' => [...$base, 'reservation_id' => 'has space'],
        'identifier that is too long' => [...$base, 'supersedes_operation_id' => str_repeat('a', 65)],
    };

    postJson('/api/wms/offline-scans', $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'like', 'wms_offline_%')->exists())->toBeFalse();
})->with([
    'missing operation type' => ['missing operation type', 'operation_type'],
    'missing warehouse' => ['missing warehouse', 'warehouse_id'],
    'missing bin' => ['missing bin', 'warehouse_bin_id'],
    'missing product' => ['missing product', 'product_id'],
    'missing quantity' => ['missing quantity', 'quantity'],
    'quantity that rounds to zero' => ['quantity that rounds to zero', 'quantity'],
    'putaway quantity that rounds to zero' => ['putaway quantity that rounds to zero', 'quantity'],
    'unknown superseded operation' => ['unknown superseded operation', 'supersedes_operation_id'],
    'alternate resolution without alternates' => ['alternate resolution without alternates', 'resolution_strategy'],
    'bin transfer without destination' => ['bin transfer without destination', 'alternate_warehouse_bin_id'],
    'identifier of the wrong type' => ['identifier of the wrong type', 'pick_task_id'],
    'identifier with forbidden characters' => ['identifier with forbidden characters', 'reservation_id'],
    'identifier that is too long' => ['identifier that is too long', 'supersedes_operation_id'],
]);

it('ignores blank optional identifiers instead of rejecting the scan', function () {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-BLANK-ID', '10.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans/batch', ['operations' => [
        offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000', [
            'pick_task_id' => '',
            'reservation_id' => null,
            'supersedes_operation_id' => '',
        ]),
    ]])
        ->assertOk()
        ->assertJsonPath('data.0.status', 201)
        ->assertJsonPath('data.0.outcome', 'applied');
});

it('rejects scans that reference unknown or mismatched master data', function (string $case, string $errorCode) {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-MASTER', '10.00');
    $plain = offlineScanPlainStock($warehouse, $binA, '5.00');
    $serial = wmsPickProduct(['tracking_mode' => Product::TRACKING_SERIAL]);
    $foreignLot = wmsPickLot(wmsPickProduct(), $warehouse, 'LOT-OFF-OTHER-PRODUCT', '3.00');

    Sanctum::actingAs($user, ['*']);

    $payload = match ($case) {
        'unknown warehouse' => offlineScanPayload(999999999, $binA, $product, $lot, '2.0000'),
        'unknown product' => offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000', [
            'product_id' => 999999999,
        ]),
        'unknown bin' => offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000', [
            'warehouse_bin_id' => 999999999,
        ]),
        'lot missing for a lot-tracked product' => offlineScanPayload($warehouse->id, $binA, $product, null, '2.0000'),
        'lot missing for a serial-tracked product' => offlineScanPayload($warehouse->id, $binA, $serial, null, '1.0000'),
        'lot supplied for an untracked product' => offlineScanPayload($warehouse->id, $binA, $plain, $lot, '1.0000'),
        'lot that belongs to another product' => offlineScanPayload($warehouse->id, $binA, $product, $foreignLot, '1.0000'),
    };

    postJson('/api/wms/offline-scans', $payload)
        ->assertStatus(422)
        ->assertJsonPath('error_code', $errorCode);

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse();
})->with([
    'unknown warehouse' => ['unknown warehouse', 'wms.offline_scan_scope_mismatch'],
    'unknown product' => ['unknown product', 'wms.offline_scan_scope_mismatch'],
    'unknown bin' => ['unknown bin', 'wms.bin_scope_mismatch'],
    'lot missing for a lot-tracked product' => ['lot missing for a lot-tracked product', 'wms.lot_allocation_required'],
    'lot missing for a serial-tracked product' => ['lot missing for a serial-tracked product', 'wms.lot_allocation_required'],
    'lot supplied for an untracked product' => ['lot supplied for an untracked product', 'wms.offline_scan_scope_mismatch'],
    'lot that belongs to another product' => ['lot that belongs to another product', 'wms.offline_scan_scope_mismatch'],
]);

it('rejects bins that cannot serve the requested operation', function (string $operationType, array $binState, string $errorCode) {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-BIN-STATE', '10.00');
    $binA->forceFill($binState)->save();

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000', [
        'operation_type' => $operationType,
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', $errorCode);

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse();
})->with([
    'pick from a bin that is not pickable' => [
        WmsOfflineScanOperation::OPERATION_PICK, ['is_pickable' => false], 'wms.bin_pick_forbidden',
    ],
    'pick from an inactive bin' => [
        WmsOfflineScanOperation::OPERATION_PICK, ['is_active' => false], 'wms.bin_pick_forbidden',
    ],
    'putaway into a bin that disallows putaway' => [
        WmsOfflineScanOperation::OPERATION_PUTAWAY, ['is_putaway_allowed' => false], 'wms.bin_putaway_forbidden',
    ],
    'putaway into an inactive bin' => [
        WmsOfflineScanOperation::OPERATION_PUTAWAY, ['is_active' => false], 'wms.bin_putaway_forbidden',
    ],
]);

it('resolves legacy warehouses without a company from their branch and rejects those without a branch', function () {
    [$company, , $user, $warehouse, $binA] = wmsPickFixture();
    $product = wmsPickProduct(['tracking_mode' => Product::TRACKING_NONE]);
    // Gudang tanpa pemilik dianggap milik perusahaan default: pastikan perusahaan operator adalah satu-satunya default.
    Company::query()->update(['is_default' => false]);
    Company::query()->whereKey($company->id)->update(['is_default' => true]);

    Sanctum::actingAs($user, ['*']);

    $putaway = fn () => postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, null, '2.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
    ]));

    Warehouse::query()->whereKey($warehouse->id)->update(['company_id' => null]);

    $putaway()
        ->assertCreated()
        ->assertJsonPath('data.branch_id', $warehouse->branch_id);

    Warehouse::query()->whereKey($warehouse->id)->update(['branch_id' => null]);

    $putaway()
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.warehouse_branch_missing');

    expect(WmsOfflineScanOperation::query()->count())->toBe(1);
});

it('supersedes a conflict by numeric id while overriding inherited fields', function () {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-OVERRIDE', '10.00');
    offlineScanDeplete($warehouse, $binA, $product, $lot, '6.00');

    Sanctum::actingAs($user, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '6.0000'))
        ->assertStatus(409)
        ->assertJsonPath('details.available_qty', '4.0000');

    $conflict = WmsOfflineScanOperation::query()->sole();

    postJson('/api/wms/offline-scans', [
        'client_operation_id' => (string) Str::ulid(),
        'supersedes_operation_id' => (string) $conflict->id,
        'quantity' => '4.0000',
        'scanned_barcode' => 'BC-RESOLVED',
    ])
        ->assertCreated()
        ->assertJsonPath('data.supersedes_operation_id', $conflict->client_operation_id)
        ->assertJsonPath('data.requested_qty', '4.0000')
        ->assertJsonPath('data.applied_qty', '4.0000')
        ->assertJsonPath('data.scanned_barcode', 'BC-RESOLVED')
        ->assertJsonPath('data.warehouse_bin_id', $binA->id)
        ->assertJsonPath('data.product_lot_id', $lot->id);

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->sole()->quantity_out)->toBe('4.00')
        ->and(WmsOfflineScanOperation::query()->count())->toBe(2);
});

it('keeps the conflict when partial pick is requested but nothing is available', function () {
    [, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-NOTHING', '5.00');
    offlineScanDeplete($warehouse, $binA, $product, $lot, '5.00');

    Sanctum::actingAs($user, ['*']);

    $conflictClientId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '3.0000', [
        'client_operation_id' => $conflictClientId,
    ]))->assertStatus(409);

    postJson('/api/wms/offline-scans', [
        'client_operation_id' => (string) Str::ulid(),
        'supersedes_operation_id' => $conflictClientId,
        'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK,
    ])
        ->assertStatus(409)
        ->assertJsonPath('details.available_qty', '0.0000')
        ->assertJsonPath('details.shortfall_qty', '3.0000');

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse()
        ->and(WmsOfflineScanOperation::query()->where('status', WmsOfflineScanOperation::STATUS_CONFLICT)->count())->toBe(2);
});

it('rebuilds replay responses from the ledger row when no response snapshot was stored', function () {
    [$company, $branch, $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-LEGACY', '10.00');

    Sanctum::actingAs($user, ['*']);

    $ledger = fn (string $clientOperationId, string $status) => WmsOfflineScanOperation::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'client_operation_id' => $clientOperationId,
        'operation_type' => WmsOfflineScanOperation::OPERATION_PICK,
        'warehouse_bin_id' => $binA->id,
        'product_id' => $product->id,
        'product_lot_id' => $lot->id,
        'quantity' => '2.0000',
        'applied_quantity' => $status === WmsOfflineScanOperation::STATUS_APPLIED ? '2.0000' : '0.0000',
        'scanned_barcode' => $binA->barcode,
        'scanned_at' => Carbon::now(),
        'status' => $status,
        'performed_by' => $user->id,
        'response_payload' => null,
    ]);

    $applied = $ledger('legacy-applied-0001', WmsOfflineScanOperation::STATUS_APPLIED);
    $conflict = $ledger('legacy-conflict-0001', WmsOfflineScanOperation::STATUS_CONFLICT);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000', [
        'client_operation_id' => 'legacy-applied-0001',
    ]))
        ->assertOk()
        ->assertJsonPath('idempotent_replay', true)
        ->assertJsonPath('data.id', $applied->id)
        ->assertJsonPath('data.ulid', $applied->ulid)
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.operation_type', 'pick')
        ->assertJsonPath('data.warehouse_bin_id', $binA->id)
        ->assertJsonPath('data.product_lot_id', $lot->id)
        ->assertJsonPath('data.requested_qty', '2.0000')
        ->assertJsonPath('data.applied_qty', '2.0000')
        ->assertJsonPath('data.scanned_barcode', $binA->barcode)
        ->assertJsonPath('data.idempotent_replay', true);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000', [
        'client_operation_id' => 'legacy-conflict-0001',
    ]))
        ->assertStatus(409)
        ->assertJsonPath('idempotent_replay', true)
        ->assertJsonPath('error_code', 'wms.offline_stock_conflict')
        ->assertJsonPath('details', []);

    expect($conflict->refresh()->status)->toBe(WmsOfflineScanOperation::STATUS_CONFLICT)
        ->and(StockMovement::query()->where('movement_type', 'like', 'wms_offline_%')->exists())->toBeFalse()
        ->and(WmsOfflineScanOperation::query()->count())->toBe(2);
});

it('hides ledger operations from operators of another branch when replaying or superseding', function () {
    [$company, , $userA, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-BRANCH-REPLAY', '5.00');
    $userOtherBranch = wmsPickUser(Branch::factory()->create(['company_id' => $company->id]));

    Sanctum::actingAs($userA, ['*']);

    $appliedPayload = offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000');
    $conflictClientId = (string) Str::ulid();

    postJson('/api/wms/offline-scans', $appliedPayload)->assertCreated();
    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '9.0000', [
        'client_operation_id' => $conflictClientId,
    ]))->assertStatus(409);

    Sanctum::actingAs($userOtherBranch, ['*']);

    postJson('/api/wms/offline-scans', $appliedPayload)->assertNotFound();
    postJson('/api/wms/offline-scans', [
        'client_operation_id' => (string) Str::ulid(),
        'supersedes_operation_id' => $conflictClientId,
        'resolution_strategy' => WmsOfflineScanOperation::RESOLUTION_PARTIAL_PICK,
    ])->assertNotFound();

    expect(WmsOfflineScanOperation::query()->count())->toBe(2)
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_pick')->count())->toBe(1);
});

it('rejects malformed input handed straight to the action', function (array $override, string $field) {
    [$company, , $user, $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-OFF-ACTION', '10.00');

    $data = [...offlineScanPayload($warehouse->id, $binA, $product, $lot, '2.0000'), ...$override];

    try {
        app(ExecuteWmsOfflineScanAction::class)->execute($data, $user, $company->id, null);
        $this->fail('Expected a ValidationException for ' . $field);
    } catch (ValidationException $exception) {
        expect(array_keys($exception->errors()))->toBe([$field]);
    }

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse();
})->with([
    'blank client operation id' => [['client_operation_id' => '  '], 'client_operation_id'],
    'unknown operation type' => [['operation_type' => 'teleport'], 'operation_type'],
    'unknown resolution strategy' => [['resolution_strategy' => 'teleport'], 'resolution_strategy'],
    'negative warehouse id' => [['warehouse_id' => '-4'], 'warehouse_id'],
    'signed warehouse id' => [['warehouse_id' => '+5'], 'warehouse_id'],
    'non numeric bin id' => [['warehouse_bin_id' => 'A-01'], 'warehouse_bin_id'],
    'array quantity' => [['quantity' => ['2']], 'quantity'],
    'scientific notation quantity' => [['quantity' => '1e3'], 'quantity'],
    'zero quantity' => [['quantity' => '0.0000'], 'quantity'],
]);

it('refuses to act for a principal that is not an application user', function () {
    Auth::setUser(new GenericUser(['id' => 1]));

    $currentUser = new ReflectionMethod(WmsOfflineScanController::class, 'currentUser');

    expect(fn () => $currentUser->invoke(new WmsOfflineScanController))
        ->toThrow(function (ApiErrorException $exception): void {
            expect($exception->getStatusCode())->toBe(403)
                ->and($exception->errorCode)->toBe('company.scope_forbidden');
        });
});
