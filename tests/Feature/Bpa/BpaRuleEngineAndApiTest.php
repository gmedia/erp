<?php

use App\Exceptions\ApiErrorException;
use App\Jobs\Bpa\EvaluateBpaRulesJob;
use App\Jobs\DispatchWebhookDeliveryJob;
use App\Models\BpaRule;
use App\Models\BpaRuleExecution;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\PurchaseOrder;
use App\Models\SupplierBill;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\GenericAppNotification;
use App\Services\Bpa\BpaActionExecutor;
use App\Services\Bpa\BpaConditionEvaluator;
use App\Services\Bpa\BpaExecutionContext;
use App\Support\DomainEvents\ErpDomainEvent;
use App\Support\Webhooks\WebhookEvents;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('bpa-rules');

beforeEach(function (): void {
    Queue::fake();
    Mail::fake();
});

/**
 * @return array{0: Company, 1: Branch, 2: Branch}
 */
function bpa2Tenant(): array
{
    $company = Company::factory()->create();
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branchA, $branchB];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bpa2Rule(Company $company, ?Branch $branch, array $overrides = []): BpaRule
{
    return BpaRule::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'name' => 'Tagihan melebihi plafon',
        'description' => 'Aturan BPA untuk pengujian',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => [
            'all' => [
                ['field' => 'grand_total', 'operator' => 'gt', 'value' => 1000000],
            ],
        ],
        'actions_json' => [
            ['type' => BpaActionExecutor::TYPE_IN_APP, 'title' => 'Tagihan besar', 'message' => 'Periksa tagihan.'],
        ],
        'priority' => 10,
        'is_active' => true,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function bpa2Event(Company $company, ?Branch $branch, array $overrides = []): ErpDomainEvent
{
    return new ErpDomainEvent(
        eventName: $overrides['eventName'] ?? WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        companyId: $company->id,
        branchId: $branch?->id,
        subjectType: $overrides['subjectType'] ?? null,
        subjectId: $overrides['subjectId'] ?? null,
        subjectUlid: $overrides['subjectUlid'] ?? null,
        payload: $overrides['payload'] ?? [
            'grand_total' => '2500000.00',
            'status' => 'confirmed',
            'supplier_id' => 9,
            'bill_number' => 'BILL-2026-001',
        ],
        idempotencyKey: $overrides['idempotencyKey'] ?? 'supplier_bill.confirmed:' . Str::ulid(),
        hopDepth: $overrides['hopDepth'] ?? 0,
    );
}

function bpa2Admin(Branch $branch, array $extraPermissions = []): User
{
    $user = CreatesBranchScopedUser::make($branch->id, [
        'bpa_rule',
        'bpa_rule.create',
        'bpa_rule.edit',
        'bpa_rule.delete',
        ...$extraPermissions,
    ]);
    Sanctum::actingAs($user);

    return $user;
}

/**
 * @return array<string, mixed>
 */
function bpa2Payload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Tagihan melebihi plafon',
        'description' => 'Aturan BPA untuk pengujian',
        'event_name' => WebhookEvents::SUPPLIER_BILL_CONFIRMED,
        'conditions_json' => [
            'all' => [
                ['field' => 'grand_total', 'operator' => 'gt', 'value' => 1000000],
            ],
        ],
        'actions_json' => [
            ['type' => BpaActionExecutor::TYPE_IN_APP, 'title' => 'Tagihan besar', 'message' => 'Periksa tagihan.'],
        ],
        'priority' => 10,
        'is_active' => true,
    ], $overrides);
}

