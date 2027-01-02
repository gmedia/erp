<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\FiscalYear;
use App\Models\IntercompanyAutoDocLink;
use App\Models\IntercompanyAutoDocRule;
use App\Models\JournalEntry;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SalesOrder;
use App\Models\StockReservation;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('intercompany-auto-doc');

const IC_AUTO_DOC_PERMISSIONS = [
    'intercompany_transaction',
    'intercompany_transaction.create',
    'intercompany_transaction.edit',
    'intercompany_transaction.delete',
];

/**
 * Pengguna admin lintas perusahaan dengan izin modul transaksi antar perusahaan.
 *
 * @param  array<int, string>  $extra
 */
function icAutoDocAdmin(array $extra = []): User
{
    return createTestUserWithPermissions([
        'view_all_companies',
        ...IC_AUTO_DOC_PERMISSIONS,
        ...$extra,
    ]);
}

/**
 * Dunia uji: perusahaan pembeli (default), penjual, dan pihak ketiga beserta master terkait.
 *
 * @return array<string, mixed>
 */
function icAutoDocWorld(): array
{
    $buyer = Company::factory()->create(['is_default' => true, 'is_active' => true]);
    $seller = Company::factory()->create(['is_active' => true]);
    $third = Company::factory()->create(['is_active' => true]);

    $buyerBranch = Branch::factory()->create(['company_id' => $buyer->id]);
    $sellerBranch = Branch::factory()->create(['company_id' => $seller->id]);
    $thirdBranch = Branch::factory()->create(['company_id' => $third->id]);

    $buyerSupplier = Supplier::factory()->create(['company_id' => $buyer->id, 'branch_id' => $buyerBranch->id]);
    $sellerSupplier = Supplier::factory()->create(['company_id' => $seller->id, 'branch_id' => $sellerBranch->id]);
    $thirdSupplier = Supplier::factory()->create(['company_id' => $third->id, 'branch_id' => $thirdBranch->id]);

    $sellerCustomer = Customer::factory()->create(['company_id' => $seller->id, 'branch_id' => $sellerBranch->id]);
    $buyerCustomer = Customer::factory()->create(['company_id' => $buyer->id, 'branch_id' => $buyerBranch->id]);
    $thirdCustomer = Customer::factory()->create(['company_id' => $third->id, 'branch_id' => $thirdBranch->id]);

    $buyerWarehouse = Warehouse::factory()->create(['company_id' => $buyer->id, 'branch_id' => $buyerBranch->id]);
    $sellerWarehouse = Warehouse::factory()->create(['company_id' => $seller->id, 'branch_id' => $sellerBranch->id]);
    $thirdWarehouse = Warehouse::factory()->create(['company_id' => $third->id, 'branch_id' => $thirdBranch->id]);

    $fiscalYear = FiscalYear::factory()->create([
        'name' => 'FY-2026-IC-AUTO',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    return [
        'buyer' => $buyer,
        'seller' => $seller,
        'third' => $third,
        'buyerBranch' => $buyerBranch,
        'sellerBranch' => $sellerBranch,
        'thirdBranch' => $thirdBranch,
        'buyerSupplier' => $buyerSupplier,
        'sellerSupplier' => $sellerSupplier,
        'thirdSupplier' => $thirdSupplier,
        'sellerCustomer' => $sellerCustomer,
        'buyerCustomer' => $buyerCustomer,
        'thirdCustomer' => $thirdCustomer,
        'buyerWarehouse' => $buyerWarehouse,
        'sellerWarehouse' => $sellerWarehouse,
        'thirdWarehouse' => $thirdWarehouse,
        'fiscalYear' => $fiscalYear,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function icAutoDocRulePayload(array $world, array $overrides = []): array
{
    return [
        'buyer_company_id' => $world['buyer']->id,
        'seller_company_id' => $world['seller']->id,
        'buyer_branch_id' => $world['buyerBranch']->id,
        'seller_branch_id' => $world['sellerBranch']->id,
        'buyer_supplier_id' => $world['buyerSupplier']->id,
        'seller_customer_id' => $world['sellerCustomer']->id,
        'buyer_warehouse_id' => $world['buyerWarehouse']->id,
        'seller_warehouse_id' => $world['sellerWarehouse']->id,
        'is_enabled' => true,
        'auto_generate_so_from_po' => true,
        'auto_generate_bill_from_invoice' => true,
        'notes' => 'Pairing antar perusahaan',
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function icAutoDocRule(array $world, array $overrides = []): IntercompanyAutoDocRule
{
    return IntercompanyAutoDocRule::query()->create([
        ...icAutoDocRulePayload($world, $overrides),
        'created_by' => null,
        'updated_by' => null,
    ]);
}

/**
 * PO milik perusahaan pembeli dengan dua baris dan total BCMath konsisten.
 *
 * @param  array<string, mixed>  $world
 * @return array{po: PurchaseOrder, items: list<PurchaseOrderItem>}
 */
function icAutoDocPurchaseOrder(array $world, array $overrides = []): array
{
    $unit = Unit::factory()->create();
    $product = Product::factory()->create([
        'company_id' => $world['seller']->id,
        'type' => 'purchased_good',
        'unit_id' => $unit->id,
        'branch_id' => $world['sellerBranch']->id,
    ]);
    $secondProduct = Product::factory()->create([
        'company_id' => $world['seller']->id,
        'type' => 'purchased_good',
        'unit_id' => $unit->id,
        'branch_id' => $world['sellerBranch']->id,
    ]);

    $po = PurchaseOrder::factory()->create([
        'company_id' => $world['buyer']->id,
        'supplier_id' => $world['buyerSupplier']->id,
        'warehouse_id' => $world['buyerWarehouse']->id,
        'status' => 'confirmed',
        'order_date' => '2026-06-15',
        'expected_delivery_date' => '2026-06-20',
        'payment_terms' => 'Net 30',
        'currency' => 'IDR',
        'subtotal' => '2010.00',
        'discount_amount' => '100.00',
        'tax_amount' => '190.00',
        'grand_total' => '2100.00',
        'notes' => 'Catatan PO',
        ...$overrides,
    ]);

    $items = [
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'product_id' => $product->id,
            'unit_id' => $unit->id,
            'quantity' => '2.00',
            'quantity_received' => '0.00',
            'unit_price' => '1000.00',
            'discount_percent' => '5.00',
            'tax_percent' => '10.00',
            'line_total' => '2090.00',
            'notes' => 'Baris utama',
        ]),
        PurchaseOrderItem::query()->create([
            'purchase_order_id' => $po->id,
            'product_id' => $secondProduct->id,
            'unit_id' => $unit->id,
            'quantity' => '1.00',
            'quantity_received' => '0.00',
            'unit_price' => '10.00',
            'discount_percent' => '0.00',
            'tax_percent' => '0.00',
            'line_total' => '10.00',
            'notes' => 'Baris kedua',
        ]),
    ];

    return ['po' => $po, 'items' => $items];
}

/**
 * Customer Invoice milik perusahaan penjual dengan satu baris dan total BCMath konsisten.
 *
 * @param  array<string, mixed>  $world
 * @return array{invoice: CustomerInvoice, items: list<CustomerInvoiceItem>}
 */
function icAutoDocCustomerInvoice(array $world, array $overrides = []): array
{
    $unit = Unit::factory()->create();
    $product = Product::factory()->create([
        'company_id' => $world['buyer']->id,
        'type' => 'finished_good',
        'unit_id' => $unit->id,
        'branch_id' => $world['buyerBranch']->id,
    ]);
    $account = Account::factory()->create();

    $invoice = CustomerInvoice::factory()->create([
        'company_id' => $world['seller']->id,
        'customer_id' => $world['sellerCustomer']->id,
        'branch_id' => $world['sellerBranch']->id,
        'fiscal_year_id' => $world['fiscalYear']->id,
        'invoice_number' => $overrides['invoice_number'] ?? ('INV-2026-' . str_pad((string) (CustomerInvoice::query()->count() + 1), 6, '0', STR_PAD_LEFT)),
        'invoice_date' => '2026-06-16',
        'due_date' => '2026-07-16',
        'payment_terms' => 'Net 30',
        'currency' => 'IDR',
        'subtotal' => '3000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '330.00',
        'grand_total' => '3330.00',
        'status' => 'sent',
        'notes' => 'Catatan Invoice',
        ...$overrides,
    ]);

    $item = CustomerInvoiceItem::query()->create([
        'customer_invoice_id' => $invoice->id,
        'product_id' => $product->id,
        'account_id' => $account->id,
        'description' => 'Jasa antar perusahaan',
        'quantity' => '3.00',
        'unit_id' => $unit->id,
        'unit_price' => '1000.00',
        'discount_percent' => '0.00',
        'tax_percent' => '11.00',
        'line_total' => '3330.00',
        'notes' => 'Baris invoice',
    ]);

    return ['invoice' => $invoice, 'items' => [$item]];
}

describe('CRUD aturan pairing', function () {
    it('membuat, melihat, mengubah, mendaftar, dan menghapus aturan via ULID', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);

        $created = postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world))
            ->assertCreated()
            ->assertJsonPath('data.is_enabled', true)
            ->assertJsonPath('data.buyer_company.id', $world['buyer']->id)
            ->assertJsonPath('data.seller_company.id', $world['seller']->id);

        $ulid = (string) $created->json('data.ulid');

        getJson("/api/intercompany-auto-doc-rules/{$ulid}")
            ->assertOk()
            ->assertJsonPath('data.buyer_supplier.id', $world['buyerSupplier']->id);

        getJson("/api/intercompany-auto-doc-rules/{$world['buyer']->id}")
            ->assertNotFound();

        putJson("/api/intercompany-auto-doc-rules/{$ulid}", [
            'is_enabled' => false,
            'notes' => 'Diubah',
        ])->assertOk()
            ->assertJsonPath('data.is_enabled', false)
            ->assertJsonPath('data.notes', 'Diubah');

        getJson('/api/intercompany-auto-doc-rules?per_page=15')
            ->assertOk()
            ->assertJsonCount(1, 'data');

        deleteJson("/api/intercompany-auto-doc-rules/{$ulid}")->assertNoContent();
        expect(IntercompanyAutoDocRule::query()->count())->toBe(0);
    });

    it('menolak self-pair dengan 422 dan pasangan duplikat dengan 422', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'seller_company_id' => $world['buyer']->id,
        ]))->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.same_company');

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world))->assertCreated();

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world))
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.duplicate_pair');
    });

    it('menolak hapus aturan yang sudah memiliki riwayat mirror dengan 409', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);
        ['po' => $po] = icAutoDocPurchaseOrder($world);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertCreated();

        deleteJson("/api/intercompany-auto-doc-rules/{$rule->ulid}")
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.rule_in_use');

        expect(IntercompanyAutoDocRule::query()->whereKey($rule->id)->exists())->toBeTrue();
    });
});

