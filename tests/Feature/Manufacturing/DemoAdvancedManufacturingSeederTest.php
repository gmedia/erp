<?php

use App\Actions\Manufacturing\ComputeProductionCostVarianceAction;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\Branch;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\QcLotDisposition;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\SubcontractComponentIssue;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\WorkCenter;
use Database\Seeders\BranchSeeder;
use Database\Seeders\CoaSeeder;
use Database\Seeders\DemoAdvancedManufacturingSeeder;
use Database\Seeders\DemoMasterData;
use Database\Seeders\ManufacturingDemoSeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\UnitSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('manufacturing');

function t6b9dSetup(): void
{
    seed(BranchSeeder::class);
    seed(WarehouseSeeder::class);
    seed(ProductCategorySeeder::class);
    seed(UnitSeeder::class);
    seed(CoaSeeder::class);
    seed(ManufacturingDemoSeeder::class);

    $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->firstOrFail();
    Supplier::factory()->create(['branch_id' => $branch->id]);
}

function t6b9dStockAdjustmentNumber(): string
{
    return sprintf(DemoAdvancedManufacturingSeeder::STOCK_ADJUSTMENT_NUMBER_FORMAT, now()->year);
}

/**
 * @return array<string, int>
 */
function t6b9dCounts(): array
{
    $orderIds = ProductionOrder::query()
        ->whereIn('order_number', ['PRD-2026-0007', 'PRD-2026-0008', 'PRD-2026-0009'])
        ->pluck('id');

    return [
        'work_centers' => WorkCenter::query()->whereIn('code', ['WC-ASSY-01', 'WC-FIN-01', 'WC-BRS-01'])->count(),
        'routings' => BomRouting::query()->whereIn('code', ['RT-BOM-2026-0001', 'RT-BOM-2026-0002', 'RT-BOM-2026-0003'])->count(),
        'routing_operations' => BomRoutingOperation::query()->whereIn('bom_routing_id', BomRouting::query()->whereIn('code', ['RT-BOM-2026-0001', 'RT-BOM-2026-0002', 'RT-BOM-2026-0003'])->pluck('id'))->count(),
        'production_orders' => $orderIds->count(),
        'production_order_items' => ProductionOrderItem::query()->whereIn('production_order_id', $orderIds)->count(),
        'qc_plans' => QcInspectionPlan::query()->whereIn('code', ['QCP-2026-0001', 'QCP-2026-0002'])->count(),
        'qc_inspections' => QcInspection::query()->whereIn('inspection_number', ['QCI-2026-0001', 'QCI-2026-0002', 'QCI-2026-0003', 'QCI-2026-0004', 'QCI-2026-0005'])->count(),
        'product_lots' => ProductLot::query()->whereIn('lot_number', ['LOT-FG-2026-0001', 'LOT-FG-2026-0002'])->count(),
        'qc_dispositions' => QcLotDisposition::query()->count(),
        'subcontract_orders' => SubcontractOrder::query()->where('order_number', DemoAdvancedManufacturingSeeder::SUBCONTRACT_ORDER_NUMBER)->count(),
        'subcontract_orders_total' => SubcontractOrder::query()->whereIn('order_number', ['SCO-2026-0001', 'SCO-2026-0002', 'SCO-2026-0003', 'SCO-2026-0004', 'SCO-2026-0005'])->count(),
        'component_issues' => SubcontractComponentIssue::query()->count(),
        'subcontract_receipts' => GoodsReceipt::query()->whereNotNull('subcontract_order_id')->count(),
        'stock_adjustments' => StockAdjustment::query()->where('adjustment_number', t6b9dStockAdjustmentNumber())->count(),
        'stock_movements' => StockMovement::query()->count(),
        'journal_entries' => JournalEntry::query()->count(),
    ];
}

