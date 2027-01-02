<?php

use App\Models\Asset;
use App\Models\AssetLocation;
use App\Models\BankReconciliation;
use App\Models\BillOfMaterial;
use App\Models\BomRouting;
use App\Models\BomRoutingOperation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\InventoryStocktake;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestItem;
use App\Models\StockAdjustment;
use App\Models\StockTransfer;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Warehouse;
use App\Models\WorkCenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Id data lain di dalam payload simpan (pemasok, pelanggan, produk, dokumen asal, karyawan) wajib milik perusahaan
 * aktif. Tanpa ini dokumen perusahaan A bisa memakai data perusahaan B dan responsnya menampilkan data itu.
 */
uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Kunci payload per endpoint. `items.*.product_id` berarti setiap baris; `{Model}` pada path = record perusahaan aktif.
 *
 * @return array<string, array<string, class-string<Model>>>
 */
function prcsReferences(): array
{
    $product = ['items.*.product_id' => Product::class];
    $lineTaxes = ['items.*.tax_group_id' => TaxGroup::class, 'items.*.tax_rule_id' => TaxRule::class];

    return [
        'ap-payments' => ['supplier_id' => Supplier::class, 'allocations.*.supplier_bill_id' => SupplierBill::class],
        'ar-receipts' => ['customer_id' => Customer::class, 'allocations.*.customer_invoice_id' => CustomerInvoice::class],
        'assets' => ['supplier_id' => Supplier::class, 'employee_id' => Employee::class, 'asset_location_id' => AssetLocation::class],
        'bank-reconciliations' => ['items.*.journal_entry_line_id' => JournalEntryLine::class],
        'bank-reconciliations/{' . BankReconciliation::class . '}/items' => ['journal_entry_line_id' => JournalEntryLine::class],
        'boms' => ['finished_product_id' => Product::class, 'lines.*.raw_material_id' => Product::class],
        'credit-notes' => ['customer_id' => Customer::class, 'customer_invoice_id' => CustomerInvoice::class, ...$product],
        'customer-invoices' => ['customer_id' => Customer::class, 'tax_group_id' => TaxGroup::class, 'items.*.tax_rule_id' => TaxRule::class, ...$product],
        'reports/demand-forecast/replenishments' => ['items.*.product_id' => Product::class, 'supplier_ids' => Supplier::class],
        'goods-receipts' => ['purchase_order_id' => PurchaseOrder::class, 'received_by' => Employee::class, ...$product],
        'landed-costs' => ['lines.*.supplier_id' => Supplier::class],
        'mes/events' => ['operator_employee_id' => Employee::class, 'bom_routing_operation_id' => BomRoutingOperation::class],
        'petty-cash-funds' => ['custodian_employee_id' => Employee::class],
        'production-orders' => ['product_id' => Product::class, ...$product],
        'projects' => ['project_manager_id' => Employee::class],
        'projects/{' . Project::class . '}/members' => ['employee_id' => Employee::class],
        'purchase-orders' => [
            'supplier_id' => Supplier::class,
            'items.*.purchase_request_item_id' => PurchaseRequestItem::class,
            'items.*.tax_rule_id' => TaxRule::class,
            ...$product,
        ],
        'purchase-requests' => ['requested_by' => Employee::class, ...$product],
        'recurring-journals' => ['lines.*.branch_id' => Branch::class],
        'sales-orders' => [...$product, ...$lineTaxes],
        'sales-quotations' => ['customer_id' => Customer::class, ...$product, ...$lineTaxes],
        'stock-adjustments' => ['inventory_stocktake_id' => InventoryStocktake::class, ...$product],
        'stock-adjustments/{' . StockAdjustment::class . '}/items' => $product,
        'stock-transfers' => ['requested_by' => Employee::class, ...$product],
        'stock-transfers/{' . StockTransfer::class . '}/items' => $product,
        'subscription-plans' => ['product_id' => Product::class, 'tax_group_id' => TaxGroup::class],
        'subscriptions' => ['subscription_plan_id' => SubscriptionPlan::class],
        'supplier-bills' => [
            'supplier_id' => Supplier::class,
            'purchase_order_id' => PurchaseOrder::class,
            'goods_receipt_id' => GoodsReceipt::class,
            'items.*.goods_receipt_item_id' => GoodsReceiptItem::class,
            'items.*.tax_rule_id' => TaxRule::class,
            ...$product,
        ],
        'supplier-returns' => [
            'supplier_id' => Supplier::class,
            'purchase_order_id' => PurchaseOrder::class,
            'goods_receipt_id' => GoodsReceipt::class,
            'items.*.goods_receipt_item_id' => GoodsReceiptItem::class,
            ...$product,
        ],
        'tax-rules' => ['tax_group_id' => TaxGroup::class],
        'withholding-tax-slips' => ['tax_rule_id' => TaxRule::class],
        'warehouse-reorder-points' => ['product_id' => Product::class, 'preferred_supplier_id' => Supplier::class],
    ];
}

