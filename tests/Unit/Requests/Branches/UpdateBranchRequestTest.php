<?php

use App\Http\Requests\Branches\UpdateBranchRequest;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('branches');

test('authorize returns true', function () {
    $request = new UpdateBranchRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $branch = Branch::factory()->create();

    $request = Mockery::mock(UpdateBranchRequest::class)->makePartial();

    $request->shouldReceive('route')
        ->with('branch')
        ->andReturn($branch);

    $request->shouldReceive('route')
        ->with('id')
        ->andReturn(null);

    expect($request->rules())->toEqual([
        'name' => ['sometimes', 'required', 'string', 'max:255', 'unique:branches,name,' . $branch->id],
        'npwp_16' => ['nullable', 'digits:16'],
        'nitku_22' => ['nullable', 'digits:22'],
        'is_pkp' => ['sometimes', 'boolean'],
        'tax_office_code' => ['nullable', 'string', 'max:16'],
        'tax_address' => ['nullable', 'string'],
        'expected_updated_at' => ['sometimes', 'nullable', 'date'],
    ]);
});
