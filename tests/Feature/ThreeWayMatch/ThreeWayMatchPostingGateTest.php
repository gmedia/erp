<?php

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PortalAccount;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillMatchException;
use App\Models\ThreeWayMatchPolicy;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Finance\Kontrabon\KontrabonService;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('three-way-match');

function twmpgCompany(): Company
{
    return Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true, 'is_active' => true]);
}

/**
 * @return array{coa: CoaVersion, inventory: Account, grir: Account, ap: Account, variance: Account, expense: Account, fiscal_year: FiscalYear}
 */
function twmpgAccounts(): array
{
    $coaVersion = createAccountingControlFixture('2026');
    $make = static fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    return [
        'coa' => $coaVersion,
        'inventory' => Account::query()->where('coa_version_id', $coaVersion->id)->where('code', '11300')->firstOrFail(),
        'grir' => Account::query()->where('coa_version_id', $coaVersion->id)->where('code', '21150')->firstOrFail(),
        'ap' => $make('21100', 'Accounts Payable', 'liability', 'credit'),
        'variance' => $make('51000', 'Inventory Variance Expense', 'expense', 'debit'),
        'expense' => $make('52000', 'General & Admin Expense', 'expense', 'debit'),
        'fiscal_year' => FiscalYear::query()->where('name', '2026')->firstOrFail(),
    ];
}

/**
 * @return array{0: PurchaseOrder, 1: PurchaseOrderItem, 2: Product, 3: Unit, 4: Warehouse, 5: Branch, 6: Supplier}
 */
function twmpgPurchaseFixture(
    Company $company,
    string $quantity = '10',
    string $unitPrice = '100',
    string $productType = 'raw_material',
): array {
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['type' => $productType]);
    $unit = Unit::factory()->create();

    $purchaseOrder = PurchaseOrder::factory()->create([
        'supplier_id' => $supplier->id,
        'warehouse_id' => $warehouse->id,
        'status' => 'confirmed',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'company_id' => $company->id,
        'order_date' => '2026-03-01',
    ]);

    $purchaseOrderItem = $purchaseOrder->items()->create([
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity' => $quantity,
        'quantity_received' => 0,
        'unit_price' => $unitPrice,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => bcmul($quantity, $unitPrice, 2),
    ]);

    return [$purchaseOrder, $purchaseOrderItem, $product, $unit, $warehouse, $branch, $supplier];
}

function twmpgConfirmedGr(
    PurchaseOrder $purchaseOrder,
    PurchaseOrderItem $purchaseOrderItem,
    string $quantityAccepted = '10',
    string $unitPrice = '100',
    string $receiptDate = '2026-03-15',
): GoodsReceipt {
    $goodsReceipt = GoodsReceipt::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $purchaseOrder->warehouse_id,
        'gr_number' => 'GR-TWMPG-' . uniqid(),
        'receipt_date' => $receiptDate,
        'status' => 'confirmed',
        'journal_entry_id' => null,
        'confirmed_by' => null,
        'confirmed_at' => now(),
    ]);

    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $goodsReceipt->id,
        'purchase_order_item_id' => $purchaseOrderItem->id,
        'product_id' => $purchaseOrderItem->product_id,
        'unit_id' => $purchaseOrderItem->unit_id,
        'quantity_received' => $quantityAccepted,
        'quantity_accepted' => $quantityAccepted,
        'quantity_rejected' => 0,
        'unit_price' => $unitPrice,
    ]);

    return $goodsReceipt->fresh(['items']);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function twmpgBillLine(int $accountId, array $overrides = []): array
{
    return array_merge([
        'account_id' => $accountId,
        'description' => 'Pembelian barang',
        'quantity' => '10',
        'unit_price' => '100',
        'discount_percent' => '0',
        'tax_percent' => '0',
        'line_total' => '1000.00',
        'goods_receipt_item_id' => null,
        'purchase_order_item_id' => null,
        'product_id' => null,
    ], $overrides);
}

/**
 * @param  list<array<string, mixed>>  $lines
 * @param  array<string, mixed>  $attributes
 */
