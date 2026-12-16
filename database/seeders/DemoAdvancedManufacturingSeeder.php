<?php

namespace Database\Seeders;

use App\Actions\AccountingPosting\PostProductionWipJournalAction;
use App\Actions\AccountingPosting\PostStockAdjustmentJournalAction;
use App\Actions\Manufacturing\IssueSubcontractComponentsAction;
use App\Actions\Manufacturing\ReceiveSubcontractFinishedGoodsAction;
use App\Actions\Manufacturing\ReleaseSubcontractOrderAction;
use App\Actions\Manufacturing\SyncQcInspectionLotStatusAction;
use App\Models\Account;
use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\QcInspection;
use App\Models\QcInspectionPlan;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\SubcontractOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Data demo manufaktur lanjutan (Track 6B, T6B-PR9, #1347).
 *
 * Melengkapi {@see ManufacturingDemoSeeder} dengan data yang saling terhubung:
 * - 3 pusat kerja: dua milik cabang demo dan satu data bersama (`branch_id` null).
 * - Routing per baris BOM kursi beserta operasi berurutan (dasar beban CRP dan biaya standar).
 * - Perintah produksi bulan berjalan: satu varians menguntungkan, satu tidak menguntungkan,
 *   dan satu berstatus dirilis untuk membentuk beban CRP.
 * - Rencana + catatan inspeksi mutu: satu lolos, satu gagal dengan lot dikarantina dan disposisi.
 * - Pesanan subkontrak yang komponennya benar-benar dikeluarkan lewat action stok, lalu barang
 *   jadi diterima dengan biaya konversi dan jurnal DR persediaan / CR WIP.
 *
 * Idempoten: seluruh baris dikunci pada kunci alami (kode, nomor dokumen, lot) dan aksi stok/GL
 * hanya dijalankan sekali. Menjalankan ulang tidak menggandakan baris, tidak menghapus baris item
 * perintah produksi, tidak menimpa status terminal atau hasil inspeksi yang sudah direkam, dan
 * tidak merusak neraca saldo karena jurnal tetap seimbang.
 */
class DemoAdvancedManufacturingSeeder extends Seeder
{
    public const WORK_CENTER_ASSEMBLY = 'WC-ASSY-01';

    public const WORK_CENTER_FINISHING = 'WC-FIN-01';

    public const WORK_CENTER_SHARED = 'WC-BRS-01';

    /** Nomor penyesuaian stok demo; sequence 301 tidak dipakai seeder demo lain. */
    public const STOCK_ADJUSTMENT_NUMBER_FORMAT = 'SA-%d-000301';

    /** Nomor lama sebelum W7-17; diganti di tempat agar seed ulang tidak menggandakan stok. */
    public const LEGACY_STOCK_ADJUSTMENT_NUMBER = 'SA-MFG-2026-0001';

    public const SUBCONTRACT_ORDER_NUMBER = 'SCO-2026-0001';

    public function run(): void
    {
        $branch = Branch::query()->where('name', DemoMasterData::BRANCH_HEAD_OFFICE)->first()
            ?? Branch::query()->orderBy('id')->first();

        if ($branch === null) {
            return;
        }

        $warehouse = Warehouse::query()->where('branch_id', $branch->id)->where('code', DemoMasterData::WAREHOUSE_PRODUCTION_CODE)->first()
            ?? Warehouse::query()->where('branch_id', $branch->id)->orderBy('id')->first();

        if ($warehouse === null) {
            return;
        }

        $companyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : (int) Company::query()->orderBy('id')->value('id');

        $products = $this->products();

        if ($products === []) {
            return;
        }

        $chairVersion = $this->activeVersion($products['chair']);

        if ($chairVersion === null) {
            return;
        }

        $centers = $this->workCenters($companyId, $branch);
        $this->routings($companyId, $chairVersion, $products, $centers);

        $orders = $this->productionOrders($products, $chairVersion, $branch, $warehouse, $companyId);
        $this->qualityInspections($products, $orders, $branch, $warehouse, $companyId);
        $this->subcontract($products, $branch, $warehouse, $companyId);
    }

    /**
     * @return array<string, Product>
     */
    private function products(): array
    {
        $codes = [
            'chair' => 'FG-FURN-101',
            'frame' => 'SA-FURN-101',
            'plywood' => 'RM-WOOD-101',
            'foam' => 'RM-WOOD-102',
            'wheel' => 'RM-HW-101',
        ];

        $products = [];

        foreach ($codes as $key => $code) {
            $product = Product::query()->where('code', $code)->first();

            if ($product === null) {
                return [];
            }

            $products[$key] = $product;
        }

        return $products;
    }

    private function activeVersion(Product $product): ?BomVersion
    {
        return BomVersion::query()
            ->whereHas('header', fn ($query) => $query->where('finished_product_id', $product->id))
            ->where('status', BomVersion::STATUS_ACTIVE)
            ->orderByDesc('version_number')
            ->first();
    }

    /**
     * Tiga pusat kerja: dua terikat cabang demo dan satu data bersama lintas cabang.
     *
     * @return array<string, WorkCenter>
     */
    private function workCenters(int $companyId, Branch $branch): array
    {
        $definitions = [
            'assembly' => [
                self::WORK_CENTER_ASSEMBLY,
                'Perakitan Rangka dan Dudukan',
                'Lini perakitan rangka kayu, pemasangan busa, dan perakitan akhir kursi.',
                $branch->id,
                '8.00',
                5,
                '95.00',
                '85000.00',
                '45000.00',
            ],
            'finishing' => [
                self::WORK_CENTER_FINISHING,
                'Finishing dan Pengecatan',
                'Pengecatan, pengeringan, dan pemeriksaan tampilan akhir produk furnitur.',
                $branch->id,
                '8.00',
                5,
                '90.00',
                '65000.00',
                '35000.00',
            ],
            'shared' => [
                self::WORK_CENTER_SHARED,
                'Perkakas dan Pemeriksaan Bersama',
                'Pusat kerja bersama untuk perawatan perkakas dan pemeriksaan akhir lintas cabang.',
                null,
                '8.00',
                6,
                '100.00',
                '50000.00',
                '25000.00',
            ],
        ];

        $centers = [];

        foreach ($definitions as $key => [$code, $name, $description, $branchId, $capacity, $days, $efficiency, $runRate, $overheadRate]) {
            $centers[$key] = WorkCenter::query()->updateOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                [
                    'branch_id' => $branchId,
                    'name' => $name,
                    'description' => $description,
                    'capacity_hours_per_day' => $capacity,
                    'working_days_per_week' => $days,
                    'efficiency_pct' => $efficiency,
                    'setup_rate_per_hour' => '45000.00',
                    'run_rate_per_hour' => $runRate,
                    'overhead_rate_per_hour' => $overheadRate,
                    'is_active' => true,
                ],
            );
        }

        return $centers;
    }

    /**
     * Routing default per baris BOM kursi. Operasi yang cocok diperbarui per `sequence`;
     * operasi tambahan yang dibuat pengguna tidak dihapus.
     *
     * @param  array<string, Product>  $products
     * @param  array<string, WorkCenter>  $centers
     */
    private function routings(int $companyId, BomVersion $version, array $products, array $centers): void
    {
        $lines = BillOfMaterial::query()
            ->where('bom_version_id', $version->id)
            ->get()
            ->keyBy('raw_material_id');

        $definitions = [
            'frame' => [
                'RT-BOM-2026-0001',
                'Routing Rangka Kursi',
                'Urutan pemotongan triplek dan perakitan rangka kayu.',
                [
                    ['Pemotongan triplek sesuai pola', 'assembly', '30.00', '8.0000'],
                    ['Perakitan rangka dan pemasangan baut', 'assembly', '20.00', '12.0000'],
                ],
            ],
            'foam' => [
                'RT-BOM-2026-0002',
                'Routing Dudukan dan Sandaran',
                'Pemasangan busa dudukan serta penjahitan sarung pelapis.',
                [
                    ['Pemasangan busa dudukan', 'finishing', '15.00', '10.0000'],
                    ['Penjahitan dan pemasangan sarung busa', 'finishing', '10.00', '8.0000'],
                ],
            ],
            'wheel' => [
                'RT-BOM-2026-0003',
                'Routing Perakitan Akhir',
                'Pemasangan roda, pemeriksaan fungsi, dan pengepakan akhir.',
                [
                    ['Pemasangan roda dan baut penguat', 'assembly', '10.00', '5.0000'],
                    ['Pemeriksaan akhir dan pengepakan', 'shared', '5.00', '3.0000'],
                ],
            ],
        ];

        foreach ($definitions as $key => [$code, $name, $notes, $operations]) {
            $line = $lines->get($products[$key]->id);

            if ($line === null) {
                continue;
            }

            $routing = BomRouting::query()->updateOrCreate(
                ['company_id' => $companyId, 'code' => $code],
                [
                    'bill_of_material_id' => $line->id,
                    'name' => $name,
                    'is_default' => true,
                    'is_active' => true,
                    'notes' => $notes,
                ],
            );

            foreach ($operations as $index => [$operationName, $centerKey, $setup, $run]) {
                $sequence = $index + 1;

                BomRoutingOperation::query()->updateOrCreate(
                    ['bom_routing_id' => $routing->id, 'sequence' => $sequence],
                    [
                        'work_center_id' => $centers[$centerKey]->id,
                        'operation_name' => $operationName,
                        'setup_minutes' => $setup,
                        'run_minutes_per_unit' => $run,
                    ],
                );
            }
        }
    }

    /**
     * Perintah produksi bulan berjalan: varians menguntungkan, varians tidak menguntungkan,
     * dan satu perintah dirilis yang membentuk beban CRP.
     *
     * @param  array<string, Product>  $products
     * @return array<string, ProductionOrder>
     */
    private function productionOrders(array $products, BomVersion $version, Branch $branch, Warehouse $warehouse, int $companyId): array
    {
        $chair = $products['chair'];
        $standard = $this->standardCosts($version, '10.00');
        $standardConversion = bcadd($standard['labor'], $standard['overhead'], 2);
        $favorableOverhead = bcsub($standardConversion, '250000', 2);
        $unfavorableOverhead = bcadd($standardConversion, '425000', 2);
        $favorableVariance = '-250000.00';
        $unfavorableVariance = '425000.00';

        $definitions = [
            'favorable' => [
                'PRD-2026-0007',
                'completed',
                '10.00',
                2,
                $standard['material'],
                $favorableOverhead,
                $favorableVariance,
                'Efisiensi pemakaian bahan pada batch kursi kerja; sisa potongan triplek dipakai ulang.',
            ],
            'unfavorable' => [
                'PRD-2026-0008',
                'completed',
                '10.00',
                7,
                $standard['material'],
                $unfavorableOverhead,
                $unfavorableVariance,
                'Pemborosan bahan di atas standar karena penyesuaian pola rangka dan penggantian busa.',
            ],
            'released' => [
                'PRD-2026-0009',
                'released',
                '12.00',
                12,
                '0.00',
                '0.00',
                '0.00',
                'Perintah produksi terjadwal untuk pesanan kursi kerja bulan ini.',
            ],
        ];

        $orders = [];

        foreach ($definitions as $key => [$number, $status, $quantity, $dayOffset, $material, $overhead, $variance, $notes]) {
            $existing = ProductionOrder::query()->where('order_number', $number)->first();

            // Status terminal adalah milik pengguna: jangan buka kembali atau timpa barisnya.
            if ($existing !== null && in_array($existing->status, [ProductionOrder::STATUS_COMPLETED, ProductionOrder::STATUS_CANCELLED], true)) {
                $orders[$key] = $existing;

                continue;
            }

            $start = $this->dateWithinCurrentMonth($dayOffset);
            $started = in_array($status, ['in_progress', 'completed'], true);
            $completed = $status === 'completed';

            $order = ProductionOrder::query()->updateOrCreate(
                ['order_number' => $number],
                [
                    'company_id' => $companyId,
                    'product_id' => $chair->id,
                    'branch_id' => $branch->id,
                    'bom_version_id' => $version->id,
                    'source_warehouse_id' => $warehouse->id,
                    'target_warehouse_id' => $warehouse->id,
                    'quantity' => $quantity,
                    'unit_id' => $chair->unit_id,
                    'planned_start_date' => $start->toDateString(),
                    'planned_end_date' => $start->copy()->addDays(4)->toDateString(),
                    'actual_start_date' => $started ? $start->toDateString() : null,
                    'actual_end_date' => $completed ? $start->copy()->addDays(3)->toDateString() : null,
                    'status' => $status,
                    'quantity_completed' => $completed ? $quantity : '0.00',
                    'quantity_scrapped' => '0.00',
                    'material_cost' => $material,
                    'overhead_cost' => $overhead,
                    'variance_cost' => $variance,
                    'total_cost' => bcadd($material, $overhead, 2),
                    'released_at' => $status === 'released' ? $start->copy()->subDay() : null,
                    'notes' => $notes,
                ],
            );

            $this->orderItems($order, $version, $quantity, $completed);
            $orders[$key] = $order;
        }

        return $orders;
    }

    /**
     * Baris bahan hasil ledakan satu tingkat versi BOM; dibuat atau diperbarui per
     * (perintah produksi, produk) tanpa menghapus baris lama agar ID tetap stabil untuk
     * alokasi lot dan mutasi stok.
     */
    private function orderItems(ProductionOrder $order, BomVersion $version, string $quantity, bool $consumed): void
    {
        foreach ($version->lines()->get() as $line) {
            $material = Product::query()->findOrFail($line->raw_material_id);
            $planned = $this->plannedQuantity($line, $quantity);
            $unitCost = bcadd((string) $material->cost, '0', 2);

            ProductionOrderItem::query()->updateOrCreate(
                [
                    'production_order_id' => $order->id,
                    'product_id' => $material->id,
                ],
                [
                    'quantity_planned' => $planned,
                    'unit_id' => $material->unit_id,
                    'quantity_used' => $consumed ? $planned : '0.0000',
                    'unit_cost' => $unitCost,
                    'cost' => $consumed ? bcmul($planned, $unitCost, 2) : '0.00',
                    'waste_percentage' => (string) $line->waste_percentage,
                    'warehouse_id' => $order->source_warehouse_id,
                ],
            );
        }
    }

    /**
     * Biaya standar material + routing untuk kuantitas order (BCMath, tanpa float).
     *
     * @return array{material: string, labor: string, overhead: string}
     */
    private function standardCosts(BomVersion $version, string $quantity): array
    {
        $materialTotal = '0';
        $labor = '0';
        $overhead = '0';

        foreach ($version->lines()->get() as $line) {
            $product = Product::query()->findOrFail($line->raw_material_id);
            $planned = $this->plannedQuantity($line, $quantity);
            $materialTotal = bcadd($materialTotal, bcmul($planned, (string) $product->cost, 8), 8);

            $routing = BomRouting::query()
                ->where('bill_of_material_id', $line->id)
                ->where('is_active', true)
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->with('operations.workCenter')
                ->first();

            if ($routing === null) {
                continue;
            }

            foreach ($routing->operations as $operation) {
                $minutes = bcadd(
                    (string) $operation->setup_minutes,
                    bcmul((string) $operation->run_minutes_per_unit, $quantity, 8),
                    8,
                );
                $hours = bcdiv($minutes, '60', 8);

                $labor = bcadd($labor, bcmul($hours, (string) $operation->workCenter->run_rate_per_hour, 8), 8);
                $overhead = bcadd($overhead, bcmul($hours, (string) $operation->workCenter->overhead_rate_per_hour, 8), 8);
            }
        }

        return [
            'material' => BcMath::round($materialTotal, 2),
            'labor' => BcMath::round($labor, 2),
            'overhead' => BcMath::round($overhead, 2),
        ];
    }

    /**
     * Rencana dan catatan inspeksi mutu: lolos, gagal (lot dikarantina), dan draf.
     *
     * @param  array<string, Product>  $products
     * @param  array<string, ProductionOrder>  $orders
     */
    private function qualityInspections(array $products, array $orders, Branch $branch, Warehouse $warehouse, int $companyId): void
    {
        $chair = $products['chair'];
        $inspectorId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $finalPlan = QcInspectionPlan::query()->updateOrCreate(
            ['company_id' => $companyId, 'code' => 'QCP-2026-0001'],
            [
                'branch_id' => $branch->id,
                'name' => 'Pemeriksaan Akhir Kursi Kerja',
                'stage' => QcInspectionPlan::STAGE_FINAL,
                'product_id' => $chair->id,
                'product_category_id' => null,
                'criteria' => [
                    ['label' => 'Pemeriksaan visual permukaan', 'required' => true],
                    ['label' => 'Dimensi rangka dan dudukan', 'required' => true],
                    ['label' => 'Fungsi roda dan sandaran', 'required' => true],
                ],
                'is_active' => true,
                'notes' => 'Rencana pemeriksaan akhir sebelum barang jadi masuk gudang.',
            ],
        );

        QcInspectionPlan::query()->updateOrCreate(
            ['company_id' => $companyId, 'code' => 'QCP-2026-0002'],
            [
                'branch_id' => $branch->id,
                'name' => 'Pemeriksaan Kedatangan Triplek',
                'stage' => QcInspectionPlan::STAGE_INCOMING,
                'product_id' => $products['plywood']->id,
                'product_category_id' => null,
                'criteria' => [
                    ['label' => 'Ketebalan dan kadar air', 'required' => true],
                    ['label' => 'Cacat permukaan dan retak', 'required' => true],
                ],
                'is_active' => true,
                'notes' => 'Pemeriksaan bahan baku triplek dari pemasok.',
            ],
        );

        $passedLot = ProductLot::query()->firstOrCreate(
            [
                'warehouse_id' => $warehouse->id,
                'product_id' => $chair->id,
                'lot_number' => 'LOT-FG-2026-0001',
            ],
            [
                'branch_id' => $branch->id,
                'company_id' => $companyId,
                'manufacture_date' => $this->dateWithinCurrentMonth(1)->toDateString(),
                'expiry_date' => Carbon::now()->addYears(2)->toDateString(),
                'qty_on_hand' => '10.00',
                'qty_reserved' => '0.00',
                'unit_cost' => '690000.00',
                'status' => ProductLot::STATUS_ACTIVE,
                'notes' => 'Batch kursi kerja yang lolos pemeriksaan akhir.',
            ],
        );

        $failedLot = ProductLot::query()->firstOrCreate(
            [
                'warehouse_id' => $warehouse->id,
                'product_id' => $chair->id,
                'lot_number' => 'LOT-FG-2026-0002',
            ],
            [
                'branch_id' => $branch->id,
                'company_id' => $companyId,
                'manufacture_date' => $this->dateWithinCurrentMonth(6)->toDateString(),
                'expiry_date' => Carbon::now()->addYears(2)->toDateString(),
                'qty_on_hand' => '6.00',
                'qty_reserved' => '0.00',
                'unit_cost' => '690000.00',
                'status' => ProductLot::STATUS_ACTIVE,
                'notes' => 'Batch kursi kerja dengan cacat jahitan sarung busa.',
            ],
        );

        $this->upsertInspection($companyId, 'QCI-2026-0001', [
            'branch_id' => $branch->id,
            'qc_inspection_plan_id' => $finalPlan->id,
            'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
            'source_id' => $orders['favorable']->id,
            'product_id' => $chair->id,
            'product_lot_id' => $passedLot->id,
            'inspected_qty' => '10.0000',
            'passed_qty' => '10.0000',
            'failed_qty' => '0.0000',
            'status' => QcInspection::STATUS_PASSED,
            'inspector_user_id' => $inspectorId,
            'inspected_at' => $this->dateWithinCurrentMonth(4)->setTime(10, 30),
            'results' => [
                ['label' => 'Pemeriksaan visual permukaan', 'result' => 'pass', 'notes' => null],
                ['label' => 'Dimensi rangka dan dudukan', 'result' => 'pass', 'notes' => null],
                ['label' => 'Fungsi roda dan sandaran', 'result' => 'pass', 'notes' => null],
            ],
            'notes' => 'Seluruh unit lolos pemeriksaan akhir.',
        ]);

        $failedInspection = $this->upsertInspection($companyId, 'QCI-2026-0002', [
            'branch_id' => $branch->id,
            'qc_inspection_plan_id' => $finalPlan->id,
            'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
            'source_id' => $orders['unfavorable']->id,
            'product_id' => $chair->id,
            'product_lot_id' => $failedLot->id,
            'inspected_qty' => '10.0000',
            'passed_qty' => '6.0000',
            'failed_qty' => '4.0000',
            'status' => QcInspection::STATUS_FAILED,
            'inspector_user_id' => $inspectorId,
            'inspected_at' => $this->dateWithinCurrentMonth(9)->setTime(14, 0),
            'results' => [
                ['label' => 'Pemeriksaan visual permukaan', 'result' => 'fail', 'notes' => 'Jahitan sarung busa tidak rapi pada empat unit.'],
                ['label' => 'Dimensi rangka dan dudukan', 'result' => 'pass', 'notes' => null],
                ['label' => 'Fungsi roda dan sandaran', 'result' => 'pass', 'notes' => null],
            ],
            'notes' => 'Empat unit gagal dan harus dikarantina untuk perbaikan jahitan.',
        ]);

        $this->upsertInspection($companyId, 'QCI-2026-0003', [
            'branch_id' => $branch->id,
            'qc_inspection_plan_id' => $finalPlan->id,
            'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
            'source_id' => $orders['released']->id,
            'product_id' => $chair->id,
            'product_lot_id' => null,
            'inspected_qty' => '0.0000',
            'passed_qty' => '0.0000',
            'failed_qty' => '0.0000',
            'status' => QcInspection::STATUS_DRAFT,
            'inspector_user_id' => null,
            'inspected_at' => null,
            'results' => null,
            'notes' => 'Menunggu hasil produksi sebelum pemeriksaan akhir.',
        ]);

        $this->upsertInspection($companyId, 'QCI-2026-0004', [
            'branch_id' => $branch->id,
            'qc_inspection_plan_id' => $finalPlan->id,
            'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
            'source_id' => $orders['released']->id,
            'product_id' => $chair->id,
            'product_lot_id' => null,
            'inspected_qty' => '0.0000',
            'passed_qty' => '0.0000',
            'failed_qty' => '0.0000',
            'status' => QcInspection::STATUS_IN_PROGRESS,
            'inspector_user_id' => $inspectorId,
            'inspected_at' => $this->dateWithinCurrentMonth(12)->setTime(9, 0),
            'results' => null,
            'notes' => 'Pemeriksaan akhir sedang berjalan untuk batch produksi terjadwal.',
        ]);

        $this->upsertInspection($companyId, 'QCI-2026-0005', [
            'branch_id' => $branch->id,
            'qc_inspection_plan_id' => $finalPlan->id,
            'source_type' => QcInspection::SOURCE_PRODUCTION_ORDER,
            'source_id' => $orders['favorable']->id,
            'product_id' => $chair->id,
            'product_lot_id' => null,
            'inspected_qty' => '10.0000',
            'passed_qty' => '9.0000',
            'failed_qty' => '1.0000',
            'status' => QcInspection::STATUS_CONDITIONAL,
            'inspector_user_id' => $inspectorId,
            'inspected_at' => $this->dateWithinCurrentMonth(13)->setTime(15, 0),
            'results' => [
                ['label' => 'Pemeriksaan visual permukaan', 'result' => 'pass', 'notes' => null],
                ['label' => 'Dimensi rangka dan dudukan', 'result' => 'fail', 'notes' => 'Satu unit perlu perbaikan jahitan sebelum dikirim.'],
                ['label' => 'Fungsi roda dan sandaran', 'result' => 'pass', 'notes' => null],
            ],
            'notes' => 'Satu unit lulus bersyarat setelah perbaikan ringan di area jahitan.',
        ]);

        // Karantina lot gagal + catat disposisi lewat action yang sama dengan endpoint rekam hasil.
        app(SyncQcInspectionLotStatusAction::class)->execute($failedInspection->refresh(), $inspectorId);
    }

    /**
     * Inspeksi demo: buat bila belum ada, perbarui hanya selama masih draf tanpa hasil.
     * Status, hasil, dan waktu inspeksi yang sudah direkam pengguna tidak ditimpa.
     *
     * @param  array<string, mixed>  $values
     */
    private function upsertInspection(int $companyId, string $number, array $values): QcInspection
    {
        $inspection = QcInspection::query()
            ->where('company_id', $companyId)
            ->where('inspection_number', $number)
            ->first();

        if ($inspection === null) {
            return QcInspection::query()->create([
                'company_id' => $companyId,
                'inspection_number' => $number,
                ...$values,
            ]);
        }

        $recorded = $inspection->status !== QcInspection::STATUS_DRAFT
            || $inspection->inspected_at !== null
            || $inspection->results !== null;

        if (! $recorded) {
            $inspection->update($values);
        }

        return $inspection;
    }

    /**
     * Pesanan subkontrak bawaan: stok komponen disiapkan lewat penyesuaian stok resmi (jurnal
     * seimbang), komponen dikeluarkan lewat action stok, lalu barang jadi diterima dengan biaya
     * konversi sehingga jurnal DR persediaan / CR WIP terbentuk.
     *
     * @param  array<string, Product>  $products
     */
    private function subcontract(array $products, Branch $branch, Warehouse $warehouse, int $companyId): void
    {
        $supplier = Supplier::query()->where('name', 'CV Mebel Jaya Abadi')->first()
            ?? Supplier::query()->orderBy('id')->first();

        if ($supplier === null) {
            return;
        }

        $chair = $products['chair'];
        $line = BillOfMaterial::query()
            ->where('finished_product_id', $chair->id)
            ->where('raw_material_id', $products['frame']->id)
            ->first();

        $order = SubcontractOrder::query()->updateOrCreate(
            ['company_id' => $companyId, 'order_number' => self::SUBCONTRACT_ORDER_NUMBER],
            [
                'branch_id' => $branch->id,
                'supplier_id' => $supplier->id,
                'bill_of_material_id' => $line?->id,
                'production_order_id' => null,
                'due_date' => $this->dateWithinCurrentMonth(18)->toDateString(),
                'notes' => 'Subkontrak perakitan dan finishing kursi kerja untuk pesanan reguler.',
            ],
        );

        $order->refresh();

        $item = $order->items()->firstOrCreate(
            ['product_id' => $chair->id],
            [
                'quantity_sent' => '20.0000',
                'quantity_returned' => '0.0000',
                'quantity_scrap' => '0.0000',
                'unit_cost' => '401500.0000',
                'notes' => 'Kursi kerja dirakit dan difinishing oleh subkontraktor.',
            ],
        );

        $this->subcontractStageOrders($products, $branch, $companyId, $supplier, $line);

        $this->ensureComponentStock($warehouse, [
            [$products['plywood'], '12.0000', '285000.00', 'Stok awal triplek rangka kursi kerja'],
            [$products['wheel'], '20.0000', '68000.00', 'Stok awal set roda kursi kerja'],
            [$products['chair'], '20.0000', '690000.00', 'Stok awal kursi kerja siap jual'],
        ]);

        if ($order->status === SubcontractOrder::STATUS_DRAFT) {
            $order = app(ReleaseSubcontractOrderAction::class)->execute($order);
        }

        if ($order->status === SubcontractOrder::STATUS_ISSUED) {
            $order = app(IssueSubcontractComponentsAction::class)->execute(
                $order,
                $this->dateWithinCurrentMonth(10)->toDateString(),
                [
                    [
                        'product_id' => $products['plywood']->id,
                        'warehouse_id' => $warehouse->id,
                        'quantity' => '12.0000',
                        'unit_cost' => '285000.00',
                        'notes' => 'Triplek rangka untuk 20 unit kursi kerja',
                    ],
                    [
                        'product_id' => $products['wheel']->id,
                        'warehouse_id' => $warehouse->id,
                        'quantity' => '20.0000',
                        'unit_cost' => '68000.00',
                        'notes' => 'Set roda untuk 20 unit kursi kerja',
                    ],
                ],
            );
        }

        if ($order->status !== SubcontractOrder::STATUS_IN_PROGRESS) {
            return;
        }

        if (GoodsReceipt::query()->where('subcontract_order_id', $order->id)->exists()) {
            return;
        }

        if (! $this->conversionJournalReady()) {
            return;
        }

        app(ReceiveSubcontractFinishedGoodsAction::class)->execute($order, [
            'warehouse_id' => $warehouse->id,
            'received_at' => $this->dateWithinCurrentMonth(14)->toDateString(),
            'conversion_cost' => '3250000.00',
            'items' => [
                [
                    'subcontract_order_item_id' => $item->id,
                    'product_id' => $chair->id,
                    'received_qty' => '20.0000',
                    'scrap_qty' => '0.0000',
                    // Biaya aktual per unit = (material 4.780.000 + konversi 3.250.000) / 20 unit.
                    'unit_cost' => '401500.00',
                ],
            ],
        ]);
    }

    /**
     * Pesanan subkontrak pada tahap draft, issued, in_progress, dan cancelled. Pesanan `completed`
     * dibentuk alur utama di atas. Tahap non-terminal tidak memposting stok atau jurnal agar kartu
     * stok dan neraca tetap konsisten.
     *
     * @param  array<string, Product>  $products
     */
    private function subcontractStageOrders(
        array $products,
        Branch $branch,
        int $companyId,
        Supplier $supplier,
        ?BillOfMaterial $line,
    ): void {
        $chair = $products['chair'];

        $stages = [
            [
                'order_number' => 'SCO-2026-0002',
                'status' => SubcontractOrder::STATUS_DRAFT,
                'issued_at' => null,
                'due_date' => $this->dateWithinCurrentMonth(22)->toDateString(),
                'notes' => 'Pesanan subkontrak menunggu konfirmasi jadwal produksi subkontraktor.',
                'quantity_sent' => '15.0000',
                'item_notes' => 'Kursi kerja untuk pesanan reguler cabang Bandung.',
            ],
            [
                'order_number' => 'SCO-2026-0003',
                'status' => SubcontractOrder::STATUS_ISSUED,
                'issued_at' => $this->dateWithinCurrentMonth(6)->setTime(9, 0),
                'due_date' => $this->dateWithinCurrentMonth(20)->toDateString(),
                'notes' => 'Pesanan dirilis ke subkontraktor, menunggu pengeluaran komponen.',
                'quantity_sent' => '12.0000',
                'item_notes' => 'Kursi kerja untuk pesanan distribusi wilayah timur.',
            ],
            [
                'order_number' => 'SCO-2026-0004',
                'status' => SubcontractOrder::STATUS_IN_PROGRESS,
                'issued_at' => $this->dateWithinCurrentMonth(4)->setTime(8, 30),
                'due_date' => $this->dateWithinCurrentMonth(16)->toDateString(),
                'notes' => 'Komponen telah dikirim; perakitan berjalan di workshop subkontraktor.',
                'quantity_sent' => '8.0000',
                'item_notes' => 'Kursi kerja untuk pesanan korporasi.',
            ],
            [
                'order_number' => 'SCO-2026-0005',
                'status' => SubcontractOrder::STATUS_CANCELLED,
                'issued_at' => null,
                'due_date' => $this->dateWithinCurrentMonth(25)->toDateString(),
                'notes' => 'Dibatalkan karena jadwal produksi internal mencukupi.',
                'quantity_sent' => '5.0000',
                'item_notes' => 'Kursi kerja untuk pesanan tambahan yang dialihkan ke produksi internal.',
            ],
        ];

        foreach ($stages as $stage) {
            $order = SubcontractOrder::query()->updateOrCreate(
                ['company_id' => $companyId, 'order_number' => $stage['order_number']],
                [
                    'branch_id' => $branch->id,
                    'supplier_id' => $supplier->id,
                    'bill_of_material_id' => $line?->id,
                    'production_order_id' => null,
                    'status' => $stage['status'],
                    'issued_at' => $stage['issued_at'],
                    'due_date' => $stage['due_date'],
                    'notes' => $stage['notes'],
                ],
            );

            $order->items()->updateOrCreate(
                ['product_id' => $chair->id],
                [
                    'quantity_sent' => $stage['quantity_sent'],
                    'quantity_returned' => '0.0000',
                    'quantity_scrap' => '0.0000',
                    'unit_cost' => '401500.0000',
                    'notes' => $stage['item_notes'],
                ],
            );
        }
    }

    /**
     * Stok awal komponen lewat penyesuaian stok `initial_stock` yang disetujui. Movement dibuat
     * oleh {@see StockPostingService} dan jurnalnya seimbang (DR persediaan / CR modal).
     *
     * @param  list<array{0: Product, 1: string, 2: string, 3: string}>  $components
     */
    private function ensureComponentStock(Warehouse $warehouse, array $components): void
    {
        $userId = User::query()->where('email', config('app.admin'))->value('id')
            ?? User::query()->orderBy('id')->value('id');

        $adjustmentDate = $this->dateWithinCurrentMonth(1);
        $number = sprintf(self::STOCK_ADJUSTMENT_NUMBER_FORMAT, $adjustmentDate->year);

        $adjustment = StockAdjustment::query()
            ->whereIn('adjustment_number', [$number, self::LEGACY_STOCK_ADJUSTMENT_NUMBER])
            ->orderByRaw('CASE WHEN adjustment_number = ? THEN 0 ELSE 1 END', [$number])
            ->first();

        if ($adjustment === null) {
            $adjustment = StockAdjustment::query()->create([
                'adjustment_number' => $number,
                'warehouse_id' => $warehouse->id,
                'adjustment_date' => $adjustmentDate->toDateString(),
                'adjustment_type' => 'initial_stock',
                'status' => 'approved',
                'notes' => 'Persediaan awal komponen untuk pesanan subkontrak furnitur.',
                'approved_by' => $userId,
                'approved_at' => now(),
                'created_by' => $userId,
            ]);
        } elseif ($adjustment->adjustment_number !== $number) {
            // Nomor demo lama diganti di tempat agar movement dan jurnal yang sudah ada tetap
            // menunjuk dokumen yang sama, lalu referensi jurnal ikut diselaraskan.
            $adjustment->forceFill(['adjustment_number' => $number])->save();

            $journal = $adjustment->journalEntry()->first();

            if ($journal !== null) {
                $journal->forceFill([
                    'reference' => $number,
                    'description' => "Stock Adjustment {$number}",
                ])->save();
            }
        }

        foreach ($components as [$product, $quantity, $unitCost, $reason]) {
            StockAdjustmentItem::query()->firstOrCreate(
                ['stock_adjustment_id' => $adjustment->id, 'product_id' => $product->id],
                [
                    'unit_id' => $product->unit_id,
                    'quantity_before' => '0.00',
                    'quantity_adjusted' => $quantity,
                    'quantity_after' => $quantity,
                    'unit_cost' => $unitCost,
                    'total_cost' => bcmul($quantity, $unitCost, 2),
                    'reason' => $reason,
                ],
            );
        }

        DB::transaction(function () use ($adjustment): void {
            app(StockPostingService::class)->postStockAdjustment($adjustment->refresh());

            if ($adjustment->journal_entry_id !== null || ! $this->stockAdjustmentJournalReady()) {
                return;
            }

            app(PostStockAdjustmentJournalAction::class)->execute($adjustment->refresh());
        });
    }

    private function stockAdjustmentJournalReady(): bool
    {
        return $this->accountsReady([
            PostStockAdjustmentJournalAction::INVENTORY_ACCOUNT_CODE,
            PostStockAdjustmentJournalAction::OPENING_STOCK_EQUITY_CODE,
        ]);
    }

    private function conversionJournalReady(): bool
    {
        return $this->accountsReady([
            PostStockAdjustmentJournalAction::INVENTORY_ACCOUNT_CODE,
            PostProductionWipJournalAction::WIP_FALLBACK_CODE,
        ]);
    }

    /**
     * @param  list<string>  $codes
     */
    private function accountsReady(array $codes): bool
    {
        foreach ($codes as $code) {
            if (! Account::query()->where('code', $code)->where('is_active', true)->exists()) {
                return false;
            }
        }

        return true;
    }

    private function plannedQuantity(BillOfMaterial $line, string $quantity): string
    {
        $wasteFactor = bcadd('1', bcdiv((string) $line->waste_percentage, '100', 6), 6);

        return bcmul(bcmul((string) $line->quantity, $quantity, 6), $wasteFactor, 4);
    }

    /**
     * Tanggal offset hari di dalam bulan berjalan (tidak pernah melewati akhir bulan).
     */
    private function dateWithinCurrentMonth(int $dayOffset): Carbon
    {
        $monthStart = Carbon::now()->startOfMonth();
        $maximumOffset = max(0, Carbon::now()->daysInMonth - 1);

        return $monthStart->copy()->addDays(min($dayOffset, $maximumOffset))->startOfDay();
    }
}
