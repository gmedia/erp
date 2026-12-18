<?php

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Department;
use App\Models\DocumentLotAllocation;
use App\Models\Employment;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionOrderOutput;
use App\Models\ProductLot;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\Warehouse;
use App\Services\Manufacturing\JointCostAllocationService;
use App\Services\StockPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('manufacturing');

const MFG_OUTPUT_PERMISSIONS = [
    'bom', 'bom.edit',
    'production_order', 'production_order.edit', 'production_order.consume', 'production_order.complete', 'production_order.reverse',
];

/**
 * @return array<string, mixed>
 */
function mfgOutputsWorld(array $permissions = MFG_OUTPUT_PERMISSIONS): array
{
    $coa = createAccountingControlFixture();
    $accounts = ['11300' => Account::query()->where('coa_version_id', $coa->id)->where('code', '11300')->firstOrFail()];

    $definitions = [
        '11320' => ['Work in Process Inventory', 'asset', 'debit', 'manufacturing_wip_account_id'],
        '51100' => ['Manufacturing Overhead Applied', 'expense', 'debit', 'manufacturing_overhead_applied_account_id'],
        '51200' => ['Production Cost Variance', 'expense', 'debit', 'manufacturing_variance_account_id'],
    ];

    foreach ($definitions as $code => [$name, $type, $normal, $setting]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $normal,
            'is_active' => true,
        ]);
        Setting::set($setting, (string) $accounts[$code]->id);
    }

    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return [
        'coa' => $coa,
        'branch' => $branch,
        'company' => Company::query()->findOrFail($branch->company_id),
        'user' => $user,
        'source' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'target' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'accounts' => $accounts,
        'department' => Department::factory()->create(),
    ];
}

function mfgOutputsStock(Product $product, Warehouse $warehouse, string $quantity, string $unitCost): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'adjustment_in',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'unit_cost' => $unitCost,
        'moved_at' => now()->subDay()->startOfDay(),
        'reference_type' => null,
        'reference_id' => null,
        'source_line_id' => null,
    ]);

    app(StockPostingService::class)->rebuildBalances([[$product->id, $warehouse->id]]);
}

function mfgOutputsBalance(Product $product, Warehouse $warehouse): string
{
    return bcadd((string) StockMovement::query()
        ->where('product_id', $product->id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')
        ->orderByDesc('id')
        ->value('balance_after'), '0', 2);
}

/**
 * @param  array<string, mixed>  $world
 * @param  list<array{0: Product, 1: string}>  $materials
 * @param  array<string, mixed>  $overrides
 */
function mfgOutputsOrder(array $world, array $materials, array $overrides = []): ProductionOrder
{
    $order = ProductionOrder::factory()->create([
        'product_id' => Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => 'none'])->id,
        'branch_id' => $world['branch']->id,
        'company_id' => $world['branch']->company_id,
        'source_warehouse_id' => $world['source']->id,
        'target_warehouse_id' => $world['target']->id,
        'department_id' => $world['department']->id,
        'status' => 'released',
        'quantity' => '10',
        'created_by' => $world['user']->id,
        'actual_start_date' => null,
        'actual_end_date' => null,
        'total_cost' => 0,
        'material_cost' => 0,
        ...$overrides,
    ]);

    foreach ($materials as [$product, $planned]) {
        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity_planned' => $planned,
            'quantity_used' => 0,
            'unit_cost' => 0,
            'cost' => 0,
            'warehouse_id' => null,
        ]);
    }

    return $order;
}

/**
 * @return array{debit: string, credit: string}
 */
function mfgOutputsJournalTotals(int $journalEntryId): array
{
    $lines = JournalEntry::query()->findOrFail($journalEntryId)->lines;

    return [
        'debit' => $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00'),
        'credit' => $lines->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->credit, 2), '0.00'),
    ];
}

function mfgOutputsAccountNet(ProductionOrder $order, Account $account): string
{
    $net = '0.00';

    foreach (JournalEntry::query()->where('source_type', ProductionOrder::class)->where('source_id', $order->id)->with('lines')->get() as $journal) {
        foreach ($journal->lines->where('account_id', $account->id) as $line) {
            $net = bcsub(bcadd($net, (string) $line->debit, 2), (string) $line->credit, 2);
        }
    }

    return $net;
}

