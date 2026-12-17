<?php

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillMatchException;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\ThreeWayMatchPolicy;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\ThreeWayMatch\ThreeWayMatchEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class)->group('three-way-match');

function twmCreateDefaultCompany(): Company
{
    return Company::factory()->create(['is_default' => true, 'is_active' => true]);
}

/**
 * @return array{inventory: Account, grir: Account, ap: Account, variance: Account, expense: Account}
 */
function twmAccounts(): array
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
        'inventory' => Account::query()->where('coa_version_id', $coaVersion->id)->where('code', '11300')->firstOrFail(),
        'grir' => Account::query()->where('coa_version_id', $coaVersion->id)->where('code', '21150')->firstOrFail(),
        'ap' => $make('21100', 'Accounts Payable', 'liability', 'credit'),
        'variance' => $make('51000', 'Inventory Variance Expense', 'expense', 'debit'),
        'expense' => $make('52000', 'General & Admin Expense', 'expense', 'debit'),
    ];
}

function twmExpenseAccount(): Account
{
    return Account::factory()->create([
        'code' => 'EXP-' . uniqid(),
        'type' => 'expense',
        'normal_balance' => 'debit',
        'is_active' => true,
    ]);
}

/**
 * @return array{0: PurchaseOrder, 1: PurchaseOrderItem, 2: Product, 3: Unit, 4: Warehouse, 5: Branch, 6: Supplier, 7: Company}
 */
function twmPurchaseFixture(
    Company $company,
    string $productType = 'raw_material',
    string $quantity = '10',
    string $unitPrice = '100',
    string $currency = 'IDR',
    string $exchangeRate = '1.000000',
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
        'currency' => $currency,
        'exchange_rate' => $exchangeRate,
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

    return [$purchaseOrder, $purchaseOrderItem, $product, $unit, $warehouse, $branch, $supplier, $company];
}

function twmConfirmedGr(
    PurchaseOrder $purchaseOrder,
    PurchaseOrderItem $purchaseOrderItem,
    string $quantityAccepted = '10',
    string $unitPrice = '100',
    string $receiptDate = '2026-03-15',
    array $attributes = [],
): GoodsReceipt {
    $goodsReceipt = GoodsReceipt::factory()->create(array_merge([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $purchaseOrder->warehouse_id,
        'gr_number' => 'GR-TWM-' . uniqid(),
        'receipt_date' => $receiptDate,
        'status' => 'confirmed',
        'journal_entry_id' => null,
        'confirmed_by' => null,
        'confirmed_at' => now(),
    ], $attributes));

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
 * @param  list<array<string, mixed>>  $lines
 */
function twmBill(
    PurchaseOrder $purchaseOrder,
    array $lines,
    string $status = 'draft',
    array $attributes = [],
): SupplierBill {
    $billDate = $attributes['bill_date'] ?? '2026-03-20';
    $branchId = Warehouse::query()->whereKey($purchaseOrder->warehouse_id)->value('branch_id');
    $fiscalYearId = FiscalYear::query()
        ->where('start_date', '<=', $billDate)
        ->where('end_date', '>=', $billDate)
        ->where('status', 'open')
        ->value('id');

    if ($fiscalYearId === null) {
        $year = substr($billDate, 0, 4);
        $fiscalYearId = FiscalYear::factory()->create([
            'name' => 'FY-' . $year,
            'start_date' => $year . '-01-01',
            'end_date' => $year . '-12-31',
            'status' => 'open',
        ])->id;
    }

    $supplierBill = SupplierBill::factory()->create(array_merge([
        'purchase_order_id' => $purchaseOrder->id,
        'supplier_id' => $purchaseOrder->supplier_id,
        'branch_id' => $branchId,
        'fiscal_year_id' => $fiscalYearId,
        'bill_date' => $billDate,
        'due_date' => '2026-04-20',
        'currency' => $purchaseOrder->currency,
        'exchange_rate' => '1.000000',
        'status' => $status,
    ], $attributes));

    foreach ($lines as $line) {
        $supplierBill->items()->create($line);
    }

    return $supplierBill->fresh(['items']);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function twmBillLine(int $accountId, array $overrides = []): array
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

function twmEntryAmount(JournalEntry $entry, int $accountId, string $side): string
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

function twmPostedNetCredit(int $accountId): string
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
 * @return array{0: SupplierBill, 1: mixed, 2: array<string, mixed>, 3: Collection<int, SupplierBillMatchException>}
 */
function twmRunMatchScenario(
    Company $company,
    Account $account,
    string $billQty,
    string $billPrice,
    array $poItemOverrides = [],
    array $billLineOverrides = [],
): array {
    [$purchaseOrder, $purchaseOrderItem, $product] = twmPurchaseFixture($company, 'raw_material', '10', '1000');

    if ($poItemOverrides !== []) {
        $purchaseOrderItem->update($poItemOverrides);
        $purchaseOrderItem->refresh();
    }

    twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '1000');

    $supplierBill = twmBill($purchaseOrder, [
        twmBillLine($account->id, array_merge([
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => $billQty,
            'unit_price' => $billPrice,
            'line_total' => bcmul($billQty, $billPrice, 2),
            'goods_receipt_item_id' => null,
        ], $billLineOverrides)),
    ]);

    $result = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill);
    $item = $supplierBill->fresh('items')->items->first();
    $exceptions = SupplierBillMatchException::query()
        ->where('supplier_bill_id', $supplierBill->id)
        ->get();

    return [$supplierBill, $item, $result, $exceptions];
}