function twmpgBill(PurchaseOrder $purchaseOrder, array $lines, string $status = 'draft', array $attributes = []): SupplierBill
{
    $billDate = $attributes['bill_date'] ?? '2026-03-20';
    $branchId = Warehouse::query()->whereKey($purchaseOrder->warehouse_id)->value('branch_id');
    $fiscalYearId = FiscalYear::query()
        ->where('start_date', '<=', $billDate)
        ->where('end_date', '>=', $billDate)
        ->where('status', 'open')
        ->value('id');

    $total = '0.00';

    foreach ($lines as $line) {
        $total = bcadd($total, (string) ($line['line_total'] ?? '0.00'), 2);
    }

    $bill = SupplierBill::factory()->create(array_merge([
        'purchase_order_id' => $purchaseOrder->id,
        'supplier_id' => $purchaseOrder->supplier_id,
        'branch_id' => $branchId,
        'fiscal_year_id' => $fiscalYearId,
        'bill_date' => $billDate,
        'due_date' => '2026-04-20',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'subtotal' => $total,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $total,
        'amount_paid' => '0.00',
        'amount_due' => $total,
        'status' => $status,
    ], $attributes));

    foreach ($lines as $line) {
        $bill->items()->create($line);
    }

    return $bill->fresh(['items']);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function twmpgPolicy(Company $company, array $overrides = []): ThreeWayMatchPolicy
{
    return ThreeWayMatchPolicy::query()->create(array_merge([
        'company_id' => $company->id,
        'qty_tolerance_percent' => '0.0000',
        'price_tolerance_percent' => '1.0000',
        'amount_tolerance_base' => '10.0000',
        'action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
        'require_gr_for_stockable_items' => true,
        'is_active' => true,
    ], $overrides));
}

function twmpgEntryAmount(JournalEntry $entry, int $accountId, string $side): string
{
    $total = '0.00';

    foreach (JournalEntryLine::query()
        ->where('journal_entry_id', $entry->id)
        ->where('account_id', $accountId)
        ->pluck($side) as $amount) {
        $total = bcadd($total, (string) $amount, 2);
    }

    return $total;
}

function twmpgPostedNetCredit(int $accountId): string
{
    $lines = JournalEntryLine::query()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->where('journal_entries.status', 'posted')
        ->where('journal_entry_lines.account_id', $accountId)
        ->get(['journal_entry_lines.debit', 'journal_entry_lines.credit']);

    $total = '0.00';

    foreach ($lines as $line) {
        $total = bcadd($total, bcsub((string) $line->credit, (string) $line->debit, 2), 2);
    }

    return $total;
}

/**
 * @param  array<string, mixed>|null  $policyOverrides
 * @param  list<string>  $creatorPermissions
 * @return array{company: Company, accounts: array<string, mixed>, po: PurchaseOrder, po_item: PurchaseOrderItem, product: Product, gr: GoodsReceipt, bill: SupplierBill, creator: User}
 */
function twmpgVarianceSetup(?array $policyOverrides = null, array $creatorPermissions = ['supplier_bill', 'supplier_bill.edit']): array
{
    $company = twmpgCompany();
    $accounts = twmpgAccounts();

    if ($policyOverrides !== null) {
        twmpgPolicy($company, $policyOverrides);
    }

    [$purchaseOrder, $purchaseOrderItem, $product] = twmpgPurchaseFixture($company);
    $goodsReceipt = twmpgConfirmedGr($purchaseOrder, $purchaseOrderItem);
    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    $creator = createTestUserWithPermissions($creatorPermissions);
    Sanctum::actingAs($creator, ['*']);

    $bill = twmpgBill($purchaseOrder, [
        twmpgBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '110',
            'line_total' => '1100.00',
        ]),
    ], 'draft', ['created_by' => $creator->id]);

    return [
        'company' => $company,
        'accounts' => $accounts,
        'po' => $purchaseOrder,
        'po_item' => $purchaseOrderItem,
        'product' => $product,
        'gr' => $goodsReceipt,
        'bill' => $bill,
        'creator' => $creator,
    ];
}

