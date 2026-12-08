<?php

use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\SubscriptionBillingRecord;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Assistant\Tools\ContextualToolSelector;
use App\Services\Assistant\Tools\ReportLinkCatalog;
use App\Services\Assistant\Tools\SubscriptionMrrSummaryTool;
use App\Services\Assistant\Tools\ToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class)->group('assistant');

/** Registri berisi tool langganan. Setiap test membangun registri sendiri (mandiri). */
function smtRegistry(): ToolRegistry
{
    $registry = new ToolRegistry;
    $registry->register(app(SubscriptionMrrSummaryTool::class));

    return $registry;
}

/**
 * @param  list<string>  $permissions
 */
function smtUser(array $permissions, ?Branch $branch = null): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branch !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
            'is_current' => true,
            'employment_status' => 'active',
        ]);
    }

    $ids = array_map(
        fn (string $name): int => Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace('_', ' ', $name))],
        )->id,
        $permissions,
    );

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    return $user->refresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function smtSubscription(Branch $branch, string $status, string $unitPrice, array $overrides = [], string $interval = 'monthly', int $intervalCount = 1): CustomerSubscription
{
    static $serial = 0;
    $serial++;

    return CustomerSubscription::factory()->create([
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create([
            'branch_id' => $branch->id,
            'name' => "Rahasia Pelanggan {$serial}",
            'email' => "rahasia{$serial}@perusahaan.contoh",
            'phone' => '081234567890',
            'npwp_16' => '99887766' . str_pad((string) $serial, 8, '0', STR_PAD_LEFT),
        ])->id,
        'subscription_plan_id' => SubscriptionPlan::factory()->create([
            'billing_interval' => $interval,
            'billing_interval_count' => $intervalCount,
            'price' => $unitPrice,
        ])->id,
        'status' => $status,
        'quantity' => '1.00',
        'unit_price' => $unitPrice,
        'start_date' => '2026-01-01',
        'next_billing_date' => '2026-02-01',
        ...$overrides,
    ]);
}

function smtRecord(CustomerSubscription $subscription, string $status, string $total, ?string $error = null, bool $withInvoice = false): SubscriptionBillingRecord
{
    static $sequence = 0;
    $sequence++;

    return SubscriptionBillingRecord::query()->create([
        'branch_id' => $subscription->branch_id,
        'customer_subscription_id' => $subscription->id,
        'customer_invoice_id' => $withInvoice ? CustomerInvoice::factory()->create(['branch_id' => $subscription->branch_id])->id : null,
        'idempotency_key' => "smt:{$subscription->id}:{$sequence}",
        'billing_period_start' => '2026-01-01',
        'billing_period_end' => '2026-01-31',
        'period_start' => '2026-01-01',
        'period_end' => '2026-01-31',
        'amount' => $total,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'total' => $total,
        'status' => $status,
        'error_message' => $error,
    ]);
}

test('subscription_mrr_summary: MRR dan ARR dihitung BCMath murni dan dinormalkan ke bulan', function () {
    $branch = Branch::factory()->create();

    smtSubscription($branch, 'active', '1000000.00');
    smtSubscription($branch, 'past_due', '250000.50');
    smtSubscription($branch, 'active', '3600000.00', interval: 'annual');
    smtSubscription($branch, 'active', '900000.00', interval: 'quarterly');
    // Tidak dihitung ke MRR.
    smtSubscription($branch, 'trial', '9999999.00');
    smtSubscription($branch, 'paused', '8888888.00');
    smtSubscription($branch, 'cancelled', '7777777.00', ['cancelled_at' => '2026-01-20 10:00:00']);

    $data = smtRegistry()->invoke('subscription_mrr_summary', smtUser(['subscription'], $branch), ['as_of_date' => '2026-01-31'])->data;

    // 1.000.000,00 + 250.000,50 + 3.600.000/12 (300.000,00) + 900.000/3 (300.000,00) = 1.850.000,50
    expect($data['recurring'])->toBe([
        ['currency' => 'IDR', 'mrr' => '1850000.50', 'arr' => '22200006.00', 'subscribers' => 4],
    ])->and($data['counts']['active'])->toBe(3)
        ->and($data['counts']['past_due'])->toBe(1)
        ->and($data['counts']['trial'])->toBe(1)
        ->and($data['counts']['paused'])->toBe(1)
        ->and($data['counts']['cancelled'])->toBe(1)
        ->and($data['revenue_subscribers'])->toBe(4);
});

