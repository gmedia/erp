<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryStocktake;
use App\Models\InventoryStocktakeItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

/*
 * Batas perusahaan dan cabang tujuh laporan pembelian dan persediaan, di layar dan di berkas ekspor.
 * Setiap gudang hanya punya satu dokumen, jadi nama gudang menunjukkan dokumen mana yang tampil.
 */

uses(RefreshDatabase::class)->group('purchasing-inventory-report-scope');

/**
 * Laporan => letak totalnya pada respons JSON (null = laporan tanpa total).
 *
 * @return array<string, string|null>
 */
function pirsReports(): array
{
    return [
        'purchase-history' => 'summary.totals.ordered_quantity',
        'purchase-order-status' => null,
        'goods-receipt' => 'summary.totals.total_received_quantity',
        'stock-movement' => null,
        'stock-adjustment' => null,
        'inventory-valuation' => 'meta.in_transit.total_quantity',
        'inventory-stocktake-variance' => null,
    ];
}

function pirsSeedDocument(string $report, Warehouse $warehouse, int $quantity): void
{
    $inWarehouse = ['warehouse_id' => $warehouse->id];

    match ($report) {
        'purchase-history', 'purchase-order-status' => PurchaseOrderItem::factory()->create([
            'purchase_order_id' => PurchaseOrder::factory()->state($inWarehouse),
            'quantity' => $quantity,
        ]),
        'goods-receipt' => GoodsReceiptItem::factory()->create([
            'goods_receipt_id' => GoodsReceipt::factory()->state([
                ...$inWarehouse,
                'purchase_order_id' => PurchaseOrder::factory()->state($inWarehouse),
                'status' => 'confirmed',
            ]),
            'quantity_received' => $quantity,
        ]),
        'stock-movement', 'inventory-valuation' => StockMovement::factory()->create($inWarehouse),
        'stock-adjustment' => StockAdjustmentItem::factory()->create([
            'stock_adjustment_id' => StockAdjustment::factory()->state($inWarehouse),
        ]),
        'inventory-stocktake-variance' => InventoryStocktakeItem::factory()->create([
            'inventory_stocktake_id' => InventoryStocktake::factory()->state($inWarehouse),
            'variance' => $quantity,
            'result' => 'surplus',
        ]),
    };

    // Total laporan valuasi berasal dari barang dalam perjalanan, bukan dari baris stoknya.
    if ($report === 'inventory-valuation') {
        StockTransferItem::factory()->create([
            'stock_transfer_id' => StockTransfer::factory()->state([
                'from_warehouse_id' => $warehouse->id,
                'to_warehouse_id' => Warehouse::factory()->state(['branch_id' => $warehouse->branch_id]),
                'status' => 'in_transit',
            ]),
            'quantity' => $quantity,
        ]);
    }
}

/**
 * Semarang dan Solo: dua cabang perusahaan default. Surabaya: cabang perusahaan lain.
 * Jumlahnya 1, 10, dan 100 supaya total menunjukkan dokumen mana yang ikut dihitung.
 *
 * @return array<string, Warehouse>
 */
function pirsSeed(string $report): array
{
    $default = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $other = Company::factory()->create();
    $warehouses = [];

    foreach ([
        ['Gudang Semarang', $default, 1],
        ['Gudang Solo', $default, 10],
        ['Gudang Surabaya', $other, 100],
    ] as [$name, $company, $quantity]) {
        $warehouses[$name] = Warehouse::factory()->create([
            'name' => $name,
            'branch_id' => Branch::factory()->state(['company_id' => $company->id]),
        ]);

        pirsSeedDocument($report, $warehouses[$name], $quantity);
    }

    return $warehouses;
}

/**
 * Tanpa $branchId, pengguna berada di perusahaan default dan tidak terikat cabang.
 *
 * @param  array<int, string>  $extraPermissions
 */
function pirsActingAs(string $report, ?int $branchId = null, array $extraPermissions = []): void
{
    $permission = str_replace('-', '_', $report) . '_report';

    Sanctum::actingAs(CreatesBranchScopedUser::make($branchId, [$permission], $extraPermissions), ['*']);
}

