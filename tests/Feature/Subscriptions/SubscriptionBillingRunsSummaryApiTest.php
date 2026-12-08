<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employment;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('subscriptions');

afterAll(fn () => RefreshDatabaseState::$migrated = false);

/** Langganan aktif + dua catatan (satu gagal, satu menunggu berfaktur) pada cabang tertentu. */
function runsFixture(Branch $branch, string $price): CustomerSubscription
{
    $subscription = CustomerSubscription::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create(['branch_id' => $branch->id])->id,
        'subscription_plan_id' => SubscriptionPlan::factory()->create(['billing_interval' => 'monthly', 'billing_interval_count' => 1, 'price' => $price])->id,
        'status' => 'active',
        'quantity' => '1.00',
        'unit_price' => $price,
        'next_billing_date' => '2026-02-01',
    ]);

    foreach ([['failed', null, 'Tahun fiskal belum dibuka'], ['pending', CustomerInvoice::factory()->create(['branch_id' => $branch->id])->id, null]] as $index => [$kind, $invoiceId, $error]) {
        SubscriptionBillingRecord::query()->create([
            'branch_id' => $branch->id,
            'customer_subscription_id' => $subscription->id,
            'customer_invoice_id' => $invoiceId,
            'idempotency_key' => "runs:{$subscription->id}:{$index}",
            'billing_period_start' => '2026-01-01',
            'billing_period_end' => '2026-01-31',
            'amount' => $price,
            'tax_amount' => '0.00',
            'discount_amount' => '0.00',
            'total' => $price,
            'status' => 'pending',
            'error_message' => $error,
        ]);
    }

    return $subscription;
}

it('summary mengembalikan MRR/ARR BCMath dan menolak pengguna tanpa izin subscription', function () {
    $branch = Branch::factory()->create();
    runsFixture($branch, '1234567.89');

    Sanctum::actingAs(createTestUserWithPermissions([]), ['*']);
    getJson('/api/subscription-billing-runs/summary')->assertForbidden();

    $user = createTestUserWithPermissions(['subscription']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/subscription-billing-runs/summary?as_of_date=2026-01-31')
        ->assertOk()
        ->assertJsonPath('data.recurring.0.mrr', '1234567.89')
        ->assertJsonPath('data.recurring.0.arr', '14814814.68')
        ->assertJsonPath('data.revenue_subscribers', 1)
        ->assertJsonPath('data.billing.0.status', 'failed')
        ->assertJsonPath('data.billing.1.status', 'pending');

    getJson('/api/subscription-billing-runs/summary?as_of_date=31-01-2026')->assertStatus(422);
});

it('summary dibatasi cabang pengguna dan tidak membocorkan data cabang lain', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    runsFixture($branchA, '1111111.00');
    runsFixture($branchB, '2222222.00');

    $user = createTestUserWithPermissions(['subscription']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branchA->company_id, 'branch_id' => $branchA->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    getJson("/api/subscription-billing-runs/summary?branch_id={$branchB->id}")
        ->assertOk()
        ->assertJsonPath('data.recurring.0.mrr', '1111111.00')
        ->assertJsonPath('data.branch_id', $branchA->id);
});

it('daftar catatan: filter failed dan pending saling lepas serta menandai is_failed', function () {
    $branch = Branch::factory()->create();
    runsFixture($branch, '500000.00');

    $user = createTestUserWithPermissions(['subscription']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branch->company_id, 'branch_id' => $branch->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/subscription-billing-records?status=failed')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_failed', true)
        ->assertJsonPath('data.0.error_message', 'Tahun fiskal belum dibuka');

    getJson('/api/subscription-billing-records?status=pending')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_failed', false);
});

it('summary view_all_branches tidak melintasi batas perusahaan aktif', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]); // perusahaan lain
    runsFixture($branchA, '1111111.00');
    runsFixture($branchB, '2222222.00');

    $user = createTestUserWithPermissions(['subscription', 'view_all_branches']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branchA->company_id, 'branch_id' => $branchA->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/subscription-billing-runs/summary?as_of_date=2026-01-31')
        ->assertOk()
        ->assertJsonCount(1, 'data.recurring')
        ->assertJsonPath('data.recurring.0.mrr', '1111111.00')
        ->assertJsonPath('data.revenue_subscribers', 1);
});
