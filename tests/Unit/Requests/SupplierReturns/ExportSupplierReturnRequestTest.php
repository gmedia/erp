<?php

use App\Http\Requests\SupplierReturns\ExportSupplierReturnRequest;
use Illuminate\Support\Facades\Validator;

uses()->group('supplier-returns');

test('export supplier return validates direction enum', function () {
    $request = new ExportSupplierReturnRequest;
    $validator = Validator::make([
        'sort_direction' => 'up',
    ], $request->rules());

    expect($validator->fails())->toBeTrue();
});

test('export supplier return accepts the relation filter keys sent by the page', function () {
    $request = new ExportSupplierReturnRequest;
    $rules = $request->rules();

    expect($rules)->toHaveKeys(['purchase_order_id', 'goods_receipt_id', 'supplier_id', 'warehouse_id']);
});
