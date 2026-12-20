<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\MesOperationLog;
use App\Models\MesWorkSession;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('mes');

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * Dunia uji MES: COA aktif + akun manufaktur + setting GL, cabang, gudang, work center,
 * produk jadi/bahan baku, dan aktor ber-izin `mes` yang terikat cabang.
 *
 * @return array{company: Company, branch: Branch, user: User, workCenter: WorkCenter, finished: Product, material: Product, source: Warehouse, target: Warehouse, department: Department}
 */
function mesWorld(?Branch $branch = null): array
{
    $coa = createAccountingControlFixture();

    $definitions = [
        '11320' => ['Work in Process Inventory', 'asset', 'debit', 'manufacturing_wip_account_id'],
        '51100' => ['Manufacturing Overhead Applied', 'expense', 'debit', 'manufacturing_overhead_applied_account_id'],
        '51200' => ['Production Cost Variance', 'expense', 'debit', 'manufacturing_variance_account_id'],
    ];

    foreach ($definitions as $code => [$name, $type, $normal, $setting]) {
        $account = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normal,
            'is_active' => true,
        ]);
        Setting::set($setting, (string) $account->id);
    }

    $company = $branch?->company_id !== null
        ? Company::query()->findOrFail($branch->company_id)
        : (Company::query()->orderByDesc('is_default')->orderBy('id')->first()
            ?? Company::factory()->create(['is_default' => true]));

    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    $user = createTestUserWithPermissions([
        'mes',
        'mes.operate',
        'mes.complete',
        'mes.manage',
        'production_order',
        'production_order.consume',
        'production_order.complete',
    ]);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);

    Sanctum::actingAs($user, ['*']);

    $workCenter = WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => 'WC-MES-' . uniqid(),
        'name' => 'Stasiun Perakitan MES',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '0.00',
        'run_rate_per_hour' => '60.00',
        'overhead_rate_per_hour' => '30.00',
        'is_active' => true,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'user' => $user,
        'workCenter' => $workCenter,
        'finished' => Product::factory()->finishedGood()->create(['branch_id' => $branch->id]),
        'material' => Product::factory()->rawMaterial()->create([
            'branch_id' => $branch->id,
            'tracking_mode' => Product::TRACKING_LOT,
        ]),
        'source' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'target' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'department' => Department::factory()->create(),
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function mesOrder(array $world, array $overrides = []): ProductionOrder
{
    $order = ProductionOrder::factory()->create([
        'product_id' => $world['finished']->id,
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'source_warehouse_id' => $world['source']->id,
        'target_warehouse_id' => $world['target']->id,
        'department_id' => $world['department']->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
        'quantity' => '10',
        'actual_start_date' => now()->toDateString(),
        'actual_end_date' => null,
        'material_cost' => '1000.00',
        'overhead_cost' => '0.00',
        'total_cost' => '0.00',
        'created_by' => $world['user']->id,
        ...$overrides,
    ]);

    ProductionOrderItem::factory()->create([
        'production_order_id' => $order->id,
        'product_id' => $world['material']->id,
        'quantity_planned' => '10',
        'quantity_used' => '0',
        'unit_cost' => '0',
        'cost' => '0',
        'warehouse_id' => null,
    ]);

    return $order;
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function mesEventPayload(array $world, ProductionOrder $order, string $eventType, array $overrides = []): array
{
    return [
        'client_event_uuid' => (string) Str::uuid(),
        'production_order_id' => $order->id,
        'work_center_id' => $world['workCenter']->id,
        'event_type' => $eventType,
        ...$overrides,
    ];
}

test('start, record output, pause, resume, record scrap tracks session totals without premature stock or journal postings', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 08:00:00'));
    $world = mesWorld();
    $order = mesOrder($world);

    $start = postJson('/api/mes/events', mesEventPayload($world, $order, 'start'))
        ->assertCreated()
        ->assertJsonPath('replayed', false)
        ->assertJsonPath('data.session.status', 'active');

    $session = MesWorkSession::query()->where('ulid', $start->json('data.session.ulid'))->firstOrFail();

    expect($session->accumulated_active_seconds)->toBe(0)
        ->and((string) $session->reported_good_qty)->toBe('0.0000');

    Carbon::setTestNow(Carbon::parse('2026-12-18 08:01:00'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'record_output', ['good_qty' => '4.5000']))
        ->assertCreated();

    expect((string) $session->refresh()->reported_good_qty)->toBe('4.5000')
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-12-18 08:02:00'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'pause'))
        ->assertCreated()
        ->assertJsonPath('data.session.status', 'paused');

    $session->refresh();
    expect($session->accumulated_active_seconds)->toBe(120)
        ->and($session->paused_at)->not->toBeNull();

    Carbon::setTestNow(Carbon::parse('2026-12-18 08:05:00'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'resume'))
        ->assertCreated()
        ->assertJsonPath('data.session.status', 'active');

    expect($session->refresh()->paused_at)->toBeNull();

    Carbon::setTestNow(Carbon::parse('2026-12-18 08:06:00'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'record_scrap', [
        'scrap_qty' => '1.2500',
        'scrap_reason_code' => 'BURRS',
    ]))->assertCreated();

    $session->refresh();
    expect((string) $session->reported_scrap_qty)->toBe('1.2500')
        ->and((string) $session->reported_good_qty)->toBe('4.5000')
        ->and($session->accumulated_active_seconds)->toBe(120)
        ->and(StockMovement::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    Carbon::setTestNow(Carbon::parse('2026-12-18 08:07:00'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'pause'))->assertCreated();

    expect($session->refresh()->accumulated_active_seconds)->toBe(240)
        ->and(MesOperationLog::query()->where('production_order_id', $order->id)->count())->toBe(6);
});

test('replaying identical client_event_uuid returns 200 without double counting and mismatched payload returns 409', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00'));
    $world = mesWorld();
    $order = mesOrder($world);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'start'))->assertCreated();

    $uuid = (string) Str::uuid();
    $payload = mesEventPayload($world, $order, 'record_output', [
        'client_event_uuid' => $uuid,
        'good_qty' => '5.0000',
    ]);

    postJson('/api/mes/events', $payload)
        ->assertCreated()
        ->assertJsonPath('replayed', false);

    postJson('/api/mes/events', $payload)
        ->assertOk()
        ->assertJsonPath('replayed', true)
        ->assertJsonPath('data.replayed', true);

    $session = MesWorkSession::query()->where('production_order_id', $order->id)->firstOrFail();

    expect((string) $session->reported_good_qty)->toBe('5.0000')
        ->and(MesOperationLog::query()->where('client_event_uuid', $uuid)->count())->toBe(1);

    postJson('/api/mes/events', [...$payload, 'good_qty' => '6.0000'])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'mes.idempotency_payload_conflict');

    expect((string) $session->refresh()->reported_good_qty)->toBe('5.0000')
        ->and(MesOperationLog::query()->where('client_event_uuid', $uuid)->count())->toBe(1);
});

