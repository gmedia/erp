<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\StockMovement;
use App\Models\StockMovementLot;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Models\WarehouseZone;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Traits\CreatesBranchScopedUser;

/**
 * Fixture bersama test WMS wave/batch picking (T5C1-PR4 #1317, T5C1-PR5 #1318).
 *
 * Semua helper diberi awalan `wmsPick` agar tidak bentrok dengan helper test modul lain
 * (Pest memuat fungsi secara global dalam satu proses).
 */
const WMS_PICK_PERMISSIONS = [
    'warehouse_pick_wave',
    'warehouse_pick_wave.create',
    'warehouse_pick_wave.release',
    'warehouse_pick_wave.confirm_pick',
    'warehouse_pick_wave.confirm_sortation',
    'warehouse_pick_wave.cancel',
    'goods_receipt.create',
    'warehouse_putaway_rule.create',
    'stock_adjustment.create',
    'stock_transfer.create',
];

/**
 * @return array{0: Company, 1: Branch}
 */
function wmsPickCompanyBranch(): array
{
    $company = Company::query()
        ->where('is_default', true)
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [$company, $branch];
}

function wmsPickUser(Branch $branch, array $permissions = WMS_PICK_PERMISSIONS): User
{
    return CreatesBranchScopedUser::make($branch->id, $permissions);
}

function wmsPickWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'code' => 'WH-' . Str::upper(Str::random(6)),
    ]);
}

function wmsPickZone(Warehouse $warehouse): WarehouseZone
{
    return WarehouseZone::query()->create([
        'company_id' => $warehouse->company_id,
        'warehouse_id' => $warehouse->id,
        'code' => 'Z-' . Str::upper(Str::random(6)),
        'name' => 'Zona Penyimpanan',
        'zone_type' => 'storage',
        'temperature_class' => 'ambient',
        'is_active' => true,
    ]);
}

function wmsPickBin(WarehouseZone $zone, string $code, int $sequence, ?string $barcode = null): WarehouseBin
{
    return WarehouseBin::query()->create([
        'company_id' => $zone->company_id,
        'warehouse_id' => $zone->warehouse_id,
        'warehouse_zone_id' => $zone->id,
        'code' => $code,
        'barcode' => $barcode,
        'bin_type' => 'storage',
        'pick_sequence' => $sequence,
        'is_pickable' => true,
        'is_putaway_allowed' => true,
        'is_active' => true,
    ]);
}

function wmsPickProduct(array $overrides = []): Product
{
    return Product::factory()->create(array_merge([
        'type' => 'finished_good',
        'status' => 'active',
        'tracking_mode' => Product::TRACKING_LOT,
        'picking_strategy' => Product::PICKING_FIFO,
    ], $overrides));
}

function wmsPickLot(
    Product $product,
    Warehouse $warehouse,
    string $lotNumber,
    string $quantity,
    ?string $expiryDate = null,
    ?Carbon $createdAt = null,
): ProductLot {
    $lot = ProductLot::query()->create([
        'branch_id' => $warehouse->branch_id,
        'company_id' => $warehouse->company_id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'lot_number' => $lotNumber,
        'manufacture_date' => Carbon::today()->subMonth()->toDateString(),
        'expiry_date' => $expiryDate ?? Carbon::today()->addYear()->toDateString(),
        'qty_on_hand' => $quantity,
        'qty_reserved' => '0.00',
        'unit_cost' => '1000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    if ($createdAt !== null) {
        $lot->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
    }

    return $lot;
}

function wmsPickInbound(Warehouse $warehouse, WarehouseBin $bin, Product $product, ProductLot $lot, string $quantity): void
{
    $movement = StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => '0.0000',
        'balance_after' => $quantity,
        'unit_cost' => '1000.00',
        'average_cost_after' => '1000.00',
    ]);

    StockMovementLot::query()->create([
        'stock_movement_id' => $movement->id,
        'product_lot_id' => $lot->id,
        'product_serial_id' => null,
        'quantity' => $quantity,
        'unit_cost' => '1000.00',
    ]);
}

