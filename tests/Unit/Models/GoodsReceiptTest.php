<?php

use App\Models\Employee;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('goods-receipts');

test('goods receipt has expected relationships', function () {
    $goodsReceipt = GoodsReceipt::factory()->create([
        'received_by' => Employee::factory(),
    ]);
    $item = GoodsReceiptItem::factory()->create(['goods_receipt_id' => $goodsReceipt->id]);

    expect($goodsReceipt->purchaseOrder)->toBeInstanceOf(PurchaseOrder::class)
        ->and($goodsReceipt->warehouse)->toBeInstanceOf(Warehouse::class)
        ->and($goodsReceipt->receiver)->toBeInstanceOf(Employee::class)
        ->and($goodsReceipt->creator)->toBeInstanceOf(User::class)
        ->and($goodsReceipt->items->first()?->id)->toBe($item->id);
});

// Issue #1968: tanggal ini menjadi stock_movements.moved_at (TIMESTAMP), yang menolak 1970-01-01.
test('factory only generates recent receipt dates', function () {
    $dates = collect(range(1, 100))
        ->map(fn (): string => GoodsReceipt::factory()->definition()['receipt_date']);

    expect($dates->min())->toBeGreaterThanOrEqual(now()->subYears(2)->subDay()->toDateString())
        ->and($dates->max())->toBeLessThanOrEqual(now()->toDateString());
});