test('scan_material resolves matching GS1-128 lot for order raw materials and rejects invalid lots', function () {
    $world = mesWorld();
    $order = mesOrder($world);

    $lot = ProductLot::factory()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'product_id' => $world['material']->id,
        'lot_number' => 'LOT-26A',
    ]);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'start'))->assertCreated();

    $validScan = postJson('/api/mes/events', mesEventPayload($world, $order, 'scan_material', [
        'scanned_gs1_raw' => '(01)08991234567891(17)270200(10)LOT-26A',
    ]))->assertCreated();

    expect($validScan->json('data.log.resolved_product_lot_id'))->toBe($lot->id)
        ->and($validScan->json('data.log.scanned_gs1_raw'))->toBe('(01)08991234567891(17)270200(10)LOT-26A');

    $otherProduct = Product::factory()->rawMaterial()->create(['branch_id' => $world['branch']->id]);
    ProductLot::factory()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'product_id' => $otherProduct->id,
        'lot_number' => 'LOT-WRONG',
    ]);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'scan_material', [
        'scanned_gs1_raw' => '(10)LOT-WRONG',
    ]))->assertStatus(422)->assertJsonPath('error_code', 'mes.invalid_gs1_lot');

    postJson('/api/mes/events', mesEventPayload($world, $order, 'scan_material', [
        'scanned_gs1_raw' => 'not-a-gs1-barcode',
    ]))->assertStatus(422)->assertJsonPath('error_code', 'mes.invalid_gs1_lot');
});