test('clean PO-GR-Bill confirmation posts GL clearing 21150 to 21100', function () {
    $company = twmpgCompany();
    $accounts = twmpgAccounts();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmpgPurchaseFixture($company);
    $goodsReceipt = twmpgConfirmedGr($purchaseOrder, $purchaseOrderItem);
    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    expect(twmpgPostedNetCredit($accounts['grir']->id))->toBe('1000.00');

    $user = createTestUserWithPermissions(['supplier_bill', 'supplier_bill.edit']);
    Sanctum::actingAs($user, ['*']);

    $bill = twmpgBill($purchaseOrder, [
        twmpgBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
        ]),
    ], 'draft', ['created_by' => $user->id]);

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.amount_due', '1000.00');

    $bill->refresh();
    $item = $bill->items()->firstOrFail();
    $entry = JournalEntry::query()->findOrFail($bill->journal_entry_id);

    expect($bill->status)->toBe('confirmed')
        ->and($bill->journal_entry_id)->not->toBeNull()
        ->and($item->goods_receipt_item_id)->toBe($goodsReceipt->items->first()->id)
        ->and($item->match_status)->toBe('matched')
        ->and(twmpgEntryAmount($entry, $accounts['grir']->id, 'debit'))->toBe('1000.00')
        ->and(twmpgEntryAmount($entry, $accounts['ap']->id, 'credit'))->toBe('1000.00')
        ->and(twmpgPostedNetCredit($accounts['grir']->id))->toBe('0.00')
        ->and(twmpgPostedNetCredit($accounts['ap']->id))->toBe('1000.00');
});

test('variance under hold_for_approval holds bill non-payable, blocks payment and kontrabon, and dispatches domain event', function () {
    Event::fake(['erp.domain_event']);

    $setup = twmpgVarianceSetup(
        ['action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL],
        ['supplier_bill', 'supplier_bill.edit', 'ap_payment', 'ap_payment.create'],
    );
    $company = $setup['company'];
    $accounts = $setup['accounts'];
    $bill = $setup['bill'];
    $creator = $setup['creator'];
    $purchaseOrder = $setup['po'];

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_match_approval')
        ->assertJsonPath('data.amount_due', '0.00')
        ->assertJsonPath('data.journal_entry_id', null);

    $bill->refresh();
    $item = $bill->items()->firstOrFail();
    $openExceptions = SupplierBillMatchException::query()
        ->where('supplier_bill_id', $bill->id)
        ->where('status', SupplierBillMatchException::STATUS_OPEN)
        ->get();

    expect($bill->status)->toBe('pending_match_approval')
        ->and((string) $bill->getRawOriginal('amount_due'))->toBe('0.00')
        ->and($bill->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()
            ->where('source_type', SupplierBill::class)
            ->where('source_id', $bill->id)
            ->exists())->toBeFalse()
        ->and($item->match_status)->toBe('exception_price')
        ->and($openExceptions)->toHaveCount(1);

    getJson("/api/supplier-bills/{$bill->ulid}/match-exceptions")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.exception_code', 'exception_price')
        ->assertJsonPath('data.0.status', 'open');

    Event::assertDispatched('erp.domain_event', function (string $event, array $payload) use ($bill): bool {
        return $event === 'erp.domain_event'
            && $payload[0] === 'supplier_bill.match_exception'
            && (int) $payload[1] === (int) $bill->company_id
            && (int) $payload[2] === (int) $bill->branch_id
            && $payload[3]['ulid'] === $bill->ulid
            && $payload[3]['status'] === 'pending_match_approval'
            && $payload[4] === 'supplier_bill.match_exception:' . $bill->ulid;
    });

    $bankAccount = Account::factory()->create([
        'coa_version_id' => $accounts['coa']->id,
        'code' => '11110',
        'name' => 'Cash in Bank',
        'type' => 'asset',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);

    postJson('/api/ap-payments', [
        'supplier_id' => $purchaseOrder->supplier_id,
        'branch_id' => $bill->branch_id,
        'fiscal_year_id' => $accounts['fiscal_year']->id,
        'payment_date' => '2026-03-25',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => $bankAccount->id,
        'currency' => 'IDR',
        'total_amount' => 100,
        'status' => 'draft',
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => 100],
        ],
    ])->assertStatus(422)->assertJsonValidationErrors(['allocations.0.supplier_bill_id']);

    expect(fn () => app(KontrabonService::class)->create([
        'type' => 'payable',
        'supplier_id' => $bill->supplier_id,
        'items' => [['supplier_bill_id' => $bill->id]],
    ], (int) $company->id, (int) $bill->branch_id, (int) $creator->id))->toThrow(ApiErrorException::class);
});

