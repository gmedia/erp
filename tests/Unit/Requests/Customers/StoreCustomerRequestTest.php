<?php

use App\Http\Requests\Customers\StoreCustomerRequest;
use Illuminate\Validation\Rules\Unique;

uses()->group('customers');

test('authorize returns true', function () {
    $request = new StoreCustomerRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $rules = (new StoreCustomerRequest)->rules();
    $uniqueEmail = array_pop($rules['email']);

    expect($uniqueEmail)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueEmail)->toBe('unique:customers,email,NULL,id');
    expect($rules)->toBe([
        'name' => 'required|string|max:255',
        'email' => ['required', 'email'],
        'phone' => 'nullable|string|max:20',
        'address' => 'required|string',
        'branch_id' => 'required|exists:branches,id',
        'category_id' => 'required|exists:customer_categories,id',
        'status' => 'required|in:active,inactive',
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

// Note: prepareForValidation logic might need to be verified against the actual Request class
// Let's assume standard implementation based on context.
// Actually, StoreCustomerRequest logic I implemented earlier:
/*
    protected function prepareForValidation()
    {
        if ($this->has('branch')) {
            $this->merge([
                'branch_id' => $this->branch,
                'branch' => null
            ]);
        }
    }
*/
