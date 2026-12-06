<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerCategory;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DocumentSequence;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderBillingMilestone;
use App\Models\SalesOrderItem;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('sales-orders');

/**
 * Pengguna dengan izin induk `sales_order` (syarat grup rute) plus izin aksi yang DIBERIKAN.
 *
 * @param  list<string>  $actions
 */
function soUser(?Branch $branch, array $actions = []): User
{
    return CreatesBranchScopedUser::make($branch?->id, ['sales_order'], $actions);
}

/**
 * Tahun fiskal yang memuat hari ini (dibutuhkan penagihan). Dibuat idempoten untuk tes ini saja.
 */
function soFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'start_date' => Carbon::today()->startOfYear()->toDateString(),
        'end_date' => Carbon::today()->endOfYear()->toDateString(),
    ]);
}

/**
 * Definisi nomor `sales_order` (prefix SO, padding 6) untuk tes yang membuat SO lewat API.
 */
function soDefinition(): DocumentSequence
{
    return DocumentSequence::query()->firstOrCreate(
        [
            'company_id' => DocumentSequence::DEFAULT_COMPANY_ID,
            'branch_id' => null,
            'document_type' => 'sales_order',
            'period_key' => DocumentSequence::PERIOD_ALL,
        ],
        [
            'prefix' => 'SO',
            'format_pattern' => '{PREFIX}-{YYYY}-{SEQ}',
            'reset_policy' => 'yearly',
            'padding' => 6,
            'last_number' => 0,
            'is_active' => true,
        ],
    );
}

/**
 * Pelanggan + akun pendapatan + produk jasa, seluruhnya milik satu tes.
 *
 * @return array{customer: Customer, account: Account, service: Product}
 */
function soFixtures(Branch $branch, array $customerOverrides = []): array
{
    $category = CustomerCategory::factory()->create();
    $customer = Customer::factory()->create(array_merge([
        'branch_id' => $branch->id,
        'category_id' => $category->id,
    ], $customerOverrides));
    $account = Account::factory()->create(['type' => 'revenue']);
    $service = Product::factory()->service()->create();

    return ['customer' => $customer, 'account' => $account, 'service' => $service];
}

/**
 * Payload SO mode standar berisi satu baris jasa dengan akun pendapatan.
 *
 * @param  array<string, mixed>  $fixtures
 * @return array<string, mixed>
 */
function soPayload(Branch $branch, array $fixtures, array $overrides = []): array
{
    return array_merge([
        'customer_id' => $fixtures['customer']->id,
        'branch_id' => $branch->id,
        'order_date' => Carbon::today()->toDateString(),
        'billing_mode' => 'standard',
        'items' => [
            [
                'item_type' => 'service',
                'product_id' => $fixtures['service']->id,
                'account_id' => $fixtures['account']->id,
                'description' => 'Jasa instalasi',
                'quantity' => 2,
                'unit_price' => 100000,
            ],
        ],
    ], $overrides);
}

/**
 * SO berstatus confirmed langsung dari model (tanpa melewati API), untuk tes penagihan.
 */
function soConfirmedService(Branch $branch, array $fixtures, string $quantity = '2.00', string $unitPrice = '100000.00'): SalesOrder
{
    $line = bcmul($quantity, $unitPrice, 2);
    $order = SalesOrder::factory()->create([
        'customer_id' => $fixtures['customer']->id,
        'branch_id' => $branch->id,
        'default_warehouse_id' => null,
        'billing_mode' => 'standard',
        'status' => SalesOrder::STATUS_CONFIRMED,
        'subtotal' => $line,
        'grand_total' => $line,
        'billed_amount' => '0.00',
        'order_date' => Carbon::today()->toDateString(),
    ]);

    SalesOrderItem::query()->create([
        'sales_order_id' => $order->id,
        'product_id' => $fixtures['service']->id,
        'item_type' => SalesOrderItem::ITEM_TYPE_SERVICE,
        'account_id' => $fixtures['account']->id,
        'description' => 'Jasa instalasi',
        'quantity' => $quantity,
        'unit_price' => $unitPrice,
        'price_source' => SalesOrderItem::PRICE_SOURCE_MANUAL_OVERRIDE,
        'discount_percent' => '0.00',
        'tax_percent' => '0.0000',
        'is_tax_inclusive' => false,
        'tax_amount' => '0.00',
        'line_total' => $line,
        'sort_order' => 0,
    ]);

    return $order->refresh();
}

