<?php

use App\Exceptions\ApiErrorException;
use App\Models\Asset;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\PivotReportDefinition;
use App\Models\PivotReportSchedule;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\WmsOfflineScanOperation;
use App\Services\Pivot\DeliverScheduledPivotReportService;
use App\Support\Access\BranchScopeResolver;
use App\Support\Pivot\PivotDatasetRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('security-hardening');

function sec1745DefaultCompany(): Company
{
    return Company::query()
        ->where('is_default', true)
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true]);
}

/**
 * @param  list<string>  $permissions
 */
function sec1745PivotUser(Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }

    $employee->permissions()->sync($ids);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
        'employment_status' => 'active',
        'termination_date' => null,
    ]);

    return $user->fresh();
}

function sec1745PivotDefinition(Company $company, User $owner, bool $shared = true): PivotReportDefinition
{
    return PivotReportDefinition::query()->create([
        'company_id' => $company->id,
        'name' => 'Ringkasan Penjualan',
        'dataset' => PivotDatasetRegistry::DATASET_SALES_ORDERS,
        'config' => [
            'date_from' => '2027-01-01',
            'date_to' => '2027-01-31',
            'rows' => ['status'],
            'columns' => [],
            'metrics' => ['count'],
            'filters' => [],
        ],
        'is_shared' => $shared,
        'created_by' => $owner->id,
    ]);
}

function sec1745PivotSchedule(
    Company $company,
    PivotReportDefinition $definition,
    User $owner,
    Branch $branch,
    User $recipient,
): PivotReportSchedule {
    return PivotReportSchedule::query()->create([
        'company_id' => $company->id,
        'pivot_report_definition_id' => $definition->id,
        'owner_user_id' => $owner->id,
        'branch_id' => $branch->id,
        'name' => 'Jadwal Ringkasan Penjualan',
        'frequency' => PivotReportSchedule::FREQUENCY_DAILY,
        'run_hour_wib' => 7,
        'date_window' => PivotReportSchedule::WINDOW_YESTERDAY,
        'export_format' => PivotReportSchedule::FORMAT_CSV,
        'delivery_channels' => [PivotReportSchedule::CHANNEL_IN_APP],
        'recipient_user_ids' => [$recipient->id],
        'is_active' => true,
    ]);
}

test('SEC-01 read-only WMS permissions cannot post offline scan mutations', function (string $permission) {
    [, $branch, , $warehouse, $binA] = wmsPickFixture();
    [$product, $lot] = offlineScanLotStock($warehouse, $binA, 'LOT-SEC-01-RO', '10.00');
    $payload = offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000');

    Sanctum::actingAs(wmsPickUser($branch, [$permission]), ['*']);

    postJson('/api/wms/offline-scans', $payload)->assertForbidden();
    postJson('/api/wms/offline-scans/batch', ['operations' => [$payload]])->assertForbidden();

    expect(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'like', 'wms_offline_%')->exists())->toBeFalse();
})->with(['stock_monitor', 'product_lot', 'warehouse_location']);

test('SEC-01 enforces per-operation WMS write permissions inside the action', function () {
    $fixture = offlineScanPickFixture();
    $warehouse = $fixture['warehouse'];
    $binA = $fixture['binA'];
    $binB = $fixture['binB'];
    $product = $fixture['product'];
    $lot = $fixture['lot'];
    $task = $fixture['task'];

    $receiptUser = wmsPickUser($fixture['branch'], ['goods_receipt.create']);
    Sanctum::actingAs($receiptUser, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000', [
        'pick_task_id' => $task->id,
    ]))->assertForbidden();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binB, $product, $lot, '1.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
    ]))->assertCreated();

    $adjustmentUser = wmsPickUser($fixture['branch'], ['stock_adjustment.create']);
    Sanctum::actingAs($adjustmentUser, ['*']);

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000', [
        'pick_task_id' => $task->id,
    ]))->assertForbidden();

    postJson('/api/wms/offline-scans', offlineScanPayload($warehouse->id, $binA, $product, $lot, '1.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_CYCLE_COUNT,
    ]))->assertCreated();

    expect(StockMovement::query()->where('movement_type', 'wms_offline_pick')->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_putaway')->exists())->toBeTrue()
        ->and(StockMovement::query()->where('movement_type', 'wms_offline_cycle_count')->exists())->toBeTrue();
});

test('SEC-01 rejects products from another company before exposing product cost', function () {
    [$companyA, , $userA, $warehouseA, $binA] = wmsPickFixture();
    $companyB = Company::factory()->create(['is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $productB = Product::factory()->create([
        'branch_id' => $branchB->id,
        'company_id' => $companyB->id,
        'tracking_mode' => Product::TRACKING_NONE,
        'cost' => '98765.43',
    ]);

    Sanctum::actingAs($userA, ['*']);

    $response = postJson('/api/wms/offline-scans', offlineScanPayload($warehouseA->id, $binA, $productB, null, '1.0000', [
        'operation_type' => WmsOfflineScanOperation::OPERATION_PUTAWAY,
    ]));

    $response->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.offline_scan_scope_mismatch');

    expect((string) $response->getContent())->not->toContain('98765.43')
        ->and(WmsOfflineScanOperation::query()->exists())->toBeFalse()
        ->and(StockMovement::query()->where('movement_type', 'like', 'wms_offline_%')->exists())->toBeFalse()
        ->and($companyA->id)->not->toBe($companyB->id);
});

