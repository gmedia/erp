<?php

use App\Http\Requests\Customers\UpdateCustomerRequest;
use App\Models\Customer;
use Illuminate\Routing\Route;
use Illuminate\Validation\Rules\Unique;

uses()->group('customers');

test('authorize returns true', function () {
    $request = new UpdateCustomerRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $customer = (new Customer)->forceFill(['id' => 1]);

    $request = new UpdateCustomerRequest;

    // Mock the route parameter
    $route = Mockery::mock(Route::class);
    $route->shouldReceive('parameter')->with('customer', null)->andReturn($customer);
    $request->setRouteResolver(fn () => $route);

    $rules = $request->rules();
    $uniqueEmail = array_pop($rules['email']);

    expect($uniqueEmail)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueEmail)->toBe('unique:customers,email,"1",id');
    expect($rules)->toEqual([
        'name' => 'sometimes|required|string|max:255',
        'email' => [
            'sometimes',
            'required',
            'email',
        ],
        'phone' => 'nullable|string|max:20',
        'address' => 'sometimes|required|string',
        'branch_id' => 'sometimes|required|exists:branches,id',
        'category_id' => 'sometimes|required|exists:customer_categories,id',
        'status' => 'sometimes|required|in:active,inactive',
        'notes' => 'nullable|string',
        'credit_limit' => 'nullable|numeric|decimal:0,2|min:0|max:9999999999999.99',
        'payment_reminders_enabled' => 'sometimes|boolean',
        'npwp_16' => 'nullable|digits:16',
        'nik' => 'nullable|digits:16',
        'nitku_22' => 'nullable|digits:22',
        'is_pkp' => 'sometimes|boolean',
        'pkp_number' => 'nullable|string|max:64',
        'pkp_registered_at' => 'nullable|date',
        'tax_address' => 'nullable|string',
    ]);
});