test('SO dibuat dengan ulid publik, nomor SO-YYYY-000001, dan dibaca lewat ulid', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    Sanctum::actingAs(soUser($branch, ['sales_order.create']));

    $created = postJson('/api/sales-orders', soPayload($branch, $fixtures))->assertCreated();

    $ulid = $created->json('data.ulid');
    expect($ulid)->toHaveLength(26)
        ->and($created->json('data.order_number'))->toMatch('/^SO-\d{4}-\d{6}$/')
        ->and($created->json('data.status'))->toBe('draft');

    getJson("/api/sales-orders/{$ulid}")->assertOk()->assertJsonPath('data.ulid', $ulid);

    config(['ulid.numeric_route_fallback' => false]);
    getJson('/api/sales-orders/' . $created->json('data.id'))->assertNotFound();
});

test('SO dari cabang lain mengembalikan 404 untuk show, update, delete, confirm, cancel, dan bill', function () {
    soDefinition();
    soFiscalYear();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $fixtures = soFixtures($otherBranch);

    $foreign = soConfirmedService($otherBranch, $fixtures);
    Sanctum::actingAs(soUser($ownBranch, [
        'sales_order.edit', 'sales_order.delete', 'sales_order.approve',
    ]));

    getJson("/api/sales-orders/{$foreign->ulid}")->assertNotFound();
    putJson("/api/sales-orders/{$foreign->ulid}", soPayload($otherBranch, $fixtures))->assertNotFound();
    deleteJson("/api/sales-orders/{$foreign->ulid}")->assertNotFound();
    postJson("/api/sales-orders/{$foreign->ulid}/confirm")->assertNotFound();
    postJson("/api/sales-orders/{$foreign->ulid}/cancel")->assertNotFound();
    postJson("/api/sales-orders/{$foreign->ulid}/create-invoice")->assertNotFound();
});

test('payload cabang lain untuk user ber-scope ditolak 403 sebelum validasi, bukan 422', function () {
    soDefinition();
    soFiscalYear();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $fixtures = soFixtures($ownBranch);
    Sanctum::actingAs(soUser($ownBranch, ['sales_order.create']));

    postJson('/api/sales-orders', soPayload($otherBranch, $fixtures, ['items' => []]))->assertForbidden();
});

test('payload tidak valid di PUT dan milestone tanpa jadwal ditolak 422 untuk cabang sendiri', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    Sanctum::actingAs(soUser($branch, ['sales_order.create', 'sales_order.edit']));

    $created = postJson('/api/sales-orders', soPayload($branch, $fixtures))->assertCreated();
    $ulid = $created->json('data.ulid');

    putJson("/api/sales-orders/{$ulid}", soPayload($branch, $fixtures, ['items' => []]))->assertUnprocessable();

    postJson('/api/sales-orders', soPayload($branch, $fixtures, [
        'billing_mode' => 'milestone',
        'milestones' => [],
    ]))->assertUnprocessable();
});

test('konversi penawaran menghasilkan SO draft, status penawaran converted, dan konversi kedua 422', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);

    $quotation = SalesQuotation::query()->create([
        'quotation_number' => 'SQ-2026-000901',
        'customer_id' => $fixtures['customer']->id,
        'branch_id' => $branch->id,
        'quotation_date' => Carbon::today()->toDateString(),
        'currency' => 'IDR',
        'subtotal' => '200000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => '200000.00',
        'status' => SalesQuotation::STATUS_APPROVED,
    ]);
    SalesQuotationItem::query()->create([
        'sales_quotation_id' => $quotation->id,
        'product_id' => $fixtures['service']->id,
        'item_type' => SalesQuotationItem::TYPE_SERVICE,
        'account_id' => $fixtures['account']->id,
        'description' => 'Jasa instalasi',
        'quantity' => '2.00',
        'unit_price' => '100000.00',
        'price_source' => SalesQuotationItem::PRICE_SOURCE_MANUAL_OVERRIDE,
        'discount_percent' => '0.00',
        'tax_percent' => '0.0000',
        'is_tax_inclusive' => false,
        'tax_amount' => '0.00',
        'line_total' => '200000.00',
        'sort_order' => 0,
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['sales_quotation'], ['sales_quotation.convert']));

    $response = postJson("/api/sales-quotations/{$quotation->ulid}/convert-to-order")->assertCreated();

    expect($response->json('data.status'))->toBe('draft')
        ->and($response->json('data.sales_quotation_id'))->toBe($quotation->id)
        ->and($response->json('data.grand_total'))->toBe('200000.00');

    expect($quotation->refresh()->status)->toBe(SalesQuotation::STATUS_CONVERTED);

    postJson("/api/sales-quotations/{$quotation->ulid}/convert-to-order")->assertUnprocessable();
});

