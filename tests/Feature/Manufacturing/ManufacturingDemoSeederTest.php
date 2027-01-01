<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use Database\Seeders\BranchSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\ManufacturingDemoSeeder;
use Database\Seeders\ProductCategorySeeder;
use Database\Seeders\UnitSeeder;
use Database\Seeders\WarehouseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('manufacturing');

/** Prasyarat minimal (cabang, gudang, kategori, satuan) agar seeder diuji mandiri tanpa DatabaseSeeder penuh. */
function seedManufacturingDemo(): void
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
function manufacturingDemoCounts(): array
{
    return [
        'products' => Product::query()->count(),
        'bom_headers' => BomHeader::query()->count(),
        'bom_versions' => BomVersion::query()->count(),
        'bom_lines' => BillOfMaterial::query()->count(),
        'orders' => ProductionOrder::query()->count(),
        'order_items' => ProductionOrderItem::query()->count(),
        'mrp_runs' => MrpRun::query()->count(),
        'mrp_lines' => MrpRunLine::query()->count(),
        'purchase_requests' => PurchaseRequest::query()->count(),
    ];
}

test('seeder manufaktur idempoten: dijalankan dua kali tidak menggandakan data', function () {
    seedManufacturingDemo();
    $first = manufacturingDemoCounts();

    seed(ManufacturingDemoSeeder::class);

    expect($first['bom_headers'])->toBe(2)
        ->and($first['orders'])->toBe(6)
        ->and($first['bom_versions'])->toBe(4)
        ->and($first['mrp_runs'])->toBe(2)
        ->and($first['mrp_lines'])->toBe(6)
        ->and(manufacturingDemoCounts())->toBe($first);
});

test('seeder manufaktur memakai nomor format produksi dan mencakup setiap tahap', function () {
    seedManufacturingDemo();

    expect(BomHeader::query()->orderBy('code')->pluck('code')->all())->toBe(['BOM-2026-0001', 'BOM-2026-0002'])
        ->and(ProductionOrder::query()->orderBy('order_number')->pluck('status', 'order_number')->all())->toBe([
            'PRD-2026-0001' => 'completed',
            'PRD-2026-0002' => 'in_progress',
            'PRD-2026-0003' => 'released',
            'PRD-2026-0004' => 'draft',
            'PRD-2026-0005' => 'cancelled',
            'PRD-2026-0006' => 'draft',
        ])
        ->and(MrpRun::query()->orderBy('run_number')->pluck('status', 'run_number')->all())->toBe([
            'MRP-2026-0001' => MrpRun::STATUS_RECOMMENDATIONS_GENERATED,
            'MRP-2026-0002' => MrpRun::STATUS_COMPLETED,
        ])
        ->and(BomVersion::query()->pluck('status')->unique()->sort()->values()->all())->toBe([BomVersion::STATUS_ACTIVE, BomVersion::STATUS_ARCHIVED, BomVersion::STATUS_DRAFT]);
});

test('seeder manufaktur membangun BOM multi-level dengan sub-rakitan sebagai komponen', function () {
    seedManufacturingDemo();

    $chair = Product::query()->where('code', 'FG-FURN-101')->firstOrFail();
    $frame = Product::query()->where('code', 'SA-FURN-101')->firstOrFail();
    $chairVersion = BomVersion::query()->whereHas('header', fn ($query) => $query->where('finished_product_id', $chair->id))->firstOrFail();

    expect($chairVersion->status)->toBe(BomVersion::STATUS_ACTIVE)
        ->and($chairVersion->lines()->where('raw_material_id', $frame->id)->exists())->toBeTrue()
        ->and(BomHeader::query()->where('finished_product_id', $frame->id)->exists())->toBeTrue();
});