describe('guard opt-in dan mirror dokumen', function () {
    it('menolak mirror PO saat aturan nonaktif atau flag PO ke SO mati', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world, ['is_enabled' => false]);
        ['po' => $po] = icAutoDocPurchaseOrder($world);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.rule_disabled');

        $rule->update(['is_enabled' => true, 'auto_generate_so_from_po' => false]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.auto_generate_so_disabled');

        expect(SalesOrder::query()->count())->toBe(0);
    });

    it('menolak mirror Invoice saat aturan nonaktif atau flag Invoice ke Bill mati', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world, ['is_enabled' => false]);
        ['invoice' => $invoice] = icAutoDocCustomerInvoice($world);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoice->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.rule_disabled');

        $rule->update(['is_enabled' => true, 'auto_generate_bill_from_invoice' => false]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoice->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.auto_generate_bill_disabled');

        expect(SupplierBill::query()->count())->toBe(0);
    });

    it('menolak mirror PO draft/cancelled/closed dan Invoice draft/cancelled/void', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);

        foreach (['draft', 'cancelled', 'closed'] as $status) {
            ['po' => $po] = icAutoDocPurchaseOrder($world, ['status' => $status]);

            postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
                'purchase_order_ulid' => $po->ulid,
            ])->assertStatus(422)
                ->assertJsonPath('error_code', 'intercompany_auto_doc.source_status_invalid')
                ->assertJsonPath('message', __('intercompany_auto_doc.source_status_invalid', ['status' => $status]));
        }

        foreach (['draft', 'cancelled', 'void'] as $status) {
            ['invoice' => $invoice] = icAutoDocCustomerInvoice($world, ['status' => $status]);

            postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
                'customer_invoice_ulid' => $invoice->ulid,
            ])->assertStatus(422)
                ->assertJsonPath('error_code', 'intercompany_auto_doc.source_status_invalid')
                ->assertJsonPath('message', __('intercompany_auto_doc.source_status_invalid', ['status' => $status]));
        }

        expect(SalesOrder::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0);
    });

    it('mirror PO menjadi draft Sales Order dengan paritas BCMath dan idempoten 409', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);
        ['po' => $po, 'items' => $poItems] = icAutoDocPurchaseOrder($world);

        $response = postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertCreated()
            ->assertJsonPath('data.target_status', 'draft')
            ->assertJsonPath('data.source_ulid', $po->ulid);

        $targetUlid = (string) $response->json('data.target_ulid');
        $linkUlid = (string) $response->json('data.link_ulid');
        $targetNumber = (string) $response->json('data.target_number');

        expect($targetNumber)->toMatch('/\ASO-\d{4}-\d{6}\z/')
            ->and($linkUlid)->not->toBeEmpty();

        $order = SalesOrder::query()->where('ulid', $targetUlid)->with('items')->firstOrFail();

        expect($order->status)->toBe('draft')
            ->and($order->company_id)->toBe($world['seller']->id)
            ->and($order->customer_id)->toBe($world['sellerCustomer']->id)
            ->and($order->branch_id)->toBe($world['sellerBranch']->id)
            ->and($order->default_warehouse_id)->toBe($world['sellerWarehouse']->id)
            ->and($order->subtotal)->toBe('2010.00')
            ->and($order->discount_amount)->toBe('100.00')
            ->and($order->tax_amount)->toBe('190.00')
            ->and($order->grand_total)->toBe('2100.00')
            ->and($order->notes)->toBe('Catatan PO')
            ->and($order->items)->toHaveCount(2);

        $firstItem = $order->items->firstWhere('product_id', $poItems[0]->product_id);
        expect((string) $firstItem->quantity)->toBe('2.00')
            ->and((string) $firstItem->unit_price)->toBe('1000.00')
            ->and((string) $firstItem->discount_percent)->toBe('5.00')
            ->and(bccomp((string) $firstItem->tax_percent, '10.00', 4))->toBe(0)
            ->and((string) $firstItem->line_total)->toBe('2090.00')
            ->and((string) $firstItem->tax_amount)->toBe('190.00');

        expect(JournalEntry::query()->count())->toBe(0)
            ->and(StockReservation::query()->count())->toBe(0)
            ->and(DB::table('stock_movements')->count())->toBe(0);

        $second = postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.already_mirrored')
            ->assertJsonPath('meta.link.link_ulid', $linkUlid)
            ->assertJsonPath('meta.link.target_ulid', $targetUlid);

        expect($second->json('message'))->not->toBeEmpty()
            ->and(SalesOrder::query()->count())->toBe(1)
            ->and(IntercompanyAutoDocLink::query()->count())->toBe(1);
    });

    it('mirror Invoice menjadi draft Supplier Bill dengan paritas BCMath dan idempoten 409', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);
        ['invoice' => $invoice, 'items' => $invoiceItems] = icAutoDocCustomerInvoice($world);

        $response = postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoice->ulid,
        ])->assertCreated()
            ->assertJsonPath('data.target_status', 'draft')
            ->assertJsonPath('data.source_ulid', $invoice->ulid);

        $targetUlid = (string) $response->json('data.target_ulid');
        $linkUlid = (string) $response->json('data.link_ulid');
        $targetNumber = (string) $response->json('data.target_number');

        expect($targetNumber)->toMatch('/\ABILL-\d{4}-\d{6}\z/');

        $bill = SupplierBill::query()->where('ulid', $targetUlid)->with('items')->firstOrFail();

        expect($bill->status)->toBe('draft')
            ->and($bill->company_id)->toBe($world['buyer']->id)
            ->and($bill->supplier_id)->toBe($world['buyerSupplier']->id)
            ->and($bill->branch_id)->toBe($world['buyerBranch']->id)
            ->and($bill->journal_entry_id)->toBeNull()
            ->and($bill->subtotal)->toBe('3000.00')
            ->and($bill->discount_amount)->toBe('0.00')
            ->and($bill->tax_amount)->toBe('330.00')
            ->and($bill->grand_total)->toBe('3330.00')
            ->and($bill->amount_due)->toBe('0.00')
            ->and($bill->notes)->toBe('Catatan Invoice')
            ->and($bill->items)->toHaveCount(1);

        $item = $bill->items->first();
        expect((string) $item->quantity)->toBe('3.00')
            ->and((string) $item->unit_price)->toBe('1000.00')
            ->and((string) $item->tax_percent)->toBe('11.00')
            ->and((string) $item->line_total)->toBe('3330.00')
            ->and($item->account_id)->toBe($invoiceItems[0]->account_id);

        expect(JournalEntry::query()->count())->toBe(0);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoice->ulid,
        ])->assertStatus(409)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.already_mirrored')
            ->assertJsonPath('meta.link.link_ulid', $linkUlid)
            ->assertJsonPath('meta.link.target_ulid', $targetUlid);

        expect(SupplierBill::query()->count())->toBe(1)
            ->and(IntercompanyAutoDocLink::query()->count())->toBe(1);
    });

    it('menampilkan riwayat mirror terlingkup perusahaan dengan filter dan ULID dokumen', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);
        ['po' => $po] = icAutoDocPurchaseOrder($world);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertCreated();

        $links = getJson("/api/intercompany-auto-doc-links?source_type=purchase_order&target_type=sales_order&rule_ulid={$rule->ulid}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.source_ulid', $po->ulid)
            ->assertJsonPath('data.0.rule_ulid', $rule->ulid);

        $targetUlid = (string) $links->json('data.0.target_ulid');
        expect($targetUlid)->not->toBeEmpty()
            ->and((string) $links->json('data.0.target_number'))->toMatch('/\ASO-\d{4}-\d{6}\z/');

        getJson('/api/intercompany-auto-doc-links?source_type=customer_invoice')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    });
});