function mfgOutputsApiError(callable $callback): ApiErrorException
{
    try {
        $callback();
    } catch (ApiErrorException $e) {
        return $e;
    }

    throw new RuntimeException('Expected ApiErrorException was not thrown.');
}

describe('JointCostAllocationService', function () {
    test('NRV: by-product dikreditkan NRV lalu sisa pool dialokasikan ke primary dan co-product', function () {
        $result = app(JointCostAllocationService::class)->allocate('1000.00', [
            ['key' => 'p', 'output_role' => 'primary', 'actual_good_qty' => '10', 'allocation_method' => 'nrv', 'estimated_selling_price' => '120', 'separable_further_cost' => '20'],
            ['key' => 'c', 'output_role' => 'co_product', 'actual_good_qty' => '5', 'allocation_method' => 'nrv', 'estimated_selling_price' => '80', 'separable_further_cost' => '0'],
            ['key' => 'b', 'output_role' => 'by_product', 'actual_good_qty' => '2', 'allocation_method' => 'by_product_credit', 'estimated_selling_price' => '30', 'separable_further_cost' => '5'],
        ]);

        expect($result[0]['allocated_total_cost'])->toBe('678.57')
            ->and($result[0]['allocated_unit_cost'])->toBe('67.857000')
            ->and($result[1]['allocated_total_cost'])->toBe('271.43')
            ->and($result[1]['allocated_unit_cost'])->toBe('54.286000')
            ->and($result[2]['by_product_credit'])->toBe('50.00')
            ->and($result[2]['allocated_total_cost'])->toBe('50.00')
            ->and($result[2]['allocated_unit_cost'])->toBe('25.000000')
            ->and(bcadd(bcadd($result[0]['allocated_total_cost'], $result[1]['allocated_total_cost'], 2), $result[2]['allocated_total_cost'], 2))->toBe('1000.00');
    });

    test('selisih pembulatan sen diserap primary pertama ber-yield sehingga total tepat sama dengan pool', function () {
        $result = app(JointCostAllocationService::class)->allocate('100.00', [
            ['key' => 'p', 'output_role' => 'primary', 'actual_good_qty' => '1', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
            ['key' => 'c1', 'output_role' => 'co_product', 'actual_good_qty' => '1', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
            ['key' => 'c2', 'output_role' => 'co_product', 'actual_good_qty' => '1', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
        ]);

        expect($result[0]['allocated_total_cost'])->toBe('33.34')
            ->and($result[1]['allocated_total_cost'])->toBe('33.33')
            ->and($result[2]['allocated_total_cost'])->toBe('33.33')
            ->and(bcadd(bcadd($result[0]['allocated_total_cost'], $result[1]['allocated_total_cost'], 2), $result[2]['allocated_total_cost'], 2))->toBe('100.00');
    });

    test('tanpa primary ber-yield, selisih diserap co-product dengan alokasi terbesar', function () {
        $result = app(JointCostAllocationService::class)->allocate('10.01', [
            ['key' => 'p', 'output_role' => 'primary', 'actual_good_qty' => '0', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
            ['key' => 'c1', 'output_role' => 'co_product', 'actual_good_qty' => '1', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
            ['key' => 'c2', 'output_role' => 'co_product', 'actual_good_qty' => '1', 'allocation_method' => 'nrv', 'estimated_selling_price' => '100'],
        ]);

        expect($result[0]['allocated_total_cost'])->toBe('0.00')
            ->and($result[1]['allocated_total_cost'])->toBe('5.00')
            ->and($result[2]['allocated_total_cost'])->toBe('5.01')
            ->and(bcadd(bcadd($result[0]['allocated_total_cost'], $result[1]['allocated_total_cost'], 2), $result[2]['allocated_total_cost'], 2))->toBe('10.01');
    });

    test('metode weight mengalokasikan pool proporsional kuantitas x faktor bobot fisik', function () {
        $result = app(JointCostAllocationService::class)->allocate('300.00', [
            ['output_role' => 'primary', 'actual_good_qty' => '10', 'allocation_method' => 'weight', 'physical_weight_factor' => '2'],
            ['output_role' => 'co_product', 'actual_good_qty' => '5', 'allocation_method' => 'weight', 'physical_weight_factor' => '4'],
        ]);

        expect($result[0]['allocated_total_cost'])->toBe('150.00')
            ->and($result[0]['allocated_unit_cost'])->toBe('15.000000')
            ->and($result[1]['allocated_total_cost'])->toBe('150.00')
            ->and($result[1]['allocated_unit_cost'])->toBe('30.000000');
    });

    test('metode fixed_percent mengalokasikan sesuai persentase dan menolak jumlah selain 100', function () {
        $service = app(JointCostAllocationService::class);

        $result = $service->allocate('500.00', [
            ['output_role' => 'primary', 'actual_good_qty' => '10', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '60'],
            ['output_role' => 'co_product', 'actual_good_qty' => '10', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '40'],
        ]);

        expect($result[0]['allocated_total_cost'])->toBe('300.00')
            ->and($result[1]['allocated_total_cost'])->toBe('200.00');

        $error = mfgOutputsApiError(fn () => $service->allocate('500.00', [
            ['output_role' => 'primary', 'actual_good_qty' => '10', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '60'],
            ['output_role' => 'co_product', 'actual_good_qty' => '10', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '30'],
        ]));

        expect($error->getStatusCode())->toBe(422)
            ->and($error->errorCode)->toBe('manufacturing.invalid_output_allocation_sum');
    });

    test('menolak kredit by-product melebihi pool biaya bersama', function () {
        $error = mfgOutputsApiError(fn () => app(JointCostAllocationService::class)->allocate('100.00', [
            ['output_role' => 'by_product', 'actual_good_qty' => '10', 'allocation_method' => 'by_product_credit', 'estimated_selling_price' => '20'],
        ]));

        expect($error->getStatusCode())->toBe(422)
            ->and($error->errorCode)->toBe('manufacturing.by_product_exceeds_joint_pool');
    });

    test('menolak total yield nol dan tidak ada primary/co-product aktif saat sisa pool positif', function () {
        $service = app(JointCostAllocationService::class);

        $zeroYield = mfgOutputsApiError(fn () => $service->allocate('100.00', [
            ['output_role' => 'primary', 'actual_good_qty' => '0', 'allocation_method' => 'nrv', 'estimated_selling_price' => '10'],
            ['output_role' => 'co_product', 'actual_good_qty' => '0', 'allocation_method' => 'nrv', 'estimated_selling_price' => '10'],
        ]));

        expect($zeroYield->getStatusCode())->toBe(422)
            ->and($zeroYield->errorCode)->toBe('manufacturing.zero_total_output_yield');

        $noPrimary = mfgOutputsApiError(fn () => $service->allocate('100.00', [
            ['output_role' => 'by_product', 'actual_good_qty' => '2', 'allocation_method' => 'by_product_credit', 'estimated_selling_price' => '10'],
        ]));

        expect($noPrimary->getStatusCode())->toBe(422)
            ->and($noPrimary->errorCode)->toBe('manufacturing.zero_total_output_yield');
    });
});

describe('Complete multi-output', function () {
    test('membuat movement & alokasi lot terpisah per output serta jurnal seimbang dengan varians pembulatan', function () {
        $world = mfgOutputsWorld();
        $material = Product::factory()->create(['type' => 'raw_material', 'tracking_mode' => 'none', 'cost' => '10.00']);
        mfgOutputsStock($material, $world['source'], '50', '10.00');
        $order = mfgOutputsOrder($world, [[$material, '10']]);
        $today = now()->toDateString();

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        $primary = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => Product::TRACKING_LOT, 'branch_id' => $world['branch']->id]);
        $co1 = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => Product::TRACKING_LOT, 'branch_id' => $world['branch']->id]);
        $co2 = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => 'none', 'branch_id' => $world['branch']->id]);

        $sync = putJson("/api/manufacturing-outputs/production-orders/{$order->ulid}", [
            'outputs' => [
                ['product_id' => $primary->id, 'output_role' => 'primary', 'allocation_method' => 'nrv', 'planned_qty' => '3', 'actual_good_qty' => '3', 'estimated_selling_price' => '100', 'separable_further_cost' => '0', 'lot_code' => 'FG-PRI-001'],
                ['product_id' => $co1->id, 'output_role' => 'co_product', 'allocation_method' => 'nrv', 'planned_qty' => '3', 'actual_good_qty' => '3', 'estimated_selling_price' => '100', 'separable_further_cost' => '0', 'lot_code' => 'FG-CO-001'],
                ['product_id' => $co2->id, 'output_role' => 'co_product', 'allocation_method' => 'nrv', 'planned_qty' => '3', 'actual_good_qty' => '3', 'estimated_selling_price' => '100', 'separable_further_cost' => '0'],
            ],
        ])->assertOk();

        expect($sync->json('data'))->toHaveCount(3);

        $preview = postJson("/api/manufacturing-outputs/production-orders/{$order->ulid}/preview-allocation", [
            'overhead_cost' => '0.00',
        ])->assertOk();

        expect($preview->json('total_joint_pool'))->toBe('100.00')
            ->and($preview->json('data.0.allocated_total_cost'))->toBe('33.34')
            ->and($preview->json('data.1.allocated_total_cost'))->toBe('33.33')
            ->and($preview->json('data.2.allocated_total_cost'))->toBe('33.33');

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => $today,
            'quantity_completed' => '9',
            'overhead_cost' => '0.00',
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $order->refresh();
        $outputs = ProductionOrderOutput::query()->where('production_order_id', $order->id)->orderBy('id')->get();

        expect($outputs->pluck('allocated_total_cost')->map(fn ($v): string => (string) $v)->all())
            ->toBe(['33.34', '33.33', '33.33'])
            ->and($outputs->pluck('allocated_unit_cost')->map(fn ($v): string => (string) $v)->all())
            ->toBe(['11.113333', '11.110000', '11.110000'])
            ->and((string) $order->quantity_completed)->toBe('9.0000');

        $movements = StockMovement::query()
            ->where('reference_type', ProductionOrder::class)
            ->where('reference_id', $order->id)
            ->where('movement_type', 'production_output')
            ->orderBy('source_line_id')
            ->get();

        expect($movements)->toHaveCount(3)
            ->and($movements->pluck('source_line_id')->map(fn ($v): int => (int) $v)->all())
            ->toBe($outputs->pluck('id')->map(fn ($v): int => (int) $v)->all())
            ->and($movements->pluck('product_id')->unique()->count())->toBe(3)
            ->and($movements->pluck('quantity_in')->map(fn ($v): string => (string) $v)->all())->toBe(['3.00', '3.00', '3.00'])
            ->and($movements->pluck('unit_cost')->map(fn ($v): string => (string) $v)->all())->toBe(['11.11', '11.11', '11.11']);

        $movementValueSum = $movements->reduce(
            fn (string $carry, StockMovement $movement): string => bcadd($carry, bcmul((string) $movement->quantity_in, (string) $movement->unit_cost, 2), 2),
            '0.00',
        );

        expect($movementValueSum)->toBe('99.99');

        $allocations = DocumentLotAllocation::query()
            ->where('document_item_type', 'production_order_outputs')
            ->whereIn('document_item_id', $outputs->pluck('id'))
            ->orderBy('document_item_id')
            ->get();

        expect($allocations)->toHaveCount(2)
            ->and($allocations->pluck('lot_number')->sort()->values()->all())->toBe(['FG-CO-001', 'FG-PRI-001'])
            ->and($allocations->pluck('quantity')->map(fn ($v): string => (string) $v)->all())->toBe(['3.00', '3.00']);

        $primaryLot = ProductLot::query()->where('product_id', $primary->id)->where('lot_number', 'FG-PRI-001')->firstOrFail();
        $coLot = ProductLot::query()->where('product_id', $co1->id)->where('lot_number', 'FG-CO-001')->firstOrFail();

        expect((string) $primaryLot->qty_on_hand)->toBe('3.00')
            ->and((string) $coLot->qty_on_hand)->toBe('3.00')
            ->and(StockMovementLot::query()->where('stock_movement_id', $movements[0]->id)->count())->toBe(1)
            ->and(StockMovementLot::query()->where('stock_movement_id', $movements[1]->id)->count())->toBe(1)
            ->and(StockMovementLot::query()->where('stock_movement_id', $movements[2]->id)->count())->toBe(0);

        expect(mfgOutputsBalance($primary, $world['target']))->toBe('3.00')
            ->and(mfgOutputsBalance($co1, $world['target']))->toBe('3.00')
            ->and(mfgOutputsBalance($co2, $world['target']))->toBe('3.00');

        $completionJournalId = (int) $order->completion_journal_entry_id;
        $totals = mfgOutputsJournalTotals($completionJournalId);
        $inventoryDebit = JournalEntry::query()->findOrFail($completionJournalId)->lines
            ->where('account_id', $world['accounts']['11300']->id)
            ->reduce(fn (string $carry, $line): string => bcadd($carry, (string) $line->debit, 2), '0.00');

        expect($totals['debit'])->toBe('100.00')
            ->and($totals['credit'])->toBe('100.00')
            ->and($inventoryDebit)->toBe($movementValueSum)
            ->and((string) $order->variance_cost)->toBe('0.01')
            ->and((string) $order->total_cost)->toBe('100.00')
            ->and(mfgOutputsAccountNet($order, $world['accounts']['11300']))->toBe('-0.01')
            ->and(mfgOutputsAccountNet($order, $world['accounts']['11320']))->toBe('0.00')
            ->and(mfgOutputsAccountNet($order, $world['accounts']['51200']))->toBe('0.01');
    });
});