test('classifies stockable, service, opening balance, standalone, and missing-link lines', function () {
    $company = twmCreateDefaultCompany();
    $account = twmExpenseAccount();
    [$purchaseOrder, $purchaseOrderItem, $product, $unit] = twmPurchaseFixture($company, 'raw_material', '10', '100');
    $goodsReceipt = twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '100');

    expect($goodsReceipt->currency)->toBe('IDR')
        ->and((string) $goodsReceipt->exchange_rate)->toBe('1.000000');

    $noGrProduct = Product::factory()->create(['type' => 'raw_material']);
    $openingProduct = Product::factory()->create(['type' => 'raw_material']);
    $poItemNoGr = $purchaseOrder->items()->create([
        'product_id' => $noGrProduct->id,
        'unit_id' => $unit->id,
        'quantity' => '5',
        'quantity_received' => 0,
        'unit_price' => '50',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '250.00',
    ]);
    $poItemOpening = $purchaseOrder->items()->create([
        'product_id' => $openingProduct->id,
        'unit_id' => $unit->id,
        'quantity' => '5',
        'quantity_received' => 0,
        'unit_price' => '50',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '250.00',
    ]);
    $serviceProduct = Product::factory()->create(['type' => 'service']);

    $supplierBill = twmBill($purchaseOrder, [
        twmBillLine($account->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'description' => 'Baris cocok',
        ]),
        twmBillLine($account->id, [
            'product_id' => $serviceProduct->id,
            'description' => 'Jasa tanpa tautan',
        ]),
        twmBillLine($account->id, [
            'product_id' => null,
            'description' => 'Biaya non-stok',
        ]),
        twmBillLine($account->id, [
            'product_id' => $product->id,
            'description' => 'Stok tanpa tautan PO',
        ]),
        twmBillLine($account->id, [
            'purchase_order_item_id' => $poItemNoGr->id,
            'product_id' => $noGrProduct->id,
            'quantity' => '5',
            'unit_price' => '50',
            'line_total' => '250.00',
            'description' => 'Belum ada GR',
        ]),
        twmBillLine($account->id, [
            'purchase_order_item_id' => $poItemOpening->id,
            'product_id' => $openingProduct->id,
            'quantity' => '5',
            'unit_price' => '50',
            'line_total' => '250.00',
            'is_opening_balance' => true,
            'description' => 'Saldo awal',
        ]),
    ]);

    app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill);

    $statuses = $supplierBill->fresh('items')->items->pluck('match_status')->all();
    $exceptions = SupplierBillMatchException::query()
        ->where('supplier_bill_id', $supplierBill->id)
        ->orderBy('id')
        ->get();

    expect($statuses)->toBe([
        'matched',
        'not_required',
        'not_required',
        'exception_missing_po_link',
        'exception_missing_gr',
        'not_required',
    ])
        ->and($exceptions)->toHaveCount(2)
        ->and($exceptions->pluck('exception_code')->all())->toBe([
            'exception_missing_po_link',
            'exception_missing_gr',
        ])
        ->and(strlen((string) $exceptions->first()->ulid))->toBe(26);

    $standaloneBill = SupplierBill::factory()->create([
        'supplier_id' => $purchaseOrder->supplier_id,
        'branch_id' => $supplierBill->branch_id,
        'fiscal_year_id' => $supplierBill->fiscal_year_id,
        'purchase_order_id' => null,
        'bill_date' => '2026-03-20',
        'due_date' => '2026-04-20',
        'status' => 'draft',
    ]);
    $standaloneBill->items()->create(twmBillLine($account->id, [
        'product_id' => $product->id,
        'description' => 'Tagihan non-PO',
    ]));

    $standaloneResult = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($standaloneBill->fresh(['items']));

    expect($standaloneBill->fresh('items')->items->first()->match_status)->toBe('not_required')
        ->and($standaloneResult['status'])->toBe('not_required');
});

