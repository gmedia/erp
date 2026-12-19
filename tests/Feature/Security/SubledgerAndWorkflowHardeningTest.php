<?php

use App\Jobs\Bpa\EvaluateBpaRulesJob;
use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employment;
use App\Models\EngineeringChangeOrder;
use App\Models\EngineeringChangeOrderImpact;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Unit;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Services\Bpa\BpaActionExecutor;
use App\Support\DomainEvents\ErpDomainEvent;
use App\Support\Webhooks\WebhookEvents;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('security-1747');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  list<string>  $permissions
 */
function swhActAs(Branch $branch, array $permissions): User
{
    $user = CreatesBranchScopedUser::make($branch->id, $permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function swhInvoice(Branch $branch, Customer $customer, int $fiscalYearId): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-1747-' . strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYearId,
        'invoice_date' => '2026-05-01',
        'due_date' => '2026-05-31',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 1000000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 1000000,
    ]);
}

/**
 * @return array{finished: Product, header: BomHeader, source: BomVersion, target: BomVersion}
 */
function swhEcoFixture(Company $company, Branch $branch, Unit $unit): array
{
    $finished = Product::factory()->create([
        'type' => 'finished_good',
        'unit_id' => $unit->id,
        'branch_id' => $branch->id,
    ]);
    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $source = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'status' => BomVersion::STATUS_ACTIVE,
        'effective_from' => '2026-01-01',
    ]);
    $target = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 2,
        'status' => BomVersion::STATUS_DRAFT,
    ]);

    return [
        'finished' => $finished,
        'header' => $header,
        'source' => $source,
        'target' => $target,
    ];
}

