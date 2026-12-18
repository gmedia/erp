<?php

use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BomVersionOutput;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionOrderOutput;
use Database\Seeders\BranchSeeder;
use Database\Seeders\ManufacturingDemoSeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\UnitSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('manufacturing');

function processMfgOutputsSeeder(): Seeder
{
    $seeder = require database_path('seeders/demo/process-mfg-outputs.php');

    if (! $seeder instanceof Seeder) {
        throw new RuntimeException('Seeder demo output proses manufaktur harus mengembalikan instance Seeder.');
    }

    return $seeder;
}

function processMfgOutputsSetup(): void
{
    seed(BranchSeeder::class);
    seed(WarehouseSeeder::class);
    seed(ProductCategorySeeder::class);
    seed(UnitSeeder::class);
    seed(ManufacturingDemoSeeder::class);
}

/**
 * @return array<string, int>
 */
function processMfgOutputsCounts(): array
{
    $orderScope = fn ($query) => $query->where('order_number', 'PRD-2026-0010');

    return [
        'products' => Product::query()->whereIn('code', ['RM-PO-201', 'FG-PO-201', 'FG-PO-202', 'FG-PO-203'])->count(),
        'bom_headers' => BomHeader::query()->where('code', 'BOM-2026-0003')->count(),
        'bom_versions' => BomVersion::query()->whereHas('header', fn ($query) => $query->where('code', 'BOM-2026-0003'))->count(),
        'bom_outputs' => BomVersionOutput::query()->whereHas('bomVersion.header', fn ($query) => $query->where('code', 'BOM-2026-0003'))->count(),
        'orders' => ProductionOrder::query()->where($orderScope)->count(),
        'order_items' => ProductionOrderItem::query()->whereHas('productionOrder', $orderScope)->count(),
        'order_outputs' => ProductionOrderOutput::query()->whereHas('productionOrder', $orderScope)->count(),
        'all_orders' => ProductionOrder::query()->count(),
        'all_order_outputs' => ProductionOrderOutput::query()->count(),
    ];
}

test('seeder output proses manufaktur berupa anonymous Seeder dan idempoten', function () {
    processMfgOutputsSetup();
    $seeder = processMfgOutputsSeeder();

    expect((new ReflectionClass($seeder))->isAnonymous())->toBeTrue();

    $seeder->run();
    $first = processMfgOutputsCounts();

    expect($first)->toMatchArray([
        'products' => 4,
        'bom_headers' => 1,
        'bom_versions' => 1,
        'bom_outputs' => 3,
        'orders' => 1,
        'order_items' => 1,
        'order_outputs' => 3,
    ]);

    $seeder->run();

    expect(processMfgOutputsCounts())->toBe($first);
});

