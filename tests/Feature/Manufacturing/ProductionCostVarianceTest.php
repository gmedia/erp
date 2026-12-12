<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\WorkCenter;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('manufacturing');

const T6B_VARIANCE_PERIOD = 'start_date=2026-03-01&end_date=2026-03-31';

function t6bVarianceActor(array $permissions = ['production_cost_variance_report']): User
{
    $user = createTestUserWithPermissions($permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Workspace varians biaya produksi: perusahaan + cabang + BOM aktif + routing + work center.
 *
 * @return array<string, mixed>
 */
function t6bVarianceWorkspace(?Company $company = null, ?Branch $branch = null, array $centerOverrides = [], array $operationOverrides = []): array
{
    $company ??= Company::query()->orderByDesc('is_default')->orderBy('id')->first() ?? Company::factory()->create();
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    $finished = Product::factory()->finishedGood()->create();
    $material = Product::factory()->rawMaterial()->create(['cost' => '10.00']);
    $unit = Unit::factory()->create();

    $header = BomHeader::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'finished_product_id' => $finished->id,
    ]);
    $version = BomVersion::factory()->create([
        'bom_header_id' => $header->id,
        'version_number' => 1,
        'status' => BomVersion::STATUS_ACTIVE,
        'standard_batch_size' => '1.0000',
    ]);
    $line = BillOfMaterial::factory()->create([
        'company_id' => $company->id,
        'bom_version_id' => $version->id,
        'finished_product_id' => $finished->id,
        'raw_material_id' => $material->id,
        'quantity' => '2.0000',
        'waste_percentage' => '0',
        'unit_id' => $unit->id,
    ]);

    $workCenter = WorkCenter::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'code' => 'WC-VAR-' . strtoupper(substr(uniqid(), -6)),
        'name' => 'Perakitan Varians',
        'capacity_hours_per_day' => '8.00',
        'working_days_per_week' => 5,
        'efficiency_pct' => '100.00',
        'setup_rate_per_hour' => '0.00',
        'run_rate_per_hour' => '60.00',
        'overhead_rate_per_hour' => '30.00',
        ...$centerOverrides,
    ]);

    $routing = BomRouting::query()->create([
        'company_id' => $company->id,
        'bill_of_material_id' => $line->id,
        'code' => 'RT-VAR-' . strtoupper(substr(uniqid(), -6)),
        'name' => 'Routing Varians',
        'is_default' => true,
        'is_active' => true,
    ]);

    $operation = BomRoutingOperation::query()->create([
        'bom_routing_id' => $routing->id,
        'sequence' => 1,
        'work_center_id' => $workCenter->id,
        'operation_name' => 'Operasi Varians',
        'setup_minutes' => '60.00',
        'run_minutes_per_unit' => '30.0000',
        ...$operationOverrides,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'finished' => $finished,
        'material' => $material,
        'unit' => $unit,
        'version' => $version,
        'line' => $line,
        'work_center' => $workCenter,
        'routing' => $routing,
        'operation' => $operation,
    ];
}

/**
 * Order + baris material tertaut movement (biaya aktual) dan overhead aktual.
 *
 * Standar: material 20 x 10 = 200, labor 6 jam x 60 = 360, overhead 6 jam x 30 = 180 (total 740).
 *
 * @param  array<string, mixed>  $workspace
 */
