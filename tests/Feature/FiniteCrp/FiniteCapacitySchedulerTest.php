<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkCenter;
use App\Models\WorkCenterScheduledOperation;
use App\Models\WorkCenterScheduleRun;
use App\Services\FiniteCrp\FiniteCapacitySchedulerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('finite-crp');

function finiteCrpDefaultCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
}

function finiteCrpBranch(Company $company, array $overrides = []): Branch
{
    return Branch::factory()->create(['company_id' => $company->id, ...$overrides]);
}

function finiteCrpCenter(Company $company, Branch $branch, array $overrides = []): WorkCenter
{
    $suffix = strtoupper(substr((string) Str::ulid(), -8));

    return WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => 'WC-' . $suffix,
        'name' => 'Stasiun Kerja ' . $suffix,
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        ...$overrides,
    ]);
}

/**
 * @param  list<array<string, mixed>>  $operations
 * @param  array<string, mixed>  $centerOverrides
 * @return array<string, mixed>
 */
function finiteCrpRoutingWorkspace(Company $company, Branch $branch, array $operations, array $centerOverrides = []): array
{
    $finished = Product::factory()->finishedGood()->create();
    $material = Product::factory()->rawMaterial()->create();
    $unit = Unit::factory()->create();

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->active()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'standard_batch_size' => '1.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '1.0000',
        'waste_percentage' => '0.00',
        'unit_id' => $unit->id,
    ]);

    $primaryCenter = finiteCrpCenter($company, $branch, $centerOverrides);

    $routing = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $line->id,
        'code' => 'RT-' . strtoupper(substr((string) Str::ulid(), -8)),
        'name' => 'Routing CRP',
        'is_default' => true,
        'is_active' => true,
    ]);

    $createdOperations = [];

    foreach ($operations as $operation) {
        $createdOperations[] = BomRoutingOperation::query()->create([
            'bom_routing_id' => $routing->id,
            'sequence' => $operation['sequence'],
            'work_center_id' => $operation['work_center_id'] ?? $primaryCenter->id,
            'operation_name' => $operation['operation_name'] ?? 'Operasi ' . $operation['sequence'],
            'setup_minutes' => $operation['setup_minutes'],
            'run_minutes_per_unit' => $operation['run_minutes_per_unit'] ?? '0.0000',
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'finished' => $finished,
        'unit' => $unit,
        'version' => $version,
        'line' => $line,
        'primary_center' => $primaryCenter,
        'routing' => $routing,
        'operations' => $createdOperations,
    ];
}

/**
 * @param  array<string, mixed>  $workspace
 * @param  array<string, mixed>  $overrides
 */
function finiteCrpOrder(array $workspace, array $overrides = []): ProductionOrder
{
    return ProductionOrder::factory()->create([
        'company_id' => $workspace['company']->id,
        'branch_id' => $workspace['branch']->id,
        'product_id' => $workspace['finished']->id,
        'unit_id' => $workspace['unit']->id,
        'bom_version_id' => $workspace['version']->id,
        'quantity' => '1',
        'quantity_completed' => '0',
        'status' => ProductionOrder::STATUS_RELEASED,
        'planned_start_date' => '2026-03-02',
        'planned_end_date' => '2026-03-10',
        ...$overrides,
    ]);
}

function finiteCrpActor(Branch $branch): User
{
    $user = CreatesBranchScopedUser::make($branch->id, [
        'finite_crp',
        'finite_crp.create',
        'finite_crp.apply',
        'finite_crp.delete',
    ]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

it('levels overloaded work center across working days in EDD order and skips non-working days', function () {
    $company = finiteCrpDefaultCompany();
    $branch = finiteCrpBranch($company);
    finiteCrpActor($branch);

    $workspace = finiteCrpRoutingWorkspace($company, $branch, [[
        'sequence' => 10,
        'setup_minutes' => '300.00',
    ]]);

    // Created in reverse due-date order to prove EDD ordering instead of insertion id.
    $orderLate = finiteCrpOrder($workspace, ['planned_end_date' => '2026-03-12']);
    $orderMid = finiteCrpOrder($workspace, ['planned_end_date' => '2026-03-11']);
    $orderEarly = finiteCrpOrder($workspace, ['planned_end_date' => '2026-03-10']);

    $response = postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-06',
        'horizon_end_date' => '2026-03-15',
    ])->assertCreated();

    $runUlid = (string) $response->json('data.ulid');
    expect(strlen($runUlid))->toBe(26)
        ->and($response->json('data.status'))->toBe('simulated');

    $run = WorkCenterScheduleRun::query()->where('ulid', $runUlid)->firstOrFail();
    $operations = WorkCenterScheduledOperation::query()
        ->where('schedule_run_id', $run->id)
        ->orderBy('id')
        ->get();

    expect($operations)->toHaveCount(4)
        ->and($operations->map(fn (WorkCenterScheduledOperation $operation): string => $operation->scheduled_date->toDateString())->all())
        ->toBe(['2026-03-06', '2026-03-06', '2026-03-09', '2026-03-09']);

    $byOrder = $operations->groupBy('production_order_id');
    expect((string) $byOrder[$orderEarly->id]->first()->allocated_minutes)->toBe('300.00')
        ->and((string) $byOrder[$orderMid->id]->first()->allocated_minutes)->toBe('180.00')
        ->and((string) $byOrder[$orderMid->id]->last()->allocated_minutes)->toBe('120.00')
        ->and((string) $byOrder[$orderLate->id]->first()->allocated_minutes)->toBe('300.00');

    $firstDateByOrder = $operations->groupBy('production_order_id')
        ->map(fn ($rows): string => $rows->first()->scheduled_date->toDateString())
        ->all();

    expect($firstDateByOrder[$orderEarly->id])->toBe('2026-03-06')
        ->and($firstDateByOrder[$orderMid->id])->toBe('2026-03-06')
        ->and($firstDateByOrder[$orderLate->id])->toBe('2026-03-09');

    foreach ($operations->groupBy(fn (WorkCenterScheduledOperation $operation): string => $operation->scheduled_date->toDateString()) as $rows) {
        $sum = '0.00';

        foreach ($rows as $row) {
            expect(bccomp((string) $row->daily_utilization_pct, '100.00', 2))->toBeLessThanOrEqual(0);
            $sum = bcadd($sum, (string) $row->allocated_minutes, 2);
        }

        expect(bccomp($sum, '480.00', 2))->toBeLessThanOrEqual(0);
    }

    getJson('/api/finite-crp/' . $runUlid)->assertOk()
        ->assertJsonPath('data.ulid', $runUlid)
        ->assertJsonCount(2, 'data.daily_utilization')
        ->assertJsonPath('data.daily_utilization.0.scheduled_date', '2026-03-06')
        ->assertJsonPath('data.daily_utilization.0.utilization_pct', '100.00')
        ->assertJsonPath('data.daily_utilization.1.scheduled_date', '2026-03-09')
        ->assertJsonPath('data.daily_utilization.1.utilization_pct', '87.50');
});

it('splits a multi-day operation into segments and delays downstream sequence to its final day', function () {
    $company = finiteCrpDefaultCompany();
    $branch = finiteCrpBranch($company);
    finiteCrpActor($branch);

    $downstreamCenter = finiteCrpCenter($company, $branch);
    $workspace = finiteCrpRoutingWorkspace($company, $branch, [
        ['sequence' => 10, 'setup_minutes' => '900.00'],
        ['sequence' => 20, 'work_center_id' => $downstreamCenter->id, 'setup_minutes' => '120.00'],
    ]);

    $order = finiteCrpOrder($workspace, ['planned_end_date' => '2026-03-10']);

    $response = postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-02',
        'horizon_end_date' => '2026-03-10',
    ])->assertCreated();

    $run = WorkCenterScheduleRun::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $operations = WorkCenterScheduledOperation::query()
        ->where('schedule_run_id', $run->id)
        ->orderBy('id')
        ->get();

    $firstOperation = $operations->where('operation_sequence', 10)->values();

    expect($firstOperation)->toHaveCount(2)
        ->and($firstOperation[0]->segment_index)->toBe(1)
        ->and($firstOperation[0]->scheduled_date->toDateString())->toBe('2026-03-02')
        ->and((string) $firstOperation[0]->allocated_minutes)->toBe('480.00')
        ->and((string) $firstOperation[0]->daily_utilization_pct)->toBe('100.00')
        ->and($firstOperation[1]->segment_index)->toBe(2)
        ->and($firstOperation[1]->scheduled_date->toDateString())->toBe('2026-03-03')
        ->and((string) $firstOperation[1]->allocated_minutes)->toBe('420.00')
        ->and((string) $firstOperation[1]->daily_utilization_pct)->toBe('87.50');

    $secondOperation = $operations->firstWhere('operation_sequence', 20);

    expect($secondOperation)->not->toBeNull()
        ->and($secondOperation->scheduled_date->toDateString())->toBe('2026-03-03')
        ->and((string) $secondOperation->allocated_minutes)->toBe('120.00')
        ->and($secondOperation->production_order_id)->toBe($order->id);
});