describe('isolasi perusahaan, anti-oracle, dan izin', function () {
    it('menolak rujukan asing dan lintas sisi dengan 403 sebelum validasi', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'buyer_supplier_id' => $world['thirdSupplier']->id,
        ]))->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'seller_customer_id' => $world['buyerCustomer']->id,
        ]))->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'buyer_branch_id' => $world['thirdBranch']->id,
        ]))->assertStatus(403);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'seller_warehouse_id' => $world['thirdWarehouse']->id,
        ]))->assertStatus(403);

        expect(IntercompanyAutoDocRule::query()->count())->toBe(0);
    });

    it('menolak pengguna tanpa akses ke salah satu perusahaan dengan 403', function () {
        $world = icAutoDocWorld();
        $buyerUser = createCompanyUser($world['buyer'], IC_AUTO_DOC_PERMISSIONS);
        Sanctum::actingAs($buyerUser, ['*']);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        $rule = icAutoDocRule($world);
        ['po' => $po] = icAutoDocPurchaseOrder($world);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        expect(SalesOrder::query()->count())->toBe(0);
    });

    it('membatasi daftar aturan ke perusahaan aktif dan menyembunyikan aturan pasangan lain', function () {
        $world = icAutoDocWorld();
        $buyerUser = createCompanyUser($world['buyer'], IC_AUTO_DOC_PERMISSIONS);
        $visible = icAutoDocRule($world);
        $hidden = icAutoDocRule($world, [
            'buyer_company_id' => $world['seller']->id,
            'seller_company_id' => $world['third']->id,
            'buyer_branch_id' => $world['sellerBranch']->id,
            'seller_branch_id' => $world['thirdBranch']->id,
            'buyer_supplier_id' => $world['sellerSupplier']->id,
            'seller_customer_id' => $world['thirdCustomer']->id,
            'buyer_warehouse_id' => $world['sellerWarehouse']->id,
            'seller_warehouse_id' => $world['thirdWarehouse']->id,
        ]);

        Sanctum::actingAs($buyerUser, ['*']);

        getJson('/api/intercompany-auto-doc-rules')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $visible->ulid);

        getJson("/api/intercompany-auto-doc-rules/{$hidden->ulid}")->assertNotFound();
    });

    it('menolak mirror dokumen milik perusahaan lain dengan 403 dan pemasok/pelanggan salah dengan 422', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);

        ['po' => $thirdPo] = icAutoDocPurchaseOrder($world, [
            'company_id' => $world['third']->id,
            'supplier_id' => $world['thirdSupplier']->id,
            'warehouse_id' => $world['thirdWarehouse']->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $thirdPo->ulid,
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        ['po' => $wrongSupplierPo] = icAutoDocPurchaseOrder($world, [
            'supplier_id' => $world['sellerSupplier']->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $wrongSupplierPo->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.source_mismatch');

        ['invoice' => $thirdInvoice] = icAutoDocCustomerInvoice($world, [
            'company_id' => $world['third']->id,
            'customer_id' => $world['thirdCustomer']->id,
            'branch_id' => $world['thirdBranch']->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $thirdInvoice->ulid,
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');

        ['invoice' => $wrongCustomerInvoice] = icAutoDocCustomerInvoice($world, [
            'customer_id' => $world['buyerCustomer']->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $wrongCustomerInvoice->ulid,
        ])->assertStatus(422)
            ->assertJsonPath('error_code', 'intercompany_auto_doc.source_mismatch');

        expect(SalesOrder::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0);
    });

    it('menolak pengguna tanpa izin intercompany_transaction dengan 403', function () {
        $world = icAutoDocWorld();
        $rule = icAutoDocRule($world);

        Sanctum::actingAs(createTestUserWithPermissions(['view_all_companies']), ['*']);

        getJson('/api/intercompany-auto-doc-rules')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        getJson('/api/intercompany-auto-doc-links')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        Sanctum::actingAs(createTestUserWithPermissions([
            'view_all_companies',
            'intercompany_transaction',
        ]), ['*']);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world))
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => '01ARZ3NDEKTSV4RRFFQ69G5FAV',
        ])->assertStatus(403)
            ->assertJsonPath('error_code', 'permission.denied');
    });
});