function t6bVarianceOrder(array $workspace, array $overrides = [], array $itemOverrides = []): ProductionOrder
{
    $order = ProductionOrder::query()->create([
        'order_number' => 'PRD-2026-' . strtoupper(substr(uniqid(), -8)),
        'product_id' => $workspace['finished']->id,
        'branch_id' => $workspace['branch']->id,
        'company_id' => $workspace['company']->id,
        'bom_version_id' => $workspace['version']->id,
        'quantity' => '10.00',
        'quantity_completed' => '10.0000',
        'quantity_scrapped' => '0.0000',
        'unit_id' => $workspace['unit']->id,
        'status' => ProductionOrder::STATUS_COMPLETED,
        'planned_start_date' => '2026-03-05',
        'planned_end_date' => '2026-03-06',
        'actual_start_date' => '2026-03-05',
        'actual_end_date' => '2026-03-06',
        'material_cost' => '555.00',
        'overhead_cost' => '200.00',
        ...$overrides,
    ]);

    $movement = StockMovement::factory()->create(['product_id' => $workspace['material']->id]);

    ProductionOrderItem::query()->create([
        'production_order_id' => $order->id,
        'product_id' => $workspace['material']->id,
        'quantity_planned' => '20.0000',
        'unit_id' => $workspace['unit']->id,
        'quantity_used' => '20.0000',
        'unit_cost' => '12.00',
        'cost' => '240.00',
        'warehouse_id' => null,
        'stock_movement_id' => $movement->id,
        ...$itemOverrides,
    ]);

    return $order;
}

it('computes standard, actual, and variance costs with BCMath', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    $order = t6bVarianceOrder($workspace);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.period.days', 31)
        ->assertJsonPath('data.summary.total_orders', 1)
        ->assertJsonPath('data.summary.unfavorable_orders', 0)
        ->assertJsonPath('data.summary.total_standard_cost', '740.00')
        ->assertJsonPath('data.summary.total_actual_cost', '440.00')
        ->assertJsonPath('data.summary.total_variance', '-300.00')
        ->assertJsonPath('data.summary.variance_pct', '-40.54')
        ->assertJsonPath('data.summary.labor_recorded', false)
        ->assertJsonPath('data.production_orders.0.order_ulid', $order->ulid)
        ->assertJsonPath('data.production_orders.0.order_number', $order->order_number)
        ->assertJsonPath('data.production_orders.0.planned_qty', '10.00')
        ->assertJsonPath('data.production_orders.0.actual_qty', '10.00')
        // Standar: 20 unit bahan x 10.00; 6 jam x 60.00; 6 jam x 30.00.
        ->assertJsonPath('data.production_orders.0.standard_material_cost', '200.00')
        ->assertJsonPath('data.production_orders.0.standard_labor_cost', '360.00')
        ->assertJsonPath('data.production_orders.0.standard_overhead_cost', '180.00')
        ->assertJsonPath('data.production_orders.0.standard_total_cost', '740.00')
        // Aktual material dari movement 240.00; labor aktual 0; overhead tercatat 200.00.
        ->assertJsonPath('data.production_orders.0.actual_material_cost', '240.00')
        ->assertJsonPath('data.production_orders.0.actual_labor_cost', '0.00')
        ->assertJsonPath('data.production_orders.0.actual_overhead_cost', '200.00')
        ->assertJsonPath('data.production_orders.0.actual_total_cost', '440.00')
        ->assertJsonPath('data.production_orders.0.material_variance', '40.00')
        ->assertJsonPath('data.production_orders.0.labor_variance', '-360.00')
        ->assertJsonPath('data.production_orders.0.overhead_variance', '20.00')
        ->assertJsonPath('data.production_orders.0.total_variance', '-300.00')
        ->assertJsonPath('data.production_orders.0.is_unfavorable', false);
});

it('flags an order as unfavorable when actual cost exceeds standard', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    t6bVarianceOrder($workspace, [], ['unit_cost' => '35.00', 'cost' => '700.00']);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.production_orders.0.actual_material_cost', '700.00')
        ->assertJsonPath('data.production_orders.0.material_variance', '500.00')
        ->assertJsonPath('data.production_orders.0.total_variance', '160.00')
        ->assertJsonPath('data.production_orders.0.is_unfavorable', true)
        ->assertJsonPath('data.summary.unfavorable_orders', 1)
        ->assertJsonPath('data.summary.total_variance', '160.00')
        ->assertJsonPath('data.summary.variance_pct', '21.62');
});