describe('evaluator AST kondisi', function () {
    it('mengevaluasi seluruh operator dan grup all/any', function () {
        $evaluator = new BpaConditionEvaluator;
        $payload = [
            'status' => 'confirmed',
            'grand_total' => '1000.0050',
            'supplier_id' => 7,
            'bill_number' => 'INV-2026-001',
            'notes' => '',
        ];

        $matched = $evaluator->evaluate([
            'all' => [
                ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'],
                ['field' => 'grand_total', 'operator' => 'eq', 'value' => 1000.005],
                ['field' => 'grand_total', 'operator' => 'gt', 'value' => 1000],
                ['field' => 'grand_total', 'operator' => 'gte', 'value' => '1000.0050'],
                ['field' => 'grand_total', 'operator' => 'lt', 'value' => 1000.01],
                ['field' => 'grand_total', 'operator' => 'lte', 'value' => 1000.0050],
                ['field' => 'status', 'operator' => 'neq', 'value' => 'draft'],
                ['field' => 'supplier_id', 'operator' => 'in', 'value' => [7, 8]],
                ['field' => 'supplier_id', 'operator' => 'not_in', 'value' => [8, 9]],
                ['field' => 'bill_number', 'operator' => 'contains', 'value' => '2026'],
                ['field' => 'notes', 'operator' => 'is_empty'],
                ['field' => 'status', 'operator' => 'not_empty'],
            ],
        ], $payload);

        $anyMatched = $evaluator->evaluate([
            'any' => [
                ['field' => 'status', 'operator' => 'eq', 'value' => 'draft'],
                ['field' => 'grand_total', 'operator' => 'gt', 'value' => 2000],
            ],
        ], $payload);

        $missing = $evaluator->evaluate(['field' => 'missing_field', 'operator' => 'is_empty'], $payload);

        expect($matched)->toBeTrue()
            ->and($anyMatched)->toBeFalse()
            ->and($missing)->toBeTrue();
    });

    it('memakai bccomp skala 4 untuk perbandingan numerik', function () {
        $evaluator = new BpaConditionEvaluator;

        expect($evaluator->evaluate(['field' => 'amount', 'operator' => 'gt', 'value' => 1000], ['amount' => '1000.0001']))->toBeTrue()
            ->and($evaluator->evaluate(['field' => 'amount', 'operator' => 'gt', 'value' => 1000], ['amount' => '1000.00001']))->toBeFalse()
            ->and($evaluator->evaluate(['field' => 'amount', 'operator' => 'eq', 'value' => 1000], ['amount' => '1000.00']))->toBeTrue()
            ->and($evaluator->evaluate(['field' => 'amount', 'operator' => 'neq', 'value' => 1000], ['amount' => '1000.01']))->toBeTrue()
            ->and($evaluator->evaluate(['field' => 'amount', 'operator' => 'gte', 'value' => '0.3000'], ['amount' => 0.3]))->toBeTrue()
            ->and($evaluator->evaluate(['field' => 'amount', 'operator' => 'gt', 'value' => 10], ['amount' => 'bukan-angka']))->toBeFalse();
    });

    it('menolak AST melebihi kedalaman 3, lebih dari 20 predikat, dan operator/field tidak sah', function () {
        $evaluator = new BpaConditionEvaluator;
        $leaf = ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'];

        $depth4 = ['all' => [['all' => [['all' => [['all' => [$leaf]]]]]]]];
        $manyPredicates = ['all' => array_fill(0, 21, $leaf)];

        expect(fn () => $evaluator->validate($depth4))->toThrow(ApiErrorException::class)
            ->and(fn () => $evaluator->validate($manyPredicates))->toThrow(ApiErrorException::class)
            ->and(fn () => $evaluator->validate(['field' => 'status', 'operator' => 'regex', 'value' => 'x']))->toThrow(ApiErrorException::class)
            ->and(fn () => $evaluator->validate(['field' => 'Status', 'operator' => 'eq', 'value' => 'x']))->toThrow(ApiErrorException::class)
            ->and(fn () => $evaluator->validate(['field' => 'status', 'operator' => 'eq', 'value' => 'x', 'extra' => 1]))->toThrow(ApiErrorException::class)
            ->and(fn () => $evaluator->validate([]))->toThrow(ApiErrorException::class);

        expect($evaluator->validate(['all' => array_fill(0, 20, $leaf)]))->toBeTrue();
    });
});

