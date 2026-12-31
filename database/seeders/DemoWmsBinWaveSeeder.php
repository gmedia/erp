<?php

namespace Database\Seeders;

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\StockReservation;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehousePickTask;
use App\Models\WarehousePickTaskAllocation;
use App\Models\WarehousePickWave;
use App\Models\WarehouseRack;
use App\Models\WarehouseZone;
use App\Services\StockPostingService;
use App\Support\Demo\DemoCalendar;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Data demo WMS level bin (T5C1-PR7, #1320): hierarki zona/rak/bin, stok ber-lot yang
 * dialokasikan ke bin, serta wave picking draft/rilis/selesai dan satu wave batch.
 *
 * Idempoten: seluruh entitas dicari berdasarkan kunci alami (kode gudang/bin, nomor wave,
 * referensi movement) sehingga `db:seed` kedua tidak menggandakan data. Stok hanya ditulis
 * ke gudang demo terpisah, sehingga saldo gudang lain tidak berubah.
 */
class DemoWmsBinWaveSeeder extends Seeder
{
    private const WAREHOUSE_CODE = 'GD-BDG';

    private const WAREHOUSE_NAME = 'Gudang Distribusi Bandung';

    private const BRANCH_NAME = 'Cabang Bandung';

    private const CUSTOMER_EMAIL = 'pelanggan.gudang@example.com';

    /** Nama kategori resmi dari CustomerCategorySeeder. */
    private const CUSTOMER_CATEGORY = 'Reseller';

    public function run(): void
    {
        $company = $this->company();
        $branch = $this->branch($company);
        $user = $this->user();
        $warehouse = $this->warehouse($branch);

        $zones = $this->zones($company, $warehouse);
        $racks = $this->racks($company, $warehouse, $zones);
        $bins = $this->bins($company, $warehouse, $zones, $racks);

        $products = $this->products();
        $lots = $this->lots($branch, $company, $warehouse, $products);
        $this->stock($warehouse, $bins, $products, $lots);

        $this->waves($company, $branch, $warehouse, $user, $bins, $products, $lots);
    }

    /**
     * Master demo dibuat seolah sudah ada sebelum transaksi pertama, agar invarian
     * "created_at master tidak lebih baru dari transaksi pertama" tetap benar.
     */
    private function backdate(Model $model): void
    {
        if (! $model->wasRecentlyCreated) {
            return;
        }

        $moment = Carbon::today()->subMonths(14)->setTime(8, 0);
        $model->forceFill(['created_at' => $moment, 'updated_at' => $moment])->save();
    }

    private function company(): Company
    {
        $existing = Company::query()->orderByDesc('is_default')->orderBy('id')->first();

        return $existing ?? Company::query()->create([
            'code' => 'ND-01',
            'name' => 'PT Nusantara Distribusi',
            'is_pkp' => true,
            'ownership_percentage' => '100.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    private function branch(Company $company): Branch
    {
        $branch = Branch::query()->firstOrCreate(
            ['name' => self::BRANCH_NAME, 'company_id' => $company->id],
            ['is_pkp' => true],
        );
        $this->backdate($branch);

        return $branch;
    }

    private function user(): User
    {
        $existing = User::query()->orderBy('id')->first();

        if ($existing !== null) {
            return $existing;
        }

        return User::query()->firstOrCreate(
            ['email' => 'petugas.gudang@example.com'],
            [
                'name' => 'Rizky Pratama',
                'password' => bcrypt(Str::random(32)),
            ],
        );
    }

    private function warehouse(Branch $branch): Warehouse
    {
        $warehouse = Warehouse::query()->firstOrCreate(
            ['code' => self::WAREHOUSE_CODE],
            [
                'name' => self::WAREHOUSE_NAME,
                'branch_id' => $branch->id,
            ],
        );
        $this->backdate($warehouse);

        return $warehouse;
    }

    /**
     * @return array<string, WarehouseZone>
     */
    private function zones(Company $company, Warehouse $warehouse): array
    {
        $definitions = [
            'receiving' => ['code' => 'RCV', 'name' => 'Area Penerimaan', 'type' => 'receiving', 'temperature' => 'ambient'],
            'storage' => ['code' => 'STO', 'name' => 'Zona Penyimpanan Utama', 'type' => 'storage', 'temperature' => 'ambient'],
            'picking' => ['code' => 'PIK', 'name' => 'Zona Pick Face', 'type' => 'picking', 'temperature' => 'ambient'],
            'staging' => ['code' => 'STG', 'name' => 'Area Staging Sortasi', 'type' => 'staging', 'temperature' => 'ambient'],
            'quarantine' => ['code' => 'QRN', 'name' => 'Zona Karantina', 'type' => 'quarantine', 'temperature' => 'chilled'],
        ];

        $zones = [];

        foreach ($definitions as $key => $definition) {
            $zones[$key] = WarehouseZone::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'code' => $definition['code']],
                [
                    'company_id' => $company->id,
                    'name' => $definition['name'],
                    'zone_type' => $definition['type'],
                    'temperature_class' => $definition['temperature'],
                    'is_active' => true,
                ],
            );
        }

        return $zones;
    }

    /**
     * @param  array<string, WarehouseZone>  $zones
     * @return array<string, WarehouseRack>
     */
    private function racks(Company $company, Warehouse $warehouse, array $zones): array
    {
        $definitions = [
            'storage_a' => ['zone' => 'storage', 'code' => 'R-01', 'name' => 'Rak Penyimpanan A', 'aisle' => 'A'],
            'storage_b' => ['zone' => 'storage', 'code' => 'R-02', 'name' => 'Rak Penyimpanan B', 'aisle' => 'B'],
            'pick' => ['zone' => 'picking', 'code' => 'R-P1', 'name' => 'Rak Pick Face 1', 'aisle' => 'P'],
        ];

        $racks = [];

        foreach ($definitions as $key => $definition) {
            $racks[$key] = WarehouseRack::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'code' => $definition['code']],
                [
                    'company_id' => $company->id,
                    'warehouse_zone_id' => $zones[$definition['zone']]->id,
                    'name' => $definition['name'],
                    'aisle' => $definition['aisle'],
                    'max_weight_kg' => '800.00',
                    'is_active' => true,
                ],
            );
        }

        return $racks;
    }

    /**
     * @param  array<string, WarehouseZone>  $zones
     * @param  array<string, WarehouseRack>  $racks
     * @return array<string, WarehouseBin>
     */
    private function bins(Company $company, Warehouse $warehouse, array $zones, array $racks): array
    {
        $definitions = [
            'rcv_1' => ['zone' => 'receiving', 'rack' => null, 'code' => 'RCV-01', 'type' => 'receiving', 'sequence' => 5, 'pickable' => false, 'units' => null, 'weight' => null, 'volume' => null],
            'rcv_2' => ['zone' => 'receiving', 'rack' => null, 'code' => 'RCV-02', 'type' => 'receiving', 'sequence' => 6, 'pickable' => false, 'units' => null, 'weight' => null, 'volume' => null],
            'storage_1' => ['zone' => 'storage', 'rack' => 'storage_a', 'code' => 'A-01-01', 'type' => 'storage', 'sequence' => 20, 'pickable' => true, 'units' => '400.0000', 'weight' => '600.00', 'volume' => '3.0000'],
            'storage_2' => ['zone' => 'storage', 'rack' => 'storage_a', 'code' => 'A-01-02', 'type' => 'storage', 'sequence' => 21, 'pickable' => true, 'units' => '400.0000', 'weight' => '600.00', 'volume' => '3.0000'],
            'storage_3' => ['zone' => 'storage', 'rack' => 'storage_b', 'code' => 'A-02-01', 'type' => 'storage', 'sequence' => 22, 'pickable' => true, 'units' => '250.0000', 'weight' => '500.00', 'volume' => '2.0000'],
            'pick_1' => ['zone' => 'picking', 'rack' => 'pick', 'code' => 'PF-01', 'type' => 'pick_face', 'sequence' => 30, 'pickable' => true, 'units' => '120.0000', 'weight' => '200.00', 'volume' => '1.0000'],
            'pick_2' => ['zone' => 'picking', 'rack' => 'pick', 'code' => 'PF-02', 'type' => 'pick_face', 'sequence' => 31, 'pickable' => true, 'units' => '80.0000', 'weight' => '180.00', 'volume' => '0.9000'],
            'pick_3' => ['zone' => 'picking', 'rack' => 'pick', 'code' => 'PF-03', 'type' => 'pick_face', 'sequence' => 32, 'pickable' => true, 'units' => '150.0000', 'weight' => '150.00', 'volume' => '0.8000'],
            'staging_1' => ['zone' => 'staging', 'rack' => null, 'code' => 'STG-01', 'type' => 'staging', 'sequence' => 40, 'pickable' => false, 'units' => '60.0000', 'weight' => '120.00', 'volume' => '0.6000'],
            'staging_2' => ['zone' => 'staging', 'rack' => null, 'code' => 'STG-02', 'type' => 'staging', 'sequence' => 41, 'pickable' => false, 'units' => '60.0000', 'weight' => '120.00', 'volume' => '0.6000'],
            'quarantine_1' => ['zone' => 'quarantine', 'rack' => null, 'code' => 'QRN-01', 'type' => 'quarantine', 'sequence' => 50, 'pickable' => false, 'units' => '30.0000', 'weight' => '60.00', 'volume' => '0.3000'],
        ];

        $bins = [];

        foreach ($definitions as $key => $definition) {
            $rackId = $definition['rack'] === null ? null : $racks[$definition['rack']]->id;

            $bins[$key] = WarehouseBin::query()->firstOrCreate(
                ['warehouse_id' => $warehouse->id, 'code' => $definition['code']],
                [
                    'company_id' => $company->id,
                    'warehouse_zone_id' => $zones[$definition['zone']]->id,
                    'warehouse_rack_id' => $rackId,
                    'barcode' => 'BC-' . $definition['code'],
                    'bin_type' => $definition['type'],
                    'pick_sequence' => $definition['sequence'],
                    'max_units' => $definition['units'],
                    'max_weight_kg' => $definition['weight'],
                    'max_volume_m3' => $definition['volume'],
                    'is_pickable' => $definition['pickable'],
                    'is_putaway_allowed' => $definition['type'] !== 'staging',
                    'is_active' => true,
                ],
            );
        }

        return $bins;
    }

    /**
     * @return array<string, Product>
     */
    private function products(): array
    {
        $definitions = [
            'oil' => ['code' => 'MG-2L-PRM', 'name' => 'Minyak Goreng Premium 2L', 'weight' => '1.8500', 'volume' => '0.003200', 'strategy' => Product::PICKING_FEFO, 'cost' => '28000.00', 'selling_price' => '35000.00'],
            'rice' => ['code' => 'BRS-5K-PRM', 'name' => 'Beras Premium 5kg', 'weight' => '5.1000', 'volume' => '0.008000', 'strategy' => Product::PICKING_FIFO, 'cost' => '62000.00', 'selling_price' => '75000.00'],
            'soap' => ['code' => 'SBN-100', 'name' => 'Sabun Mandi Batang 100g', 'weight' => '0.1100', 'volume' => '0.000180', 'strategy' => Product::PICKING_FIFO, 'cost' => '3500.00', 'selling_price' => '4500.00'],
            'water' => ['code' => 'AIR-600-D24', 'name' => 'Air Mineral 600ml (dus 24)', 'weight' => '0.6400', 'volume' => '0.001500', 'strategy' => Product::PICKING_FIFO, 'cost' => '38000.00', 'selling_price' => '48000.00'],
        ];

        $category = ProductCategory::query()->firstOrCreate(['name' => 'Sembako']);
        $unit = Unit::query()->firstOrCreate(['name' => 'Buah'], ['symbol' => 'pcs']);
        $this->backdate($category);
        $this->backdate($unit);

        $products = [];

        foreach ($definitions as $key => $definition) {
            $products[$key] = Product::query()->firstOrCreate(
                ['code' => $definition['code']],
                [
                    'name' => $definition['name'],
                    'type' => 'finished_good',
                    'product_category_id' => $category->id,
                    'unit_id' => $unit->id,
                    'tracking_mode' => Product::TRACKING_LOT,
                    'picking_strategy' => $definition['strategy'],
                    'weight_kg' => $definition['weight'],
                    'volume_m3' => $definition['volume'],
                    'cost' => $definition['cost'],
                    'selling_price' => $definition['selling_price'],
                    'status' => 'active',
                ],
            );
            $this->backdate($products[$key]);
        }

        return $products;
    }

    /**
     * @param  array<string, Product>  $products
     * @return array<string, ProductLot>
     */
    private function lots(Branch $branch, Company $company, Warehouse $warehouse, array $products): array
    {
        $definitions = [
            'oil_storage_1' => ['product' => 'oil', 'number' => 'LOT-MG-2601', 'qty' => '120.00', 'expiry' => '+10 months', 'status' => ProductLot::STATUS_ACTIVE],
            'oil_storage_2' => ['product' => 'oil', 'number' => 'LOT-MG-2602', 'qty' => '80.00', 'expiry' => '+14 months', 'status' => ProductLot::STATUS_ACTIVE],
            'oil_pick' => ['product' => 'oil', 'number' => 'LOT-MG-2601-PF', 'qty' => '24.00', 'expiry' => '+10 months', 'status' => ProductLot::STATUS_ACTIVE],
            'rice_storage' => ['product' => 'rice', 'number' => 'LOT-BRS-2601', 'qty' => '60.00', 'expiry' => '+18 months', 'status' => ProductLot::STATUS_ACTIVE],
            'rice_pick' => ['product' => 'rice', 'number' => 'LOT-BRS-2601-PF', 'qty' => '12.00', 'expiry' => '+18 months', 'status' => ProductLot::STATUS_ACTIVE],
            'soap_pick' => ['product' => 'soap', 'number' => 'LOT-SBN-2601', 'qty' => '200.00', 'expiry' => '+24 months', 'status' => ProductLot::STATUS_ACTIVE],
            'water_storage' => ['product' => 'water', 'number' => 'LOT-AIR-2601', 'qty' => '48.00', 'expiry' => '+9 months', 'status' => ProductLot::STATUS_ACTIVE],
            'oil_quarantine' => ['product' => 'oil', 'number' => 'LOT-MG-QRN-2601', 'qty' => '10.00', 'expiry' => '+6 months', 'status' => ProductLot::STATUS_QUARANTINE],
        ];

        $lots = [];

        foreach ($definitions as $key => $definition) {
            $lots[$key] = ProductLot::query()->firstOrCreate(
                [
                    'warehouse_id' => $warehouse->id,
                    'product_id' => $products[$definition['product']]->id,
                    'lot_number' => $definition['number'],
                ],
                [
                    'branch_id' => $branch->id,
                    'company_id' => $company->id,
                    'manufacture_date' => Carbon::today()->subMonths(2)->toDateString(),
                    'expiry_date' => Carbon::today()->modify($definition['expiry'])->toDateString(),
                    'qty_on_hand' => $definition['qty'],
                    'qty_reserved' => '0.00',
                    'unit_cost' => '0.00',
                    'status' => $definition['status'],
                ],
            );
        }

        return $lots;
    }

    /**
     * @param  array<string, WarehouseBin>  $bins
     * @param  array<string, Product>  $products
     * @param  array<string, ProductLot>  $lots
     */
    private function stock(Warehouse $warehouse, array $bins, array $products, array $lots): void
    {
        $placements = [
            ['bin' => 'storage_1', 'lot' => 'oil_storage_1', 'qty' => '120.00', 'days_ago' => 12],
            ['bin' => 'storage_2', 'lot' => 'oil_storage_2', 'qty' => '80.00', 'days_ago' => 10],
            ['bin' => 'pick_1', 'lot' => 'oil_pick', 'qty' => '24.00', 'days_ago' => 8],
            ['bin' => 'storage_3', 'lot' => 'rice_storage', 'qty' => '60.00', 'days_ago' => 9],
            ['bin' => 'pick_2', 'lot' => 'rice_pick', 'qty' => '12.00', 'days_ago' => 7],
            ['bin' => 'pick_3', 'lot' => 'soap_pick', 'qty' => '200.00', 'days_ago' => 6],
            ['bin' => 'storage_1', 'lot' => 'water_storage', 'qty' => '48.00', 'days_ago' => 5],
            ['bin' => 'quarantine_1', 'lot' => 'oil_quarantine', 'qty' => '10.00', 'days_ago' => 4],
        ];

        $scopes = [];

        foreach ($placements as $placement) {
            $bin = $bins[$placement['bin']];
            $lot = $lots[$placement['lot']];
            $reference = 'WMS-BIN-' . $bin->code . '-' . $lot->lot_number;

            $movement = StockMovement::query()->firstOrCreate(
                ['reference_number' => $reference],
                [
                    'product_id' => $lot->product_id,
                    'warehouse_id' => $warehouse->id,
                    'warehouse_bin_id' => $bin->id,
                    'movement_type' => 'goods_receipt',
                    'quantity_in' => $placement['qty'],
                    'quantity_out' => '0.00',
                    'balance_after' => $placement['qty'],
                    'unit_cost' => '0.00',
                    'average_cost_after' => '0.00',
                    'moved_at' => Carbon::today()->subDays($placement['days_ago'])->setTime(9, 0),
                ],
            );

            if ($movement->wasRecentlyCreated) {
                StockMovementLot::query()->create([
                    'stock_movement_id' => $movement->id,
                    'product_lot_id' => $lot->id,
                    'product_serial_id' => null,
                    'quantity' => $placement['qty'],
                    'unit_cost' => '0.00',
                ]);
            }

            $scopes[$lot->product_id . ':' . $warehouse->id] = [(int) $lot->product_id, (int) $warehouse->id];
        }

        app(StockPostingService::class)->rebuildBalances(array_values($scopes));
    }

    /**
     * @param  array<string, WarehouseBin>  $bins
     * @param  array<string, Product>  $products
     * @param  array<string, ProductLot>  $lots
     */
    private function waves(
        Company $company,
        Branch $branch,
        Warehouse $warehouse,
        User $user,
        array $bins,
        array $products,
        array $lots,
    ): void {
        $year = Carbon::now()->format('Y');

        $draft = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000101', WarehousePickWave::STATUS_DRAFT, WarehousePickWave::PICKING_MODE_WAVE, $bins['staging_1']);
        $this->task($draft, $products['oil'], $lots['oil_pick'], $bins['pick_1'], '5.0000', WarehousePickTask::STATUS_PENDING);
        $this->task($draft, $products['rice'], $lots['rice_pick'], $bins['pick_2'], '3.0000', WarehousePickTask::STATUS_PENDING);

        $released = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000102', WarehousePickWave::STATUS_RELEASED, WarehousePickWave::PICKING_MODE_WAVE, $bins['staging_1']);
        $this->task($released, $products['soap'], $lots['soap_pick'], $bins['pick_3'], '10.0000', WarehousePickTask::STATUS_PENDING);

        $inProgress = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000105', WarehousePickWave::STATUS_IN_PROGRESS, WarehousePickWave::PICKING_MODE_WAVE, $bins['staging_1']);
        $this->task($inProgress, $products['oil'], $lots['oil_storage_1'], $bins['storage_1'], '4.0000', WarehousePickTask::STATUS_PICKED);
        $this->task($inProgress, $products['rice'], $lots['rice_storage'], $bins['storage_3'], '4.0000', WarehousePickTask::STATUS_PENDING);

        $completed = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000103', WarehousePickWave::STATUS_COMPLETED, WarehousePickWave::PICKING_MODE_WAVE, $bins['staging_1']);
        $this->task($completed, $products['water'], $lots['water_storage'], $bins['storage_1'], '6.0000', WarehousePickTask::STATUS_PICKED);
        $this->shortTask($completed, $products['oil'], $lots['oil_storage_2'], $bins['storage_2'], '6.0000', '4.0000');

        $cancelled = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000106', WarehousePickWave::STATUS_CANCELLED, WarehousePickWave::PICKING_MODE_WAVE, $bins['staging_1']);
        $this->task($cancelled, $products['soap'], $lots['soap_pick'], $bins['pick_3'], '2.0000', WarehousePickTask::STATUS_CANCELLED);

        $batch = $this->wave($company, $warehouse, $user, 'WAVE-' . $year . '-000104', WarehousePickWave::STATUS_RELEASED, WarehousePickWave::PICKING_MODE_BATCH, $bins['staging_2']);
        $batchTask = $this->task($batch, $products['oil'], $lots['oil_pick'], $bins['pick_1'], '8.0000', WarehousePickTask::STATUS_PENDING);

        if (! $batchTask->allocations()->exists()) {
            [$delivery, $items] = $this->batchDeliveryOrder($company, $branch, $warehouse, $user, $products);

            foreach ([['qty' => '5.0000', 'status' => WarehousePickTaskAllocation::STATUS_PENDING], ['qty' => '3.0000', 'status' => WarehousePickTaskAllocation::STATUS_SORTED]] as $index => $allocation) {
                WarehousePickTaskAllocation::query()->create([
                    'company_id' => $company->id,
                    'warehouse_pick_task_id' => $batchTask->id,
                    'delivery_order_id' => $delivery->id,
                    'delivery_order_item_id' => $items[$index]->id,
                    'target_staging_bin_id' => $bins['staging_2']->id,
                    'allocated_qty' => $allocation['qty'],
                    'sorted_qty' => $allocation['status'] === WarehousePickTaskAllocation::STATUS_SORTED ? $allocation['qty'] : '0.0000',
                    'status' => $allocation['status'],
                ]);
            }
        }
    }

    /**
     * DO draft demo untuk alokasi batch (FK alokasi non-nullable). Idempoten by nomor DO.
     *
     * @param  array<string, Product>  $products
     * @return array{0: DeliveryOrder, 1: list<DeliveryOrderItem>}
     */
    private function batchDeliveryOrder(
        Company $company,
        Branch $branch,
        Warehouse $warehouse,
        User $user,
        array $products,
    ): array {
        $number = 'DO-WMS-' . Carbon::now()->format('Y') . '-0001';
        $existing = DeliveryOrder::query()->where('delivery_number', $number)->first();

        if ($existing !== null) {
            return [$existing, $existing->items()->orderBy('id')->get()->all()];
        }

        $fiscalYear = $this->fiscalYear();
        $customer = $this->customer($company, $branch);

        $revenueAccountId = Account::query()
            ->where('coa_version_id', DemoCalendar::currentCoaVersionId())
            ->where('code', '41000')
            ->value('id');

        $lines = [];
        $subtotal = '0.00';

        foreach ([['product' => 'oil', 'quantity' => '5.0000'], ['product' => 'rice', 'quantity' => '3.0000']] as $sortOrder => $definition) {
            $product = $products[$definition['product']];
            $unitPrice = (string) $product->selling_price;
            $lineTotal = bcmul($definition['quantity'], $unitPrice, 2);
            $subtotal = bcadd($subtotal, $lineTotal, 2);

            $lines[] = [
                'product' => $product,
                'quantity' => $definition['quantity'],
                'unit_price' => $unitPrice,
                'line_total' => $lineTotal,
                'sort_order' => $sortOrder,
            ];
        }

        $order = SalesOrder::query()->create([
            'ulid' => (string) Str::ulid(),
            'order_number' => 'SO-WMS-' . Carbon::now()->format('Y') . '-0001',
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'customer_id' => $customer->id,
            'default_warehouse_id' => $warehouse->id,
            'order_date' => Carbon::today()->toDateString(),
            'expected_delivery_date' => Carbon::today()->addDays(7)->toDateString(),
            'billing_mode' => SalesOrder::BILLING_MODE_STANDARD,
            'currency' => 'IDR',
            'subtotal' => $subtotal,
            'discount_amount' => '0.00',
            'tax_amount' => '0.00',
            'grand_total' => $subtotal,
            'exchange_rate' => '1.000000',
            'base_subtotal' => $subtotal,
            'base_tax_amount' => '0.00',
            'base_grand_total' => $subtotal,
            'status' => SalesOrder::STATUS_CONFIRMED,
            'credit_override_approved' => false,
            'payment_terms' => 'Net 30',
            'notes' => 'Pesanan untuk pengiriman batch gudang.',
            'created_by' => $user->id,
            'confirmed_by' => $user->id,
            'confirmed_at' => Carbon::today()->setTime(10, 0),
        ]);

        $delivery = DeliveryOrder::query()->create([
            'ulid' => (string) Str::ulid(),
            'delivery_number' => $number,
            'sales_order_id' => $order->id,
            'customer_id' => $customer->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'company_id' => $company->id,
            'fiscal_year_id' => $fiscalYear->id,
            'delivery_date' => Carbon::today()->toDateString(),
            'status' => DeliveryOrder::STATUS_DRAFT,
        ]);

        $items = [];

        foreach ($lines as $line) {
            $soItem = SalesOrderItem::query()->create([
                'sales_order_id' => $order->id,
                'product_id' => $line['product']->id,
                'warehouse_id' => $warehouse->id,
                'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
                'unit_id' => $line['product']->unit_id,
                'account_id' => $revenueAccountId,
                'description' => $line['product']->name,
                'quantity' => $line['quantity'],
                'delivered_quantity' => '0.00',
                'returned_quantity' => '0.00',
                'billed_quantity' => '0.00',
                'unit_price' => $line['unit_price'],
                'price_source' => SalesOrderItem::PRICE_SOURCE_CATALOG_DEFAULT,
                'discount_percent' => '0.00',
                'tax_percent' => '0.00',
                'is_tax_inclusive' => false,
                'tax_amount' => '0.00',
                'line_total' => $line['line_total'],
                'sort_order' => $line['sort_order'],
            ]);

            // Pesanan terkonfirmasi selalu memesan stoknya; tanpa ini baris demo tampil sebagai kurang (#2261).
            StockReservation::query()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'warehouse_id' => $warehouse->id,
                'product_id' => $line['product']->id,
                'sales_order_id' => $order->id,
                'sales_order_item_id' => $soItem->id,
                'reserved_qty' => $line['quantity'],
                'fulfilled_qty' => '0.00',
                'released_qty' => '0.00',
                'status' => StockReservation::STATUS_ACTIVE,
                'created_by' => $user->id,
            ]);

            $items[] = DeliveryOrderItem::query()->create([
                'delivery_order_id' => $delivery->id,
                'sales_order_item_id' => $soItem->id,
                'product_id' => $line['product']->id,
                'quantity_ordered' => $line['quantity'],
                'quantity_delivered' => $line['quantity'],
                'unit_cost' => '0.00',
                'cogs_amount' => '0.00',
            ]);
        }

        return [$delivery, $items];
    }

    private function fiscalYear(): FiscalYear
    {
        $today = Carbon::today();

        return FiscalYear::query()
            ->where('start_date', '<=', $today->toDateString())
            ->where('end_date', '>=', $today->toDateString())
            ->first()
            ?? FiscalYear::query()->firstOrCreate(
                ['name' => (string) $today->year],
                [
                    'start_date' => $today->copy()->startOfYear()->toDateString(),
                    'end_date' => $today->copy()->endOfYear()->toDateString(),
                    'status' => 'open',
                ],
            );
    }

    /**
     * Pelanggan aktif cabang demo. Cadangannya dikunci pada email per perusahaan (kunci unik tabel),
     * sehingga pelanggan yang pindah cabang atau nonaktif dipakai ulang, bukan dibuat ganda.
     */
    private function customer(Company $company, Branch $branch): Customer
    {
        $existing = Customer::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'active')
            ->orderBy('id')
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $customer = Customer::query()->firstOrNew(
            ['email' => self::CUSTOMER_EMAIL, 'company_id' => $company->id],
            [
                'name' => 'Toko Sinar Jaya',
                'phone' => '0812-3456-7890',
                'address' => 'Jl. Soekarno-Hatta No. 120, Bandung',
            ],
        );
        $customer->category_id ??= CustomerCategory::query()->firstOrCreate(['name' => self::CUSTOMER_CATEGORY])->id;

        // Pesanan mewajibkan pelanggan aktif di cabang yang sama.
        $customer->fill(['branch_id' => $branch->id, 'status' => 'active'])->save();

        return $customer;
    }

    private function wave(
        Company $company,
        Warehouse $warehouse,
        User $user,
        string $number,
        string $status,
        string $mode,
        WarehouseBin $stagingBin,
    ): WarehousePickWave {
        $released = in_array($status, [
            WarehousePickWave::STATUS_RELEASED,
            WarehousePickWave::STATUS_IN_PROGRESS,
            WarehousePickWave::STATUS_COMPLETED,
        ], true);

        return WarehousePickWave::query()->firstOrCreate(
            ['company_id' => $company->id, 'wave_number' => $number],
            [
                'warehouse_id' => $warehouse->id,
                'status' => $status,
                'picking_mode' => $mode,
                'staging_bin_id' => $stagingBin->id,
                'created_by_user_id' => $user->id,
                'released_by_user_id' => $released ? $user->id : null,
                'released_at' => $released ? Carbon::today()->subDays(3)->setTime(8, 0) : null,
                'completed_at' => $status === WarehousePickWave::STATUS_COMPLETED
                    ? Carbon::today()->subDays(2)->setTime(15, 30)
                    : null,
            ],
        );
    }

    private function shortTask(
        WarehousePickWave $wave,
        Product $product,
        ProductLot $lot,
        WarehouseBin $bin,
        string $requested,
        string $picked,
    ): WarehousePickTask {
        $existing = WarehousePickTask::query()
            ->where('warehouse_pick_wave_id', $wave->id)
            ->where('product_id', $product->id)
            ->where('product_lot_id', $lot->id)
            ->where('source_bin_id', $bin->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        return WarehousePickTask::query()->create([
            'company_id' => $wave->company_id,
            'warehouse_pick_wave_id' => $wave->id,
            'delivery_order_id' => null,
            'delivery_order_item_id' => null,
            'product_id' => $product->id,
            'product_lot_id' => $lot->id,
            'source_bin_id' => $bin->id,
            'target_staging_bin_id' => $wave->staging_bin_id,
            'pick_sequence' => $bin->pick_sequence,
            'requested_qty' => $requested,
            'picked_qty' => $picked,
            'status' => WarehousePickTask::STATUS_SHORT_PICKED,
            'picked_by_user_id' => $wave->created_by_user_id,
            'picked_at' => Carbon::today()->subDays(2)->setTime(14, 0),
        ]);
    }

    private function task(
        WarehousePickWave $wave,
        Product $product,
        ProductLot $lot,
        WarehouseBin $bin,
        string $quantity,
        string $status,
    ): WarehousePickTask {
        $existing = WarehousePickTask::query()
            ->where('warehouse_pick_wave_id', $wave->id)
            ->where('product_id', $product->id)
            ->where('product_lot_id', $lot->id)
            ->where('source_bin_id', $bin->id)
            ->first();

        if ($existing !== null) {
            return $existing;
        }

        $picked = in_array($status, WarehousePickTask::DONE_STATUSES, true);

        return WarehousePickTask::query()->create([
            'company_id' => $wave->company_id,
            'warehouse_pick_wave_id' => $wave->id,
            'delivery_order_id' => null,
            'delivery_order_item_id' => null,
            'product_id' => $product->id,
            'product_lot_id' => $lot->id,
            'source_bin_id' => $bin->id,
            'target_staging_bin_id' => $wave->staging_bin_id,
            'pick_sequence' => $bin->pick_sequence,
            'requested_qty' => $quantity,
            'picked_qty' => $picked ? $quantity : '0.0000',
            'status' => $status,
            'picked_by_user_id' => $picked ? $wave->created_by_user_id : null,
            'picked_at' => $picked ? Carbon::today()->subDays(2)->setTime(14, 0) : null,
        ]);
    }
}