test('seeder mengisi BOM multi-output dan output produksi aktual yang valid tanpa mengganggu order single-output', function () {
    processMfgOutputsSetup();

    $existingOrders = ProductionOrder::query()->orderBy('id')->pluck('id', 'order_number')->all();
    $existingOutputCount = ProductionOrderOutput::query()->count();

    processMfgOutputsSeeder()->run();

    $version = BomVersion::query()
        ->whereHas('header', fn ($query) => $query->where('code', 'BOM-2026-0003'))
        ->with('header')
        ->firstOrFail();
    $order = ProductionOrder::query()->where('order_number', 'PRD-2026-0010')->firstOrFail();

    expect($version->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($version->header->finished_product_id)->toBe(Product::query()->where('code', 'FG-PO-201')->value('id'))
        ->and($version->standard_batch_size)->toBe('1000.0000')
        ->and($version->lines()->count())->toBe(1)
        ->and($order->status)->toBe(ProductionOrder::STATUS_COMPLETED)
        ->and($order->bom_version_id)->toBe($version->id)
        ->and($order->product_id)->toBe($version->header->finished_product_id);

    $bomOutputs = BomVersionOutput::query()->where('bom_version_id', $version->id)->orderBy('id')->get();
    $orderOutputs = ProductionOrderOutput::query()->where('production_order_id', $order->id)->orderBy('id')->get();

    expect($bomOutputs->pluck('output_role')->all())->toBe(['primary', 'co_product', 'by_product'])
        ->and($bomOutputs->pluck('allocation_method')->all())->toBe(['nrv', 'nrv', 'by_product_credit'])
        ->and($bomOutputs->every(fn (BomVersionOutput $output): bool => bccomp((string) $output->yield_quantity, '0', 4) > 0))->toBeTrue()
        ->and($bomOutputs->every(fn (BomVersionOutput $output): bool => strlen($output->ulid) === 26))->toBeTrue()
        ->and($orderOutputs->pluck('output_role')->all())->toBe(['primary', 'co_product', 'by_product'])
        ->and($orderOutputs->pluck('allocation_method')->all())->toBe(['nrv', 'nrv', 'by_product_credit'])
        ->and($orderOutputs->every(fn (ProductionOrderOutput $output): bool => strlen($output->ulid) === 26))->toBeTrue()
        ->and($orderOutputs->every(fn (ProductionOrderOutput $output): bool => bccomp((string) $output->allocated_unit_cost, '0', 6) > 0))->toBeTrue();

    $allocatedSum = $orderOutputs->reduce(
        fn (string $carry, ProductionOrderOutput $output): string => bcadd($carry, (string) $output->allocated_total_cost, 2),
        '0.00',
    );

    expect($allocatedSum)->toBe('14500000.00')
        ->and($orderOutputs->firstWhere('output_role', 'by_product')?->lot_code)->toBe('LOT-PFAD-2026-001');

    foreach ($existingOrders as $number => $id) {
        if ($number === 'PRD-2026-0010') {
            continue;
        }

        expect(ProductionOrder::query()->whereKey($id)->exists())->toBeTrue()
            ->and(ProductionOrderOutput::query()->where('production_order_id', $id)->count())->toBe(0);
    }

    expect(ProductionOrderOutput::query()->count())->toBe($existingOutputCount + 3);
});

test('data demo output proses manufaktur tidak memuat penanda demo', function () {
    processMfgOutputsSetup();
    processMfgOutputsSeeder()->run();

    $texts = collect()
        ->merge(Product::query()->whereIn('code', ['RM-PO-201', 'FG-PO-201', 'FG-PO-202', 'FG-PO-203'])->get(['code', 'name', 'description'])->flatMap(fn ($row) => [$row->code, $row->name, $row->description]))
        ->merge(BomHeader::query()->where('code', 'BOM-2026-0003')->get(['code', 'name', 'description'])->flatMap(fn ($row) => [$row->code, $row->name, $row->description]))
        ->merge(BomVersion::query()->whereHas('header', fn ($query) => $query->where('code', 'BOM-2026-0003'))->pluck('notes'))
        ->merge(ProductionOrder::query()->where('order_number', 'PRD-2026-0010')->get(['order_number', 'notes'])->flatMap(fn ($row) => [$row->order_number, $row->notes]))
        ->merge(ProductionOrderOutput::query()->whereHas('productionOrder', fn ($query) => $query->where('order_number', 'PRD-2026-0010'))->pluck('lot_code'))
        ->filter()
        ->implode(' | ');

    expect($texts)->not->toBeEmpty();

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $marker) {
        expect(mb_strtolower($texts))->not->toContain($marker);
    }
});

test('seeder tidak menjalankan apa pun di lingkungan production', function () {
    processMfgOutputsSetup();
    $seeder = processMfgOutputsSeeder();
    $originalEnvironment = $this->app['env'];
    $this->app['env'] = 'production';

    try {
        $seeder->run();
    } finally {
        $this->app['env'] = $originalEnvironment;
    }

    expect(Product::query()->whereIn('code', ['RM-PO-201', 'FG-PO-201', 'FG-PO-202', 'FG-PO-203'])->count())->toBe(0)
        ->and(BomHeader::query()->where('code', 'BOM-2026-0003')->count())->toBe(0)
        ->and(ProductionOrder::query()->where('order_number', 'PRD-2026-0010')->count())->toBe(0)
        ->and(BomVersionOutput::query()->count())->toBe(0)
        ->and(ProductionOrderOutput::query()->count())->toBe(0);
});