describe('BpaExecutionContext & hop guard', function () {
    it('memulihkan hopDepth setelah callback normal maupun exception (aman Octane)', function () {
        $context = app(BpaExecutionContext::class);

        expect($context->currentDepth())->toBe(0)
            ->and($context->runAtDepth(2, fn (): int => $context->currentDepth()))->toBe(2)
            ->and($context->currentDepth())->toBe(0);

        expect(fn () => $context->runAtDepth(1, function (): void {
            throw new RuntimeException('boom');
        }))->toThrow(RuntimeException::class);

        expect($context->currentDepth())->toBe(0)
            ->and($context->runAtDepth(1, fn (): int => $context->runAtDepth(2, fn (): int => $context->currentDepth())))->toBe(2)
            ->and($context->currentDepth())->toBe(0);
    });

    it('mewariskan hopDepth ke ErpDomainEvent yang dibuat di dalam runAtDepth', function () {
        Event::fake([ErpDomainEvent::class]);
        [$company, $branch] = bpa2Tenant();
        $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
        $order = PurchaseOrder::factory()->create([
            'company_id' => $company->id,
            'warehouse_id' => $warehouse->id,
            'status' => 'draft',
        ]);

        app(BpaExecutionContext::class)->runAtDepth(1, function () use ($order): void {
            $order->forceFill(['status' => 'confirmed'])->save();
        });

        Event::assertDispatched(ErpDomainEvent::class, fn (ErpDomainEvent $event): bool => $event->eventName === WebhookEvents::PURCHASE_ORDER_APPROVED
            && $event->hopDepth === 1
            && $event->idempotencyKey === 'purchase_order.approved:' . $order->ulid);
    });

    it('men-drop event hopDepth >= 1 sebelum enqueue dan job mencatat skipped_hop_guard', function () {
        [$company, $branch] = bpa2Tenant();
        $rule = bpa2Rule($company, $branch);
        $event = bpa2Event($company, $branch, ['hopDepth' => 1]);

        Event::dispatch($event);

        Queue::assertNotPushed(EvaluateBpaRulesJob::class);

        (new EvaluateBpaRulesJob($event))->handle();

        $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

        expect($execution->status)->toBe(BpaRuleExecution::STATUS_SKIPPED_HOP_GUARD)
            ->and($execution->actions_summary_json)->toBe(['hop_depth' => 1]);
    });

    it('men-dispatch EvaluateBpaRulesJob secara asinkron untuk event hopDepth 0', function () {
        [$company, $branch] = bpa2Tenant();
        $event = bpa2Event($company, $branch);

        Event::dispatch($event);

        Queue::assertPushed(EvaluateBpaRulesJob::class, fn (EvaluateBpaRulesJob $job): bool => $job->event->idempotencyKey === $event->idempotencyKey);
    });
});

