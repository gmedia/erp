<?php

use App\Models\ProductLot;
use App\Models\WarehouseZone;
use App\Models\WmsPickReservation;
use App\Services\Wms\WmsOfflineStockCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class)->group('wms');

it('derives lot physical stock from the ledger, caps it at the lot on hand, and never goes below zero', function () {
    [, , , $warehouse, $binA, $binB] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-CALC-NET', '10.00');
    offlineScanDeplete($warehouse, $binA, $product, $lot, '3.00');

    $calculator = app(WmsOfflineStockCalculator::class);
    $physical = fn (int $binId, ?int $lotId): string => $calculator->physicalQuantity(
        $warehouse->id,
        $product->id,
        $binId,
        $lotId,
    );

    expect($physical($binA->id, $lot->id))->toBe('7.0000')
        ->and($physical($binB->id, $lot->id))->toBe('0.0000')
        ->and($physical($binA->id, 999999999))->toBe('0.0000');

    // Data lama dapat menurunkan qty lot tanpa pergerakan baru: qty lot menjadi batas atas saldo ledger,
    // sedangkan saldo ledger negatif di bin lain tidak pernah dilaporkan di bawah nol.
    offlineScanDeplete($warehouse, $binB, $product, $lot, '2.00');

    expect((string) $lot->refresh()->qty_on_hand)->toBe('5.00')
        ->and($physical($binA->id, $lot->id))->toBe('5.0000')
        ->and($physical($binB->id, $lot->id))->toBe('0.0000');
});

it('sums the bin ledger for products without lot tracking', function () {
    [, , , $warehouse, $binA, $binB] = wmsPickFixture();
    $product = offlineScanPlainStock($warehouse, $binA, '10.00');
    offlineScanPlainDeplete($warehouse, $binA, $product, '3.50');

    $calculator = app(WmsOfflineStockCalculator::class);

    expect($calculator->physicalQuantity($warehouse->id, $product->id, $binA->id, null))->toBe('6.5000')
        ->and($calculator->physicalQuantity($warehouse->id, $product->id, $binB->id, null))->toBe('0.0000');

    offlineScanPlainDeplete($warehouse, $binB, $product, '1.00');

    expect($calculator->physicalQuantity($warehouse->id, $product->id, $binB->id, null))->toBe('0.0000');
});

it('lists only active reservations that still hold a positive remaining quantity', function () {
    [
        'company' => $company,
        'warehouse' => $warehouse,
        'binA' => $binA,
        'product' => $product,
        'lot' => $lot,
        'reservation' => $reservation,
    ] = offlineScanPickFixture('10.00', '4.00');

    $calculator = app(WmsOfflineStockCalculator::class);
    $rows = fn (bool $lock = false): array => $calculator->activeReservationRows(
        $company->id,
        $warehouse->id,
        $product->id,
        $lock,
    );

    expect($rows())->toBe([[
        'id' => $reservation->id,
        'warehouse_bin_id' => $binA->id,
        'product_lot_id' => $lot->id,
        'remaining' => '4.0000',
    ]]);

    $reservation->forceFill(['fulfilled_qty' => '1.5000'])->save();

    expect($rows(true)[0]['remaining'])->toBe('2.5000');

    $reservation->forceFill(['fulfilled_qty' => '4.0000'])->save();

    expect($rows())->toBe([]);

    $reservation->forceFill(['fulfilled_qty' => '0.0000', 'status' => WmsPickReservation::STATUS_RELEASED])->save();

    expect($rows())->toBe([])
        ->and($calculator->activeReservationRows($company->id, $warehouse->id, $product->id + 1))->toBe([]);
});

it('subtracts only matching reservations from the physical stock and floors availability at zero', function () {
    $calculator = app(WmsOfflineStockCalculator::class);
    $reservations = [
        ['id' => 1, 'warehouse_bin_id' => 5, 'product_lot_id' => 9, 'remaining' => '3.0000'],
        ['id' => 2, 'warehouse_bin_id' => 5, 'product_lot_id' => 9, 'remaining' => '2.5000'],
        ['id' => 3, 'warehouse_bin_id' => 6, 'product_lot_id' => 9, 'remaining' => '4.0000'],
        ['id' => 4, 'warehouse_bin_id' => 5, 'product_lot_id' => 8, 'remaining' => '1.0000'],
        ['id' => 5, 'warehouse_bin_id' => 5, 'product_lot_id' => null, 'remaining' => '1.0000'],
    ];

    expect($calculator->availableQuantity('10.0000', $reservations, 5, 9))->toBe('4.5000')
        ->and($calculator->availableQuantity('10.0000', $reservations, 5, 9, 1))->toBe('7.5000')
        ->and($calculator->availableQuantity('10.0000', $reservations, 5, null))->toBe('9.0000')
        ->and($calculator->availableQuantity('4.0000', $reservations, 5, 9))->toBe('0.0000')
        ->and($calculator->availableQuantity('10.0000', [], 5, 9))->toBe('10.0000');
});