describe('visibilitas produk dan satuan pada mirror', function () {
    it('menolak produk atau satuan perusahaan asing dan mengizinkan baris global', function () {
        $world = icAutoDocWorld();
        Sanctum::actingAs(icAutoDocAdmin(), ['*']);
        $rule = icAutoDocRule($world);

        ['po' => $po] = icAutoDocPurchaseOrder($world);
        $foreignProduct = Product::factory()->create([
            'company_id' => $world['buyer']->id,
            'type' => 'purchased_good',
            'branch_id' => $world['buyerBranch']->id,
        ]);
        $po->items()->first()->update(['product_id' => $foreignProduct->id]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $po->ulid,
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        expect(SalesOrder::query()->count())->toBe(0);

        ['po' => $poForeignUnit] = icAutoDocPurchaseOrder($world);
        $foreignUnit = Unit::factory()->create(['company_id' => $world['buyer']->id]);
        $poForeignUnit->items()->first()->update(['unit_id' => $foreignUnit->id]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $poForeignUnit->ulid,
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        ['po' => $poGlobal] = icAutoDocPurchaseOrder($world);
        $globalProduct = Product::factory()->create([
            'type' => 'purchased_good',
            'branch_id' => null,
        ]);
        $globalProduct->forceFill(['company_id' => null])->save();
        $poGlobal->items()->first()->update([
            'product_id' => $globalProduct->id,
            'unit_id' => Unit::factory()->create()->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-purchase-order", [
            'purchase_order_ulid' => $poGlobal->ulid,
        ])->assertCreated();

        expect(SalesOrder::query()->count())->toBe(1);

        ['invoice' => $invoice] = icAutoDocCustomerInvoice($world);
        $sellerForeignProduct = Product::factory()->create([
            'company_id' => $world['seller']->id,
            'type' => 'finished_good',
            'branch_id' => $world['sellerBranch']->id,
        ]);
        $invoice->items()->first()->update(['product_id' => $sellerForeignProduct->id]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoice->ulid,
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        expect(SupplierBill::query()->count())->toBe(0);

        ['invoice' => $invoiceForeignUnit] = icAutoDocCustomerInvoice($world);
        $sellerUnit = Unit::factory()->create(['company_id' => $world['seller']->id]);
        $invoiceForeignUnit->items()->first()->update(['unit_id' => $sellerUnit->id]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoiceForeignUnit->ulid,
        ])->assertUnprocessable()->assertJsonValidationErrors('items');

        ['invoice' => $invoiceGlobal] = icAutoDocCustomerInvoice($world);
        $globalInvoiceProduct = Product::factory()->create([
            'type' => 'finished_good',
            'branch_id' => null,
        ]);
        $globalInvoiceProduct->forceFill(['company_id' => null])->save();
        $invoiceGlobal->items()->first()->update(['product_id' => $globalInvoiceProduct->id]);

        postJson("/api/intercompany-auto-doc-rules/{$rule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $invoiceGlobal->ulid,
        ])->assertCreated();

        expect(SupplierBill::query()->count())->toBe(1);
    });
});

describe('isolasi cabang aturan dan riwayat mirror', function () {
    it('membatasi aturan, riwayat, dan mirror dokumen ke cabang pengguna', function () {
        $world = icAutoDocWorld();
        $buyerBranch2 = Branch::factory()->create(['company_id' => $world['buyer']->id]);
        $sellerBranch2 = Branch::factory()->create(['company_id' => $world['seller']->id]);

        $branchUser = CreatesBranchScopedUser::make($world['buyerBranch']->id, [
            'view_all_companies',
            ...IC_AUTO_DOC_PERMISSIONS,
        ]);
        Sanctum::actingAs($branchUser, ['*']);

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'buyer_branch_id' => $buyerBranch2->id,
            'seller_branch_id' => null,
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'buyer_branch_id' => $world['buyerBranch']->id,
            'seller_branch_id' => $sellerBranch2->id,
        ]))->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $ownRule = postJson('/api/intercompany-auto-doc-rules', icAutoDocRulePayload($world, [
            'buyer_branch_id' => $world['buyerBranch']->id,
            'seller_branch_id' => null,
        ]))->assertCreated();
        $ownRuleUlid = (string) $ownRule->json('data.ulid');

        putJson("/api/intercompany-auto-doc-rules/{$ownRuleUlid}", [
            'buyer_branch_id' => $buyerBranch2->id,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        $hiddenRule = icAutoDocRule($world, [
            'buyer_company_id' => $world['seller']->id,
            'seller_company_id' => $world['third']->id,
            'buyer_branch_id' => $world['sellerBranch']->id,
            'seller_branch_id' => $world['thirdBranch']->id,
            'buyer_supplier_id' => $world['sellerSupplier']->id,
            'seller_customer_id' => $world['thirdCustomer']->id,
            'buyer_warehouse_id' => $world['sellerWarehouse']->id,
            'seller_warehouse_id' => $world['thirdWarehouse']->id,
        ]);

        getJson('/api/intercompany-auto-doc-rules')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ownRuleUlid);

        getJson("/api/intercompany-auto-doc-rules/{$hiddenRule->ulid}")->assertNotFound();
        putJson("/api/intercompany-auto-doc-rules/{$hiddenRule->ulid}", ['notes' => 'Blocked'])->assertNotFound();
        deleteJson("/api/intercompany-auto-doc-rules/{$hiddenRule->ulid}")->assertNotFound();

        ['po' => $foreignBranchPo] = icAutoDocPurchaseOrder($world, [
            'warehouse_id' => Warehouse::factory()->create([
                'company_id' => $world['buyer']->id,
                'branch_id' => $buyerBranch2->id,
            ])->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$ownRuleUlid}/mirror-purchase-order", [
            'purchase_order_ulid' => $foreignBranchPo->ulid,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        ['po' => $ownPo] = icAutoDocPurchaseOrder($world);
        $ownMirror = postJson("/api/intercompany-auto-doc-rules/{$ownRuleUlid}/mirror-purchase-order", [
            'purchase_order_ulid' => $ownPo->ulid,
        ])->assertCreated();
        $ownLinkUlid = (string) $ownMirror->json('data.link_ulid');

        $hiddenLink = IntercompanyAutoDocLink::query()->create([
            'rule_id' => $hiddenRule->id,
            'source_type' => IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER,
            'source_id' => 900001,
            'source_company_id' => $world['seller']->id,
            'target_type' => IntercompanyAutoDocLink::TARGET_SALES_ORDER,
            'target_id' => 900001,
            'target_company_id' => $world['third']->id,
            'generated_by' => null,
            'generated_at' => now(),
        ]);

        $linkUlids = collect(getJson('/api/intercompany-auto-doc-links')->assertOk()->json('data'))
            ->pluck('ulid')
            ->all();

        expect($linkUlids)->toContain($ownLinkUlid)
            ->and($linkUlids)->not->toContain($hiddenLink->ulid);

        $invoiceRule = icAutoDocRule($world, [
            'buyer_company_id' => $world['third']->id,
            'seller_company_id' => $world['seller']->id,
            'buyer_branch_id' => null,
            'seller_branch_id' => $world['sellerBranch']->id,
            'buyer_supplier_id' => $world['thirdSupplier']->id,
            'seller_customer_id' => $world['sellerCustomer']->id,
            'buyer_warehouse_id' => $world['thirdWarehouse']->id,
            'seller_warehouse_id' => $world['sellerWarehouse']->id,
        ]);

        $sellerBranchUser = CreatesBranchScopedUser::make($world['sellerBranch']->id, [
            'view_all_companies',
            ...IC_AUTO_DOC_PERMISSIONS,
        ]);
        Sanctum::actingAs($sellerBranchUser, ['*']);

        ['invoice' => $foreignBranchInvoice] = icAutoDocCustomerInvoice($world, [
            'branch_id' => $sellerBranch2->id,
        ]);

        postJson("/api/intercompany-auto-doc-rules/{$invoiceRule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $foreignBranchInvoice->ulid,
        ])->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        ['invoice' => $ownInvoice] = icAutoDocCustomerInvoice($world);
        $thirdProduct = Product::factory()->create([
            'company_id' => $world['third']->id,
            'type' => 'finished_good',
            'branch_id' => $world['thirdBranch']->id,
        ]);
        $ownInvoice->items()->first()->update(['product_id' => $thirdProduct->id]);

        postJson("/api/intercompany-auto-doc-rules/{$invoiceRule->ulid}/mirror-customer-invoice", [
            'customer_invoice_ulid' => $ownInvoice->ulid,
        ])->assertCreated();

        $allBranchesUser = CreatesBranchScopedUser::make($world['buyerBranch']->id, [
            'view_all_companies',
            ...IC_AUTO_DOC_PERMISSIONS,
        ], ['view_all_branches']);
        Sanctum::actingAs($allBranchesUser, ['*']);

        $allRuleUlids = collect(getJson('/api/intercompany-auto-doc-rules')->assertOk()->json('data'))
            ->pluck('ulid')
            ->all();
        $allLinkUlids = collect(getJson('/api/intercompany-auto-doc-links')->assertOk()->json('data'))
            ->pluck('ulid')
            ->all();

        expect($allRuleUlids)->toContain($hiddenRule->ulid)
            ->and($allLinkUlids)->toContain($hiddenLink->ulid);
    });
});

