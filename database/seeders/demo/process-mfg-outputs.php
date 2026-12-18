<?php

use App\Models\BillOfMaterial;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\BomVersionOutput;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductionOrderOutput;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Manufacturing\JointCostAllocationService;
use Database\Seeders\DemoMasterData;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Data demo output proses manufaktur (T9B-PR4, #1692).
 *
 * Menyiapkan produk olahan kelapa sawit, BOM fraksinasi multi-output aktif
 * (primary + co_product + by_product dengan NRV dan kredit produk ikutan), serta
 * perintah produksi dengan output aktual dan alokasi biaya bersama yang dihitung
 * oleh {@see JointCostAllocationService}. Idempoten pada kode/nomor alami dan
 * tidak menyentuh perintah produksi single-output milik seeder lain.
 */
return new class extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $branch = Branch::query()
            ->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)
            ->first()
            ?? Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $warehouse = Warehouse::query()
            ->where('branch_id', $branch->id)
            ->where('code', DemoMasterData::WAREHOUSE_PRODUCTION_CODE)
            ->first()
            ?? Warehouse::query()->where('branch_id', $branch->id)->orderBy('id')->first();

        if ($warehouse === null) {
            return;
        }

        $unit = Unit::query()->where('symbol', 'kg')->first()
            ?? Unit::query()->where('name', 'Kilogram')->first()
            ?? Unit::query()->orderBy('id')->first();

        if ($unit === null) {
            return;
        }

        $companyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : Company::query()->orderByDesc('is_default')->orderBy('id')->value('id');

        if ($companyId === null) {
            return;
        }

        $category = ProductCategory::query()->firstOrCreate(
            ['name' => 'Produk Olahan Kelapa Sawit'],
            ['description' => 'Produk hilir fraksinasi minyak sawit mentah'],
        );
        $this->backdateCategory($category);

        $products = $this->products($category, $unit, $branch, (int) $companyId);
        $version = $this->bom($products, $branch, (int) $companyId);
        $order = $this->productionOrder($products, $version, $branch, $warehouse, $unit, (int) $companyId);
        $this->orderOutputs($products, $order, (int) $companyId);
    }

    /**
     * Seeder drop-in ini berjalan setelah seeder transaksi yang memundurkan tanggal jurnal, jadi
     * kategori baru (created_at = sekarang) melanggar invarian "master dibuat sebelum transaksi
     * pertama". Kategori dimundurkan ke titik yang sama dengan DemoWmsBinWaveSeeder; baris lama
     * yang terlanjur lebih baru dari titik itu ikut dibetulkan agar seed ulang pada DB yang sudah
     * ada tetap idempoten.
     */
    private function backdateCategory(ProductCategory $category): void
    {
        $moment = Carbon::today()->subMonths(14)->setTime(8, 0);
        $createdLate = $category->created_at !== null && $category->created_at->gt($moment);

        if (! $category->wasRecentlyCreated && ! $createdLate) {
            return;
        }

        $category->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();
    }

    /**
     * @return array<string, Product>
     */
    private function products(ProductCategory $category, Unit $unit, Branch $branch, int $companyId): array
    {
        // Output fraksinasi curah (RBD, stearin, PFAD) adalah barang setengah jadi sebelum dikemas ritel,
        // jadi bertipe work_in_progress. Seeder drop-in berjalan setelah SalesO2cDemoSeeder; produk
        // finished_good berharga jual di sini menambah baris product_prices saat O2C dijalankan ulang
        // sehingga daftar harga tidak lagi idempoten.
        // Fraksinasi sawit adalah manufaktur proses berbasis batch, jadi semua produk di sini dilacak per lot
        // (TRACKING_LOT, sejalan dengan lot_code output). Ini juga menjaga StockAdjustmentSampleDataSeeder dan
        // DemoDataConsistencyTest tetap idempoten: seeder global hanya membuat stok awal produk TRACKING_NONE,
        // sehingga produk tanpa pelacakan akan menambah stock_movements pada seed kedua.
        $definitions = [
            'cpo' => [
                'RM-PO-201',
                'Crude Palm Oil (CPO)',
                'raw_material',
                '12000.00',
                '0.00',
                'Minyak sawit mentah sebagai bahan baku fraksinasi.',
            ],
            'rbd' => [
                'FG-PO-201',
                'RBD Palm Oil',
                'work_in_progress',
                '14500.00',
                '14500.00',
                'Minyak sawit olahan hasil fraksinasi untuk industri pangan.',
            ],
            'stearin' => [
                'FG-PO-202',
                'RBD Palm Stearin',
                'work_in_progress',
                '11000.00',
                '11000.00',
                'Fraksi padat minyak sawit untuk produk margarin dan sabun.',
            ],
            'pfad' => [
                'FG-PO-203',
                'Palm Fatty Acid Distillate (PFAD)',
                'work_in_progress',
                '6500.00',
                '6500.00',
                'Produk ikutan distilasi asam lemak untuk industri oleokimia.',
            ],
        ];

        $products = [];

        foreach ($definitions as $key => [$code, $name, $type, $cost, $sellingPrice, $description]) {
            $products[$key] = Product::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'description' => $description,
                    'type' => $type,
                    'product_category_id' => $category->id,
                    'unit_id' => $unit->id,
                    'branch_id' => $branch->id,
                    'company_id' => $companyId,
                    'cost' => $cost,
                    'selling_price' => $sellingPrice,
                    'billing_model' => 'one_time',
                    'tracking_mode' => Product::TRACKING_LOT,
                    'status' => 'active',
                ],
            );
        }

        return $products;
    }

    /**
     * @param  array<string, Product>  $products
     */
    private function bom(array $products, Branch $branch, int $companyId): BomVersion
    {
        $header = BomHeader::query()->updateOrCreate(
            ['company_id' => $companyId, 'code' => 'BOM-2026-0003'],
            [
                'branch_id' => $branch->id,
                'finished_product_id' => $products['rbd']->id,
                'name' => 'Fraksinasi Minyak Sawit RBD',
                'description' => 'Resep fraksinasi CPO menjadi RBD Palm Oil, RBD Palm Stearin, dan PFAD.',
                'is_active' => true,
            ],
        );

        $version = BomVersion::query()->updateOrCreate(
            ['bom_header_id' => $header->id, 'version_number' => 1],
            [
                'status' => BomVersion::STATUS_ACTIVE,
                'standard_batch_size' => '1000.0000',
                'standard_overhead_cost' => '2500000.00',
                'effective_from' => '2026-01-01',
                'effective_to' => null,
                'notes' => 'Resep produksi bersama fraksinasi minyak sawit mentah.',
            ],
        );

        BillOfMaterial::query()->updateOrCreate(
            [
                'bom_version_id' => $version->id,
                'finished_product_id' => $products['rbd']->id,
                'raw_material_id' => $products['cpo']->id,
            ],
            [
                'company_id' => $companyId,
                'sequence' => 1,
                'quantity' => '1000.0000',
                'waste_percentage' => '0.00',
                'unit_id' => $products['cpo']->unit_id,
                'notes' => 'Bahan baku CPO untuk satu batch fraksinasi 1000 kg.',
            ],
        );

        $outputs = [
            [
                'product' => $products['rbd'],
                'role' => BomVersionOutput::ROLE_PRIMARY,
                'yield' => '650.0000',
                'method' => BomVersionOutput::METHOD_NRV,
                'price' => '14500.0000',
                'separable' => '500.0000',
            ],
            [
                'product' => $products['stearin'],
                'role' => BomVersionOutput::ROLE_CO_PRODUCT,
                'yield' => '280.0000',
                'method' => BomVersionOutput::METHOD_NRV,
                'price' => '11000.0000',
                'separable' => '400.0000',
            ],
            [
                'product' => $products['pfad'],
                'role' => BomVersionOutput::ROLE_BY_PRODUCT,
                'yield' => '70.0000',
                'method' => BomVersionOutput::METHOD_BY_PRODUCT_CREDIT,
                'price' => '6500.0000',
                'separable' => '300.0000',
            ],
        ];

        foreach ($outputs as $output) {
            BomVersionOutput::query()->updateOrCreate(
                [
                    'bom_version_id' => $version->id,
                    'product_id' => $output['product']->id,
                ],
                [
                    'company_id' => $companyId,
                    'output_role' => $output['role'],
                    'yield_quantity' => $output['yield'],
                    'allocation_method' => $output['method'],
                    'allocation_percent' => null,
                    'estimated_selling_price' => $output['price'],
                    'separable_further_cost' => $output['separable'],
                    'physical_weight_factor' => '1.0000',
                ],
            );
        }

        return $version;
    }

    /**
     * @param  array<string, Product>  $products
     */
    private function productionOrder(
        array $products,
        BomVersion $version,
        Branch $branch,
        Warehouse $warehouse,
        Unit $unit,
        int $companyId,
    ): ProductionOrder {
        $userId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $plannedStart = Carbon::now()->subDays(10)->startOfDay();
        $actualStart = Carbon::now()->subDays(9)->startOfDay();
        $plannedEnd = Carbon::now()->subDays(6)->startOfDay();
        $actualEnd = Carbon::now()->subDays(5)->startOfDay();

        $order = ProductionOrder::query()->updateOrCreate(
            ['order_number' => 'PRD-2026-0010'],
            [
                'company_id' => $companyId,
                'product_id' => $products['rbd']->id,
                'branch_id' => $branch->id,
                'bom_version_id' => $version->id,
                'source_warehouse_id' => $warehouse->id,
                'target_warehouse_id' => $warehouse->id,
                'quantity' => '1000.00',
                'unit_id' => $unit->id,
                'planned_start_date' => $plannedStart->toDateString(),
                'planned_end_date' => $plannedEnd->toDateString(),
                'actual_start_date' => $actualStart->toDateString(),
                'actual_end_date' => $actualEnd->toDateString(),
                'status' => ProductionOrder::STATUS_COMPLETED,
                'quantity_completed' => '983.0000',
                'quantity_scrapped' => '17.0000',
                'material_cost' => '12000000.00',
                'overhead_cost' => '2500000.00',
                'variance_cost' => '0.00',
                'total_cost' => '14500000.00',
                'released_at' => $plannedStart->copy()->subDay()->setTime(8, 30),
                'notes' => 'Fraksinasi CPO batch 1000 kg menjadi RBD Palm Oil, RBD Palm Stearin, dan PFAD.',
                'created_by' => $userId,
            ],
        );

        ProductionOrderItem::query()->updateOrCreate(
            [
                'production_order_id' => $order->id,
                'product_id' => $products['cpo']->id,
            ],
            [
                'quantity_planned' => '1000.0000',
                'unit_id' => $products['cpo']->unit_id,
                'quantity_used' => '1000.0000',
                'unit_cost' => '12000.00',
                'cost' => '12000000.00',
                'waste_percentage' => '0.00',
                'warehouse_id' => $warehouse->id,
                'notes' => 'Konsumsi CPO untuk batch fraksinasi 1000 kg.',
            ],
        );

        return $order;
    }

    /**
     * @param  array<string, Product>  $products
     */
    private function orderOutputs(array $products, ProductionOrder $order, int $companyId): void
    {
        $definitions = [
            'primary' => [
                'product' => $products['rbd'],
                'role' => ProductionOrderOutput::ROLE_PRIMARY,
                'method' => ProductionOrderOutput::METHOD_NRV,
                'planned' => '650.0000',
                'actual' => '640.0000',
                'scrap' => '10.0000',
                'price' => '14500.0000',
                'separable' => '500.0000',
                'lot_code' => 'LOT-RBD-2026-001',
            ],
            'co_product' => [
                'product' => $products['stearin'],
                'role' => ProductionOrderOutput::ROLE_CO_PRODUCT,
                'method' => ProductionOrderOutput::METHOD_NRV,
                'planned' => '280.0000',
                'actual' => '275.0000',
                'scrap' => '5.0000',
                'price' => '11000.0000',
                'separable' => '400.0000',
                'lot_code' => 'LOT-STN-2026-001',
            ],
            'by_product' => [
                'product' => $products['pfad'],
                'role' => ProductionOrderOutput::ROLE_BY_PRODUCT,
                'method' => ProductionOrderOutput::METHOD_BY_PRODUCT_CREDIT,
                'planned' => '70.0000',
                'actual' => '68.0000',
                'scrap' => '2.0000',
                'price' => '6500.0000',
                'separable' => '300.0000',
                'lot_code' => 'LOT-PFAD-2026-001',
            ],
        ];

        $allocationRows = [];

        foreach ($definitions as $key => $definition) {
            $allocationRows[] = [
                'key' => $key,
                'output_role' => $definition['role'],
                'actual_good_qty' => $definition['actual'],
                'allocation_method' => $definition['method'],
                'allocation_percent' => null,
                'estimated_selling_price' => $definition['price'],
                'separable_further_cost' => $definition['separable'],
                'physical_weight_factor' => '1.0000',
            ];
        }

        $totalJointPool = bcadd((string) $order->material_cost, (string) $order->overhead_cost, 2);
        $allocated = app(JointCostAllocationService::class)->allocate($totalJointPool, $allocationRows);
        $allocatedByKey = [];

        foreach ($allocated as $row) {
            $allocatedByKey[(string) $row['key']] = $row;
        }

        foreach ($definitions as $key => $definition) {
            $result = $allocatedByKey[$key] ?? null;

            ProductionOrderOutput::query()->updateOrCreate(
                [
                    'production_order_id' => $order->id,
                    'product_id' => $definition['product']->id,
                ],
                [
                    'company_id' => $companyId,
                    'output_role' => $definition['role'],
                    'allocation_method' => $definition['method'],
                    'allocation_percent' => null,
                    'planned_qty' => $definition['planned'],
                    'actual_good_qty' => $definition['actual'],
                    'scrap_qty' => $definition['scrap'],
                    'estimated_selling_price' => $definition['price'],
                    'separable_further_cost' => $definition['separable'],
                    'physical_weight_factor' => '1.0000',
                    'allocated_total_cost' => is_array($result) ? (string) $result['allocated_total_cost'] : '0.00',
                    'allocated_unit_cost' => is_array($result) ? (string) $result['allocated_unit_cost'] : '0.000000',
                    'lot_code' => $definition['lot_code'],
                ],
            );
        }
    }
};