it('filters orders by planned start date range', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    t6bVarianceOrder($workspace);
    t6bVarianceOrder($workspace, ['planned_start_date' => '2026-05-10']);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1);

    getJson('/api/manufacturing/production-cost-variance?start_date=2026-05-01&end_date=2026-05-31')->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1)
        ->assertJsonPath('data.production_orders.0.planned_qty', '10.00');
});

it('includes completed and in-progress orders but excludes cancelled and draft orders', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    t6bVarianceOrder($workspace);
    t6bVarianceOrder($workspace, ['status' => ProductionOrder::STATUS_IN_PROGRESS, 'quantity_completed' => '4.0000']);
    t6bVarianceOrder($workspace, ['status' => ProductionOrder::STATUS_CANCELLED]);
    t6bVarianceOrder($workspace, ['status' => ProductionOrder::STATUS_DRAFT]);

    $response = getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk();

    $response->assertJsonPath('data.summary.total_orders', 2)
        ->assertJsonPath('data.production_orders.0.status', ProductionOrder::STATUS_COMPLETED)
        ->assertJsonPath('data.production_orders.1.status', ProductionOrder::STATUS_IN_PROGRESS)
        ->assertJsonPath('data.production_orders.1.actual_qty', '4.00');
});

it('scopes results per company and exposes zero existence oracle for foreign orders', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    $order = t6bVarianceOrder($workspace);

    $foreignCompany = Company::factory()->create(['is_default' => false]);
    $foreign = t6bVarianceWorkspace($foreignCompany);
    $foreignOrder = t6bVarianceOrder($foreign, ['planned_start_date' => '2026-03-06']);

    // Order aktif = perusahaan default; order asing tidak pernah tampil.
    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1)
        ->assertJsonPath('data.production_orders.0.order_ulid', $order->ulid);

    // Filter order asing -> hasil kosong seragam, bukan 403/422.
    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD . '&production_order_id=' . $foreignOrder->id)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 0)
        ->assertJsonPath('data.summary.total_standard_cost', '0.00')
        ->assertJsonPath('data.production_orders', []);

    // Filter order milik sendiri tetap bekerja.
    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD . '&production_order_id=' . $order->id)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1);
});

it('scopes results by branch and returns empty for foreign branch filters', function () {
    t6bVarianceActor();
    $workspace = t6bVarianceWorkspace();
    $order = t6bVarianceOrder($workspace);

    $otherBranch = Branch::factory()->create(['company_id' => $workspace['company']->id]);
    $other = t6bVarianceWorkspace($workspace['company'], $otherBranch);
    t6bVarianceOrder($other, ['planned_start_date' => '2026-03-07']);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 2);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD . '&branch_id=' . $workspace['branch']->id)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1)
        ->assertJsonPath('data.production_orders.0.order_ulid', $order->ulid);

    $foreignBranch = Branch::factory()->create(['company_id' => Company::factory()->create(['is_default' => false])->id]);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD . '&branch_id=' . $foreignBranch->id)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 0)
        ->assertJsonPath('data.production_orders', []);
});

it('forces branch-scoped users to their own branch', function () {
    $user = createTestUserWithPermissions(['production_cost_variance_report']);
    $workspace = t6bVarianceWorkspace();
    $order = t6bVarianceOrder($workspace);

    $other = t6bVarianceWorkspace($workspace['company']);
    t6bVarianceOrder($other, ['planned_start_date' => '2026-03-08']);

    $user->employee->update(['branch_id' => $workspace['branch']->id]);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'branch_id' => $workspace['branch']->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user->fresh(), ['*']);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)->assertOk()
        ->assertJsonPath('data.summary.total_orders', 1)
        ->assertJsonPath('data.production_orders.0.order_ulid', $order->ulid);
});

