<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('customers');

test('factory creates a valid customer', function () {
    $customer = Customer::factory()->create();

    assertDatabaseHas('customers', ['id' => $customer->id]);

    expect($customer->getAttributes())->toMatchArray([
        'name' => $customer->name,
        'email' => $customer->email,
        'phone' => $customer->phone,
        'address' => $customer->address,
        'branch_id' => $customer->branch_id,
        'category_id' => $customer->category_id,
        'status' => $customer->status,
        'notes' => $customer->notes,
    ]);
});

test('customer belongs to a branch', function () {
    $branch = Branch::factory()->create();
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    expect($customer->branch)->toBeInstanceOf(Branch::class)
        ->and($customer->branch->id)->toBe($branch->id);
});

test('customer belongs to a category', function () {
    $category = CustomerCategory::factory()->create();
    $customer = Customer::factory()->create(['category_id' => $category->id]);

    expect($customer->category)->toBeInstanceOf(CustomerCategory::class)
        ->and($customer->category->id)->toBe($category->id);
});

test('fillable attributes are defined correctly', function () {
    $fillable = (new Customer)->getFillable();

    expect($fillable)->toBe([
        'code',
        'name',
        'email',
        'phone',
        'address',
        'branch_id',
        'category_id',
        'status',
        'notes',
        'npwp_16',
        'nik',
        'nitku_22',
        'is_pkp',
        'pkp_number',
        'pkp_registered_at',
        'tax_address',
        'credit_limit',
        'payment_terms_days',
        'credit_hold',
        'payment_reminders_enabled',
        'company_id',
    ]);
});
