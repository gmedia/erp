<?php

use App\Http\Requests\Suppliers\StoreSupplierRequest;
use Illuminate\Validation\Rules\Unique;

uses()->group('suppliers');

test('authorize returns true', function () {
    $request = new StoreSupplierRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $rules = (new StoreSupplierRequest)->rules();
    $uniqueEmail = array_pop($rules['email']);

    expect($uniqueEmail)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueEmail)->toBe('unique:suppliers,email,NULL,id');
    expect($rules)->toEqual([
        'name' => 'required|string|max:255',
        'email' => ['nullable', 'email'],
        'phone' => 'nullable|string|max:20',
        'address' => 'nullable|string',
        'branch_id' => 'required|exists:branches,id',
        'category_id' => 'required|exists:supplier_categories,id',
        'status' => 'required|in:active,inactive',
        'npwp_16' => 'nullable|digits:16',
        'nik' => 'nullable|digits:16',
        'nitku_22' => 'nullable|digits:22',
        'is_pkp' => 'sometimes|boolean',
        'pkp_number' => 'nullable|string|max:64',
        'pkp_registered_at' => 'nullable|date',
        'tax_address' => 'nullable|string',
    ]);
});