test('variance under hard_block policy rejects confirmation with 422 and policy endpoints persist settings', function () {
    $setup = twmpgVarianceSetup(null, [
        'supplier_bill',
        'supplier_bill.edit',
        'three_way_match_policy',
        'three_way_match_policy.manage',
    ]);
    $company = $setup['company'];
    $bill = $setup['bill'];

    putJson('/api/three-way-match/policy', [
        'qty_tolerance_percent' => 0,
        'price_tolerance_percent' => 1,
        'amount_tolerance_base' => 10,
        'action_on_variance' => 'hard_block',
        'require_gr_for_stockable_items' => true,
        'is_active' => true,
    ])->assertOk()
        ->assertJsonPath('data.company_id', $company->id)
        ->assertJsonPath('data.action_on_variance', 'hard_block');

    getJson('/api/three-way-match/policy')
        ->assertOk()
        ->assertJsonPath('data.action_on_variance', 'hard_block')
        ->assertJsonPath('data.amount_tolerance_base', '10.0000');

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'three_way_match.variance_blocked');

    $bill->refresh();

    expect($bill->status)->toBe('draft')
        ->and($bill->journal_entry_id)->toBeNull()
        ->and(JournalEntry::query()
            ->where('source_type', SupplierBill::class)
            ->where('source_id', $bill->id)
            ->exists())->toBeFalse();
});