test('konversi penawaran ditolak 403 tanpa izin sales_quotation.convert', function () {
    soDefinition();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);

    $quotation = SalesQuotation::query()->create([
        'quotation_number' => 'SQ-2026-000902',
        'customer_id' => $fixtures['customer']->id,
        'branch_id' => $branch->id,
        'quotation_date' => Carbon::today()->toDateString(),
        'currency' => 'IDR',
        'subtotal' => '0.00',
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => '0.00',
        'status' => SalesQuotation::STATUS_APPROVED,
    ]);

    Sanctum::actingAs(CreatesBranchScopedUser::make($branch->id, ['sales_quotation']));

    postJson("/api/sales-quotations/{$quotation->ulid}/convert-to-order")->assertForbidden();
});

test('confirm diblokir credit_hold dan batas kredit, 403 bila override tanpa izin, dan sukses bila diizinkan', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $held = soFixtures($branch, ['credit_hold' => true]);
    $heldOrder = soConfirmedService($branch, $held);
    $heldOrder->forceFill(['status' => SalesOrder::STATUS_DRAFT])->save();

    Sanctum::actingAs(soUser($branch, ['sales_order.approve']));
    postJson("/api/sales-orders/{$heldOrder->ulid}/confirm")->assertUnprocessable();

    $limited = soFixtures($branch, ['credit_limit' => '1000.00']);
    $limitedOrder = soConfirmedService($branch, $limited);
    $limitedOrder->forceFill(['status' => SalesOrder::STATUS_DRAFT])->save();

    postJson("/api/sales-orders/{$limitedOrder->ulid}/confirm", ['override_credit' => true])->assertForbidden();

    Sanctum::actingAs(soUser($branch, ['sales_order.approve', 'sales_order.override_credit']));
    postJson("/api/sales-orders/{$limitedOrder->ulid}/confirm", ['override_credit' => true])
        ->assertOk()
        ->assertJsonPath('data.status', SalesOrder::STATUS_CONFIRMED);
});

test('SO jasa non-stok: create-invoice menautkan faktur dan baris, billed_quantity naik, tagihan kedua 422', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    $order = soConfirmedService($branch, $fixtures, '2.00', '100000.00');

    Sanctum::actingAs(soUser($branch, ['sales_order.edit']));

    $response = postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertCreated();
    $invoiceId = $response->json('data.id');

    $invoice = CustomerInvoice::query()->findOrFail($invoiceId);
    expect($invoice->sales_order_id)->toBe($order->id)
        ->and($invoice->status)->toBe('draft')
        ->and($invoice->invoice_number)->toMatch('/^INV-\d{4}-\d{6}$/');

    $line = CustomerInvoiceItem::query()->where('customer_invoice_id', $invoiceId)->firstOrFail();
    $item = SalesOrderItem::query()->where('sales_order_id', $order->id)->firstOrFail();
    expect($line->sales_order_item_id)->toBe($item->id)
        ->and((string) $item->refresh()->billed_quantity)->toBe('2.00')
        ->and((string) $order->refresh()->billed_amount)->toBe('200000.00');

    postJson("/api/sales-orders/{$order->ulid}/create-invoice")->assertUnprocessable();
});