describe('REST output endpoints', function () {
    test('BOM version outputs dapat disinkronkan dan dibaca dengan ULID', function () {
        $world = mfgOutputsWorld();
        $finished = Product::factory()->create(['type' => 'finished_good', 'branch_id' => $world['branch']->id]);
        $header = BomHeader::factory()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'finished_product_id' => $finished->id,
        ]);
        $version = BomVersion::factory()->create(['bom_header_id' => $header->id, 'status' => BomVersion::STATUS_ACTIVE]);

        $primary = Product::factory()->create(['branch_id' => $world['branch']->id]);
        $co = Product::factory()->create(['branch_id' => $world['branch']->id]);
        $by = Product::factory()->create(['branch_id' => $world['branch']->id]);

        $response = putJson("/api/manufacturing-outputs/bom-versions/{$version->ulid}", [
            'outputs' => [
                ['product_id' => $primary->id, 'output_role' => 'primary', 'yield_quantity' => '10', 'allocation_method' => 'nrv', 'estimated_selling_price' => '120', 'separable_further_cost' => '20'],
                ['product_id' => $co->id, 'output_role' => 'co_product', 'yield_quantity' => '5', 'allocation_method' => 'weight', 'physical_weight_factor' => '2'],
                ['product_id' => $by->id, 'output_role' => 'by_product', 'yield_quantity' => '2', 'allocation_method' => 'by_product_credit', 'estimated_selling_price' => '30', 'separable_further_cost' => '5'],
            ],
        ])->assertOk();

        expect($response->json('data'))->toHaveCount(3)
            ->and($response->json('data.0.output_role'))->toBe('primary')
            ->and($response->json('data.0.yield_quantity'))->toBe('10.0000')
            ->and($response->json('data.2.output_role'))->toBe('by_product')
            ->and($response->json('data.2.ulid'))->toHaveLength(26);

        $listed = getJson("/api/manufacturing-outputs/bom-versions/{$version->ulid}")->assertOk();

        expect($listed->json('data'))->toHaveCount(3)
            ->and($listed->json('data.1.allocation_method'))->toBe('weight')
            ->and($listed->json('data.1.physical_weight_factor'))->toBe('2.0000');
    });

    test('endpoint output BOM dan order menolak record perusahaan lain dengan 403', function () {
        $world = mfgOutputsWorld();
        $foreignCompany = Company::factory()->create();
        $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);

        $foreignHeader = BomHeader::factory()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'finished_product_id' => Product::factory()->create(['type' => 'finished_good', 'branch_id' => $foreignBranch->id])->id,
        ]);
        $foreignVersion = BomVersion::factory()->create(['bom_header_id' => $foreignHeader->id]);
        $foreignOrder = ProductionOrder::factory()->create([
            'company_id' => $foreignCompany->id,
            'branch_id' => $foreignBranch->id,
            'status' => 'in_progress',
        ]);

        getJson("/api/manufacturing-outputs/bom-versions/{$foreignVersion->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/manufacturing-outputs/bom-versions/{$foreignVersion->ulid}", ['outputs' => []])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson("/api/manufacturing-outputs/production-orders/{$foreignOrder->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/manufacturing-outputs/production-orders/{$foreignOrder->ulid}", ['outputs' => []])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/manufacturing-outputs/production-orders/{$foreignOrder->ulid}/preview-allocation", [])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    test('preview allocation mengembalikan 422 kode galat domain untuk input alokasi tidak valid', function () {
        $world = mfgOutputsWorld();
        $order = mfgOutputsOrder($world, [], ['status' => 'in_progress', 'material_cost' => '100.00', 'actual_start_date' => now()->toDateString()]);

        postJson("/api/manufacturing-outputs/production-orders/{$order->ulid}/preview-allocation", [
            'overhead_cost' => '0.00',
            'outputs' => [
                ['output_role' => 'primary', 'actual_good_qty' => '1', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '60'],
                ['output_role' => 'co_product', 'actual_good_qty' => '1', 'allocation_method' => 'fixed_percent', 'allocation_percent' => '30'],
            ],
        ])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.invalid_output_allocation_sum');

        postJson("/api/manufacturing-outputs/production-orders/{$order->ulid}/preview-allocation", [
            'outputs' => [
                ['output_role' => 'by_product', 'actual_good_qty' => '10', 'allocation_method' => 'by_product_credit', 'estimated_selling_price' => '20'],
            ],
        ])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.by_product_exceeds_joint_pool');

        postJson("/api/manufacturing-outputs/production-orders/{$order->ulid}/preview-allocation", [
            'outputs' => [
                ['output_role' => 'primary', 'actual_good_qty' => '0', 'allocation_method' => 'nrv', 'estimated_selling_price' => '10'],
            ],
        ])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.zero_total_output_yield');
    });

    test('order outputs dapat disinkronkan lalu dibaca kembali lewat endpoint ULID', function () {
        $world = mfgOutputsWorld();
        $order = mfgOutputsOrder($world, [], ['status' => 'in_progress', 'material_cost' => '200.00', 'actual_start_date' => now()->toDateString()]);
        $primary = Product::factory()->create(['branch_id' => $world['branch']->id]);
        $co = Product::factory()->create(['branch_id' => $world['branch']->id]);

        $saved = putJson("/api/manufacturing-outputs/production-orders/{$order->ulid}", [
            'outputs' => [
                ['product_id' => $primary->id, 'output_role' => 'primary', 'allocation_method' => 'nrv', 'planned_qty' => '10', 'actual_good_qty' => '8', 'estimated_selling_price' => '50', 'separable_further_cost' => '10', 'lot_code' => 'LOT-P'],
                ['product_id' => $co->id, 'output_role' => 'co_product', 'allocation_method' => 'weight', 'planned_qty' => '4', 'actual_good_qty' => '4', 'physical_weight_factor' => '2'],
            ],
        ])->assertOk();

        expect($saved->json('data'))->toHaveCount(2)
            ->and($saved->json('data.0.actual_good_qty'))->toBe('8.0000')
            ->and($saved->json('data.0.lot_code'))->toBe('LOT-P');

        $listed = getJson("/api/manufacturing-outputs/production-orders/{$order->ulid}")->assertOk();

        expect($listed->json('data'))->toHaveCount(2)
            ->and($listed->json('data.1.output_role'))->toBe('co_product')
            ->and($listed->json('data.1.physical_weight_factor'))->toBe('2.0000');
    });
});