/**
 * @param  array{header: BomHeader, source: BomVersion, target: BomVersion}  $fixture
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function swhEcoPayload(array $fixture, array $overrides = []): array
{
    return array_merge([
        'eco_number' => 'ECO-1747-0001',
        'bom_header_id' => $fixture['header']->id,
        'source_bom_version_id' => $fixture['source']->id,
        'target_bom_version_id' => $fixture['target']->id,
        'title' => 'Substitusi material',
        'change_reason' => 'cost_reduction',
        'effective_date' => '2026-06-15',
        'in_flight_wo_policy' => 'keep_snapshot',
    ], $overrides);
}

test('SEC-07 rejects cross-branch PDC allocations and non-plain decimal inputs', function () {
    $this->seed(CoaSeeder::class);

    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $otherBranch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    $invoice = swhInvoice($branch, $customer, $fiscalYear->id);
    $otherBranchInvoice = swhInvoice($otherBranch, $customer, $fiscalYear->id);

    swhActAs($branch, ['post_dated_check', 'post_dated_check.create']);

    $payload = [
        'branch_id' => $branch->id,
        'direction' => 'receivable',
        'customer_id' => $customer->id,
        'check_number' => 'CHK-1747-001',
        'issuer_bank_name' => 'Bank Nusantara',
        'issue_date' => '2026-06-01',
        'maturity_date' => '2026-07-01',
        'amount' => '1000000.00',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1000000.00'],
        ],
    ];

    postJson('/api/post-dated-checks', [...$payload, 'allocations' => [
        ['customer_invoice_id' => $otherBranchInvoice->id, 'allocated_amount' => '1000000.00'],
    ]])->assertStatus(422)->assertJsonPath('error_code', 'post_dated_check.document_ineligible');

    postJson('/api/post-dated-checks', [...$payload, 'amount' => '1e5'])
        ->assertStatus(422)->assertJsonValidationErrors('amount');

    postJson('/api/post-dated-checks', [...$payload, 'allocations' => [
        ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '1e5'],
    ]])->assertStatus(422)->assertJsonValidationErrors('allocated_amount');

    postJson('/api/post-dated-checks', [...$payload, 'exchange_rate' => '1e5'])
        ->assertStatus(422)->assertJsonPath('error_code', 'fx.rate_invalid');
});

test('SEC-08 enforces branch scope, company product ownership, and locked status guards on manufacturing outputs', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

    $productA = Product::factory()->create(['branch_id' => $branchA->id]);
    $productB = Product::factory()->create(['branch_id' => $branchB->id]);
    $foreignProduct = Product::factory()->create(['branch_id' => $foreignBranch->id]);

    $headerA = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'finished_product_id' => $productA->id,
    ]);
    $headerB = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'finished_product_id' => $productB->id,
    ]);
    $versionA = BomVersion::factory()->create(['bom_header_id' => $headerA->id, 'status' => BomVersion::STATUS_ACTIVE]);
    $versionB = BomVersion::factory()->create(['bom_header_id' => $headerB->id, 'status' => BomVersion::STATUS_ACTIVE]);
    $archivedVersion = BomVersion::factory()->create([
        'bom_header_id' => $headerA->id,
        'version_number' => 2,
        'status' => BomVersion::STATUS_ARCHIVED,
    ]);

    $orderB = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'product_id' => $productB->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
    ]);
    $orderA = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'product_id' => $productA->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
    ]);
    $completedOrder = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'product_id' => $productA->id,
        'status' => ProductionOrder::STATUS_COMPLETED,
    ]);
    $cancelledOrder = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'product_id' => $productA->id,
        'status' => ProductionOrder::STATUS_CANCELLED,
    ]);

    swhActAs($branchA, ['bom', 'bom.edit', 'production_order', 'production_order.edit']);

    getJson("/api/manufacturing-outputs/bom-versions/{$versionB->ulid}")->assertNotFound();
    putJson("/api/manufacturing-outputs/bom-versions/{$versionB->ulid}", ['outputs' => []])->assertNotFound();
    getJson("/api/manufacturing-outputs/production-orders/{$orderB->ulid}")->assertNotFound();
    putJson("/api/manufacturing-outputs/production-orders/{$orderB->ulid}", ['outputs' => []])->assertNotFound();
    postJson("/api/manufacturing-outputs/production-orders/{$orderB->ulid}/preview-allocation", [])->assertNotFound();

    putJson("/api/manufacturing-outputs/production-orders/{$orderA->ulid}", [
        'outputs' => [[
            'product_id' => $foreignProduct->id,
            'output_role' => 'primary',
            'planned_qty' => '1',
            'actual_good_qty' => '1',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors('outputs.0.product_id');

    putJson("/api/manufacturing-outputs/bom-versions/{$versionA->ulid}", [
        'outputs' => [[
            'product_id' => $foreignProduct->id,
            'output_role' => 'primary',
            'yield_quantity' => '1',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors('outputs.0.product_id');

    $ownOutput = [
        'outputs' => [[
            'product_id' => $productA->id,
            'output_role' => 'primary',
            'planned_qty' => '1',
            'actual_good_qty' => '1',
        ]],
    ];

    putJson("/api/manufacturing-outputs/production-orders/{$completedOrder->ulid}", $ownOutput)
        ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_submitted_locked');
    putJson("/api/manufacturing-outputs/production-orders/{$cancelledOrder->ulid}", $ownOutput)
        ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_submitted_locked');

    putJson("/api/manufacturing-outputs/bom-versions/{$archivedVersion->ulid}", [
        'outputs' => [[
            'product_id' => $productA->id,
            'output_role' => 'primary',
            'yield_quantity' => '1',
        ]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.bom_version_locked');

    putJson("/api/manufacturing-outputs/production-orders/{$orderA->ulid}", $ownOutput)->assertOk();
});

test('SEC-09 prevents draft editor or submitter from approving ECO', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $unit = Unit::factory()->create();
    $fixture = swhEcoFixture($company, $branch, $unit);

    $creator = swhActAs($branch, ['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $ulid = (string) postJson('/api/plm-eco', swhEcoPayload($fixture))->assertCreated()->json('data.ulid');

    $editor = swhActAs($branch, ['plm_eco', 'plm_eco.edit', 'plm_eco.approve', 'plm_eco.apply']);
    putJson("/api/plm-eco/{$ulid}", ['title' => 'Diubah editor'])->assertOk();
    postJson("/api/plm-eco/{$ulid}/submit")->assertOk();
    postJson("/api/plm-eco/{$ulid}/approve")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'approval.self_approval_forbidden');

    expect(EngineeringChangeOrder::query()->where('ulid', $ulid)->value('requested_by'))->toBe($editor->id)
        ->and($creator->id)->not->toBe($editor->id);
});

test('SEC-09 filters ECO impacts to production orders in caller branch scope', function () {
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $unit = Unit::factory()->create();
    $fixture = swhEcoFixture($company, $branchA, $unit);

    $userA = swhActAs($branchA, ['plm_eco', 'plm_eco.create', 'plm_eco.edit']);
    $ulid = (string) postJson('/api/plm-eco', swhEcoPayload($fixture))->assertCreated()->json('data.ulid');
    $eco = EngineeringChangeOrder::query()->where('ulid', $ulid)->firstOrFail();

    $orderA = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'product_id' => $fixture['finished']->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
    ]);
    $orderB = ProductionOrder::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branchB->id,
        'product_id' => $fixture['finished']->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
    ]);

    foreach ([$orderA, $orderB] as $order) {
        EngineeringChangeOrderImpact::query()->create([
            'engineering_change_order_id' => $eco->id,
            'company_id' => $company->id,
            'production_order_id' => $order->id,
            'disposition' => EngineeringChangeOrderImpact::DISPOSITION_HOLD_FOR_REVIEW,
        ]);
    }

    $impacts = collect(getJson("/api/plm-eco/{$ulid}")->assertOk()->json('data.impacts'));

    expect($impacts)->toHaveCount(1)
        ->and($impacts->first()['production_order_id'])->toBe($orderA->id)
        ->and($impacts->first()['production_order']['ulid'])->toBe($orderA->ulid)
        ->and($userA->id)->toBe($eco->requested_by);
});

test('SEC-11 requires webhook permission and subscribed endpoint for BPA webhook actions', function () {
    Queue::fake();
    Mail::fake();
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $subscribed = WebhookEndpoint::factory()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'is_active' => true,
        'events' => [WebhookEvents::SUPPLIER_BILL_CONFIRMED],
    ]);
    $unsubscribed = WebhookEndpoint::factory()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'is_active' => true,
        'events' => [WebhookEvents::SALES_ORDER_CONFIRMED],
    ]);
    $payload = [
        'name' => 'Webhook tagihan',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'],
        'actions_json' => [[
            'type' => BpaActionExecutor::TYPE_WEBHOOK,
            'webhook_endpoint_ulid' => $subscribed->ulid,
        ]],
        'is_active' => true,
    ];

    swhActAs($branch, ['bpa_rule', 'bpa_rule.create']);
    postJson('/api/bpa-rules', $payload)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');

    swhActAs($branch, ['bpa_rule', 'bpa_rule.create', 'webhook']);
    postJson('/api/bpa-rules', [...$payload, 'actions_json' => [[
        'type' => BpaActionExecutor::TYPE_WEBHOOK,
        'webhook_endpoint_ulid' => $unsubscribed->ulid,
    ]]])->assertStatus(422)->assertJsonPath('error_code', 'bpa.invalid_action_config');

    postJson('/api/bpa-rules', $payload)
        ->assertCreated()
        ->assertJsonPath('data.event_name', WebhookEvents::SUPPLIER_BILL_CONFIRMED);
});

test('SEC-11 skips BPA webhook delivery when endpoint is not subscribed to the event', function () {
    Queue::fake();
    Mail::fake();
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $endpoint = WebhookEndpoint::factory()->create([
        'company_id' => $company->id,
        'branch_id' => null,
        'is_active' => true,
        'events' => [WebhookEvents::SALES_ORDER_CONFIRMED],
    ]);
    $rule = BpaRule::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Webhook tidak berlangganan',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'],
        'actions_json' => [[
            'type' => BpaActionExecutor::TYPE_WEBHOOK,
            'webhook_endpoint_ulid' => $endpoint->ulid,
        ]],
        'priority' => 1,
        'is_active' => true,
    ]);
    $event = new ErpDomainEvent(
        eventName: WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        companyId: $company->id,
        branchId: $branch->id,
        subjectType: null,
        subjectId: null,
        subjectUlid: null,
        payload: ['status' => 'confirmed', 'grand_total' => '2500000.00'],
        idempotencyKey: 'supplier_bill.confirmed:' . uniqid(),
    );

    (new EvaluateBpaRulesJob($event))->handle();

    $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

    expect($execution->actions_summary_json[0]['status'] ?? null)->toBe('skipped_event_not_subscribed')
        ->and(WebhookDelivery::query()->count())->toBe(0);
    Queue::assertNotPushed(DispatchWebhookDeliveryJob::class);
});

test('SEC-11 excludes employees terminated effective today from BPA recipients', function () {
    Queue::fake();
    Mail::fake();
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $activeUser = CreatesBranchScopedUser::make($branch->id, []);
    $terminatedToday = CreatesBranchScopedUser::make($branch->id, []);

    Employment::query()->where('employee_id', $terminatedToday->employee->id)->update([
        'termination_date' => now()->toDateString(),
    ]);

    $rule = BpaRule::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Notifikasi penerima',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'],
        'actions_json' => [['type' => BpaActionExecutor::TYPE_IN_APP, 'title' => 'Tagihan', 'message' => 'Periksa.']],
        'priority' => 1,
        'is_active' => true,
    ]);
    $event = new ErpDomainEvent(
        eventName: WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        companyId: $company->id,
        branchId: $branch->id,
        subjectType: null,
        subjectId: null,
        subjectUlid: null,
        payload: ['status' => 'confirmed', 'grand_total' => '2500000.00'],
        idempotencyKey: 'supplier_bill.confirmed:' . uniqid(),
    );

    (new EvaluateBpaRulesJob($event))->handle();

    $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

    expect($execution->actions_summary_json[0]['recipients'] ?? null)->toBe(1)
        ->and($activeUser->notifications()->count())->toBe(1)
        ->and($terminatedToday->notifications()->count())->toBe(0);
});