/**
 * @return array<string, array{0: string, 1: string, 2: class-string<Model>}>
 */
function prcsDataset(): array
{
    $dataset = [];

    foreach (prcsReferences() as $path => $references) {
        foreach ($references as $key => $model) {
            $dataset[preg_replace('/\{.*\}/', '{id}', $path) . ' ' . $key] = [$path, $key, $model];
        }
    }

    return $dataset;
}

/**
 * Satu record $model milik perusahaan cabang $branch.
 *
 * @param  class-string<Model>  $model
 */
function prcsRecord(string $model, Branch $branch): Model
{
    $warehouse = fn (): int => Warehouse::factory()->create(['branch_id' => $branch->id])->id;

    return match ($model) {
        BomRoutingOperation::class => $model::query()->create([
            'bom_routing_id' => BomRouting::query()->create([
                'company_id' => $branch->company_id,
                'bill_of_material_id' => BillOfMaterial::factory()->create(['finished_product_id' => prcsRecord(Product::class, $branch)->id])->id,
                'code' => "RT-2026-{$branch->id}",
                'name' => 'Perakitan',
            ])->id,
            'sequence' => 1,
            'work_center_id' => WorkCenter::query()->create([
                'company_id' => $branch->company_id,
                'code' => "WC-2026-{$branch->id}",
                'name' => 'Lini Perakitan',
            ])->id,
            'operation_name' => 'Perakitan',
        ]),
        Branch::class => $branch,
        Employee::class => tap(Employee::factory()->create(), fn (Employee $employee) => Employment::factory()->create([
            'employee_id' => $employee->id,
            'company_id' => $branch->company_id,
            'branch_id' => $branch->id,
        ])),
        GoodsReceipt::class, InventoryStocktake::class, PurchaseOrder::class, StockAdjustment::class => $model::factory()->create(['warehouse_id' => $warehouse()]),
        GoodsReceiptItem::class => $model::factory()->create(['goods_receipt_id' => prcsRecord(GoodsReceipt::class, $branch)]),
        JournalEntryLine::class => $model::factory()->create(['journal_entry_id' => prcsRecord(JournalEntry::class, $branch)]),
        PurchaseRequestItem::class => $model::factory()->create(['purchase_request_id' => prcsRecord(PurchaseRequest::class, $branch)]),
        StockTransfer::class => $model::factory()->create(['from_warehouse_id' => $warehouse(), 'to_warehouse_id' => $warehouse()]),
        SubscriptionPlan::class, TaxGroup::class, TaxRule::class => $model::factory()->create(['company_id' => $branch->company_id]),
        default => $model::factory()->create(['branch_id' => $branch->id]),
    };
}

/**
 * Izin yang diminta middleware route, supaya penolakan pada tes pasti berasal dari pemeriksaan perusahaan.
 *
 * @return list<string>
 */
function prcsPermissions(string $url): array
{
    $middleware = Route::getRoutes()->match(Request::create($url, 'POST'))->gatherMiddleware();
    preg_match_all('/permission(?:-any)?:([\w.]+)/', implode(' ', array_filter($middleware, 'is_string')), $matches);

    return $matches[1];
}

/**
 * @return array<string, mixed>
 */
function prcsPayload(string $key, mixed $id): array
{
    $payload = [];

    return data_set($payload, str_replace('*', '0', $key), $id);
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id]);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
});

