<?php

use App\Http\Requests\Employees\ImportEmployeeRequest;

uses()->group('employees');

test('import employee request authorizes access', function () {
    $request = new ImportEmployeeRequest;

    expect($request->authorize())->toBeTrue();
});

test('import employee request returns correct validation rules', function () {
    $request = new ImportEmployeeRequest;

    expect($request->rules())->toHaveKey('upload_id')
        ->and($request->rules())->not->toHaveKey('file');
});
