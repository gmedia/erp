<?php

use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\Rules\Unique;

uses(RefreshDatabase::class)->group('suppliers');

test('authorize returns true', function () {
    $request = new UpdateSupplierRequest;
    expect($request->authorize())->toBeTrue();
});

test('rules returns correct validation rules', function () {
    $supplier = Supplier::factory()->create();

    $request = new UpdateSupplierRequest;
    $request->setRouteResolver(function () use ($supplier) {
        return new class($supplier)
        {
            public function __construct(public $supplier)
            {
                // No-op constructor for promoted property in anonymous route model stub.
            }

            public function parameter($key, $default = null)
            {
                return $this->supplier;
            }
        };
    });

    $rules = $request->rules();
    $uniqueEmail = array_pop($rules['email']);

    expect($uniqueEmail)->toBeInstanceOf(Unique::class)
        ->and((string) $uniqueEmail)->toBe('unique:suppliers,email,"' . $supplier->id . '",id');
    expect($rules)->toEqual([
        'name' => 'sometimes|required|string|max:255',
        'email' => [
            'nullable',
            'email',
        ],
        'phone' => 'nullable|string|max:20',
        'address' => 'nullable|string',
        'branch_id' => 'sometimes|required|exists:branches,id',
        'category_id' => 'sometimes|required|exists:supplier_categories,id',
        'status' => 'sometimes|required|in:active,inactive',
        'npwp_16' => 'nullable|digits:16',
        'nik' => 'nullable|digits:16',
        'nitku_22' => 'nullable|digits:22',
        'is_pkp' => 'sometimes|boolean',
        'pkp_number' => 'nullable|string|max:64',
        'pkp_registered_at' => 'nullable|date',
        'tax_address' => 'nullable|string',
    ]);
});