test('FIFO-allocates unlinked PO lines across partial goods receipts and clears GR/IR when bill is posted', function () {
    $accounts = twmAccounts();
    $company = twmCreateDefaultCompany();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmPurchaseFixture($company, 'raw_material', '10', '100');

    // Buat GR bertanggal lebih akhir lebih dulu untuk membuktikan FIFO memakai receipt_date, bukan id.
    $grLate = twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '6', '100', '2026-03-10');
    $grEarly = twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '4', '100', '2026-03-05');

    app(PostGoodsReceiptJournalAction::class)->execute($grEarly->fresh(['items']));
    app(PostGoodsReceiptJournalAction::class)->execute($grLate->fresh(['items']));

    expect(twmPostedNetCredit($accounts['grir']->id))->toBe('1000.00');

    $supplierBill = twmBill($purchaseOrder, [
        twmBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
            'goods_receipt_item_id' => null,
        ]),
    ], 'confirmed');

    $result = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill);
    $item = $supplierBill->fresh('items')->items->first();
    $earlyGrItemId = (int) $grEarly->items->first()->id;
    $lateGrItemId = (int) $grLate->items->first()->id;

    expect($item->goods_receipt_item_id)->toBe($earlyGrItemId)
        ->and($item->match_status)->toBe('matched')
        ->and($result['items'][0]['allocations'][$earlyGrItemId])->toBe('4.0000')
        ->and($result['items'][0]['allocations'][$lateGrItemId])->toBe('6.0000');

    $entry = app(PostSupplierBillJournalAction::class)->execute($supplierBill->fresh(['items']));

    expect($entry->isBalanced())->toBeTrue()
        ->and(twmEntryAmount($entry, $accounts['grir']->id, 'debit'))->toBe('1000.00')
        ->and(twmEntryAmount($entry, $accounts['expense']->id, 'debit'))->toBe('0.00')
        ->and(twmPostedNetCredit($accounts['grir']->id))->toBe('0.00');
});