test('bill creator cannot self-approve variance override (SoD)', function () {
    $setup = twmpgVarianceSetup(
        ['action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL],
        ['supplier_bill', 'supplier_bill.edit', 'supplier_bill.approve_match_variance'],
    );
    $bill = $setup['bill'];

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_match_approval');

    postJson("/api/supplier-bills/{$bill->ulid}/approve-match-variance", [
        'override_reason' => 'Selisih harga disetujui karena kenaikan pasar',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'three_way_match.sod_violation');

    $bill->refresh();

    expect($bill->status)->toBe('pending_match_approval')
        ->and($bill->journal_entry_id)->toBeNull()
        ->and(SupplierBillMatchException::query()
            ->where('supplier_bill_id', $bill->id)
            ->where('status', SupplierBillMatchException::STATUS_OPEN)
            ->count())->toBe(1);
});

test('authorized second user approves variance override and posts GL 21100', function () {
    $setup = twmpgVarianceSetup(['action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL]);
    $accounts = $setup['accounts'];
    $bill = $setup['bill'];

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_match_approval');

    $approver = createTestUserWithPermissions(['supplier_bill', 'supplier_bill.approve_match_variance']);
    Sanctum::actingAs($approver, ['*']);

    $reason = 'Kenaikan harga disetujui oleh direktur keuangan';

    postJson("/api/supplier-bills/{$bill->ulid}/approve-match-variance", [
        'override_reason' => $reason,
    ])->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.amount_due', '1100.00')
        ->assertJsonPath('data.confirmed_by.id', $approver->id);

    $bill->refresh();
    $exception = SupplierBillMatchException::query()->where('supplier_bill_id', $bill->id)->firstOrFail();
    $item = $bill->items()->firstOrFail();
    $entry = JournalEntry::query()->findOrFail($bill->journal_entry_id);

    expect($bill->status)->toBe('confirmed')
        ->and($bill->confirmed_by)->toBe($approver->id)
        ->and((string) $bill->getRawOriginal('amount_due'))->toBe('1100.00')
        ->and($exception->status)->toBe('approved')
        ->and($exception->approved_by)->toBe($approver->id)
        ->and($exception->approved_at)->not->toBeNull()
        ->and($exception->override_reason)->toBe($reason)
        ->and($item->match_status)->toBe('approved_override')
        ->and(twmpgEntryAmount($entry, $accounts['grir']->id, 'debit'))->toBe('1000.00')
        ->and(twmpgEntryAmount($entry, $accounts['variance']->id, 'debit'))->toBe('100.00')
        ->and(twmpgEntryAmount($entry, $accounts['ap']->id, 'credit'))->toBe('1100.00')
        ->and(twmpgPostedNetCredit($accounts['ap']->id))->toBe('1100.00')
        ->and(twmpgPostedNetCredit($accounts['grir']->id))->toBe('0.00');
});

test('Vendor Portal PO-only draft bill confirms and FIFO-clears 21150 GR/IR', function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');
    Storage::fake(ExportStorage::privateDiskName());

    $company = twmpgCompany();
    $company->update(['portal_enabled' => true]);
    $accounts = twmpgAccounts();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmpgPurchaseFixture($company);
    $goodsReceipt = twmpgConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '100');
    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    $portalAccount = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_SUPPLIER,
        'supplier_id' => $purchaseOrder->supplier_id,
        'name' => 'Vendor Contoh',
        'email' => 'vendor-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $bytes = '%PDF-1.4 tagihan vendor';
    $upload = ChunkedUpload::factory()->completed('application/pdf')->create([
        'user_id' => null,
        'portal_account_id' => $portalAccount->id,
        'company_id' => $company->id,
        'purpose' => SubmitVendorBillAction::ATTACHMENT_PURPOSE,
        'original_name' => 'tagihan.pdf',
        'total_size' => strlen($bytes),
        'total_chunks' => 1,
        'received_chunks' => 1,
    ]);
    $sourcePath = 'tmp/uploads/' . $upload->id;
    Storage::disk('local')->put($sourcePath, $bytes);
    $upload->update(['stored_path' => $sourcePath]);

    $bill = app(SubmitVendorBillAction::class)->execute($portalAccount, [
        'purchase_order_id' => $purchaseOrder->id,
        'supplier_invoice_number' => 'VINV-' . uniqid(),
        'supplier_invoice_date' => '2026-03-20',
        'bill_date' => '2026-03-20',
        'due_date' => '2026-04-20',
        'payment_terms' => 'Net 30',
        'notes' => 'Tagihan vendor melalui portal',
        'attachment_upload_id' => $upload->id,
        'items' => [[
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'quantity' => '10',
            'unit_price' => '100',
            'discount_percent' => '0',
            'tax_percent' => '0',
            'description' => 'Barang sesuai PO',
        ]],
    ]);

    expect($bill->status)->toBe('draft')
        ->and($bill->items()->firstOrFail()->product_id)->toBe($product->id);

    $staff = createTestUserWithPermissions(['supplier_bill', 'supplier_bill.edit']);
    Sanctum::actingAs($staff, ['*']);

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    $bill->refresh();
    $item = $bill->items()->firstOrFail();
    $entry = JournalEntry::query()->findOrFail($bill->journal_entry_id);

    expect($bill->status)->toBe('confirmed')
        ->and($item->goods_receipt_item_id)->toBe($goodsReceipt->items->first()->id)
        ->and($item->match_status)->toBe('matched')
        ->and(twmpgEntryAmount($entry, $accounts['grir']->id, 'debit'))->toBe('1000.00')
        ->and(twmpgEntryAmount($entry, $accounts['ap']->id, 'credit'))->toBe('1000.00')
        ->and(twmpgPostedNetCredit($accounts['grir']->id))->toBe('0.00');
});

test('GoodsReceipt cancellation is blocked when a bill line references its receipt item', function () {
    $company = twmpgCompany();
    $accounts = twmpgAccounts();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmpgPurchaseFixture($company);
    $goodsReceipt = twmpgConfirmedGr($purchaseOrder, $purchaseOrderItem);
    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    $user = createTestUserWithPermissions(['goods_receipt', 'goods_receipt.edit']);
    Sanctum::actingAs($user, ['*']);

    twmpgBill($purchaseOrder, [
        twmpgBillLine($accounts['expense']->id, [
            'goods_receipt_item_id' => $goodsReceipt->items->first()->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
        ]),
    ], 'confirmed', ['created_by' => $user->id]);

    putJson("/api/goods-receipts/{$goodsReceipt->ulid}", ['status' => 'cancelled'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'three_way_match.gr_referenced_by_bill');

    expect($goodsReceipt->refresh()->status)->toBe('confirmed');
});

test('GoodsReceipt cancellation is blocked when posted billed qty would exceed remaining confirmed GR qty', function () {
    $company = twmpgCompany();
    $accounts = twmpgAccounts();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmpgPurchaseFixture($company);
    $goodsReceipt = twmpgConfirmedGr($purchaseOrder, $purchaseOrderItem);
    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    $user = createTestUserWithPermissions(['goods_receipt', 'goods_receipt.edit']);
    Sanctum::actingAs($user, ['*']);

    twmpgBill($purchaseOrder, [
        twmpgBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
        ]),
    ], 'confirmed', ['created_by' => $user->id]);

    putJson("/api/goods-receipts/{$goodsReceipt->ulid}", ['status' => 'cancelled'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'three_way_match.gr_referenced_by_bill');

    expect($goodsReceipt->refresh()->status)->toBe('confirmed');
});