test('subscription_mrr_summary: churn memakai jendela 30 hari dan nol bila tanpa basis', function () {
    $branch = Branch::factory()->create();

    smtSubscription($branch, 'active', '100000.00');
    smtSubscription($branch, 'active', '100000.00');
    smtSubscription($branch, 'paused', '100000.00');
    smtSubscription($branch, 'cancelled', '100000.00', ['cancelled_at' => '2026-01-15 08:00:00']);
    // Dibatalkan di luar jendela: tidak dihitung churn.
    smtSubscription($branch, 'cancelled', '100000.00', ['cancelled_at' => '2025-11-01 08:00:00']);

    $user = smtUser(['subscription'], $branch);
    $churn = smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '2026-01-31'])->data['churn'];

    // 1 dibatalkan / (3 bertahan + 1 dibatalkan) = 25.00%
    expect($churn)->toBe(['window_days' => 30, 'cancelled_in_window' => 1, 'base' => 4, 'rate_percent' => '25.00']);

    $other = Branch::factory()->create();
    $empty = smtRegistry()->invoke('subscription_mrr_summary', smtUser(['subscription'], $other), ['as_of_date' => '2026-01-31'])->data;

    expect($empty['churn']['rate_percent'])->toBe('0.00')->and($empty['recurring'])->toBe([]);
});

test('subscription_mrr_summary: tagihan bermasalah dikelompokkan failed/pending/overdue per mata uang', function () {
    $branch = Branch::factory()->create();
    $idr = smtSubscription($branch, 'active', '1000000.00');
    $usd = Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_base' => false, 'is_active' => true]);
    $foreign = smtSubscription($branch, 'active', '100.00', ['currency_id' => $usd->id]);

    smtRecord($idr, 'pending', '0.00', 'Tahun fiskal belum dibuka');
    smtRecord($idr, 'pending', '1110000.00', withInvoice: true);
    smtRecord($idr, 'overdue', '2220000.10', withInvoice: true);
    smtRecord($idr, 'overdue', '0.05', withInvoice: true);
    smtRecord($idr, 'paid', '5000000.00', withInvoice: true);
    smtRecord($foreign, 'overdue', '111.00', withInvoice: true);

    $data = smtRegistry()->invoke('subscription_mrr_summary', smtUser(['subscription'], $branch), ['as_of_date' => '2026-01-31'])->data;

    expect($data['billing'])->toBe([
        ['currency' => 'IDR', 'status' => 'failed', 'record_count' => 1, 'total' => '0.00'],
        ['currency' => 'IDR', 'status' => 'overdue', 'record_count' => 2, 'total' => '2220000.15'],
        ['currency' => 'IDR', 'status' => 'pending', 'record_count' => 1, 'total' => '1110000.00'],
        ['currency' => 'USD', 'status' => 'overdue', 'record_count' => 1, 'total' => '111.00'],
    ])->and($data['recurring'])->toBe([
        ['currency' => 'IDR', 'mrr' => '1000000.00', 'arr' => '12000000.00', 'subscribers' => 1],
        ['currency' => 'USD', 'mrr' => '100.00', 'arr' => '1200.00', 'subscribers' => 1],
    ]);
});

test('subscription_mrr_summary: nol PII, hanya agregat', function () {
    $branch = Branch::factory()->create();
    $subscription = smtSubscription($branch, 'active', '1500000.00', ['subscription_number' => 'SUB-2026-0042']);
    smtRecord($subscription, 'overdue', '1665000.00', withInvoice: true);

    $json = (string) json_encode(
        smtRegistry()->invoke('subscription_mrr_summary', smtUser(['subscription'], $branch), ['as_of_date' => '2026-01-31'])->data,
        JSON_UNESCAPED_UNICODE,
    );

    expect($json)->not->toContain('Rahasia')
        ->and($json)->not->toContain('perusahaan.contoh')
        ->and($json)->not->toContain('081234567890')
        ->and($json)->not->toContain('99887766')
        ->and($json)->not->toContain('SUB-2026-0042')
        ->and($json)->not->toContain('INV-')
        ->and($json)->not->toContain('customer')
        ->and($json)->not->toContain('email');
});

test('subscription_mrr_summary: isolasi cabang ketat dan branch_id lintas cabang ditolak 403', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    smtSubscription($branchA, 'active', '4444401.00');
    smtSubscription($branchB, 'active', '4444402.00');

    $user = smtUser(['subscription'], $branchA);
    $json = (string) json_encode(smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '2026-01-31'])->data);

    expect($json)->toContain('4444401.00')->and($json)->not->toContain('4444402.00');

    try {
        smtRegistry()->invoke('subscription_mrr_summary', $user, ['branch_id' => $branchB->id]);
        test()->fail('Diharapkan 403 assistant.branch_forbidden.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403)->and($exception->errorCode)->toBe('assistant.branch_forbidden');
    }
});

test('subscription_mrr_summary: view_all_branches menggabungkan seluruh cabang', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    smtSubscription($branchA, 'active', '1000000.00');
    smtSubscription($branchB, 'active', '2000000.00');

    $user = smtUser(['subscription', 'view_all_branches']);
    $data = smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '2026-01-31'])->data;

    expect($data['recurring'][0]['mrr'])->toBe('3000000.00')->and($data['branch_id'])->toBeNull();
});

test('subscription_mrr_summary: RBAC menolak user tanpa izin subscription dan menyembunyikan tool', function () {
    $branch = Branch::factory()->create();
    $user = smtUser([], $branch);

    expect(fn () => smtRegistry()->invoke('subscription_mrr_summary', $user, []))->toThrow(ApiErrorException::class);

    $names = array_column(array_column(smtRegistry()->toolsForUser($user), 'function'), 'name');

    expect($names)->not->toContain('subscription_mrr_summary');

    $allowed = array_column(array_column(smtRegistry()->toolsForUser(smtUser(['subscription'], $branch)), 'function'), 'name');

    expect($allowed)->toContain('subscription_mrr_summary');
});

