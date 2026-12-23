<?php

use App\Http\Requests\GoodsReceipts\ExportGoodsReceiptRequest;
use Illuminate\Support\Facades\Validator;

uses()->group('goods-receipts');

test('export goods receipt validates direction enum', function () {
    $request = new ExportGoodsReceiptRequest;
    $validator = Validator::make([
        'sort_direction' => 'up',
    ], $request->rules());

    expect($validator->fails())->toBeTrue();
});

test('export goods receipt accepts the relation filter keys sent by the page', function () {
    $request = new ExportGoodsReceiptRequest;
    $rules = $request->rules();

    expect($rules)->toHaveKeys(['purchase_order_id', 'warehouse_id']);
});