test('baris MRP konsisten dengan rumus kekurangan dan draf dokumen menempel pada baris', function () {
    seedManufacturingDemo();

    // Rumus kekurangan berlaku untuk setiap run; draf dokumen hanya menempel pada run yang sudah membuatnya.
    $lines = MrpRunLine::query()->get();
    $generatedLines = MrpRunLine::query()->whereHas('run', fn ($query) => $query->where('run_number', 'MRP-2026-0001'))->get();

    foreach ($lines as $line) {
        $net = bcsub(bcadd(bcadd(bcsub((string) $line->on_hand_qty, (string) $line->reserved_qty, 4), (string) $line->inbound_po_qty, 4), (string) $line->inbound_mo_qty, 4), (string) $line->min_qty, 4);
        $expected = bccomp((string) $line->gross_demand_qty, $net, 4) > 0 ? bcsub((string) $line->gross_demand_qty, $net, 4) : '0.0000';

        expect((string) $line->net_available_qty)->toBe($net)
            ->and((string) $line->net_shortage_qty)->toBe($expected);
    }

    expect($generatedLines->where('recommended_action', MrpRunLine::ACTION_PURCHASE_REQUEST)->whereNotNull('generated_purchase_request_id'))->toHaveCount(1)
        ->and($generatedLines->where('recommended_action', MrpRunLine::ACTION_PRODUCTION_ORDER)->whereNotNull('generated_production_order_id'))->toHaveCount(1)
        ->and($generatedLines->where('recommended_action', MrpRunLine::ACTION_NONE)->whereNull('generated_purchase_request_id'))->toHaveCount(1)
        // Run selesai belum membuat draf apa pun: tombol Buat Draf masih tersedia.
        ->and($lines->diff($generatedLines)->whereNotNull('generated_purchase_request_id')->count())->toBe(0)
        ->and($lines->diff($generatedLines)->whereNotNull('generated_production_order_id')->count())->toBe(0)
        ->and(PurchaseRequest::query()->where('pr_number', 'PR-2026-0301')->value('status'))->toBe(PurchaseRequest::STATUS_DRAFT);
});

test('baris MRP sub-rakitan menaut ke draf Perintah Produksi yang cocok produk, versi BOM, dan kuantitasnya', function () {
    seedManufacturingDemo();

    $line = MrpRunLine::query()
        ->whereHas('run', fn ($query) => $query->where('run_number', 'MRP-2026-0001'))
        ->whereHas('product', fn ($query) => $query->where('code', 'SA-FURN-101'))
        ->firstOrFail();
    $order = $line->generatedProductionOrder;

    expect((string) $line->net_shortage_qty)->toBe('28.0000')
        ->and($order)->not->toBeNull()
        ->and($order->product_id)->toBe($line->product_id)
        ->and($order->bom_version_id)->toBe($line->bom_version_id)
        ->and((string) $order->quantity)->toBe('28.00')
        ->and($order->status)->toBe('draft')
        ->and($order->notes)->toBe('MRP MRP-2026-0001');
});

test('db:seed dua kali tidak mengubah jumlah item PO tahun berjalan', function () {
    seed(DatabaseSeeder::class);
    $poNumber = 'PO-' . now()->format('Y') . '-000106';
    $items = fn (): int => PurchaseOrderItem::query()
        ->whereHas('purchaseOrder', fn ($query) => $query->where('po_number', $poNumber))
        ->count();
    $first = $items();

    seed(DatabaseSeeder::class);

    expect($first)->toBeGreaterThan(0)->and($items())->toBe($first);
});

test('data demo manufaktur tidak memuat penanda sample, dummy, test, contoh, atau lorem', function () {
    seedManufacturingDemo();

    $texts = collect()
        ->merge(Product::query()->whereIn('code', ['RM-WOOD-101', 'RM-WOOD-102', 'RM-HW-101', 'RM-HW-102', 'SA-FURN-101', 'FG-FURN-101'])->get(['name', 'description'])->flatMap(fn ($row) => [$row->name, $row->description]))
        ->merge(BomHeader::query()->get(['code', 'name', 'description'])->flatMap(fn ($row) => [$row->code, $row->name, $row->description]))
        ->merge(ProductionOrder::query()->where('order_number', 'like', 'PRD-2026-000_')->get(['order_number', 'notes'])->flatMap(fn ($row) => [$row->order_number, $row->notes]))
        ->merge(MrpRun::query()->get(['run_number', 'notes'])->flatMap(fn ($row) => [$row->run_number, $row->notes]))
        ->filter()
        ->implode(' | ');

    expect($texts)->not->toBeEmpty();

    foreach (['sample', 'dummy', 'test', 'contoh', 'lorem'] as $marker) {
        expect(mb_strtolower($texts))->not->toContain($marker);
    }
});