it('validates date order, range cap, date format, and identifier types', function () {
    t6bVarianceActor();

    getJson('/api/manufacturing/production-cost-variance?start_date=2026-03-31&end_date=2026-03-01')->assertStatus(422);
    getJson('/api/manufacturing/production-cost-variance?start_date=2025-01-01&end_date=2026-03-31')->assertStatus(422);
    getJson('/api/manufacturing/production-cost-variance?start_date=2026-03-01&end_date=2026-03-31&production_order_id=0')->assertStatus(422);
    getJson('/api/manufacturing/production-cost-variance?start_date=2026-03-01&end_date=2026-03-31&branch_id=abc')->assertStatus(422);
    getJson('/api/manufacturing/production-cost-variance?start_date=03-01-2026&end_date=2026-03-31')->assertStatus(422);
});

it('requires the production cost variance report permission', function () {
    t6bVarianceActor([]);

    getJson('/api/manufacturing/production-cost-variance?' . T6B_VARIANCE_PERIOD)
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
});

it('registers the permission migration and catalog entry', function () {
    expect(Permission::query()->where('name', 'production_cost_variance_report')->exists())->toBeTrue();

    $permission = Permission::query()->where('name', 'production_cost_variance_report')->firstOrFail();

    expect($permission->display_name)->toBe('Production Cost Variance Report')
        ->and($permission->parent_id)->toBeNull();
});

/**
 * @return array{version: CoaVersion, material: Account, labor: Account, overhead: Account, group: Account}
 */
function t6bVarianceAccounts(): array
{
    seed(CoaSeeder::class);

    $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    $account = fn (string $code): Account => Account::query()
        ->where('coa_version_id', $version->id)
        ->where('code', $code)
        ->firstOrFail();

    return [
        'version' => $version,
        'material' => $account('51410'),
        'labor' => $account('51420'),
        'overhead' => $account('51430'),
        'group' => $account('51400'),
    ];
}

describe('COA varians biaya produksi', function () {
    it('places variance leaves under a new group parent, not under an active leaf', function () {
        $coa = t6bVarianceAccounts();

        expect($coa['group']->parent->code)->toBe('50000')
            ->and($coa['group']->type)->toBe('expense')
            ->and($coa['group']->normal_balance)->toBe('debit');

        foreach ([$coa['material'], $coa['labor'], $coa['overhead']] as $leaf) {
            expect($leaf->parent_id)->toBe($coa['group']->id)
                ->and($leaf->parent->code)->toBe('51400')
                ->and($leaf->level)->toBe(3)
                ->and($leaf->type)->toBe('expense')
                // Bukan menempel pada daun aktif lama 51000/52000 maupun akun 51200.
                ->and($leaf->parent->code)->not->toBeIn(['51000', '52000', '51200']);
        }

        // Grup baru benar-benar grup (punya anak), sedangkan daun tidak punya anak.
        expect($coa['group']->children()->count())->toBe(3)
            ->and($coa['material']->children()->count())->toBe(0)
            ->and($coa['labor']->children()->count())->toBe(0)
            ->and($coa['overhead']->children()->count())->toBe(0);
    });

    it('keeps a sample posting to the new leaves balanced', function () {
        t6bVarianceActor();
        $workspace = t6bVarianceWorkspace();
        $coa = t6bVarianceAccounts();

        $journal = app(CreateJournalEntryAction::class)->execute([
            'entry_date' => '2026-06-15',
            'reference' => 'VAR-SAMPLE',
            'description' => 'Production cost variance sample posting',
            'status' => 'posted',
            'journal_type' => 'system',
            'company_id' => $workspace['company']->id,
            'lines' => [
                ['account_id' => $coa['material']->id, 'debit' => '100.00', 'credit' => '0.00', 'memo' => 'material variance'],
                ['account_id' => $coa['labor']->id, 'debit' => '0.00', 'credit' => '100.00', 'memo' => 'labor variance'],
            ],
        ]);

        $debit = '0.00';
        $credit = '0.00';

        foreach ($journal->lines as $line) {
            $debit = bcadd($debit, (string) $line->debit, 2);
            $credit = bcadd($credit, (string) $line->credit, 2);
        }

        expect($debit)->toBe('100.00')
            ->and($credit)->toBe('100.00')
            ->and($debit)->toBe($credit);
    });
});
