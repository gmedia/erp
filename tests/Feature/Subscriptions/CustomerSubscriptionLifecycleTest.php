<?php

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerSubscription;
use App\Models\Employment;
use App\Models\ProductPrice;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionProrationCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('subscriptions');

/*
 * Langganan pelanggan (T4A-PR2a, #1079): CRUD ULID, nomor SUB, siklus hidup, prorata BCMath, resolusi harga V2.
 * Setiap test membangun datanya sendiri.
 */

const SUB_ALL_PERMISSIONS = ['subscription', 'subscription.create', 'subscription.edit', 'subscription.delete', 'subscription.manage_lifecycle'];

/** Aktor tanpa employment (lintas cabang). */
function subActor(array $permissions = SUB_ALL_PERMISSIONS): User
{
    $user = createTestUserWithPermissions($permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/** Aktor yang dibatasi ke satu cabang. */
function subBranchActor(Branch $branch, array $permissions = SUB_ALL_PERMISSIONS): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function subPlan(array $overrides = []): SubscriptionPlan
{
    return SubscriptionPlan::factory()->create([
        'billing_interval' => 'monthly',
        'billing_interval_count' => 1,
        'is_proratable' => true,
        'is_active' => true,
        'trial_days' => 14,
        'price' => '290000.00',
        ...$overrides,
    ]);
}

function subCustomer(Branch $branch, ?CustomerCategory $category = null): Customer
{
    return Customer::factory()->create([
        'branch_id' => $branch->id,
        'category_id' => ($category ?? CustomerCategory::factory()->create())->id,
    ]);
}

/**
 * Langganan siap pakai. Default: aktif, bulanan Feb 2028 yang sudah ditagih (siklus 2028-02-01 .. 2028-02-29).
 */
function subRecord(Branch $branch, SubscriptionPlan $plan, array $overrides = []): CustomerSubscription
{
    return CustomerSubscription::factory()->create([
        'customer_id' => subCustomer($branch)->id,
        'subscription_plan_id' => $plan->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'status' => 'active',
        'quantity' => '1.00',
        'unit_price' => (string) $plan->price,
        'start_date' => '2028-01-01',
        'end_date' => null,
        'next_billing_date' => '2028-03-01',
        'notes' => null,
        ...$overrides,
    ]);
}

function subStorePayload(Branch $branch, SubscriptionPlan $plan, array $overrides = []): array
{
    return [
        'branch_id' => $branch->id,
        'customer_id' => subCustomer($branch)->id,
        'subscription_plan_id' => $plan->id,
        'start_date' => '2027-03-01',
        ...$overrides,
    ];
}

// ---------------------------------------------------------------------------------------------
// CRUD via ULID, nomor SUB, default non-null
// ---------------------------------------------------------------------------------------------

it('membuat langganan draft: HTTP 201 dengan default non-null, nomor SUB berurutan, dan akses via ULID', function () {
    subActor();
    $branch = Branch::factory()->create();
    $plan = subPlan();

    $first = postJson('/api/subscriptions', subStorePayload($branch, $plan))->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.subscription_number', 'SUB-2027-0001')
        ->assertJsonPath('data.quantity', '1.00')
        ->assertJsonPath('data.unit_price', '290000.00')
        ->assertJsonPath('data.auto_post_invoice', false)
        ->assertJsonPath('data.recognize_deferred_revenue', false)
        ->assertJsonPath('data.next_billing_date', '2027-03-01')
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.plan.id', $plan->id);

    $second = postJson('/api/subscriptions', subStorePayload($branch, $plan))->assertCreated()
        ->assertJsonPath('data.subscription_number', 'SUB-2027-0002');

    expect($first->json('data.ulid'))->toHaveLength(26)
        ->and($first->json('data.quantity'))->not->toBeNull();

    getJson("/api/subscriptions/{$first->json('data.ulid')}")->assertOk()
        ->assertJsonPath('data.subscription_number', 'SUB-2027-0001')
        ->assertJsonPath('data.billing_records_count', 0);

    // Counter SUB dipisah per tahun.
    postJson('/api/subscriptions', subStorePayload($branch, $plan, ['start_date' => '2028-01-10']))->assertCreated()
        ->assertJsonPath('data.subscription_number', 'SUB-2028-0001');

    expect($second->json('data.ulid'))->not->toBe($first->json('data.ulid'));
});

it('status trial menggeser tanggal tagih pertama sebanyak trial_days paket dan menyimpan harga ProductPrice V2', function () {
    subActor();
    $branch = Branch::factory()->create();
    $category = CustomerCategory::factory()->create();
    $plan = subPlan(['trial_days' => 14]);
    ProductPrice::factory()->create([
        'product_id' => $plan->product_id, 'customer_category_id' => $category->id, 'branch_id' => null,
        'price' => '199000.50', 'min_qty' => 1, 'is_active' => true, 'effective_from' => '2026-01-01', 'effective_until' => null,
    ]);
    $customer = subCustomer($branch, $category);

    postJson('/api/subscriptions', subStorePayload($branch, $plan, [
        'customer_id' => $customer->id, 'status' => 'trial', 'quantity' => '2', 'start_date' => '2027-03-01',
    ]))->assertCreated()
        ->assertJsonPath('data.status', 'trial')
        ->assertJsonPath('data.next_billing_date', '2027-03-15')
        ->assertJsonPath('data.unit_price', '199000.50')
        ->assertJsonPath('data.quantity', '2.00');
});

it('pengguna ber-scope dipaksa ke cabangnya dan customer lintas cabang ditolak 422', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    subBranchActor($branch);
    $plan = subPlan();

    postJson('/api/subscriptions', subStorePayload($other, $plan, ['customer_id' => subCustomer($branch)->id]))
        ->assertCreated()
        ->assertJsonPath('data.branch_id', $branch->id);

    postJson('/api/subscriptions', subStorePayload($branch, $plan, ['customer_id' => subCustomer($other)->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
});

it('pengguna lintas cabang wajib memilih cabang dan customer harus milik cabang itu', function () {
    subActor();
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $plan = subPlan();

    postJson('/api/subscriptions', subStorePayload($branch, $plan, ['branch_id' => null, 'customer_id' => subCustomer($branch)->id]))
        ->assertUnprocessable();

    postJson('/api/subscriptions', subStorePayload($branch, $plan, ['customer_id' => subCustomer($other)->id]))
        ->assertUnprocessable()->assertJsonValidationErrors('customer_id');
});

it('menolak input berbahaya pada store tanpa HTTP 500', function (array $override, string $field) {
    $branch = Branch::factory()->create();
    subActor();
    $plan = subPlan();

    postJson('/api/subscriptions', subStorePayload($branch, $plan, $override))
        ->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'notasi ilmiah' => [['quantity' => '1e5'], 'quantity'],
    'kuantitas array' => [['quantity' => ['1']], 'quantity'],
    'kuantitas nol' => [['quantity' => '0'], 'quantity'],
    'desimal berlebih' => [['quantity' => '1.234'], 'quantity'],
    'customer array' => [['customer_id' => [1]], 'customer_id'],
    'paket array' => [['subscription_plan_id' => [[1]]], 'subscription_plan_id'],
    'tanggal bukan Y-m-d' => [['start_date' => '01/03/2027'], 'start_date'],
    'tanggal tidak ada' => [['start_date' => '2027-02-30'], 'start_date'],
    'status tidak diizinkan' => [['status' => 'active'], 'status'],
]);

it('menolak paket nonaktif', function () {
    $branch = Branch::factory()->create();
    subActor();

    postJson('/api/subscriptions', subStorePayload($branch, subPlan(['is_active' => false])))
        ->assertUnprocessable()->assertJsonValidationErrors('subscription_plan_id');
});

it('index: paginasi default 15, pencarian nomor/customer, filter status/cabang/paket, dan scope cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $plan = subPlan();
    $other = subPlan();
    $a = subRecord($branchA, $plan, ['subscription_number' => 'SUB-2028-0101', 'status' => 'active']);
    subRecord($branchA, $other, ['subscription_number' => 'SUB-2028-0102', 'status' => 'paused']);
    subRecord($branchB, $plan, ['subscription_number' => 'SUB-2028-0103', 'status' => 'active']);
    $a->customer->update(['name' => 'Budi Santoso']);

    subActor();

    getJson('/api/subscriptions')->assertOk()->assertJsonPath('meta.per_page', 15)->assertJsonPath('meta.total', 3);
    getJson('/api/subscriptions?search=0102')->assertOk()->assertJsonPath('meta.total', 1);
    getJson('/api/subscriptions?search=Budi')->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.ulid', $a->ulid);
    getJson('/api/subscriptions?status=paused')->assertOk()->assertJsonPath('meta.total', 1);
    getJson("/api/subscriptions?plan_id={$other->id}")->assertOk()->assertJsonPath('meta.total', 1);
    getJson("/api/subscriptions?branch_id={$branchB->id}")->assertOk()->assertJsonPath('meta.total', 1);
    getJson('/api/subscriptions?status=bogus')->assertUnprocessable();

    subBranchActor($branchA);
    getJson("/api/subscriptions?branch_id={$branchB->id}")->assertOk()->assertJsonPath('meta.total', 2);
});

it('akses lintas cabang dijawab 404 polos (anti-oracle) tanpa memvalidasi payload', function () {
    $branch = Branch::factory()->create();
    $other = Branch::factory()->create();
    $plan = subPlan();
    $foreign = subRecord($other, $plan, ['status' => 'draft']);
    subBranchActor($branch);

    getJson("/api/subscriptions/{$foreign->ulid}")->assertNotFound();
    // Payload tidak valid + immutable: tetap 404, bukan 422.
    putJson("/api/subscriptions/{$foreign->ulid}", ['customer_id' => 'x', 'quantity' => '1e5'])->assertNotFound();
    deleteJson("/api/subscriptions/{$foreign->ulid}")->assertNotFound();
    foreach (['activate', 'pause', 'resume', 'cancel'] as $action) {
        postJson("/api/subscriptions/{$foreign->ulid}/{$action}")->assertNotFound();
    }
    postJson("/api/subscriptions/{$foreign->ulid}/change-plan", [])->assertNotFound();
    postJson("/api/subscriptions/{$foreign->ulid}/preview-proration", ['subscription_plan_id' => [1]])->assertNotFound();

    expect($foreign->fresh()->status)->toBe('draft');
});

it('mengubah langganan draft: PUT parsial memakai nilai saat ini, immutable ditolak, non-draft 422', function () {
    $branch = Branch::factory()->create();
    subActor();
    $plan = subPlan();
    $draft = subRecord($branch, $plan, ['status' => 'draft', 'quantity' => '3.00', 'notes' => 'Catatan awal', 'start_date' => '2027-03-01', 'next_billing_date' => '2027-03-01']);

    putJson("/api/subscriptions/{$draft->ulid}", ['notes' => 'Catatan baru'])->assertOk()
        ->assertJsonPath('data.notes', 'Catatan baru')
        ->assertJsonPath('data.quantity', '3.00')
        ->assertJsonPath('data.start_date', '2027-03-01');

    putJson("/api/subscriptions/{$draft->ulid}", ['quantity' => '5', 'start_date' => '2027-04-01'])->assertOk()
        ->assertJsonPath('data.quantity', '5.00')
        ->assertJsonPath('data.next_billing_date', '2027-04-01');

    foreach (['branch_id' => $branch->id, 'customer_id' => $draft->customer_id, 'status' => 'active'] as $field => $value) {
        putJson("/api/subscriptions/{$draft->ulid}", [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    putJson("/api/subscriptions/{$draft->ulid}", ['quantity' => null])->assertUnprocessable()->assertJsonValidationErrors('quantity');

    $active = subRecord($branch, $plan);
    putJson("/api/subscriptions/{$active->ulid}", ['notes' => 'x'])->assertUnprocessable()
        ->assertJsonPath('error_code', 'subscription.not_editable');
});

it('menghapus hanya draft tanpa catatan penagihan', function () {
    $branch = Branch::factory()->create();
    subActor();
    $plan = subPlan();

    $draft = subRecord($branch, $plan, ['status' => 'draft']);
    deleteJson("/api/subscriptions/{$draft->ulid}")->assertNoContent();
    expect(CustomerSubscription::query()->whereKey($draft->id)->exists())->toBeFalse();

    $active = subRecord($branch, $plan);
    deleteJson("/api/subscriptions/{$active->ulid}")->assertUnprocessable()
        ->assertJsonPath('error_code', 'subscription.not_deletable');

    $billed = subRecord($branch, $plan, ['status' => 'draft']);
    SubscriptionBillingRecord::factory()->create(['customer_subscription_id' => $billed->id]);
    deleteJson("/api/subscriptions/{$billed->ulid}")->assertUnprocessable()
        ->assertJsonPath('error_code', 'subscription.has_billing_records');
    expect(CustomerSubscription::query()->whereKey($billed->id)->exists())->toBeTrue();
});

it('menegakkan izin per aksi', function () {
    $branch = Branch::factory()->create();
    $subscription = subRecord($branch, subPlan(), ['status' => 'draft']);

    subActor(['subscription']);
    getJson('/api/subscriptions')->assertOk();
    postJson('/api/subscriptions', [])->assertForbidden();
    putJson("/api/subscriptions/{$subscription->ulid}", [])->assertForbidden();
    deleteJson("/api/subscriptions/{$subscription->ulid}")->assertForbidden();
    postJson("/api/subscriptions/{$subscription->ulid}/activate")->assertForbidden();
    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", [])->assertForbidden();

    subActor([]);
    getJson('/api/subscriptions')->assertForbidden();
});

// ---------------------------------------------------------------------------------------------
// Siklus hidup
// ---------------------------------------------------------------------------------------------

it('menjalankan draft -> active -> paused -> active -> cancelled dan menolak transisi tidak valid', function () {
    $branch = Branch::factory()->create();
    subActor();
    $subscription = subRecord($branch, subPlan(), ['status' => 'draft']);
    $base = "/api/subscriptions/{$subscription->ulid}";

    postJson("{$base}/pause")->assertUnprocessable()->assertJsonPath('error_code', 'subscription.invalid_transition');
    postJson("{$base}/resume")->assertUnprocessable()->assertJsonPath('error_code', 'subscription.invalid_transition');

    postJson("{$base}/activate")->assertOk()->assertJsonPath('data.status', 'active');
    postJson("{$base}/activate")->assertUnprocessable()->assertJsonPath('error_code', 'subscription.invalid_transition');

    postJson("{$base}/pause")->assertOk()->assertJsonPath('data.status', 'paused');
    expect($subscription->fresh()->paused_at)->not->toBeNull();

    postJson("{$base}/resume")->assertOk()->assertJsonPath('data.status', 'active');
    expect($subscription->fresh()->paused_at)->toBeNull();

    $cancelled = postJson("{$base}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
    expect($cancelled->json('data.cancelled_at'))->not->toBeNull()
        ->and($cancelled->json('data.end_date'))->not->toBeNull();

    foreach (['activate', 'pause', 'resume', 'cancel'] as $action) {
        postJson("{$base}/{$action}")->assertUnprocessable()->assertJsonPath('error_code', 'subscription.invalid_transition');
    }
});

it('trial dapat diaktifkan dan draft dapat dibatalkan', function () {
    $branch = Branch::factory()->create();
    subActor();
    $plan = subPlan();
    $trial = subRecord($branch, $plan, ['status' => 'trial']);
    $draft = subRecord($branch, $plan, ['status' => 'draft']);

    postJson("/api/subscriptions/{$trial->ulid}/activate")->assertOk()->assertJsonPath('data.status', 'active');
    postJson("/api/subscriptions/{$draft->ulid}/cancel")->assertOk()->assertJsonPath('data.status', 'cancelled');
});

// ---------------------------------------------------------------------------------------------
// Ganti paket + prorata
// ---------------------------------------------------------------------------------------------

it('upgrade di tahun kabisat: prorata harian atas siklus 2028-02-01 .. 2028-02-29 (29 hari)', function () {
    $branch = Branch::factory()->create();
    subActor();
    $old = subPlan(['price' => '290000.00']);
    $new = subPlan(['price' => '580000.00']);
    $subscription = subRecord($branch, $old);
    $url = "/api/subscriptions/{$subscription->ulid}";

    $preview = postJson("{$url}/preview-proration", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-15'])
        ->assertOk()
        ->assertJsonPath('data.direction', 'upgrade')
        ->assertJsonPath('data.proration.period_start', '2028-02-01')
        ->assertJsonPath('data.proration.period_end', '2028-02-29')
        ->assertJsonPath('data.proration.total_days', 29)
        ->assertJsonPath('data.proration.remaining_days', 15)
        ->assertJsonPath('data.proration.credit_amount', '150000.00')
        ->assertJsonPath('data.proration.charge_amount', '300000.00')
        ->assertJsonPath('data.proration.net_amount', '150000.00');
    expect($preview->json('data.price_source'))->toBe('plan_price');

    // Pratinjau tidak mengubah DB.
    expect($subscription->fresh())
        ->subscription_plan_id->toBe($old->id)
        ->unit_price->toBe('290000.00');

    postJson("{$url}/change-plan", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-15'])
        ->assertOk()
        ->assertJsonPath('data.subscription_plan_id', $new->id)
        ->assertJsonPath('data.unit_price', '580000.00')
        ->assertJsonPath('change.proration.net_amount', '150000.00');

    expect($subscription->fresh())->subscription_plan_id->toBe($new->id)->unit_price->toBe('580000.00');
});

it('downgrade menghasilkan kredit negatif', function () {
    $branch = Branch::factory()->create();
    subActor();
    $subscription = subRecord($branch, subPlan(['price' => '580000.00']));
    $cheap = subPlan(['price' => '290000.00']);

    postJson("/api/subscriptions/{$subscription->ulid}/change-plan", ['subscription_plan_id' => $cheap->id, 'effective_date' => '2028-02-15'])
        ->assertOk()
        ->assertJsonPath('change.direction', 'downgrade')
        ->assertJsonPath('change.proration.net_amount', '-150000.00')
        ->assertJsonPath('change.proration.credit_amount', '300000.00')
        ->assertJsonPath('change.proration.charge_amount', '150000.00');
});

it('pergantian di tengah siklus dibulatkan 2 desimal dan kuantitas ikut dihitung', function () {
    $branch = Branch::factory()->create();
    subActor();
    $subscription = subRecord($branch, subPlan(['price' => '100000.00']));
    $new = subPlan(['price' => '250000.00']);

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-10'])
        ->assertOk()
        ->assertJsonPath('data.proration.remaining_days', 20)
        ->assertJsonPath('data.proration.credit_amount', '68965.52')
        ->assertJsonPath('data.proration.charge_amount', '172413.79')
        ->assertJsonPath('data.proration.net_amount', '103448.27');

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", ['subscription_plan_id' => $new->id, 'quantity' => '2', 'effective_date' => '2028-02-01'])
        ->assertOk()
        ->assertJsonPath('data.proration.remaining_days', 29)
        ->assertJsonPath('data.proration.credit_amount', '100000.00')
        ->assertJsonPath('data.proration.charge_amount', '500000.00')
        ->assertJsonPath('data.new_quantity', '2.00');
});

it('is_proratable = false pada salah satu paket menghasilkan prorata 0.00', function () {
    $branch = Branch::factory()->create();
    subActor();
    $old = subPlan(['price' => '290000.00']);
    $subscription = subRecord($branch, $old);
    $flat = subPlan(['price' => '580000.00', 'is_proratable' => false]);

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", ['subscription_plan_id' => $flat->id, 'effective_date' => '2028-02-15'])
        ->assertOk()
        ->assertJsonPath('data.direction', 'upgrade')
        ->assertJsonPath('data.proration.is_proratable', false)
        ->assertJsonPath('data.proration.credit_amount', '0.00')
        ->assertJsonPath('data.proration.charge_amount', '0.00')
        ->assertJsonPath('data.proration.net_amount', '0.00');
});

it('resolusi harga ProductPrice V2 (kategori, cabang, kuantitas) dengan fallback ke harga paket', function () {
    $branch = Branch::factory()->create();
    subActor();
    $category = CustomerCategory::factory()->create();
    $old = subPlan(['price' => '290000.00']);
    $new = subPlan(['price' => '580000.00']);
    $customer = subCustomer($branch, $category);
    $subscription = subRecord($branch, $old, ['customer_id' => $customer->id]);
    $payload = ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-01'];

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", $payload)->assertOk()
        ->assertJsonPath('data.price_source', 'plan_price')
        ->assertJsonPath('data.new_unit_price', '580000.00')
        ->assertJsonPath('data.product_price_id', null);

    ProductPrice::factory()->create([
        'product_id' => $new->product_id, 'customer_category_id' => $category->id, 'branch_id' => null,
        'price' => '435000.00', 'min_qty' => 1, 'is_active' => true, 'effective_from' => '2028-01-01', 'effective_until' => null,
    ]);
    $branchPrice = ProductPrice::factory()->create([
        'product_id' => $new->product_id, 'customer_category_id' => $category->id, 'branch_id' => $branch->id,
        'price' => '400000.00', 'min_qty' => 1, 'is_active' => true, 'effective_from' => '2028-01-01', 'effective_until' => null,
    ]);
    ProductPrice::factory()->create([
        'product_id' => $new->product_id, 'customer_category_id' => $category->id, 'branch_id' => $branch->id,
        'price' => '350000.00', 'min_qty' => 5, 'is_active' => true, 'effective_from' => '2028-01-01', 'effective_until' => null,
    ]);

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", $payload)->assertOk()
        ->assertJsonPath('data.price_source', 'price_list')
        ->assertJsonPath('data.new_unit_price', '400000.00')
        ->assertJsonPath('data.product_price_id', $branchPrice->id)
        ->assertJsonPath('data.proration.charge_amount', '400000.00');

    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", [...$payload, 'quantity' => '5'])->assertOk()
        ->assertJsonPath('data.new_unit_price', '350000.00')
        ->assertJsonPath('data.proration.charge_amount', '1750000.00');

    // Tanggal efektif sebelum masa berlaku daftar harga -> kembali ke harga paket.
    postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", [...$payload, 'effective_date' => '2027-12-31'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'subscription.effective_date_out_of_cycle');
});

it('menolak change-plan untuk paket sama, status bukan active, atau tanggal efektif di luar siklus', function () {
    $branch = Branch::factory()->create();
    subActor();
    $old = subPlan();
    $new = subPlan(['price' => '580000.00']);
    $subscription = subRecord($branch, $old);
    $url = "/api/subscriptions/{$subscription->ulid}";

    postJson("{$url}/change-plan", ['subscription_plan_id' => $old->id])->assertUnprocessable()
        ->assertJsonPath('error_code', 'subscription.same_plan');
    postJson("{$url}/change-plan", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-03-01'])->assertUnprocessable()
        ->assertJsonPath('error_code', 'subscription.effective_date_out_of_cycle');
    postJson("{$url}/change-plan", ['subscription_plan_id' => $new->id, 'quantity' => '1e3'])->assertUnprocessable()
        ->assertJsonValidationErrors('quantity');
    postJson("{$url}/change-plan", ['subscription_plan_id' => [$new->id]])->assertUnprocessable()
        ->assertJsonValidationErrors('subscription_plan_id');

    $paused = subRecord($branch, $old, ['status' => 'paused']);
    postJson("/api/subscriptions/{$paused->ulid}/change-plan", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-15'])
        ->assertUnprocessable()->assertJsonPath('error_code', 'subscription.invalid_transition');
    expect($subscription->fresh()->subscription_plan_id)->toBe($old->id);
});

it('langganan yang belum ditagih (draft / baru aktif) tidak punya siklus prorata', function () {
    $branch = Branch::factory()->create();
    subActor();
    $old = subPlan();
    $new = subPlan(['price' => '580000.00']);
    $draft = subRecord($branch, $old, ['status' => 'draft', 'start_date' => '2028-02-01', 'next_billing_date' => '2028-02-01']);
    $fresh = subRecord($branch, $old, ['status' => 'active', 'start_date' => '2028-02-01', 'next_billing_date' => '2028-02-01']);

    foreach ([$draft, $fresh] as $subscription) {
        postJson("/api/subscriptions/{$subscription->ulid}/preview-proration", ['subscription_plan_id' => $new->id, 'effective_date' => '2028-02-10'])
            ->assertOk()
            ->assertJsonPath('data.proration.period_start', null)
            ->assertJsonPath('data.proration.net_amount', '0.00');
    }
});

// ---------------------------------------------------------------------------------------------
// Kalkulator prorata (BCMath murni)
// ---------------------------------------------------------------------------------------------

it('menghitung hari inklusif memakai selisih kalender nyata (Feb kabisat vs biasa)', function () {
    $calc = new SubscriptionProrationCalculator;

    expect($calc->daysInPeriod('2028-02-01', '2028-02-29'))->toBe(29)
        ->and($calc->daysInPeriod('2027-02-01', '2027-02-28'))->toBe(28)
        ->and($calc->daysInPeriod('2028-01-01', '2028-12-31'))->toBe(366)
        ->and($calc->daysInPeriod('2028-03-05', '2028-03-05'))->toBe(1)
        ->and($calc->remainingDays('2028-02-01', '2028-02-29', '2028-02-29'))->toBe(1)
        ->and($calc->remainingDays('2028-02-01', '2028-02-29', '2028-01-15'))->toBe(29)
        ->and($calc->remainingDays('2028-02-01', '2028-02-29', '2028-03-02'))->toBe(0)
        ->and(fn () => $calc->daysInPeriod('2028-02-10', '2028-02-01'))->toThrow(InvalidArgumentException::class);
});

it('menurunkan siklus berjalan dari tanggal tagih berikutnya untuk semua interval', function () {
    $calc = new SubscriptionProrationCalculator;

    expect($calc->currentCycle('2028-03-01', 'monthly', 1, '2027-01-01'))->toBe(['start' => '2028-02-01', 'end' => '2028-02-29'])
        ->and($calc->currentCycle('2028-04-01', 'quarterly', 1, '2027-01-01'))->toBe(['start' => '2028-01-01', 'end' => '2028-03-31'])
        ->and($calc->currentCycle('2028-07-01', 'semi_annual', 1, '2027-01-01'))->toBe(['start' => '2028-01-01', 'end' => '2028-06-30'])
        ->and($calc->currentCycle('2029-01-01', 'annual', 1, '2027-01-01'))->toBe(['start' => '2028-01-01', 'end' => '2028-12-31'])
        ->and($calc->currentCycle('2028-03-08', 'weekly', 1, '2027-01-01'))->toBe(['start' => '2028-03-01', 'end' => '2028-03-07'])
        ->and($calc->currentCycle('2028-03-02', 'daily', 1, '2027-01-01'))->toBe(['start' => '2028-03-01', 'end' => '2028-03-01'])
        ->and($calc->currentCycle('2028-05-01', 'monthly', 2, '2027-01-01'))->toBe(['start' => '2028-03-01', 'end' => '2028-04-30'])
        // 31 Mar - 1 bulan dijepit ke 29 Feb (tidak melimpah ke Mar).
        ->and($calc->currentCycle('2028-03-31', 'monthly', 1, '2027-01-01'))->toBe(['start' => '2028-02-29', 'end' => '2028-03-30'])
        // Siklus tidak pernah dimulai sebelum awal langganan.
        ->and($calc->currentCycle('2028-03-01', 'monthly', 1, '2028-02-10'))->toBe(['start' => '2028-02-10', 'end' => '2028-02-29'])
        ->and(fn () => $calc->currentCycle('2028-03-01', 'hourly', 1, '2027-01-01'))->toThrow(InvalidArgumentException::class);
});

it('membulatkan half-away-from-zero, menghindari -0.00, dan tidak memakai cast float', function () {
    $calc = new SubscriptionProrationCalculator;

    // 1.00 x 1/8 = 0.125 -> 0.13 ; kredit 0.125 -> 0.13 ; net = 0.13 - 0.13 -> 0.00 (bukan -0.00)
    $same = $calc->calculate('2028-02-01', '2028-02-08', '2028-02-08', '1.00', '1.00');
    expect($same['credit_amount'])->toBe('0.13')
        ->and($same['charge_amount'])->toBe('0.13')
        ->and($same['net_amount'])->toBe('0.00');

    $down = $calc->calculate('2028-02-01', '2028-02-29', '2028-02-15', '580000.00', '290000.00');
    expect($down['net_amount'])->toBe('-150000.00');

    $off = $calc->calculate('2028-02-01', '2028-02-29', '2028-02-15', '580000.00', '290000.00', false);
    expect($off['net_amount'])->toBe('0.00')->and($off['credit_amount'])->toBe('0.00');

    $source = file_get_contents(app_path('Services/Subscriptions/SubscriptionProrationCalculator.php'));
    expect($source)->not->toContain('(float)')->and($source)->not->toContain('diffInDays');
});
