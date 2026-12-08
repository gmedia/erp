<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employment;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionRevenueSchedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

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

/**
 * Dua perusahaan, masing-masing satu cabang dengan langganan jatuh tempo + catatan + jadwal pendapatan.
 * Pengguna view_all_branches (tanpa view_all_companies) berada di perusahaan A.
 *
 * @return array{a: Branch, b: Branch, subA: CustomerSubscription, subB: CustomerSubscription}
 */
function twoCompanyRunsFixture(): array
{
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    $subA = runsFixture($branchA, '1111111.00');
    $subB = runsFixture($branchB, '2222222.00');

    foreach ([$subA, $subB] as $subscription) {
        SubscriptionRevenueSchedule::factory()->create([
            'branch_id' => $subscription->branch_id,
            'subscription_billing_record_id' => SubscriptionBillingRecord::query()->where('customer_subscription_id', $subscription->id)->orderBy('id')->value('id'),
        ]);
    }

    $user = createTestUserWithPermissions(['subscription', 'subscription.run_billing', 'view_all_branches']);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $branchA->company_id, 'branch_id' => $branchA->id, 'is_current' => true]);
    Sanctum::actingAs($user, ['*']);

    return ['a' => $branchA, 'b' => $branchB, 'subA' => $subA, 'subB' => $subB];
}

it('multi-company: daftar catatan & jadwal tidak membocorkan perusahaan lain dan branch_id perusahaan lain 403', function () {
    $f = twoCompanyRunsFixture();

    getJson('/api/subscription-billing-records')->assertOk()->assertJsonCount(2, 'data');
    getJson("/api/subscription-billing-records?branch_id={$f['b']->id}")->assertForbidden();
    getJson("/api/subscription-billing-records?branch_id={$f['a']->id}")->assertOk()->assertJsonCount(2, 'data');

    getJson('/api/subscription-revenue-schedules')->assertOk()->assertJsonCount(1, 'data');
    getJson("/api/subscription-revenue-schedules?branch_id={$f['b']->id}")->assertForbidden();
});

it('multi-company: preview dan execute hanya menyentuh langganan perusahaan aktif', function () {
    $f = twoCompanyRunsFixture();
    $recordsB = SubscriptionBillingRecord::query()->where('customer_subscription_id', $f['subB']->id)->count();

    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '2026-02-28'])
        ->assertOk()
        ->assertJsonPath('data.count', 1)
        ->assertJsonPath('data.items.0.customer_subscription_id', $f['subA']->id);
    postJson('/api/subscription-billing-runs/preview', ['as_of_date' => '2026-02-28', 'branch_id' => $f['b']->id])->assertForbidden();

    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2026-02-28'])
        ->assertOk()
        ->assertJsonPath('data.processed', 1);
    postJson('/api/subscription-billing-runs/execute', ['as_of_date' => '2026-02-28', 'branch_id' => $f['b']->id])->assertForbidden();

    expect(SubscriptionBillingRecord::query()->where('customer_subscription_id', $f['subB']->id)->count())->toBe($recordsB)
        ->and($f['subB']->fresh()->next_billing_date->toDateString())->toBe('2026-02-01');
});

it('multi-company: retry catatan perusahaan lain dijawab 404 polos sebelum validasi', function () {
    $f = twoCompanyRunsFixture();
    $foreign = SubscriptionBillingRecord::query()->where('customer_subscription_id', $f['subB']->id)->whereNull('customer_invoice_id')->firstOrFail();

    postJson("/api/subscription-billing-records/{$foreign->ulid}/retry")->assertNotFound();

    $own = SubscriptionBillingRecord::query()->where('customer_subscription_id', $f['subA']->id)->whereNull('customer_invoice_id')->firstOrFail();

    // Milik sendiri lolos otorisasi (422 karena periode bukan jatuh tempo berikutnya, bukan 404).
    postJson("/api/subscription-billing-records/{$own->ulid}/retry")->assertStatus(422);
});

it('multi-company: recognize hanya memproses jadwal perusahaan aktif', function () {
    $f = twoCompanyRunsFixture();
    $scheduleB = SubscriptionRevenueSchedule::query()->where('branch_id', $f['b']->id)->firstOrFail();

    $payload = postJson('/api/subscription-revenue-schedules/recognize', ['as_of_date' => '2099-12-31'])->assertOk()->json('data');

    expect($payload['recognized'] + $payload['skipped'] + count($payload['failed']))->toBe(1)
        ->and(array_column($payload['failed'], 'schedule_id'))->not->toContain($scheduleB->id)
        ->and($scheduleB->fresh()->status)->toBe(SubscriptionRevenueSchedule::STATUS_PENDING);

    postJson('/api/subscription-revenue-schedules/recognize', ['as_of_date' => '2099-12-31', 'branch_id' => $f['b']->id])->assertForbidden();
});