test('complete_order delegates once to CompleteProductionOrderAction with MES overhead and closes sessions', function () {
    Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:00'));
    $world = mesWorld();
    $order = mesOrder($world);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'start'))->assertCreated();

    Carbon::setTestNow(Carbon::parse('2026-12-18 10:00:30'));
    postJson('/api/mes/events', mesEventPayload($world, $order, 'record_output', ['good_qty' => '10.0000']))->assertCreated();

    Carbon::setTestNow(Carbon::parse('2026-12-18 11:00:00'));

    $uuid = (string) Str::uuid();
    $completePayload = ['client_event_uuid' => $uuid];

    postJson("/api/mes/orders/{$order->ulid}/complete", $completePayload)
        ->assertCreated()
        ->assertJsonPath('data.production_order.status', 'completed');

    $order->refresh();
    $session = MesWorkSession::query()->where('production_order_id', $order->id)->firstOrFail();
    $outputs = StockMovement::query()
        ->where('movement_type', 'production_output')
        ->where('reference_id', $order->id)
        ->get();
    $journal = JournalEntry::query()->findOrFail($order->completion_journal_entry_id);
    $journalDebit = $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');
    $journalCredit = $journal->lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00');

    expect($order->status)->toBe(ProductionOrder::STATUS_COMPLETED)
        ->and((string) $order->quantity_completed)->toBe('10.0000')
        ->and((string) $order->overhead_cost)->toBe('90.00')
        ->and($session->status)->toBe(MesWorkSession::STATUS_COMPLETED)
        ->and($session->ended_at)->not->toBeNull()
        ->and($session->accumulated_active_seconds)->toBe(3600)
        ->and($outputs)->toHaveCount(1)
        ->and((string) $outputs->first()->quantity_in)->toBe('10.00')
        ->and($journalDebit)->toBe('1090.00')
        ->and($journalCredit)->toBe('1090.00')
        ->and(MesOperationLog::query()->where('event_type', 'complete_order')->count())->toBe(1);

    // Replay idempoten tidak memposting ulang output/jurnal.
    postJson("/api/mes/orders/{$order->ulid}/complete", $completePayload)
        ->assertOk()
        ->assertJsonPath('replayed', true);

    expect(StockMovement::query()
        ->where('movement_type', 'production_output')
        ->where('reference_id', $order->id)
        ->count())->toBe(1)
        ->and(JournalEntry::query()
            ->where('source_type', ProductionOrder::class)
            ->where('source_id', $order->id)
            ->count())->toBe(1)
        ->and(MesOperationLog::query()->where('event_type', 'complete_order')->count())->toBe(1);
});

test('complete_order event via events endpoint requires mes.complete permission', function () {
    $world = mesWorld();
    $order = mesOrder($world);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'start'))->assertCreated();
    postJson('/api/mes/events', mesEventPayload($world, $order, 'record_output', ['good_qty' => '10']))->assertCreated();

    $operator = createTestUserWithPermissions(['mes', 'mes.operate']);
    Employment::factory()->create([
        'employee_id' => $operator->employee->id,
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($operator, ['*']);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'complete_order', ['good_qty' => '10']))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');

    expect($order->refresh()->status)->toBe(ProductionOrder::STATUS_IN_PROGRESS);

    Sanctum::actingAs($world['user'], ['*']);

    postJson('/api/mes/events', mesEventPayload($world, $order, 'complete_order', ['good_qty' => '10']))
        ->assertCreated();

    expect($order->refresh()->status)->toBe(ProductionOrder::STATUS_COMPLETED)
        ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(1);
});

test('queue prioritizes in-progress orders and active sessions over released and paused regardless of planned date', function () {
    $world = mesWorld();
    $releasedEarlier = mesOrder($world, [
        'order_number' => 'PRD-2026-0009',
        'status' => ProductionOrder::STATUS_RELEASED,
        'planned_start_date' => '2026-12-01',
    ]);
    $inProgressLater = mesOrder($world, [
        'order_number' => 'PRD-2026-0002',
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
        'planned_start_date' => '2026-12-10',
    ]);

    $activeSession = MesWorkSession::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'production_order_id' => $inProgressLater->id,
        'work_center_id' => $world['workCenter']->id,
        'status' => MesWorkSession::STATUS_ACTIVE,
        'started_at' => now()->subHour(),
        'accumulated_active_seconds' => 0,
        'reported_good_qty' => '0.0000',
        'reported_scrap_qty' => '0.0000',
        'created_by' => $world['user']->id,
    ]);
    $pausedSession = MesWorkSession::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'production_order_id' => $releasedEarlier->id,
        'work_center_id' => $world['workCenter']->id,
        'status' => MesWorkSession::STATUS_PAUSED,
        'started_at' => now()->subHours(3),
        'paused_at' => now()->subHour(),
        'accumulated_active_seconds' => 0,
        'reported_good_qty' => '0.0000',
        'reported_scrap_qty' => '0.0000',
        'created_by' => $world['user']->id,
    ]);

    $queue = getJson('/api/mes')->assertOk();

    expect(collect($queue->json('data.orders'))->pluck('id')->all())
        ->toBe([$inProgressLater->id, $releasedEarlier->id])
        ->and(collect($queue->json('data.sessions'))->pluck('id')->all())
        ->toBe([$activeSession->id, $pausedSession->id]);
});