describe('job evaluasi & aksi aman', function () {
    it('mengeksekusi notifikasi in-app hanya ke user aktif non-terminated yang punya visibilitas cabang', function () {
        [$company, $branchA, $branchB] = bpa2Tenant();
        $otherCompany = Company::factory()->create();
        $branchOther = Branch::factory()->create(['company_id' => $otherCompany->id]);

        $allowed = CreatesBranchScopedUser::make($branchA->id, []);
        $allBranches = CreatesBranchScopedUser::make($branchA->id, ['view_all_branches']);
        $otherBranch = CreatesBranchScopedUser::make($branchB->id, []);
        $otherCompanyUser = CreatesBranchScopedUser::make($branchOther->id, ['view_all_branches']);
        $terminated = CreatesBranchScopedUser::make($branchA->id, []);
        Employment::query()->where('employee_id', $terminated->employee->id)->update([
            'termination_date' => now()->subDay()->toDateString(),
        ]);

        $rule = bpa2Rule($company, $branchA);
        $event = bpa2Event($company, $branchA);

        (new EvaluateBpaRulesJob($event))->handle();

        $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

        expect($execution->status)->toBe(BpaRuleExecution::STATUS_EXECUTED)
            ->and($execution->actions_summary_json[0]['type'] ?? null)->toBe(BpaActionExecutor::TYPE_IN_APP)
            ->and($execution->actions_summary_json[0]['recipients'] ?? null)->toBe(2)
            ->and($allowed->notifications()->count())->toBe(1)
            ->and($allBranches->notifications()->count())->toBe(1)
            ->and($otherBranch->notifications()->count())->toBe(0)
            ->and($otherCompanyUser->notifications()->count())->toBe(0)
            ->and($terminated->notifications()->count())->toBe(0);

        $notification = $allowed->notifications()->firstOrFail();
        expect($notification->data['title'] ?? null)->toBe('Tagihan besar')
            ->and($notification->data['target_url'] ?? null)->toBe('/bpa-rules/' . $rule->ulid);
    });

    it('menghormati filter branch_id aturan dan cap 25 penerima', function () {
        [$company, $branchA, $branchB] = bpa2Tenant();
        $ruleBranchB = bpa2Rule($company, $branchB, ['name' => 'Cabang B']);
        $event = bpa2Event($company, $branchA);

        (new EvaluateBpaRulesJob($event))->handle();

        expect(BpaRuleExecution::query()->where('bpa_rule_id', $ruleBranchB->id)->exists())->toBeFalse();

        $rule = bpa2Rule($company, $branchA, ['name' => 'Batas penerima']);

        for ($i = 0; $i < 27; $i++) {
            CreatesBranchScopedUser::make($branchA->id, []);
        }

        (new EvaluateBpaRulesJob($event))->handle();

        $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

        expect($execution->status)->toBe(BpaRuleExecution::STATUS_EXECUTED)
            ->and($execution->actions_summary_json[0]['recipients'] ?? null)->toBe(25)
            ->and(DatabaseNotification::query()->count())->toBe(25);
    });

    it('mengantre email hanya ke penerima terotorisasi tanpa alamat eksternal bebas', function () {
        [$company, $branchA, $branchB] = bpa2Tenant();
        $allowed = CreatesBranchScopedUser::make($branchA->id, []);
        $otherBranch = CreatesBranchScopedUser::make($branchB->id, []);
        $otherCompany = Company::factory()->create();
        $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $foreign = CreatesBranchScopedUser::make($otherCompanyBranch->id, []);

        bpa2Rule($company, $branchA, [
            'actions_json' => [
                ['type' => BpaActionExecutor::TYPE_EMAIL, 'subject' => 'Tagihan besar', 'message' => 'Mohon ditindaklanjuti.'],
            ],
        ]);

        (new EvaluateBpaRulesJob(bpa2Event($company, $branchA)))->handle();

        Mail::assertQueued(GenericAppNotification::class, 1);
        Mail::assertQueued(GenericAppNotification::class, fn (GenericAppNotification $mail): bool => $mail->recipientEmail === $allowed->email
            && $mail->payload['title'] === 'Tagihan besar');

        expect($allowed->email)->not->toBe($otherBranch->email)
            ->and($allowed->email)->not->toBe($foreign->email);
    });

    it('mengantre webhook ke endpoint aktif milik perusahaan event dan menolak endpoint asing/inaktif', function () {
        [$company, $branchA] = bpa2Tenant();
        $otherCompany = Company::factory()->create();

        $endpoint = WebhookEndpoint::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'is_active' => true,
            'events' => [WebhookEvents::SUPPLIER_BILL_CONFIRMED],
        ]);
        $inactive = WebhookEndpoint::factory()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'is_active' => false,
            'events' => [WebhookEvents::SUPPLIER_BILL_CONFIRMED],
        ]);
        $foreign = WebhookEndpoint::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => null,
            'is_active' => true,
            'events' => [WebhookEvents::SUPPLIER_BILL_CONFIRMED],
        ]);

        bpa2Rule($company, $branchA, [
            'actions_json' => [
                ['type' => BpaActionExecutor::TYPE_WEBHOOK, 'webhook_endpoint_ulid' => $endpoint->ulid],
            ],
        ]);
        bpa2Rule($company, $branchA, [
            'name' => 'Endpoint inaktif',
            'actions_json' => [
                ['type' => BpaActionExecutor::TYPE_WEBHOOK, 'webhook_endpoint_ulid' => $inactive->ulid],
            ],
        ]);
        bpa2Rule($company, $branchA, [
            'name' => 'Endpoint asing',
            'actions_json' => [
                ['type' => BpaActionExecutor::TYPE_WEBHOOK, 'webhook_endpoint_ulid' => $foreign->ulid],
            ],
        ]);

        (new EvaluateBpaRulesJob(bpa2Event($company, $branchA)))->handle();

        $deliveries = WebhookDelivery::query()->where('webhook_endpoint_id', $endpoint->id)->get();

        expect($deliveries)->toHaveCount(1)
            ->and($deliveries->first()->event)->toBe(WebhookEvents::SUPPLIER_BILL_CONFIRMED)
            ->and($deliveries->first()->payload['data']['grand_total'] ?? null)->toBe('2500000.00')
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $inactive->id)->exists())->toBeFalse()
            ->and(WebhookDelivery::query()->where('webhook_endpoint_id', $foreign->id)->exists())->toBeFalse();

        Queue::assertPushed(DispatchWebhookDeliveryJob::class, 1);
    });

    it('menambah activity log follow-up note tanpa menyentuh jurnal GL', function () {
        [$company, $branch] = bpa2Tenant();

        bpa2Rule($company, $branch, [
            'actions_json' => [
                ['type' => BpaActionExecutor::TYPE_NOTE, 'note' => 'Tindak lanjuti tagihan besar.'],
            ],
        ]);

        $journalsBefore = JournalEntry::query()->count();

        (new EvaluateBpaRulesJob(bpa2Event($company, $branch)))->handle();

        $activity = Activity::query()->where('log_name', 'bpa')->where('description', 'bpa.follow_up_note')->first();

        expect($activity)->not->toBeNull()
            ->and($activity->properties['note'] ?? null)->toBe('Tindak lanjuti tagihan besar.')
            ->and(JournalEntry::query()->count())->toBe($journalsBefore);
    });

    it('idempoten per (bpa_rule_id, event_idempotency_key)', function () {
        [$company, $branch] = bpa2Tenant();
        $user = CreatesBranchScopedUser::make($branch->id, []);
        $rule = bpa2Rule($company, $branch);
        $event = bpa2Event($company, $branch, ['idempotencyKey' => 'supplier_bill.confirmed:fixed-key']);

        (new EvaluateBpaRulesJob($event))->handle();
        (new EvaluateBpaRulesJob($event))->handle();

        expect(BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->count())->toBe(1)
            ->and($user->notifications()->count())->toBe(1);
    });

    it('memverifikasi ulang keberadaan subject model di perusahaan event sebelum aksi', function () {
        [$company, $branch] = bpa2Tenant();
        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $user = CreatesBranchScopedUser::make($branch->id, []);

        $foreignBill = SupplierBill::factory()->create([
            'company_id' => $otherCompany->id,
            'branch_id' => $otherBranch->id,
            'status' => 'draft',
        ]);

        $rule = bpa2Rule($company, $branch);

        (new EvaluateBpaRulesJob(bpa2Event($company, $branch, [
            'subjectType' => SupplierBill::class,
            'subjectId' => $foreignBill->id,
            'subjectUlid' => $foreignBill->ulid,
        ])))->handle();

        expect(BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->exists())->toBeFalse()
            ->and($user->notifications()->count())->toBe(0);

        $ownBill = SupplierBill::factory()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'status' => 'draft',
        ]);

        (new EvaluateBpaRulesJob(bpa2Event($company, $branch, [
            'subjectType' => SupplierBill::class,
            'subjectId' => $ownBill->id,
            'subjectUlid' => $ownBill->ulid,
        ])))->handle();

        expect(BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->where('status', BpaRuleExecution::STATUS_EXECUTED)->exists())->toBeTrue()
            ->and($user->notifications()->count())->toBe(1);
    });

    it('melewati aturan yang kondisinya tidak cocok dengan status skipped_conditions', function () {
        [$company, $branch] = bpa2Tenant();
        $rule = bpa2Rule($company, $branch);

        (new EvaluateBpaRulesJob(bpa2Event($company, $branch, ['payload' => ['grand_total' => '500']])))->handle();

        $execution = BpaRuleExecution::query()->where('bpa_rule_id', $rule->id)->firstOrFail();

        expect($execution->status)->toBe(BpaRuleExecution::STATUS_SKIPPED_CONDITIONS);
    });
});