/**
 * @param  array<string, mixed>  $query
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function pirsListedWarehouses(string $report, array $query = [], array $headers = []): array
{
    return getJson("/api/reports/{$report}?" . http_build_query($query), $headers)
        ->assertOk()
        ->collect('data')
        ->pluck('warehouse.name')
        ->sort()
        ->values()
        ->all();
}

/**
 * Dibaca dari berkas Excel yang benar-benar tersimpan, bukan dari Excel::fake().
 *
 * @param  array<string, mixed>  $payload
 * @param  array<string, string>  $headers
 * @return array<int, string>
 */
function pirsExportedWarehouses(string $report, array $payload = [], array $headers = []): array
{
    Storage::fake('public');

    $filename = postJson("/api/reports/{$report}/export", $payload, $headers)->assertOk()->json('filename');
    $rows = Excel::toArray(null, "exports/{$filename}", 'public')[0];
    $column = array_key_first(array_intersect(array_shift($rows), ['Warehouse', 'Warehouse Name']));

    return collect($rows)->pluck($column)->sort()->values()->all();
}

/**
 * @param  array<string, mixed>  $query
 * @param  array<string, string>  $headers
 */
function pirsTotal(string $report, array $query = [], array $headers = []): ?string
{
    return getJson("/api/reports/{$report}?" . http_build_query($query), $headers)
        ->assertOk()
        ->json(pirsReports()[$report]);
}

dataset('pirs-reports', array_keys(pirsReports()));
dataset('pirs-reports-with-totals', array_keys(array_filter(pirsReports())));

test('the list only has rows of the active company', function (string $report) {
    pirsSeed($report);
    pirsActingAs($report);

    expect(pirsListedWarehouses($report))->toBe(['Gudang Semarang', 'Gudang Solo']);
})->with('pirs-reports');

test('the totals only count the active company', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, extraPermissions: ['view_all_companies']);

    $otherCompany = ['X-Company-Id' => (string) $warehouses['Gudang Surabaya']->company_id];

    expect(pirsTotal($report))->toBe('11.00')
        ->and(pirsTotal($report, headers: $otherCompany))->toBe('100.00');
})->with('pirs-reports-with-totals');

test('the export only has rows of the active company', function (string $report) {
    pirsSeed($report);
    pirsActingAs($report);

    expect(pirsExportedWarehouses($report))->toBe(['Gudang Semarang', 'Gudang Solo']);
})->with('pirs-reports');

test('view_all_companies with X-Company-Id shows the other company in the list', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, extraPermissions: ['view_all_companies']);

    $otherCompany = ['X-Company-Id' => (string) $warehouses['Gudang Surabaya']->company_id];

    expect(pirsListedWarehouses($report, headers: $otherCompany))->toBe(['Gudang Surabaya']);
})->with('pirs-reports');

test('view_all_companies with X-Company-Id shows the other company in the export', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, extraPermissions: ['view_all_companies']);

    $otherCompany = ['X-Company-Id' => (string) $warehouses['Gudang Surabaya']->company_id];

    expect(pirsExportedWarehouses($report, headers: $otherCompany))->toBe(['Gudang Surabaya']);
})->with('pirs-reports');

test('a user tied to one branch only sees that branch in the list, even when asking for another', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, $warehouses['Gudang Semarang']->branch_id);

    $otherBranch = ['branch_id' => $warehouses['Gudang Solo']->branch_id];

    expect(pirsListedWarehouses($report, $otherBranch))->toBe(['Gudang Semarang'])
        ->and(pirsListedWarehouses($report))->toBe(['Gudang Semarang']);
})->with('pirs-reports');

test('a user tied to one branch only gets the totals of that branch, even when asking for another', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, $warehouses['Gudang Semarang']->branch_id);

    $otherBranch = ['branch_id' => $warehouses['Gudang Solo']->branch_id];

    expect(pirsTotal($report, $otherBranch))->toBe('1.00')
        ->and(pirsTotal($report))->toBe('1.00');
})->with('pirs-reports-with-totals');

test('a user tied to one branch only exports that branch, even when asking for another', function (string $report) {
    $warehouses = pirsSeed($report);
    pirsActingAs($report, $warehouses['Gudang Semarang']->branch_id);

    $otherBranch = ['branch_id' => $warehouses['Gudang Solo']->branch_id];

    expect(pirsExportedWarehouses($report, $otherBranch))->toBe(['Gudang Semarang'])
        ->and(pirsExportedWarehouses($report))->toBe(['Gudang Semarang']);
})->with('pirs-reports');