it('offers lot alternates in FEFO then FIFO order, honouring caps, holds, and bin or lot eligibility', function () {
    [, , , $warehouse, $binA, $binB] = wmsPickFixture();
    $zone = WarehouseZone::query()->findOrFail($binA->warehouse_zone_id);
    $binC = wmsPickBin($zone, 'C-01-01', 30, 'BC-C0101');
    $binD = wmsPickBin($zone, 'D-01-01', 40, 'BC-D0101');
    $binInactive = wmsPickBin($zone, 'E-01-01', 50, 'BC-E0101');
    $binNotPickable = wmsPickBin($zone, 'F-01-01', 60, 'BC-F0101');
    $binInactive->forceFill(['is_active' => false])->save();
    $binNotPickable->forceFill(['is_pickable' => false])->save();

    $in5Days = Carbon::today()->addDays(5)->toDateString();
    $in10Days = Carbon::today()->addDays(10)->toDateString();
    $product = wmsPickProduct();
    $requested = wmsPickLot($product, $warehouse, 'LOT-CALC-REQUESTED', '10.00');
    $noExpiry = wmsPickLot($product, $warehouse, 'LOT-CALC-NO-EXPIRY', '5.00');
    $noExpiry->forceFill(['expiry_date' => null])->save();
    $soonest = wmsPickLot($product, $warehouse, 'LOT-CALC-SOONEST', '6.00', $in5Days);
    // Qty lot lebih kecil dari saldo ledger: tiap kandidat dibatasi qty lot.
    $capped = wmsPickLot($product, $warehouse, 'LOT-CALC-CAPPED', '2.00', $in10Days);
    $expired = wmsPickLot($product, $warehouse, 'LOT-CALC-EXPIRED', '4.00', Carbon::today()->subDay()->toDateString());
    $quarantined = wmsPickLot($product, $warehouse, 'LOT-CALC-QUARANTINE', '4.00');
    $quarantined->forceFill(['status' => ProductLot::STATUS_QUARANTINE])->save();
    $held = wmsPickLot($product, $warehouse, 'LOT-CALC-HELD', '4.00');
    $hidden = wmsPickLot($product, $warehouse, 'LOT-CALC-HIDDEN', '4.00');

    wmsPickInbound($warehouse, $binA, $product, $requested, '10.00');
    wmsPickInbound($warehouse, $binC, $product, $requested, '3.00');
    wmsPickInbound($warehouse, $binB, $product, $noExpiry, '5.00');
    wmsPickInbound($warehouse, $binB, $product, $soonest, '6.00');
    wmsPickInbound($warehouse, $binC, $product, $capped, '4.00');
    wmsPickInbound($warehouse, $binD, $product, $capped, '3.00');
    wmsPickInbound($warehouse, $binC, $product, $expired, '4.00');
    wmsPickInbound($warehouse, $binC, $product, $quarantined, '4.00');
    wmsPickInbound($warehouse, $binD, $product, $held, '4.00');
    wmsPickInbound($warehouse, $binInactive, $product, $hidden, '4.00');
    wmsPickInbound($warehouse, $binNotPickable, $product, $hidden, '4.00');

    $reservations = [
        ['id' => 91, 'warehouse_bin_id' => $binB->id, 'product_lot_id' => $soonest->id, 'remaining' => '1.5000'],
        ['id' => 92, 'warehouse_bin_id' => $binD->id, 'product_lot_id' => $held->id, 'remaining' => '4.0000'],
    ];

    $alternates = app(WmsOfflineStockCalculator::class)->alternateBinsLots(
        $warehouse->company_id,
        $warehouse->id,
        $product->id,
        $binA->id,
        $requested->id,
        $reservations,
        true,
    );

    expect($alternates)->toBe([
        [
            'warehouse_bin_id' => $binB->id,
            'bin_code' => 'B-01-01',
            'product_lot_id' => $soonest->id,
            'lot_number' => 'LOT-CALC-SOONEST',
            'expiry_date' => $in5Days,
            'unreserved_available_qty' => '4.5000',
        ],
        [
            'warehouse_bin_id' => $binC->id,
            'bin_code' => 'C-01-01',
            'product_lot_id' => $capped->id,
            'lot_number' => 'LOT-CALC-CAPPED',
            'expiry_date' => $in10Days,
            'unreserved_available_qty' => '2.0000',
        ],
        [
            'warehouse_bin_id' => $binD->id,
            'bin_code' => 'D-01-01',
            'product_lot_id' => $capped->id,
            'lot_number' => 'LOT-CALC-CAPPED',
            'expiry_date' => $in10Days,
            'unreserved_available_qty' => '2.0000',
        ],
        [
            'warehouse_bin_id' => $binC->id,
            'bin_code' => 'C-01-01',
            'product_lot_id' => $requested->id,
            'lot_number' => 'LOT-CALC-REQUESTED',
            'expiry_date' => Carbon::today()->addYear()->toDateString(),
            'unreserved_available_qty' => '3.0000',
        ],
        [
            'warehouse_bin_id' => $binB->id,
            'bin_code' => 'B-01-01',
            'product_lot_id' => $noExpiry->id,
            'lot_number' => 'LOT-CALC-NO-EXPIRY',
            'expiry_date' => null,
            'unreserved_available_qty' => '5.0000',
        ],
    ]);
});