test('SEC-02 terminated historical employee fails closed in resolver and controller scope', function () {
    $company = sec1745DefaultCompany();
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $user = sec1745PivotUser($branchA, ['asset']);

    Employment::query()
        ->where('employee_id', $user->employee->id)
        ->update([
            'is_current' => false,
            'termination_date' => now()->subDay()->toDateString(),
            'employment_status' => 'terminated',
        ]);

    $user = $user->fresh();
    $resolver = app(BranchScopeResolver::class);

    try {
        $resolver->resolve($user, $branchB->id);
        $this->fail('Expected terminated historical employee branch resolution to fail closed.');
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe(403);
    }

    $asset = Asset::factory()->create([
        'branch_id' => $branchB->id,
        'company_id' => $company->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    getJson('/api/assets?branch_id=' . $branchB->id)->assertForbidden();
    getJson('/api/assets/' . $asset->ulid)->assertForbidden();
});

test('SEC-03 schedule deliveries, update, destroy, and run-now require owner or branch authority', function () {
    $company = sec1745DefaultCompany();
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $permissions = ['pivot_report', 'pivot_report.run', 'pivot_report.schedule'];

    $owner = sec1745PivotUser($branchA, $permissions);
    $recipient = sec1745PivotUser($branchA, ['pivot_report', 'pivot_report.run']);
    $sameBranch = sec1745PivotUser($branchA, $permissions);
    $otherBranch = sec1745PivotUser($branchB, $permissions);
    $definition = sec1745PivotDefinition($company, $owner, true);
    $schedule = sec1745PivotSchedule($company, $definition, $owner, $branchA, $recipient);

    Sanctum::actingAs($otherBranch, ['*']);

    getJson("/api/pivot-schedules/{$schedule->ulid}/deliveries")->assertForbidden();
    putJson("/api/pivot-schedules/{$schedule->ulid}", ['name' => 'Diubah Cabang Lain'])->assertForbidden();
    deleteJson("/api/pivot-schedules/{$schedule->ulid}")->assertForbidden();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertForbidden();

    Sanctum::actingAs($sameBranch, ['*']);

    getJson("/api/pivot-schedules/{$schedule->ulid}/deliveries")->assertOk();
    putJson("/api/pivot-schedules/{$schedule->ulid}", ['name' => 'Diubah Rekan'])->assertForbidden();
    deleteJson("/api/pivot-schedules/{$schedule->ulid}")->assertForbidden();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertForbidden();

    Employment::query()
        ->where('employee_id', $owner->employee->id)
        ->update(['termination_date' => now()->subDay()->toDateString()]);

    Sanctum::actingAs($owner->fresh(), ['*']);

    getJson("/api/pivot-schedules/{$schedule->ulid}/deliveries")->assertForbidden();
    putJson("/api/pivot-schedules/{$schedule->ulid}", ['name' => 'Diubah Pemilik Terminasi'])->assertForbidden();
    deleteJson("/api/pivot-schedules/{$schedule->ulid}")->assertForbidden();
    postJson("/api/pivot-schedules/{$schedule->ulid}/run-now")->assertForbidden();

    expect(PivotReportSchedule::query()->whereKey($schedule->id)->exists())->toBeTrue()
        ->and(PivotReportSchedule::query()->whereKey($schedule->id)->value('name'))->toBe('Jadwal Ringkasan Penjualan');
});

test('SEC-03 update validates capabilities against the requester instead of the existing owner', function () {
    $company = sec1745DefaultCompany();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    $owner = sec1745PivotUser($branch, [
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    $recipient = sec1745PivotUser($branch, ['pivot_report', 'pivot_report.run']);
    $privateDefinition = sec1745PivotDefinition($company, $owner, false);
    $schedule = sec1745PivotSchedule($company, $privateDefinition, $owner, $branch, $recipient);

    $missingRun = sec1745PivotUser($branch, [
        'pivot_report',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    Sanctum::actingAs($missingRun, ['*']);
    putJson("/api/pivot-schedules/{$schedule->ulid}", ['name' => 'Tanpa Izin Run'])->assertForbidden();

    $noDefinitionAccess = sec1745PivotUser($branch, [
        'pivot_report',
        'pivot_report.run',
        'pivot_report.schedule',
        'view_all_branches',
    ]);
    Sanctum::actingAs($noDefinitionAccess, ['*']);
    putJson("/api/pivot-schedules/{$schedule->ulid}", ['name' => 'Tanpa Akses Definisi'])->assertForbidden();

    expect(PivotReportSchedule::query()->whereKey($schedule->id)->value('name'))->toBe('Jadwal Ringkasan Penjualan')
        ->and(app(DeliverScheduledPivotReportService::class))->toBeInstanceOf(DeliverScheduledPivotReportService::class);
});