test('mes endpoints enforce company and branch scope isolation', function () {
    $world = mesWorld();
    $order = mesOrder($world);

    $sessionA = MesWorkSession::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'production_order_id' => $order->id,
        'work_center_id' => $world['workCenter']->id,
        'status' => MesWorkSession::STATUS_ACTIVE,
        'started_at' => now(),
        'accumulated_active_seconds' => 0,
        'reported_good_qty' => '0.0000',
        'reported_scrap_qty' => '0.0000',
        'created_by' => $world['user']->id,
    ]);

    $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
    $otherWorkCenter = WorkCenter::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $otherBranch->id,
        'code' => 'WC-MES-OTHER',
        'name' => 'Stasiun Cabang Lain',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '0.00',
        'run_rate_per_hour' => '60.00',
        'overhead_rate_per_hour' => '30.00',
        'is_active' => true,
    ]);
    $otherBranchOrder = ProductionOrder::factory()->create([
        'product_id' => $world['finished']->id,
        'branch_id' => $otherBranch->id,
        'company_id' => $world['company']->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
        'actual_start_date' => now()->toDateString(),
    ]);
    $otherBranchSession = MesWorkSession::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $otherBranch->id,
        'production_order_id' => $otherBranchOrder->id,
        'work_center_id' => $otherWorkCenter->id,
        'status' => MesWorkSession::STATUS_ACTIVE,
        'started_at' => now(),
        'accumulated_active_seconds' => 0,
        'reported_good_qty' => '0.0000',
        'reported_scrap_qty' => '0.0000',
        'created_by' => $world['user']->id,
    ]);

    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $workCenterB = WorkCenter::query()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
        'code' => 'WC-MES-B',
        'name' => 'Stasiun Perusahaan Lain',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '0.00',
        'run_rate_per_hour' => '60.00',
        'overhead_rate_per_hour' => '30.00',
        'is_active' => true,
    ]);
    $productB = Product::factory()->finishedGood()->create(['branch_id' => $branchB->id]);
    $orderB = ProductionOrder::factory()->create([
        'product_id' => $productB->id,
        'branch_id' => $branchB->id,
        'company_id' => $companyB->id,
        'status' => ProductionOrder::STATUS_IN_PROGRESS,
        'actual_start_date' => now()->toDateString(),
    ]);
    $sessionB = MesWorkSession::query()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
        'production_order_id' => $orderB->id,
        'work_center_id' => $workCenterB->id,
        'status' => MesWorkSession::STATUS_ACTIVE,
        'started_at' => now(),
        'accumulated_active_seconds' => 0,
        'reported_good_qty' => '0.0000',
        'reported_scrap_qty' => '0.0000',
        'created_by' => $world['user']->id,
    ]);

    getJson("/api/mes/sessions/{$sessionB->ulid}")->assertStatus(404);
    getJson("/api/mes/sessions/{$otherBranchSession->ulid}")->assertStatus(404);

    postJson('/api/mes/events', [
        'client_event_uuid' => (string) Str::uuid(),
        'production_order_id' => $orderB->id,
        'work_center_id' => $workCenterB->id,
        'event_type' => 'start',
    ])->assertStatus(404);

    postJson('/api/mes/events', [
        'client_event_uuid' => (string) Str::uuid(),
        'production_order_id' => $otherBranchOrder->id,
        'work_center_id' => $otherWorkCenter->id,
        'event_type' => 'start',
    ])->assertStatus(404);

    $queue = getJson('/api/mes')->assertOk();
    $orderIds = collect($queue->json('data.orders'))->pluck('id')->all();

    expect($orderIds)->toContain($order->id)
        ->and($orderIds)->not->toContain($otherBranchOrder->id)
        ->and($orderIds)->not->toContain($orderB->id);

    getJson("/api/mes/sessions/{$sessionA->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $sessionA->ulid);
});