describe('API BPA Rules', function () {
    it('menyediakan katalog event, field, operator, dan aksi', function () {
        [$company, $branch] = bpa2Tenant();
        bpa2Admin($branch);

        $response = getJson('/api/bpa-rules/catalog')->assertOk();

        $events = collect($response->json('data.events'));
        $supplierBill = $events->firstWhere('event_name', WebhookEvents::SUPPLIER_BILL_CONFIRMED);

        expect($supplierBill)->not->toBeNull()
            ->and($supplierBill['fields'])->toContain('grand_total')
            ->and($response->json('data.operators'))->toContain('eq', 'gt', 'in', 'contains', 'is_empty')
            ->and($response->json('data.actions'))->toContain(
                BpaActionExecutor::TYPE_IN_APP,
                BpaActionExecutor::TYPE_EMAIL,
                BpaActionExecutor::TYPE_WEBHOOK,
                BpaActionExecutor::TYPE_NOTE,
            )
            ->and($events->pluck('event_name'))->not->toContain(WebhookEvents::WEBHOOK_PING);
    });

    it('CRUD aturan dengan ULID route key dan validasi kepemilikan perusahaan/cabang', function () {
        [$company, $branchA, $branchB] = bpa2Tenant();
        $user = bpa2Admin($branchA);

        $created = postJson('/api/bpa-rules', bpa2Payload())->assertCreated();
        $ulid = $created->json('data.ulid');

        expect(Str::isUlid($ulid))->toBeTrue()
            ->and($created->json('data.company_id'))->toBe($company->id)
            ->and($created->json('data.branch_id'))->toBe($branchA->id)
            ->and($created->json('data.created_by'))->toBe($user->id)
            ->and($created->json('data.conditions_json'))->toBe(bpa2Payload()['conditions_json']);

        getJson('/api/bpa-rules')->assertOk()->assertJsonCount(1, 'data');
        getJson("/api/bpa-rules/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);

        putJson("/api/bpa-rules/{$ulid}", [
            'name' => 'Nama baru',
            'priority' => 3,
            'is_active' => false,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Nama baru')
            ->assertJsonPath('data.priority', 3)
            ->assertJsonPath('data.is_active', false);

        deleteJson("/api/bpa-rules/{$ulid}")->assertNoContent();
        expect(BpaRule::query()->where('ulid', $ulid)->exists())->toBeFalse();

        $otherCompany = Company::factory()->create();
        $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
        $foreignRule = bpa2Rule($otherCompany, $otherBranch);

        getJson("/api/bpa-rules/{$foreignRule->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        $branchBRule = bpa2Rule($company, $branchB);
        $branchBUser = bpa2Admin($branchB);
        getJson("/api/bpa-rules/{$branchBRule->ulid}")->assertOk();
        $branchAUser = bpa2Admin($branchA);
        getJson("/api/bpa-rules/{$branchBRule->ulid}")->assertNotFound();
        expect($branchAUser->id)->not->toBe($branchBUser->id);
    });

    it('menolak AST tidak sah, event tak dikenal, dan aksi tidak sah dengan 422 error_code stabil', function () {
        [$company, $branch] = bpa2Tenant();
        bpa2Admin($branch);

        $badAst = [
            'all' => [['all' => [['all' => [['all' => [['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed']]]]]]]],
        ];
        postJson('/api/bpa-rules', bpa2Payload(['conditions_json' => $badAst]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_condition_ast');

        $many = ['all' => array_fill(0, 21, ['field' => 'status', 'operator' => 'eq', 'value' => 'confirmed'])];
        postJson('/api/bpa-rules', bpa2Payload(['conditions_json' => $many]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_condition_ast');

        postJson('/api/bpa-rules', bpa2Payload(['conditions_json' => ['field' => 'status', 'operator' => 'regex', 'value' => 'x']]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_condition_ast');

        postJson('/api/bpa-rules', bpa2Payload(['event_name' => 'webhook.ping']))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.unknown_event');

        postJson('/api/bpa-rules', bpa2Payload(['event_name' => 'payroll.run_posted']))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.unknown_event');

        postJson('/api/bpa-rules', bpa2Payload([
            'actions_json' => [['type' => BpaActionExecutor::TYPE_EMAIL, 'to' => 'attacker@example.com']],
        ]))->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_action_config');

        postJson('/api/bpa-rules', bpa2Payload([
            'actions_json' => [['type' => BpaActionExecutor::TYPE_WEBHOOK, 'webhook_endpoint_ulid' => 'bukan-ulid']],
        ]))->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_action_config');

        postJson('/api/bpa-rules', bpa2Payload([
            'actions_json' => [['type' => 'delete_all_journals']],
        ]))->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.invalid_action_config');

        expect(BpaRule::query()->count())->toBe(0);
    });

    it('menegakkan kuota 25 aturan aktif per event per perusahaan', function () {
        [$company, $branch] = bpa2Tenant();
        bpa2Admin($branch);

        for ($i = 0; $i < 25; $i++) {
            bpa2Rule($company, $branch, ['name' => 'Aturan ' . $i]);
        }

        postJson('/api/bpa-rules', bpa2Payload(['name' => 'Aturan ke-26']))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'bpa.quota_exceeded');

        postJson('/api/bpa-rules', bpa2Payload(['name' => 'Aturan nonaktif', 'is_active' => false]))
            ->assertCreated();

        expect(BpaRule::query()->where('company_id', $company->id)->where('event_name', WebhookEvents::SUPPLIER_BILL_CONFIRMED)->where('is_active', true)->count())->toBe(25);
    });

    it('menjalankan dry-run tanpa efek samping dan mengembalikan matched', function () {
        [$company, $branch] = bpa2Tenant();
        $user = CreatesBranchScopedUser::make($branch->id, ['bpa_rule']);
        Sanctum::actingAs($user);
        $rule = bpa2Rule($company, $branch);
        $activitiesBefore = Activity::query()->count();

        postJson("/api/bpa-rules/{$rule->ulid}/dry-run", ['payload' => ['grand_total' => '1500000']])
            ->assertOk()
            ->assertJsonPath('data.matched', true)
            ->assertJsonPath('data.rule_ulid', $rule->ulid);

        postJson("/api/bpa-rules/{$rule->ulid}/dry-run", ['payload' => ['grand_total' => '500']])
            ->assertOk()
            ->assertJsonPath('data.matched', false);

        expect(BpaRuleExecution::query()->count())->toBe(0)
            ->and(DatabaseNotification::query()->count())->toBe(0)
            ->and(Activity::query()->count())->toBe($activitiesBefore)
            ->and(WebhookDelivery::query()->count())->toBe(0);
    });

    it('menyajikan riwayat eksekusi aturan', function () {
        [$company, $branch] = bpa2Tenant();
        bpa2Admin($branch);
        $rule = bpa2Rule($company, $branch);
        $event = bpa2Event($company, $branch);

        (new EvaluateBpaRulesJob($event))->handle();

        getJson("/api/bpa-rules/{$rule->ulid}/executions")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.status', BpaRuleExecution::STATUS_EXECUTED)
            ->assertJsonPath('data.0.event_idempotency_key', $event->idempotencyKey);
    });

    it('menegakkan izin modul dan izin aksi pada seluruh endpoint', function () {
        [$company, $branch] = bpa2Tenant();
        $rule = bpa2Rule($company, $branch);

        $noPermission = CreatesBranchScopedUser::make($branch->id, []);
        Sanctum::actingAs($noPermission);
        getJson('/api/bpa-rules')->assertForbidden();
        getJson('/api/bpa-rules/catalog')->assertForbidden();
        postJson('/api/bpa-rules', bpa2Payload())->assertForbidden();

        $readOnly = CreatesBranchScopedUser::make($branch->id, ['bpa_rule']);
        Sanctum::actingAs($readOnly);
        getJson('/api/bpa-rules')->assertOk();
        getJson("/api/bpa-rules/{$rule->ulid}")->assertOk();
        postJson('/api/bpa-rules', bpa2Payload())->assertForbidden();
        putJson("/api/bpa-rules/{$rule->ulid}", ['name' => 'X'])->assertForbidden();
        deleteJson("/api/bpa-rules/{$rule->ulid}")->assertForbidden();

        $creator = CreatesBranchScopedUser::make($branch->id, ['bpa_rule', 'bpa_rule.create']);
        Sanctum::actingAs($creator);
        $created = postJson('/api/bpa-rules', bpa2Payload())->assertCreated();
        $ulid = $created->json('data.ulid');
        putJson("/api/bpa-rules/{$ulid}", ['name' => 'X'])->assertForbidden();
        deleteJson("/api/bpa-rules/{$ulid}")->assertForbidden();
    });
});