test('nets confirmed supplier returns from net received quantity before FIFO allocation and matching', function () {
    $company = twmCreateDefaultCompany();
    $account = twmExpenseAccount();
    [$purchaseOrder, $purchaseOrderItem, $product, $unit] = twmPurchaseFixture($company, 'raw_material', '10', '100');
    $goodsReceipt = twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '100');
    $grItem = $goodsReceipt->items->first();

    $return = SupplierReturn::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'goods_receipt_id' => $goodsReceipt->id,
        'supplier_id' => $purchaseOrder->supplier_id,
        'warehouse_id' => $purchaseOrder->warehouse_id,
        'return_date' => '2026-03-18',
        'reason' => 'damaged',
        'status' => 'confirmed',
    ]);
    SupplierReturnItem::factory()->create([
        'supplier_return_id' => $return->id,
        'goods_receipt_item_id' => $grItem->id,
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity_returned' => '3',
        'unit_price' => '100',
    ]);

    $matchedBill = twmBill($purchaseOrder, [
        twmBillLine($account->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '7',
            'unit_price' => '100',
            'line_total' => '700.00',
            'goods_receipt_item_id' => null,
        ]),
    ]);
    $matchedResult = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($matchedBill);
    $matchedItem = $matchedBill->fresh('items')->items->first();

    expect($matchedItem->match_status)->toBe('matched')
        ->and($matchedItem->goods_receipt_item_id)->toBe($grItem->id)
        ->and($matchedResult['items'][0]['net_received_qty'])->toBe('7.0000')
        ->and($matchedResult['items'][0]['cumulative_billed_qty'])->toBe('7.0000');

    [$purchaseOrder2, $purchaseOrderItem2, $product2, $unit2] = twmPurchaseFixture($company, 'raw_material', '10', '100');
    $goodsReceipt2 = twmConfirmedGr($purchaseOrder2, $purchaseOrderItem2, '10', '100');
    $grItem2 = $goodsReceipt2->items->first();
    $return2 = SupplierReturn::factory()->create([
        'purchase_order_id' => $purchaseOrder2->id,
        'goods_receipt_id' => $goodsReceipt2->id,
        'supplier_id' => $purchaseOrder2->supplier_id,
        'warehouse_id' => $purchaseOrder2->warehouse_id,
        'return_date' => '2026-03-18',
        'reason' => 'damaged',
        'status' => 'confirmed',
    ]);
    SupplierReturnItem::factory()->create([
        'supplier_return_id' => $return2->id,
        'goods_receipt_item_id' => $grItem2->id,
        'product_id' => $product2->id,
        'unit_id' => $unit2->id,
        'quantity_returned' => '3',
        'unit_price' => '100',
    ]);

    $exceptionBill = twmBill($purchaseOrder2, [
        twmBillLine($account->id, [
            'purchase_order_item_id' => $purchaseOrderItem2->id,
            'product_id' => $product2->id,
            'quantity' => '8',
            'unit_price' => '100',
            'line_total' => '800.00',
            'goods_receipt_item_id' => null,
        ]),
    ]);
    app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($exceptionBill);
    $exceptionItem = $exceptionBill->fresh('items')->items->first();
    $exception = SupplierBillMatchException::query()
        ->where('supplier_bill_id', $exceptionBill->id)
        ->firstOrFail();

    expect($exceptionItem->match_status)->toBe('exception_qty')
        ->and($exceptionItem->goods_receipt_item_id)->toBe($grItem2->id)
        ->and($exception->exception_code)->toBe('exception_qty')
        ->and((string) $exception->net_received_qty)->toBe('7.0000')
        ->and((string) $exception->cumulative_billed_qty)->toBe('8.0000');
});