it('rejects zero effective capacity from efficiency or working days', function () {
    $company = finiteCrpDefaultCompany();
    $branch = finiteCrpBranch($company);
    finiteCrpActor($branch);

    $zeroEfficiency = finiteCrpRoutingWorkspace($company, $branch, [[
        'sequence' => 10,
        'setup_minutes' => '60.00',
    ]], ['efficiency_pct' => '0.00']);
    finiteCrpOrder($zeroEfficiency);

    postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-02',
        'horizon_end_date' => '2026-03-08',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'finite_crp.zero_effective_capacity');

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherBranch = finiteCrpBranch($otherCompany);
    finiteCrpActor($otherBranch);

    $zeroDays = finiteCrpRoutingWorkspace($otherCompany, $otherBranch, [[
        'sequence' => 10,
        'setup_minutes' => '60.00',
    ]], ['working_days_per_week' => 0]);
    finiteCrpOrder($zeroDays);

    postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-02',
        'horizon_end_date' => '2026-03-08',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'finite_crp.zero_effective_capacity');
});

it('rejects scheduling that exceeds the 366-day horizon cap', function () {
    $company = finiteCrpDefaultCompany();
    $branch = finiteCrpBranch($company);
    finiteCrpActor($branch);

    $workspace = finiteCrpRoutingWorkspace($company, $branch, [[
        'sequence' => 10,
        'setup_minutes' => '200000.00',
    ]]);
    finiteCrpOrder($workspace);

    postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-02',
        'horizon_end_date' => '2026-03-08',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'finite_crp.horizon_exceeded');

    expect(WorkCenterScheduleRun::query()->count())->toBe(0);
});