it('seeder manufaktur lanjutan idempoten dan menjaga neraca saldo', function () {
    t6b9dSetup();

    seed(DemoAdvancedManufacturingSeeder::class);
    $first = t6b9dCounts();

    seed(DemoAdvancedManufacturingSeeder::class);

    expect(t6b9dCounts())->toBe($first)
        ->and($first['work_centers'])->toBe(3)
        ->and($first['routings'])->toBe(3)
        ->and($first['routing_operations'])->toBe(6)
        ->and($first['production_orders'])->toBe(3)
        ->and($first['qc_plans'])->toBe(2)
        ->and($first['qc_inspections'])->toBe(5)
        ->and($first['qc_dispositions'])->toBe(1)
        ->and($first['component_issues'])->toBe(2)
        ->and($first['subcontract_orders'])->toBe(1)
        ->and($first['subcontract_orders_total'])->toBe(5)
        ->and($first['subcontract_receipts'])->toBe(1)
        ->and($first['journal_entries'])->toBeGreaterThanOrEqual(2)
        ->and(QcInspection::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe(collect(QcInspection::STATUSES)->sort()->values()->all())
        ->and(SubcontractOrder::query()->pluck('status')->unique()->sort()->values()->all())
        ->toBe([
            SubcontractOrder::STATUS_CANCELLED,
            SubcontractOrder::STATUS_COMPLETED,
            SubcontractOrder::STATUS_DRAFT,
            SubcontractOrder::STATUS_IN_PROGRESS,
            SubcontractOrder::STATUS_ISSUED,
        ]);

    $unbalanced = JournalEntryLine::query()
        ->selectRaw('journal_entry_id, SUM(debit) as total_debit, SUM(credit) as total_credit')
        ->groupBy('journal_entry_id')
        ->get()
        ->filter(fn ($row): bool => bccomp((string) $row->total_debit, (string) $row->total_credit, 2) !== 0);

    expect($unbalanced)->toHaveCount(0);
});

it('seeder mempertahankan item, operasi tambahan, status terminal, dan hasil inspeksi', function () {
    t6b9dSetup();
    seed(DemoAdvancedManufacturingSeeder::class);

    $order = ProductionOrder::query()->where('order_number', 'PRD-2026-0009')->firstOrFail();
    $itemIds = ProductionOrderItem::query()
        ->where('production_order_id', $order->id)
        ->orderBy('id')
        ->pluck('id')
        ->all();

    seed(DemoAdvancedManufacturingSeeder::class);

    expect(ProductionOrderItem::query()
        ->where('production_order_id', $order->id)
        ->orderBy('id')
        ->pluck('id')
        ->all())->toBe($itemIds);

    $order->forceFill([
        'status' => ProductionOrder::STATUS_COMPLETED,
        'quantity_completed' => '12.0000',
    ])->save();

    $routing = BomRouting::query()->where('code', 'RT-BOM-2026-0001')->firstOrFail();
    $extraOperation = BomRoutingOperation::query()->create([
        'bom_routing_id' => $routing->id,
        'sequence' => 99,
        'work_center_id' => $routing->operations()->firstOrFail()->work_center_id,
        'operation_name' => 'Operasi tambahan pengguna',
        'setup_minutes' => '1.00',
        'run_minutes_per_unit' => '0.1000',
    ]);

    $inspection = QcInspection::query()->where('inspection_number', 'QCI-2026-0003')->firstOrFail();
    $recordedResults = [['label' => 'Pemeriksaan tambahan', 'result' => 'pass', 'notes' => null]];
    $inspection->forceFill([
        'status' => QcInspection::STATUS_PASSED,
        'inspected_at' => now(),
        'results' => $recordedResults,
    ])->save();

    seed(DemoAdvancedManufacturingSeeder::class);

    expect($order->fresh()->status)->toBe(ProductionOrder::STATUS_COMPLETED)
        ->and(ProductionOrderItem::query()
            ->where('production_order_id', $order->id)
            ->orderBy('id')
            ->pluck('id')
            ->all())->toBe($itemIds)
        ->and($extraOperation->fresh())->not->toBeNull()
        ->and($inspection->fresh()->status)->toBe(QcInspection::STATUS_PASSED)
        ->and($inspection->fresh()->results)->toBe($recordedResults);
});

it('seeder menghasilkan varians menguntungkan dan tidak menguntungkan pada bulan berjalan', function () {
    t6b9dSetup();
    seed(DemoAdvancedManufacturingSeeder::class);

    $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->firstOrFail();
    $result = app(ComputeProductionCostVarianceAction::class)->execute(
        (int) $branch->company_id,
        (int) $branch->id,
        null,
        now()->startOfMonth()->toDateString(),
        now()->endOfMonth()->toDateString(),
    );
    $rows = collect($result['production_orders'])->keyBy('order_number');

    expect($rows->has('PRD-2026-0007'))->toBeTrue()
        ->and($rows->has('PRD-2026-0008'))->toBeTrue()
        ->and($rows['PRD-2026-0007']['is_unfavorable'])->toBeFalse()
        ->and($rows['PRD-2026-0008']['is_unfavorable'])->toBeTrue()
        ->and(bccomp((string) $rows['PRD-2026-0007']['total_variance'], '0', 2))->toBe(-1)
        ->and(bccomp((string) $rows['PRD-2026-0008']['total_variance'], '0', 2))->toBe(1);
});

it('seeder mengarantina lot gagal dan menyelesaikan subkontrak dengan jurnal konversi', function () {
    t6b9dSetup();
    seed(DemoAdvancedManufacturingSeeder::class);

    $failedInspection = QcInspection::query()->where('inspection_number', 'QCI-2026-0002')->firstOrFail();
    $failedLot = ProductLot::query()->where('lot_number', 'LOT-FG-2026-0002')->firstOrFail();

    expect($failedInspection->status)->toBe(QcInspection::STATUS_FAILED)
        ->and($failedLot->status)->toBe(ProductLot::STATUS_QUARANTINE)
        ->and(QcLotDisposition::query()->where('product_lot_id', $failedLot->id)->count())->toBe(1);

    $order = SubcontractOrder::query()
        ->where('order_number', DemoAdvancedManufacturingSeeder::SUBCONTRACT_ORDER_NUMBER)
        ->firstOrFail();
    $receipt = GoodsReceipt::query()->where('subcontract_order_id', $order->id)->firstOrFail();

    expect($order->status)->toBe(SubcontractOrder::STATUS_COMPLETED)
        ->and($order->componentIssues()->count())->toBe(2)
        ->and((string) $receipt->subcontract_conversion_cost)->toBe('3250000.00')
        ->and($receipt->journal_entry_id)->not->toBeNull()
        ->and(StockMovement::query()->where('movement_type', 'subcontract_issue')->count())->toBe(2);
});

it('data demo manufaktur lanjutan tidak memuat penanda demo', function () {
    t6b9dSetup();
    seed(DemoAdvancedManufacturingSeeder::class);

    $texts = collect()
        ->merge(WorkCenter::query()->get(['code', 'name', 'description'])->flatMap(fn ($row) => [$row->code, $row->name, $row->description]))
        ->merge(BomRouting::query()->get(['code', 'name', 'notes'])->flatMap(fn ($row) => [$row->code, $row->name, $row->notes]))
        ->merge(BomRoutingOperation::query()->get(['operation_name', 'notes'])->flatMap(fn ($row) => [$row->operation_name, $row->notes]))
        ->merge(ProductionOrder::query()->whereIn('order_number', ['PRD-2026-0007', 'PRD-2026-0008', 'PRD-2026-0009'])->get(['order_number', 'notes'])->flatMap(fn ($row) => [$row->order_number, $row->notes]))
        ->merge(QcInspectionPlan::query()->get(['code', 'name', 'notes'])->flatMap(fn ($row) => [$row->code, $row->name, $row->notes]))
        ->merge(QcInspectionPlan::query()->pluck('criteria')->map(fn ($criteria) => json_encode($criteria)))
        ->merge(QcInspection::query()->get(['inspection_number', 'notes'])->flatMap(fn ($row) => [$row->inspection_number, $row->notes]))
        ->merge(QcInspection::query()->pluck('results')->map(fn ($results) => json_encode($results)))
        ->merge(SubcontractOrder::query()->get(['order_number', 'notes'])->flatMap(fn ($row) => [$row->order_number, $row->notes]))
        ->merge(StockAdjustment::query()->where('adjustment_number', t6b9dStockAdjustmentNumber())->get(['adjustment_number', 'notes'])->flatMap(fn ($row) => [$row->adjustment_number, $row->notes]))
        ->merge(ProductLot::query()->whereIn('lot_number', ['LOT-FG-2026-0001', 'LOT-FG-2026-0002'])->get(['lot_number', 'notes'])->flatMap(fn ($row) => [$row->lot_number, $row->notes]))
        ->filter()
        ->implode(' | ');

    expect($texts)->not->toBeEmpty();

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $marker) {
        expect(mb_strtolower($texts))->not->toContain($marker);
    }
});