test('classifies matched, within tolerance, quantity exception, and price exception lines', function () {
    $company = twmCreateDefaultCompany();
    $account = twmExpenseAccount();

    ThreeWayMatchPolicy::query()->create([
        'company_id' => $company->id,
        'qty_tolerance_percent' => '5.0000',
        'price_tolerance_percent' => '2.0000',
        'amount_tolerance_base' => '100.0000',
        'action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
        'require_gr_for_stockable_items' => true,
        'is_active' => true,
    ]);

    $policy = ThreeWayMatchPolicy::query()->where('company_id', $company->id)->firstOrFail();
    expect(strlen((string) $policy->ulid))->toBe(26);

    [$matchedBill, $matchedItem, , $matchedExceptions] = twmRunMatchScenario(
        $company,
        $account,
        '10',
        '1000',
        ['discount_percent' => '10', 'tax_percent' => '11'],
        ['discount_percent' => '10', 'tax_percent' => '11'],
    );
    expect($matchedItem->match_status)->toBe('matched')
        ->and($matchedExceptions)->toHaveCount(0);

    [, $withinPriceItem, , $withinPriceExceptions] = twmRunMatchScenario($company, $account, '10', '1010');
    expect($withinPriceItem->match_status)->toBe('within_tolerance')
        ->and($withinPriceExceptions)->toHaveCount(0);

    [, $withinQtyItem, , $withinQtyExceptions] = twmRunMatchScenario($company, $account, '10.5', '1000');
    expect($withinQtyItem->match_status)->toBe('within_tolerance')
        ->and($withinQtyExceptions)->toHaveCount(0);

    [, $qtyExceptionItem, , $qtyExceptions] = twmRunMatchScenario($company, $account, '11', '1000');
    $qtyException = $qtyExceptions->firstWhere('exception_code', 'exception_qty');
    expect($qtyExceptionItem->match_status)->toBe('exception_qty')
        ->and($qtyException)->not->toBeNull()
        ->and((string) $qtyException->ordered_qty)->toBe('10.0000')
        ->and((string) $qtyException->net_received_qty)->toBe('10.0000')
        ->and((string) $qtyException->cumulative_billed_qty)->toBe('11.0000');

    [, $priceExceptionItem, , $priceExceptions] = twmRunMatchScenario($company, $account, '10', '1100');
    $priceException = $priceExceptions->firstWhere('exception_code', 'exception_price');
    expect($priceExceptionItem->match_status)->toBe('exception_price')
        ->and($priceException)->not->toBeNull()
        ->and((string) $priceException->po_unit_price)->toBe('1000.0000')
        ->and((string) $priceException->bill_net_unit_price)->toBe('1100.0000')
        ->and((string) $priceException->commercial_price_variance_base)->toBe('1000.0000')
        ->and((string) $priceException->fx_rate_delta_base)->toBe('0.0000');
});

test('inherits PO currency, snapshots GR FX, converts GR journal to base, and separates PSAK 10 FX delta from price variance', function () {
    $accounts = twmAccounts();
    $company = twmCreateDefaultCompany();

    [$purchaseOrder, $purchaseOrderItem, $product] = twmPurchaseFixture(
        $company,
        'raw_material',
        '10',
        '100',
        'USD',
        '16000.000000',
    );
    $inheritedGr = twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '100', '2026-03-15');

    expect($inheritedGr->currency)->toBe('USD')
        ->and((string) $inheritedGr->exchange_rate)->toBe('16000.000000');

    [$purchaseOrder2, $purchaseOrderItem2, $product2] = twmPurchaseFixture(
        $company,
        'raw_material',
        '10',
        '100',
        'USD',
        '16000.000000',
    );
    $goodsReceipt = twmConfirmedGr($purchaseOrder2, $purchaseOrderItem2, '10', '100', '2026-03-15', [
        'exchange_rate' => '15000.000000',
    ]);

    expect($goodsReceipt->currency)->toBe('USD')
        ->and((string) $goodsReceipt->exchange_rate)->toBe('15000.000000');

    $grEntry = app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    expect($grEntry->isBalanced())->toBeTrue()
        ->and(twmEntryAmount($grEntry, $accounts['inventory']->id, 'debit'))->toBe('15000000.00')
        ->and(twmEntryAmount($grEntry, $accounts['grir']->id, 'credit'))->toBe('15000000.00')
        ->and((string) $goodsReceipt->fresh()->base_total_cost)->toBe('15000000.00');

    ThreeWayMatchPolicy::query()->create([
        'company_id' => $company->id,
        'qty_tolerance_percent' => '0.0000',
        'price_tolerance_percent' => '1.0000',
        'amount_tolerance_base' => '100.0000',
        'action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
        'require_gr_for_stockable_items' => true,
        'is_active' => true,
    ]);

    $supplierBill = twmBill($purchaseOrder2, [
        twmBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem2->id,
            'product_id' => $product2->id,
            'quantity' => '10',
            'unit_price' => '110',
            'line_total' => '1100.00',
            'goods_receipt_item_id' => null,
        ]),
    ], 'draft', ['currency' => 'USD', 'exchange_rate' => '16000.000000']);

    $result = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill);
    $item = $supplierBill->fresh('items')->items->first();
    $exception = SupplierBillMatchException::query()
        ->where('supplier_bill_id', $supplierBill->id)
        ->where('exception_code', 'exception_price')
        ->firstOrFail();

    expect($item->match_status)->toBe('exception_price')
        ->and($item->goods_receipt_item_id)->toBe($goodsReceipt->items->first()->id)
        ->and($result['items'][0]['commercial_price_variance_base'])->toBe('1600000.0000')
        ->and($result['items'][0]['fx_rate_delta_base'])->toBe('1000000.0000')
        ->and((string) $exception->commercial_price_variance_base)->toBe('1600000.0000')
        ->and((string) $exception->fx_rate_delta_base)->toBe('1000000.0000');

    [$purchaseOrder3, $purchaseOrderItem3, $product3] = twmPurchaseFixture(
        $company,
        'raw_material',
        '10',
        '100',
        'USD',
        '16000.000000',
    );
    twmConfirmedGr($purchaseOrder3, $purchaseOrderItem3, '10', '100', '2026-03-15', [
        'exchange_rate' => '15000.000000',
    ]);
    $matchedBill = twmBill($purchaseOrder3, [
        twmBillLine($accounts['expense']->id, [
            'purchase_order_item_id' => $purchaseOrderItem3->id,
            'product_id' => $product3->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
            'goods_receipt_item_id' => null,
        ]),
    ], 'draft', ['currency' => 'USD', 'exchange_rate' => '16000.000000']);
    $matchedResult = app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($matchedBill);

    expect($matchedBill->fresh('items')->items->first()->match_status)->toBe('matched')
        ->and($matchedResult['items'][0]['commercial_price_variance_base'])->toBe('0.0000')
        ->and($matchedResult['items'][0]['fx_rate_delta_base'])->toBe('1000000.0000');
});