it('applies planned dates once and enforces company and branch scope', function () {
    $company = finiteCrpDefaultCompany();
    $branchA = finiteCrpBranch($company);
    $branchB = finiteCrpBranch($company);
    $actor = finiteCrpActor($branchA);

    $workspace = finiteCrpRoutingWorkspace($company, $branchA, [[
        'sequence' => 10,
        'setup_minutes' => '60.00',
    ]]);
    $order = finiteCrpOrder($workspace, [
        'planned_start_date' => '2026-04-01',
        'planned_end_date' => '2026-04-02',
    ]);

    $journalCountBefore = JournalEntry::query()->count();

    $simulate = postJson('/api/finite-crp/simulate', [
        'horizon_start_date' => '2026-03-02',
        'horizon_end_date' => '2026-03-08',
    ])->assertCreated();

    $runUlid = (string) $simulate->json('data.ulid');
    $routingOperationBefore = $workspace['operations'][0]->fresh()->only(['setup_minutes', 'run_minutes_per_unit']);

    postJson("/api/finite-crp/{$runUlid}/apply")
        ->assertOk()
        ->assertJsonPath('data.status', 'applied')
        ->assertJsonPath('data.applied_by', $actor->id);

    $order->refresh();

    expect($order->planned_start_date?->toDateString())->toBe('2026-03-02')
        ->and($order->planned_end_date?->toDateString())->toBe('2026-03-02')
        ->and($workspace['operations'][0]->fresh()->only(['setup_minutes', 'run_minutes_per_unit']))->toBe($routingOperationBefore)
        ->and(JournalEntry::query()->count())->toBe($journalCountBefore);

    postJson("/api/finite-crp/{$runUlid}/apply")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'finite_crp.run_already_applied');

    deleteJson("/api/finite-crp/{$runUlid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'finite_crp.run_already_applied');

    $branchBRun = app(FiniteCapacitySchedulerService::class)->simulate(
        $company->id,
        $branchB->id,
        '2026-03-02',
        '2026-03-08',
        WorkCenterScheduleRun::DISPATCH_RULE_EDD,
        FiniteCapacitySchedulerService::DEFAULT_STATUSES,
        $actor->id,
    );

    getJson("/api/finite-crp/{$branchBRun->ulid}")->assertNotFound();

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherBranch = finiteCrpBranch($otherCompany);
    $otherWorkspace = finiteCrpRoutingWorkspace($otherCompany, $otherBranch, [[
        'sequence' => 10,
        'setup_minutes' => '60.00',
    ]]);
    finiteCrpOrder($otherWorkspace);

    $otherRun = app(FiniteCapacitySchedulerService::class)->simulate(
        $otherCompany->id,
        $otherBranch->id,
        '2026-03-02',
        '2026-03-08',
    );

    getJson("/api/finite-crp/{$otherRun->ulid}")->assertNotFound();
    postJson("/api/finite-crp/{$otherRun->ulid}/apply")->assertNotFound();

    getJson('/api/finite-crp?company_id=' . $otherCompany->id, ['X-Company-Id' => (string) $otherCompany->id])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});