describe('filter perusahaan UNION terindeks', function () {
    it('menggabungkan sisi sumber dan tujuan tanpa duplikat serta menjaga urutan halaman', function () {
        $world = icAutoDocWorld();
        $buyerBranch2 = Branch::factory()->create(['company_id' => $world['buyer']->id]);
        $branchUser = CreatesBranchScopedUser::make($world['buyerBranch']->id, IC_AUTO_DOC_PERMISSIONS);

        $outboundRule = icAutoDocRule($world);
        $inboundRule = icAutoDocRule($world, [
            'buyer_company_id' => $world['seller']->id,
            'seller_company_id' => $world['buyer']->id,
            'buyer_branch_id' => $world['sellerBranch']->id,
            'seller_branch_id' => $world['buyerBranch']->id,
            'buyer_supplier_id' => $world['sellerSupplier']->id,
            'seller_customer_id' => $world['buyerCustomer']->id,
            'buyer_warehouse_id' => $world['sellerWarehouse']->id,
            'seller_warehouse_id' => $world['buyerWarehouse']->id,
        ]);
        $hiddenBranchRule = icAutoDocRule($world, [
            'buyer_company_id' => $world['buyer']->id,
            'seller_company_id' => $world['third']->id,
            'buyer_branch_id' => $buyerBranch2->id,
            'seller_branch_id' => $world['thirdBranch']->id,
            'buyer_supplier_id' => $world['buyerSupplier']->id,
            'seller_customer_id' => $world['thirdCustomer']->id,
            'buyer_warehouse_id' => $world['buyerWarehouse']->id,
            'seller_warehouse_id' => $world['thirdWarehouse']->id,
        ]);

        $makeLink = fn (IntercompanyAutoDocRule $rule, int $sourceCompanyId, int $targetCompanyId, string $generatedAt, int $offset): IntercompanyAutoDocLink => IntercompanyAutoDocLink::query()->create([
            'rule_id' => $rule->id,
            'source_type' => IntercompanyAutoDocLink::SOURCE_PURCHASE_ORDER,
            'source_id' => 910000 + $offset,
            'source_company_id' => $sourceCompanyId,
            'target_type' => IntercompanyAutoDocLink::TARGET_SALES_ORDER,
            'target_id' => 920000 + $offset,
            'target_company_id' => $targetCompanyId,
            'generated_by' => null,
            'generated_at' => $generatedAt,
        ]);

        $outbound = $makeLink($outboundRule, $world['buyer']->id, $world['seller']->id, '2026-06-10 10:00:00', 1);
        $bothSides = $makeLink($outboundRule, $world['buyer']->id, $world['buyer']->id, '2026-06-11 10:00:00', 2);
        $inbound = $makeLink($inboundRule, $world['seller']->id, $world['buyer']->id, '2026-06-12 10:00:00', 3);
        $hiddenBranch = $makeLink($hiddenBranchRule, $world['buyer']->id, $world['third']->id, '2026-06-13 10:00:00', 4);
        $otherCompany = $makeLink($outboundRule, $world['seller']->id, $world['third']->id, '2026-06-14 10:00:00', 5);

        Sanctum::actingAs($branchUser, ['*']);

        getJson('/api/intercompany-auto-doc-links?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.ulid', $inbound->ulid)
            ->assertJsonPath('data.1.ulid', $bothSides->ulid)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('per_page', 2)
            ->assertJsonPath('last_page', 2);

        getJson('/api/intercompany-auto-doc-links?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $outbound->ulid)
            ->assertJsonPath('total', 3)
            ->assertJsonPath('current_page', 2);

        getJson("/api/intercompany-auto-doc-links?per_page=15&rule_ulid={$outboundRule->ulid}")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.ulid', $bothSides->ulid)
            ->assertJsonPath('data.1.ulid', $outbound->ulid)
            ->assertJsonPath('total', 2);

        $companyUser = createCompanyUser($world['buyer'], IC_AUTO_DOC_PERMISSIONS);
        Sanctum::actingAs($companyUser, ['*']);

        $allVisible = getJson('/api/intercompany-auto-doc-links?per_page=15')
            ->assertOk()
            ->assertJsonCount(4, 'data')
            ->assertJsonPath('total', 4);

        expect(collect($allVisible->json('data'))->pluck('ulid')->all())
            ->toBe([$hiddenBranch->ulid, $inbound->ulid, $bothSides->ulid, $outbound->ulid])
            ->not->toContain($otherCompany->ulid);
    });
});
