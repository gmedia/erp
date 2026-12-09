<?php

namespace Database\Seeders;

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\MrpRun;
use App\Models\MrpRunLine;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo manufaktur (T4B-PR7, #1114): BOM multi-level berversi (draf, aktif, diarsipkan), perintah produksi di
 * setiap tahap, dan dua MRP Run: satu menghasilkan draf PR/Perintah Produksi, satu selesai dihitung (#1163).
 *
 * Idempoten: semua baris dikunci pada kunci alami (kode BOM, nomor dokumen, produk/gudang) sehingga
 * menjalankan ulang tidak menggandakan data. Nomor memakai format produksi `BOM-2026-0001`,
 * `PRD-2026-0001`, `MRP-2026-0001`.
 *
 * Kuantitas, biaya, dan kekurangan MRP ditulis sebagai string desimal agar tidak melewati float.
 * Seeder ini TIDAK memposting stok maupun jurnal: tahap `in_progress`/`completed` membawa biaya
 * ringkasan saja, sedangkan alur posting nyata dijalankan lewat UI/API Perintah Produksi.
 */
class ManufacturingDemoSeeder extends Seeder
{
    /** Kode produk demo manufaktur; dikecualikan dari seeder pembelian agar seed ulang tidak mengubah isi PO demo. */
    public const PRODUCT_CODES = ['RM-WOOD-101', 'RM-WOOD-102', 'RM-HW-101', 'RM-HW-102', 'SA-FURN-101', 'FG-FURN-101'];

    public function run(): void
    {
        $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->first() ?? Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $warehouse = Warehouse::query()->where('branch_id', $branch->id)->where('code', DemoMasterData::WAREHOUSE_PRODUCTION_CODE)->first()
            ?? Warehouse::query()->where('branch_id', $branch->id)->orderBy('id')->first();

        if ($warehouse === null) {
            return;
        }

        $companyId = $branch->company_id ?? Company::query()->orderBy('id')->value('id');
        $products = $this->products();
        $versions = $this->boms($products, $companyId);

        $this->orders($products, $versions, $branch, $warehouse, $companyId);
        $this->mrp($products, $versions, $branch, $warehouse, $companyId);
    }

    /**
     * Rangka kursi (sub-rakitan) dipakai Kursi Kerja Ergonomis, sehingga BOM-nya multi-level.
     *
     * @return array<string, Product>
     */
    private function products(): array
    {
        $wood = ProductCategory::query()->where('name', DemoMasterData::PRODUCT_CATEGORY_RAW_WOOD)->value('id');
        $hardware = ProductCategory::query()->where('name', DemoMasterData::PRODUCT_CATEGORY_RAW_HARDWARE)->value('id');
        $finished = ProductCategory::query()->where('name', DemoMasterData::PRODUCT_CATEGORY_FINISHED_FURNITURE)->value('id');
        $piece = Unit::query()->where('symbol', 'pcs')->value('id');
        $sheet = Unit::query()->where('name', DemoMasterData::UNIT_SHEET)->value('id') ?? $piece;
        $box = Unit::query()->where('name', DemoMasterData::UNIT_BOX)->value('id') ?? $piece;

        $definitions = [
            'plywood' => ['RM-WOOD-101', 'Triplek Meranti 18mm', 'raw_material', $wood, $sheet, '285000.00', 'Triplek meranti untuk rangka dan dudukan'],
            'foam' => ['RM-WOOD-102', 'Busa Dudukan Kursi Densitas 32', 'raw_material', $wood, $piece, '95000.00', 'Busa padat untuk dudukan dan sandaran'],
            'wheel' => ['RM-HW-101', 'Roda Kursi Nilon 50mm (Set 5)', 'raw_material', $hardware, $box, '68000.00', 'Set roda nilon untuk kursi putar'],
            'bolt' => ['RM-HW-102', 'Baut dan Mur Rangka M8 (Box isi 50)', 'raw_material', $hardware, $box, '34000.00', 'Baut galvanis untuk perakitan rangka'],
            'frame' => ['SA-FURN-101', 'Rangka Kursi Kayu Rakitan', 'work_in_progress', $finished, $piece, '412000.00', 'Sub-rakitan rangka kursi sebelum finishing'],
            'chair' => ['FG-FURN-101', 'Kursi Kerja Ergonomis', 'finished_good', $finished, $piece, '690000.00', 'Kursi kerja putar dengan sandaran busa'],
        ];

        $products = [];

        foreach ($definitions as $key => [$code, $name, $type, $categoryId, $unitId, $cost, $description]) {
            $products[$key] = Product::query()->updateOrCreate(['code' => $code], [
                'name' => $name,
                'description' => $description,
                'type' => $type,
                'product_category_id' => $categoryId,
                'unit_id' => $unitId,
                'cost' => $cost,
                'selling_price' => $type === 'finished_good' ? '1250000.00' : '0.00',
                'status' => 'active',
            ]);
        }

        return $products;
    }

    /**
     * Setiap resep punya riwayat versi: rangka (v1 diarsipkan, v2 aktif) dan kursi (v1 aktif, v2 draf revisi).
     * Hanya SATU versi aktif per header; versi aktiflah yang dipakai perintah produksi dan MRP.
     *
     * @param  array<string, Product>  $products
     * @return array<string, BomVersion> versi aktif per produk jadi/sub-rakitan
     */
    private function boms(array $products, ?int $companyId): array
    {
        $recipes = [
            'frame' => [
                'BOM-2026-0001', 'Rangka Kursi Kayu Rakitan',
                [
                    [1, BomVersion::STATUS_ARCHIVED, '15000.00', '2026-01-01', '2026-03-31', 'Versi awal, digantikan versi hemat limbah', [['plywood', '0.5000', '5.00'], ['bolt', '1.0000', '0.00']]],
                    [2, BomVersion::STATUS_ACTIVE, '14000.00', '2026-04-01', null, null, [['plywood', '0.4500', '4.00'], ['bolt', '1.0000', '0.00']]],
                ],
            ],
            'chair' => [
                'BOM-2026-0002', 'Kursi Kerja Ergonomis',
                [
                    [1, BomVersion::STATUS_ACTIVE, '28000.00', '2026-01-01', null, null, [['frame', '1.0000', '0.00'], ['foam', '2.0000', '3.00'], ['wheel', '1.0000', '0.00']]],
                    [2, BomVersion::STATUS_DRAFT, '26500.00', null, null, 'Usulan revisi: tambah baut penguat dudukan', [['frame', '1.0000', '0.00'], ['foam', '2.0000', '3.00'], ['wheel', '1.0000', '0.00'], ['bolt', '0.2000', '0.00']]],
                ],
            ],
        ];

        $versions = [];

        foreach ($recipes as $key => [$code, $name, $definitions]) {
            $product = $products[$key];
            $header = BomHeader::query()->updateOrCreate(['finished_product_id' => $product->id], [
                'company_id' => $companyId,
                'code' => $code,
                'name' => $name,
                'description' => 'Resep produksi standar dengan komponen bertingkat',
                'is_active' => true,
            ]);

            foreach ($definitions as $definition) {
                $version = $this->seedVersion($header, $product, $products, $definition, $companyId);

                if ($version->status === BomVersion::STATUS_ACTIVE) {
                    $versions[$key] = $version;
                }
            }
        }

        return $versions;
    }

    /**
     * @param  array<string, Product>  $products
     * @param  array{0: int, 1: string, 2: string, 3: string|null, 4: string|null, 5: string|null, 6: list<array{0: string, 1: string, 2: string}>}  $definition
     */
    private function seedVersion(BomHeader $header, Product $product, array $products, array $definition, ?int $companyId): BomVersion
    {
        [$number, $status, $overhead, $from, $to, $notes, $lines] = $definition;

        $version = BomVersion::query()->updateOrCreate(['bom_header_id' => $header->id, 'version_number' => $number], [
            'status' => $status,
            'standard_batch_size' => '1.0000',
            'standard_overhead_cost' => $overhead,
            'effective_from' => $from,
            'effective_to' => $to,
            'notes' => $notes,
        ]);

        foreach ($lines as $index => [$materialKey, $quantity, $waste]) {
            $material = $products[$materialKey];

            BillOfMaterial::query()->updateOrCreate([
                'bom_version_id' => $version->id,
                'finished_product_id' => $product->id,
                'raw_material_id' => $material->id,
            ], [
                'company_id' => $companyId,
                'sequence' => $index + 1,
                'quantity' => $quantity,
                'waste_percentage' => $waste,
                'unit_id' => $material->unit_id,
            ]);
        }

        return $version;
    }

    /**
     * Satu perintah produksi per tahap alur kerja. Biaya hanya ringkasan; posting stok/jurnal tidak dibuat.
     *
     * @param  array<string, Product>  $products
     * @param  array<string, BomVersion>  $versions
     */
    private function orders(array $products, array $versions, Branch $branch, Warehouse $warehouse, ?int $companyId): void
    {
        $stages = [
            ['PRD-2026-0001', 'completed', '40.00', -30, '27600000.00', '1120000.00', '-45000.00'],
            ['PRD-2026-0002', 'in_progress', '25.00', -6, '17250000.00', '700000.00', '0.00'],
            ['PRD-2026-0003', 'released', '30.00', 2, '0.00', '0.00', '0.00'],
            ['PRD-2026-0004', 'draft', '15.00', 9, '0.00', '0.00', '0.00'],
            ['PRD-2026-0005', 'cancelled', '10.00', -12, '0.00', '0.00', '0.00'],
        ];

        $chair = $products['chair'];
        $version = $versions['chair'];

        foreach ($stages as [$number, $status, $quantity, $startOffset, $material, $overhead, $variance]) {
            $start = Carbon::now()->addDays($startOffset)->startOfDay();
            $started = in_array($status, ['in_progress', 'completed'], true);

            $order = ProductionOrder::query()->updateOrCreate(['order_number' => $number], [
                'company_id' => $companyId,
                'product_id' => $chair->id,
                'branch_id' => $branch->id,
                'bom_version_id' => $version->id,
                'source_warehouse_id' => $warehouse->id,
                'target_warehouse_id' => $warehouse->id,
                'quantity' => $quantity,
                'unit_id' => $chair->unit_id,
                'planned_start_date' => $start->toDateString(),
                'planned_end_date' => $start->copy()->addDays(7)->toDateString(),
                'actual_start_date' => $started ? $start->toDateString() : null,
                'actual_end_date' => $status === 'completed' ? $start->copy()->addDays(6)->toDateString() : null,
                'status' => $status,
                'quantity_completed' => $status === 'completed' ? $quantity : '0.00',
                'quantity_scrapped' => '0.00',
                'material_cost' => $material,
                'overhead_cost' => $overhead,
                'variance_cost' => $variance,
                'total_cost' => bcadd($material, $overhead, 2),
                'released_at' => in_array($status, ['released', 'in_progress', 'completed'], true) ? $start->copy()->subDay() : null,
                'notes' => 'Produksi kursi kerja untuk pesanan reguler bulanan',
            ]);

            $this->orderItems($order, $version, $quantity, $started);
        }
    }

    /**
     * Baris bahan hasil ledakan satu tingkat dari versi BOM (BCMath), dibuat ulang tiap jalan agar idempoten.
     */
    private function orderItems(ProductionOrder $order, BomVersion $version, string $quantity, bool $consumed): void
    {
        ProductionOrderItem::query()->where('production_order_id', $order->id)->delete();

        foreach ($version->lines()->get() as $line) {
            $material = Product::query()->findOrFail($line->raw_material_id);
            $planned = bcmul(bcmul((string) $line->quantity, $quantity, 4), bcadd('1', bcdiv((string) $line->waste_percentage, '100', 6), 6), 4);
            $unitCost = bcadd((string) $material->cost, '0', 2);

            ProductionOrderItem::query()->create([
                'production_order_id' => $order->id,
                'product_id' => $material->id,
                'quantity_planned' => $planned,
                'unit_id' => $material->unit_id,
                'quantity_used' => $consumed ? $planned : '0.0000',
                'unit_cost' => $unitCost,
                'cost' => $consumed ? bcmul($planned, $unitCost, 2) : '0.00',
                'waste_percentage' => (string) $line->waste_percentage,
                'warehouse_id' => $order->source_warehouse_id,
            ]);
        }
    }

    /**
     * MRP Run terhitung dengan satu baris tiap rekomendasi (beli, produksi, cukup) dan draf dokumen hasilnya.
     * Kekurangan dihitung dengan rumus mesin MRP: kebutuhan kotor - (tersedia - cadangan + PO masuk + MO masuk - minimum).
     *
     * @param  array<string, Product>  $products
     * @param  array<string, BomVersion>  $versions
     */
    private function mrp(array $products, array $versions, Branch $branch, Warehouse $warehouse, ?int $companyId): void
    {
        $rows = $this->mrpRows();

        $request = $this->draftPurchaseRequest($products['plywood'], $branch, $rows['plywood']['shortage']);
        $order = $this->draftProductionOrder($products['frame'], $versions['frame'], $branch, $warehouse, $companyId, $rows['frame']['shortage']);

        $this->persistMrpRun('MRP-2026-0001', MrpRun::STATUS_RECOMMENDATIONS_GENERATED, $rows, $products, $versions, $branch, $warehouse, $companyId, [
            'generated_pr_count' => 1,
            'generated_mo_count' => 1,
            'horizon' => Carbon::now()->addMonth(),
            'notes' => 'Perencanaan kebutuhan material produksi kursi bulan depan',
            'purchase_request_id' => $request->id,
            'production_order_id' => $order->id,
        ]);

        // Run selesai dihitung tetapi belum menghasilkan draf PR/Perintah Produksi (tombol Buat Draf masih tersedia).
        $this->persistMrpRun('MRP-2026-0002', MrpRun::STATUS_COMPLETED, $rows, $products, $versions, $branch, $warehouse, $companyId, [
            'generated_pr_count' => 0,
            'generated_mo_count' => 0,
            'horizon' => Carbon::now()->addMonths(2),
            'notes' => 'Simulasi kebutuhan material dua bulan ke depan',
            'purchase_request_id' => null,
            'production_order_id' => null,
        ]);
    }

    /**
     * Baris MRP: kekurangan dihitung dengan rumus mesin MRP (BCMath).
     *
     * @return array<string, array<string, string>>
     */
    private function mrpRows(): array
    {
        // [produk, kebutuhan kotor, tersedia, dicadangkan, PO masuk, MO masuk, minimum, aksi jika kurang]
        $inputs = [
            ['plywood', '120.0000', '70.0000', '10.0000', '15.0000', '0.0000', '20.0000', MrpRunLine::ACTION_PURCHASE_REQUEST],
            ['frame', '40.0000', '12.0000', '0.0000', '0.0000', '0.0000', '0.0000', MrpRunLine::ACTION_PRODUCTION_ORDER],
            ['wheel', '40.0000', '85.0000', '5.0000', '0.0000', '0.0000', '10.0000', MrpRunLine::ACTION_PURCHASE_REQUEST],
        ];

        $rows = [];

        foreach ($inputs as [$key, $gross, $onHand, $reserved, $inboundPo, $inboundMo, $min, $action]) {
            $net = bcsub(bcadd(bcadd(bcsub($onHand, $reserved, 4), $inboundPo, 4), $inboundMo, 4), $min, 4);
            $shortage = bccomp($gross, $net, 4) > 0 ? bcsub($gross, $net, 4) : '0.0000';

            $rows[$key] = [
                'gross' => $gross,
                'onHand' => $onHand,
                'reserved' => $reserved,
                'inboundPo' => $inboundPo,
                'inboundMo' => $inboundMo,
                'min' => $min,
                'net' => $net,
                'shortage' => $shortage,
                'action' => bccomp($shortage, '0', 4) > 0 ? $action : MrpRunLine::ACTION_NONE,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<string, array<string, string>>  $rows
     * @param  array<string, Product>  $products
     * @param  array<string, BomVersion>  $versions
     * @param  array{generated_pr_count: int, generated_mo_count: int, horizon: Carbon, notes: string, purchase_request_id: int|null, production_order_id: int|null}  $options
     */
    private function persistMrpRun(string $number, string $status, array $rows, array $products, array $versions, Branch $branch, Warehouse $warehouse, ?int $companyId, array $options): void
    {
        $run = MrpRun::query()->updateOrCreate(['run_number' => $number], [
            'company_id' => $companyId,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'horizon_date' => $options['horizon']->toDateString(),
            'status' => $status,
            'total_items_analyzed' => count($rows),
            'shortage_items_count' => count(array_filter($rows, fn (array $row): bool => $row['action'] !== MrpRunLine::ACTION_NONE)),
            'generated_pr_count' => $options['generated_pr_count'],
            'generated_mo_count' => $options['generated_mo_count'],
            'notes' => $options['notes'],
        ]);

        foreach ($rows as $key => $row) {
            MrpRunLine::query()->updateOrCreate([
                'mrp_run_id' => $run->id,
                'product_id' => $products[$key]->id,
                'warehouse_id' => $warehouse->id,
            ], [
                'so_gross_demand_qty' => $row['gross'],
                'mo_gross_demand_qty' => '0.0000',
                'gross_demand_qty' => $row['gross'],
                'on_hand_qty' => $row['onHand'],
                'reserved_qty' => $row['reserved'],
                'inbound_po_qty' => $row['inboundPo'],
                'inbound_mo_qty' => $row['inboundMo'],
                'min_qty' => $row['min'],
                'net_available_qty' => $row['net'],
                'net_shortage_qty' => $row['shortage'],
                'recommended_action' => $row['action'],
                'bom_version_id' => $row['action'] === MrpRunLine::ACTION_PRODUCTION_ORDER ? $versions[$key]->id : null,
                'generated_purchase_request_id' => $row['action'] === MrpRunLine::ACTION_PURCHASE_REQUEST ? $options['purchase_request_id'] : null,
                'generated_production_order_id' => $row['action'] === MrpRunLine::ACTION_PRODUCTION_ORDER ? $options['production_order_id'] : null,
            ]);
        }
    }

    /**
     * Draf Perintah Produksi hasil MRP untuk sub-rakitan: produk, versi BOM, dan kuantitas = kekurangan baris MRP.
     */
    private function draftProductionOrder(Product $product, BomVersion $version, Branch $branch, Warehouse $warehouse, ?int $companyId, string $shortage): ProductionOrder
    {
        $quantity = bcadd($shortage, '0', 2);
        $start = Carbon::now()->addDays(5)->startOfDay();

        $order = ProductionOrder::query()->updateOrCreate(['order_number' => 'PRD-2026-0006'], [
            'company_id' => $companyId,
            'product_id' => $product->id,
            'branch_id' => $branch->id,
            'bom_version_id' => $version->id,
            'source_warehouse_id' => $warehouse->id,
            'target_warehouse_id' => $warehouse->id,
            'quantity' => $quantity,
            'unit_id' => $product->unit_id,
            'planned_start_date' => $start->toDateString(),
            'planned_end_date' => $start->copy()->addDays(5)->toDateString(),
            'actual_start_date' => null,
            'actual_end_date' => null,
            'status' => 'draft',
            'quantity_completed' => '0.00',
            'quantity_scrapped' => '0.00',
            'material_cost' => '0.00',
            'overhead_cost' => '0.00',
            'variance_cost' => '0.00',
            'total_cost' => '0.00',
            'released_at' => null,
            'notes' => 'MRP MRP-2026-0001',
        ]);

        $this->orderItems($order, $version, $quantity, false);

        return $order;
    }

    /**
     * Draf PR hasil MRP: kuantitas = kekurangan dibulatkan ke atas 2 desimal (sama dengan aksi generate).
     */
    private function draftPurchaseRequest(Product $product, Branch $branch, string $shortage): PurchaseRequest
    {
        $request = PurchaseRequest::query()->updateOrCreate(['pr_number' => 'PR-2026-0301'], [
            'branch_id' => $branch->id,
            'request_date' => Carbon::now()->toDateString(),
            'priority' => 'normal',
            'status' => PurchaseRequest::STATUS_DRAFT,
            'notes' => 'MRP MRP-2026-0001',
        ]);

        $quantity = bcadd($shortage, '0.0099', 2);
        $price = bcadd((string) $product->cost, '0', 2);
        $total = bcmul($quantity, $price, 2);

        PurchaseRequestItem::query()->updateOrCreate(
            ['purchase_request_id' => $request->id, 'product_id' => $product->id],
            [
                'unit_id' => $product->unit_id,
                'quantity' => $quantity,
                'quantity_ordered' => '0.00',
                'estimated_unit_price' => $price,
                'estimated_total' => $total,
                'notes' => 'Kebutuhan triplek untuk rangka kursi',
            ],
        );

        $request->update(['estimated_amount' => $total]);

        return $request;
    }
}