it('offers unlotted bin alternates ordered by bin, excluding the scanned, empty, held, and unusable bins', function () {
    [, , , $warehouse, $binA, $binB] = wmsPickFixture();
    $zone = WarehouseZone::query()->findOrFail($binA->warehouse_zone_id);
    $binC = wmsPickBin($zone, 'C-01-01', 30, 'BC-C0101');
    $binEmpty = wmsPickBin($zone, 'D-01-01', 40, 'BC-D0101');
    $binInactive = wmsPickBin($zone, 'E-01-01', 50, 'BC-E0101');
    $binNotPickable = wmsPickBin($zone, 'F-01-01', 60, 'BC-F0101');
    $binHeld = wmsPickBin($zone, 'G-01-01', 70, 'BC-G0101');
    $binInactive->forceFill(['is_active' => false])->save();
    $binNotPickable->forceFill(['is_pickable' => false])->save();

    $product = offlineScanPlainStock($warehouse, $binA, '2.00');
    wmsPickUnlotInbound($warehouse, $binC, $product, '5.00');
    wmsPickUnlotInbound($warehouse, $binB, $product, '4.00');
    wmsPickUnlotInbound($warehouse, $binEmpty, $product, '3.00');
    offlineScanPlainDeplete($warehouse, $binEmpty, $product, '3.00');
    wmsPickUnlotInbound($warehouse, $binInactive, $product, '6.00');
    wmsPickUnlotInbound($warehouse, $binNotPickable, $product, '7.00');
    wmsPickUnlotInbound($warehouse, $binHeld, $product, '3.00');

    $alternates = app(WmsOfflineStockCalculator::class)->alternateBinsLots(
        $warehouse->company_id,
        $warehouse->id,
        $product->id,
        $binA->id,
        null,
        [
            ['id' => 1, 'warehouse_bin_id' => $binB->id, 'product_lot_id' => null, 'remaining' => '2.0000'],
            ['id' => 2, 'warehouse_bin_id' => $binC->id, 'product_lot_id' => null, 'remaining' => '1.0000'],
            ['id' => 3, 'warehouse_bin_id' => $binHeld->id, 'product_lot_id' => null, 'remaining' => '3.0000'],
        ],
        false,
    );

    expect($alternates)->toBe([
        [
            'warehouse_bin_id' => $binB->id,
            'bin_code' => 'B-01-01',
            'product_lot_id' => null,
            'lot_number' => null,
            'expiry_date' => null,
            'unreserved_available_qty' => '2.0000',
        ],
        [
            'warehouse_bin_id' => $binC->id,
            'bin_code' => 'C-01-01',
            'product_lot_id' => null,
            'lot_number' => null,
            'expiry_date' => null,
            'unreserved_available_qty' => '4.0000',
        ],
    ]);
});

it('floors decimal strings at zero and normalises them to four decimals', function (string $input, string $expected) {
    expect(app(WmsOfflineStockCalculator::class)->floorZero($input))->toBe($expected);
})->with([
    'negative' => ['-1.5000', '0.0000'],
    'zero' => ['0.0000', '0.0000'],
    'integer' => ['3', '3.0000'],
    'short fraction' => ['2.5', '2.5000'],
]);