test('locks purchase order items before confirmed goods receipt items and skips locks when disabled', function () {
    $company = twmCreateDefaultCompany();
    $account = twmExpenseAccount();
    [$purchaseOrder, $purchaseOrderItem, $product] = twmPurchaseFixture($company, 'raw_material', '10', '100');
    twmConfirmedGr($purchaseOrder, $purchaseOrderItem, '10', '100');

    $supplierBill = twmBill($purchaseOrder, [
        twmBillLine($account->id, [
            'purchase_order_item_id' => $purchaseOrderItem->id,
            'product_id' => $product->id,
            'quantity' => '10',
            'unit_price' => '100',
            'line_total' => '1000.00',
            'goods_receipt_item_id' => null,
        ]),
    ]);

    $lockQueries = [];
    DB::listen(function ($query) use (&$lockQueries): void {
        if (str_contains(strtolower($query->sql), 'for update')) {
            $lockQueries[] = $query->sql;
        }
    });

    app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill, true);

    $poLockIndex = null;
    $grLockIndex = null;

    foreach ($lockQueries as $index => $sql) {
        if ($poLockIndex === null && str_contains($sql, 'purchase_order_items')) {
            $poLockIndex = $index;
        }

        if ($grLockIndex === null && str_contains($sql, 'goods_receipt_items')) {
            $grLockIndex = $index;
        }
    }

    expect($poLockIndex)->not->toBeNull()
        ->and($grLockIndex)->not->toBeNull()
        ->and($poLockIndex)->toBeLessThan($grLockIndex)
        ->and(strtolower($lockQueries[$poLockIndex]))->toContain('order by')->toContain('asc')
        ->and(strtolower($lockQueries[$grLockIndex]))->toContain('order by')->toContain('asc');

    $lockQueries = [];
    app(ThreeWayMatchEvaluator::class)->evaluateAndAllocate($supplierBill->fresh(['items']), false);

    expect($lockQueries)->toBe([]);
});