test('penagihan milestone 30% lalu 70% menghasilkan dua faktur, billed_amount = grand_total, lalu completed', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    Sanctum::actingAs(soUser($branch, ['sales_order.create', 'sales_order.edit']));

    $payload = soPayload($branch, $fixtures, [
        'billing_mode' => 'milestone',
        'milestones' => [
            ['sequence' => 1, 'name' => 'Uang Muka 30%', 'percentage' => 30, 'amount' => 60000],
            ['sequence' => 2, 'name' => 'Serah Terima 70%', 'percentage' => 70, 'amount' => 140000],
        ],
    ]);

    $created = postJson('/api/sales-orders', $payload)->assertCreated();
    $ulid = $created->json('data.ulid');
    $order = SalesOrder::query()->where('ulid', $ulid)->firstOrFail();

    // Konfirmasi lewat model agar tes fokus pada penagihan (konfirmasi sudah diuji terpisah).
    $order->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();

    $m1 = SalesOrderBillingMilestone::query()->where('sales_order_id', $order->id)->where('sequence', 1)->firstOrFail();
    $m2 = SalesOrderBillingMilestone::query()->where('sales_order_id', $order->id)->where('sequence', 2)->firstOrFail();

    postJson("/api/sales-orders/{$ulid}/milestones/{$m1->ulid}/bill")->assertCreated();
    expect($order->refresh()->status)->toBe(SalesOrder::STATUS_PARTIALLY_BILLED);

    postJson("/api/sales-orders/{$ulid}/milestones/{$m2->ulid}/bill")->assertCreated();

    $order->refresh();
    expect((string) $order->billed_amount)->toBe((string) $order->grand_total)
        ->and($order->status)->toBe(SalesOrder::STATUS_COMPLETED);

    $invoices = CustomerInvoice::query()->where('sales_order_id', $order->id)->get();
    expect($invoices)->toHaveCount(2)
        ->and($invoices->pluck('sales_order_milestone_id')->sort()->values()->all())
        ->toBe([$m1->id, $m2->id]);

    postJson("/api/sales-orders/{$ulid}/milestones/{$m1->ulid}/bill")->assertUnprocessable();
});

test('validasi milestone: total persentase atau nominal harus menutup 100%', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    Sanctum::actingAs(soUser($branch, ['sales_order.create']));

    postJson('/api/sales-orders', soPayload($branch, $fixtures, [
        'billing_mode' => 'milestone',
        'milestones' => [
            ['sequence' => 1, 'name' => 'Termin Tunggal', 'percentage' => 50, 'amount' => 50000],
        ],
    ]))->assertUnprocessable();
});

test('milestone dari SO lain tidak bisa ditagih lewat URL SO ini (scoped, bukan id mentah)', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    Sanctum::actingAs(soUser($branch, ['sales_order.create', 'sales_order.edit']));

    $payload = fn (string $name) => soPayload($branch, $fixtures, [
        'billing_mode' => 'milestone',
        'milestones' => [
            ['sequence' => 1, 'name' => $name, 'percentage' => 100, 'amount' => 200000],
        ],
    ]);

    $first = postJson('/api/sales-orders', $payload('Termin A'))->assertCreated();
    $second = postJson('/api/sales-orders', $payload('Termin B'))->assertCreated();

    $firstOrder = SalesOrder::query()->where('ulid', $first->json('data.ulid'))->firstOrFail();
    $firstOrder->forceFill(['status' => SalesOrder::STATUS_CONFIRMED])->save();
    $foreignMilestone = SalesOrderBillingMilestone::query()
        ->where('sales_order_id', $second->json('data.id'))
        ->firstOrFail();

    postJson("/api/sales-orders/{$first->json('data.ulid')}/milestones/{$foreignMilestone->ulid}/bill")
        ->assertNotFound();
});

test('tabel customer_invoices dan credit_notes tetap kompatibel untuk dokumen standalone (FK O2C null)', function () {
    $branch = Branch::factory()->create();
    $fixtures = soFixtures($branch);
    $created = CustomerInvoice::factory()->create([
        'customer_id' => $fixtures['customer']->id,
        'branch_id' => $branch->id,
    ]);

    $invoice = CustomerInvoice::query()->findOrFail($created->getKey());

    expect($invoice->sales_order_id)->toBeNull()
        ->and($invoice->sales_order_milestone_id)->toBeNull()
        ->and($invoice->delivery_order_id)->toBeNull();
});

test('index memfilter status dengan is_string dan membatasi cabang user ber-scope', function () {
    soDefinition();
    soFiscalYear();
    $branch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $fixtures = soFixtures($branch);

    soConfirmedService($branch, $fixtures);
    soConfirmedService($otherBranch, soFixtures($otherBranch));

    Sanctum::actingAs(soUser($branch, ['sales_order']));

    $rows = getJson('/api/sales-orders?status=confirmed')->assertOk()->json('data');

    expect($rows)->toHaveCount(1)
        ->and($rows[0]['branch']['id'])->toBe($branch->id);

    getJson('/api/sales-orders?status[]=confirmed')->assertOk();
});
