<?php

use App\Http\Requests\Branches\StoreBranchRequest;
use Illuminate\Validation\Rules\Unique;

uses()->group('branches');

test('authorize returns true', function () {
    $request = new StoreBranchRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $rules = (new StoreBranchRequest)->rules();
    $uniqueName = array_pop($rules['name']);

    expect($uniqueName)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueName)->toBe('unique:branches,name,NULL,id');
    expect($rules)->toEqual([
        'name' => ['required', 'string', 'max:255'],
        'npwp_16' => ['nullable', 'digits:16'],
        'nitku_22' => ['nullable', 'digits:22'],
        'is_pkp' => ['sometimes', 'boolean'],
        'tax_office_code' => ['nullable', 'string', 'max:16'],
        'tax_address' => ['nullable', 'string'],
    ]);
});