test('subscription_mrr_summary: skema ketat dan argumen tidak valid ditolak', function () {
    $tool = app(SubscriptionMrrSummaryTool::class);
    $user = smtUser(['subscription'], Branch::factory()->create());

    expect($tool->scopeMode())->toBe('branch')
        ->and($tool->inputSchema()['additionalProperties'])->toBeFalse();

    expect(fn () => smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '31-01-2026']))
        ->toThrow(ValidationException::class);
    expect(fn () => smtRegistry()->invoke('subscription_mrr_summary', $user, ['branch_id' => 0]))
        ->toThrow(ValidationException::class);
    expect(fn () => smtRegistry()->invoke('subscription_mrr_summary', $user, ['customer_name' => 'x']))
        ->toThrow(ValidationException::class);
});

test('subscription_mrr_summary: read-only, tidak menulis data', function () {
    $branch = Branch::factory()->create();
    $subscription = smtSubscription($branch, 'active', '1000000.00');
    smtRecord($subscription, 'pending', '0.00', 'Gagal');

    $before = [CustomerSubscription::query()->count(), SubscriptionBillingRecord::query()->count(), Customer::query()->count()];
    smtRegistry()->invoke('subscription_mrr_summary', smtUser(['subscription'], $branch), ['as_of_date' => '2026-01-31']);

    expect([CustomerSubscription::query()->count(), SubscriptionBillingRecord::query()->count(), Customer::query()->count()])->toBe($before);
});

test('ContextualToolSelector memilih tool langganan dari kata kunci dan konteks halaman', function () {
    $definitions = array_map(fn (string $name): array => [
        'type' => 'function',
        'function' => ['name' => $name, 'description' => $name, 'parameters' => ['type' => 'object']],
    ], ['report_link', 'search_user_guide', 'subscription_mrr_summary', 'stock_on_hand', 'ar_aging_summary', 'ap_aging_summary', 'asset_lookup', 'purchase_order_status']);

    $byKeyword = (new ContextualToolSelector)->select($definitions, 'berapa MRR langganan bulan ini?');
    $byPage = (new ContextualToolSelector)->select($definitions, 'ringkas', '/subscriptions/billing-runs');

    expect(array_column(array_column($byKeyword, 'function'), 'name'))->toContain('subscription_mrr_summary')
        ->and(array_column(array_column($byPage, 'function'), 'name'))->toContain('subscription_mrr_summary');
});

test('ReportLinkCatalog menautkan billing runs dan langganan hanya untuk izin subscription', function () {
    $catalog = app(ReportLinkCatalog::class);
    $allowed = smtUser(['subscription']);
    $denied = smtUser([]);

    expect($catalog->buildLink($allowed, 'subscription-billing-runs'))->toBe('/subscriptions/billing-runs')
        ->and($catalog->buildLink($allowed, 'subscriptions', ['status' => 'active', 'foo' => 'bar']))->toBe('/subscriptions?status=active')
        ->and($catalog->buildLink($denied, 'subscription-billing-runs'))->toBeNull();
});

test('subscription_mrr_summary: view_all_branches tanpa view_all_companies tetap terkunci pada perusahaannya', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    smtSubscription($branchA, 'active', '5555501.00');
    smtSubscription($branchB, 'active', '5555502.00');

    $user = smtUser(['subscription', 'view_all_branches'], $branchA);
    $json = (string) json_encode(smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '2026-01-31'])->data);

    expect($json)->toContain('5555501.00')->and($json)->not->toContain('5555502.00');

    try {
        smtRegistry()->invoke('subscription_mrr_summary', $user, ['branch_id' => $branchB->id]);
        test()->fail('Diharapkan 403 company.scope_forbidden.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }
});

test('subscription_mrr_summary: panggilan berurutan lintas perusahaan dalam satu proses tidak saling mencemari', function () {
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => Company::factory()->create()->id]);
    smtSubscription($branchA, 'active', '6666601.00');
    smtSubscription($branchB, 'active', '6666602.00');

    $userA = smtUser(['subscription', 'view_all_branches'], $branchA);
    $userB = smtUser(['subscription', 'view_all_branches'], $branchB);
    $invoke = fn (User $user): string => (string) json_encode(smtRegistry()->invoke('subscription_mrr_summary', $user, ['as_of_date' => '2026-01-31'])->data);

    $first = $invoke($userA);
    $second = $invoke($userB);
    $third = $invoke($userA);

    expect($first)->toContain('6666601.00')->and($first)->not->toContain('6666602.00')
        ->and($second)->toContain('6666602.00')->and($second)->not->toContain('6666601.00')
        ->and($third)->toContain('6666601.00')->and($third)->not->toContain('6666602.00')
        ->and(app('request')->attributes->has('active_company_id'))->toBeFalse();
});
