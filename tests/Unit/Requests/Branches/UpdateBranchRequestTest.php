<?php

use App\Http\Requests\Branches\UpdateBranchRequest;
use App\Models\Branch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rules\Unique;

uses(RefreshDatabase::class)->group('branches');

test('authorize returns true', function () {
    $request = new UpdateBranchRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $branch = Branch::factory()->create();

    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('branch', null)->andReturn($branch);
    $request = new UpdateBranchRequest;
    $request->setRouteResolver(fn () => $route);

    $rules = $request->rules();
    $uniqueName = array_pop($rules['name']);

    expect($uniqueName)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueName)->toBe('unique:branches,name,"' . $branch->id . '",id');
    expect($rules)->toEqual([
        'name' => ['sometimes', 'required', 'string', 'max:255'],
        'npwp_16' => ['nullable', 'digits:16'],
        'nitku_22' => ['nullable', 'digits:22'],
        'is_pkp' => ['sometimes', 'boolean'],
        'tax_office_code' => ['nullable', 'string', 'max:16'],
        'tax_address' => ['nullable', 'string'],
        'expected_updated_at' => ['sometimes', 'nullable', 'date'],
    ]);
});