test('rujukan milik perusahaan lain ditolak sebelum validasi', function (string $path, string $key, string $model) {
    $own = prcsRecord($model, $this->branchA);
    $foreign = prcsRecord($model, $this->branchB);
    $url = '/api/' . preg_replace_callback(
        '/\{(.*)\}/',
        fn (array $match): string => (string) prcsRecord($match[1], $this->branchA)->getRouteKey(),
        $path,
    );
    Sanctum::actingAs(createCompanyUser($this->companyA, prcsPermissions($url)));

    // Database membaca '05', '5.0', dan '5abc' sebagai 5, jadi bentuk itu tidak boleh melewati pemeriksaan.
    foreach ([$foreign->id, "0{$foreign->id}", "{$foreign->id}.0", "{$foreign->id}abc"] as $id) {
        postJson($url, prcsPayload($key, $id))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect(postJson($url, prcsPayload($key, $own->id))->status())->not->toBe(403);
    postJson($url, prcsPayload($key, 999999))->assertUnprocessable();
})->with(prcsDataset());

test('ubah dokumen dengan rujukan perusahaan lain ditolak dan datanya tidak berubah', function () {
    $order = prcsRecord(PurchaseOrder::class, $this->branchA);
    $before = $order->fresh()->getAttributes();
    Sanctum::actingAs(createCompanyUser($this->companyA, ['purchase_order', 'purchase_order.edit']));

    putJson("/api/purchase-orders/{$order->getRouteKey()}", [
        'notes' => 'Diubah',
        'supplier_id' => prcsRecord(Supplier::class, $this->branchB)->id,
    ])->assertForbidden();

    expect($order->fresh()->getAttributes())->toBe($before);
});

test('aset yang pemegangnya sudah pindah perusahaan tetap bisa diubah', function () {
    $moved = prcsRecord(Employee::class, $this->branchB);
    $asset = Asset::factory()->create(['branch_id' => $this->branchA->id, 'employee_id' => $moved->id]);
    Sanctum::actingAs(createCompanyUser($this->companyA, ['asset', 'asset.edit']));

    putJson("/api/assets/{$asset->ulid}", ['employee_id' => $moved->id, 'notes' => 'Dicat ulang'])->assertOk();
    putJson("/api/assets/{$asset->ulid}", ['employee_id' => prcsRecord(Employee::class, $this->branchB)->id])->assertForbidden();

    expect($asset->fresh()->notes)->toBe('Dicat ulang')
        ->and($asset->fresh()->employee_id)->toBe($moved->id);
});

test('produk pada baris dokumen lama yang sudah milik perusahaan lain tetap bisa dikirim ulang', function () {
    $order = prcsRecord(PurchaseOrder::class, $this->branchA);
    $moved = prcsRecord(Product::class, $this->branchB);
    PurchaseOrderItem::factory()->create(['purchase_order_id' => $order->id, 'product_id' => $moved->id]);
    $url = "/api/purchase-orders/{$order->getRouteKey()}";
    Sanctum::actingAs(createCompanyUser($this->companyA, ['purchase_order', 'purchase_order.edit']));

    expect(putJson($url, prcsPayload('items.*.product_id', $moved->id))->status())->not->toBe(403);
    putJson($url, prcsPayload('items.*.product_id', prcsRecord(Product::class, $this->branchB)->id))->assertForbidden();
    // Tersimpan di baris bukan berarti boleh dipakai di kolom lain.
    putJson($url, prcsPayload('items.*.purchase_request_item_id', prcsRecord(PurchaseRequestItem::class, $this->branchB)->id))->assertForbidden();
});

test('pemegang view_all_companies memakai data perusahaan yang dipilih', function () {
    $url = '/api/purchase-orders';
    $headers = ['X-Company-Id' => (string) $this->companyB->id];
    Sanctum::actingAs(createCompanyUser($this->companyA, [...prcsPermissions($url), 'view_all_companies']));

    postJson($url, prcsPayload('supplier_id', prcsRecord(Supplier::class, $this->branchB)->id), $headers)->assertUnprocessable();
    postJson($url, prcsPayload('supplier_id', prcsRecord(Supplier::class, $this->branchA)->id), $headers)->assertForbidden();
});

test('pratinjau harga paket langganan menolak pelanggan perusahaan lain', function () {
    $plan = prcsRecord(SubscriptionPlan::class, $this->branchA);
    $url = "/api/subscription-plans/{$plan->ulid}/preview-price?customer_id=";
    Sanctum::actingAs(createCompanyUser($this->companyA, ['subscription_plan']));

    getJson($url . prcsRecord(Customer::class, $this->branchB)->id)
        ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    getJson($url . prcsRecord(Customer::class, $this->branchA)->id)->assertOk();
});

test('produk bersama tanpa perusahaan dan cabang boleh dipakai semua perusahaan', function () {
    $url = '/api/purchase-requests';
    $product = Product::factory()->create(['branch_id' => null]);
    Product::query()->whereKey($product->id)->update(['company_id' => null]);

    foreach ([$this->companyA, $this->companyB] as $company) {
        Sanctum::actingAs(createCompanyUser($company, prcsPermissions($url)));
        postJson($url, prcsPayload('items.*.product_id', $product->id))->assertUnprocessable();
    }
});