/**
 * Pergerakan stok masuk tanpa lot untuk produk `none`/`serial`.
 */
function wmsPickUnlotInbound(Warehouse $warehouse, WarehouseBin $bin, Product $product, string $quantity): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'warehouse_bin_id' => $bin->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => '0.0000',
        'balance_after' => $quantity,
        'unit_cost' => '1000.00',
        'average_cost_after' => '1000.00',
    ]);
}

/**
 * SO terkonfirmasi tanpa DO, untuk membuat DO draft via endpoint.
 *
 * @param  array<int, string>  $productQuantities  product_id => quantity
 * @return array{0: SalesOrder, 1: array<int, SalesOrderItem>} product_id => SO item
 */
function wmsPickSalesOrder(Company $company, Branch $branch, Warehouse $warehouse, array $productQuantities): array
{
    $customer = Customer::factory()->create();
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
    ]);

    $items = [];

    foreach ($productQuantities as $productId => $quantity) {
        $items[$productId] = SalesOrderItem::factory()->create([
            'sales_order_id' => $order->id,
            'product_id' => $productId,
            'warehouse_id' => $warehouse->id,
            'item_type' => SalesOrderItem::ITEM_TYPE_STOCKABLE,
            'quantity' => $quantity,
            'delivered_quantity' => '0.00',
            'unit_price' => '100000.00',
            'line_total' => '100000.00',
        ]);
    }

    return [$order, $items];
}

/**
 * @param  array<int, string>  $productQuantities  product_id => quantity
 * @return array{0: DeliveryOrder, 1: list<DeliveryOrderItem>}
 */
function wmsPickDeliveryOrder(
    Company $company,
    Branch $branch,
    Warehouse $warehouse,
    array $productQuantities,
): array {
    $fiscalYear = FiscalYear::factory()->create();
    $customer = Customer::factory()->create();
    $order = SalesOrder::factory()->create([
        'branch_id' => $branch->id,
        'company_id' => $company->id,
        'customer_id' => $customer->id,
        'default_warehouse_id' => $warehouse->id,
        'status' => SalesOrder::STATUS_CONFIRMED,
    ]);

    $deliveryOrder = DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-2027-' . str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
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

    foreach ($productQuantities as $productId => $quantity) {
        $soItem = SalesOrderItem::factory()->create([
            'sales_order_id' => $order->id,
            'product_id' => $productId,
            'warehouse_id' => $warehouse->id,
            'quantity' => $quantity,
            'delivered_quantity' => '0.00',
        ]);

        $items[] = DeliveryOrderItem::query()->create([
            'delivery_order_id' => $deliveryOrder->id,
            'sales_order_item_id' => $soItem->id,
            'product_id' => $productId,
            // Selaras SaveDeliveryOrderDraftAction: ordered = baris SO penuh, delivered = kirim DO ini.
            'quantity_ordered' => $quantity,
            'quantity_delivered' => $quantity,
            'unit_cost' => '1000.00',
            'cogs_amount' => '0.00',
        ]);
    }

    return [$deliveryOrder, $items];
}

/**
 * @return array{0: Company, 1: Branch, 2: User, 3: Warehouse, 4: WarehouseBin, 5: WarehouseBin}
 */
function wmsPickFixture(): array
{
    [$company, $branch] = wmsPickCompanyBranch();
    $user = wmsPickUser($branch);
    $warehouse = wmsPickWarehouse($branch);
    $zone = wmsPickZone($warehouse);
    $binA = wmsPickBin($zone, 'A-01-01', 10, 'BC-A0101');
    $binB = wmsPickBin($zone, 'B-01-01', 20, 'BC-B0101');

    return [$company, $branch, $user, $warehouse, $binA, $binB];
}
