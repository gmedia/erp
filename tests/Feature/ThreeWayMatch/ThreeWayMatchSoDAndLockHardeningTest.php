<?php

use App\Actions\AccountingPosting\PostGoodsReceiptJournalAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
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
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('three-way-match');

/**
 * @return array<string, mixed>
 */
function twshFixture(string $billUnitPrice = '110'): array
{
    $company = Company::query()
        ->orderByDesc('is_default')
        ->orderBy('id')
        ->first()
        ?? Company::factory()->create(['is_default' => true, 'is_active' => true]);

    $coa = createAccountingControlFixture('2026');
    $makeAccount = static fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);
    $ap = $makeAccount('21100', 'Accounts Payable', 'liability', 'credit');
    $variance = $makeAccount('51000', 'Inventory Variance Expense', 'expense', 'debit');
    $expense = $makeAccount('52000', 'General & Admin Expense', 'expense', 'debit');
    $fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $supplier = Supplier::factory()->create(['branch_id' => $branch->id]);
    $product = Product::factory()->create(['type' => 'raw_material']);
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

    $poItem = PurchaseOrderItem::query()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity' => '10',
        'quantity_received' => 0,
        'unit_price' => '100',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '1000.00',
    ]);

    $goodsReceipt = GoodsReceipt::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $warehouse->id,
        'gr_number' => 'GR-TWSH-' . uniqid(),
        'receipt_date' => '2026-03-15',
        'status' => 'confirmed',
        'journal_entry_id' => null,
        'confirmed_by' => null,
        'confirmed_at' => now(),
    ]);

    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $goodsReceipt->id,
        'purchase_order_item_id' => $poItem->id,
        'product_id' => $product->id,
        'unit_id' => $unit->id,
        'quantity_received' => '10',
        'quantity_accepted' => '10',
        'quantity_rejected' => 0,
        'unit_price' => '100',
    ]);

    app(PostGoodsReceiptJournalAction::class)->execute($goodsReceipt->fresh(['items']));

    ThreeWayMatchPolicy::query()->create([
        'company_id' => $company->id,
        'qty_tolerance_percent' => '0.0000',
        'price_tolerance_percent' => '1.0000',
        'amount_tolerance_base' => '10.0000',
        'action_on_variance' => ThreeWayMatchPolicy::ACTION_HOLD_FOR_APPROVAL,
        'require_gr_for_stockable_items' => true,
        'is_active' => true,
    ]);

    $creator = User::factory()->create();
    $total = bcmul('10', $billUnitPrice, 2);
    $bill = SupplierBill::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'bill_date' => '2026-03-20',
        'due_date' => '2026-04-20',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'subtotal' => $total,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $total,
        'amount_paid' => '0.00',
        'amount_due' => $total,
        'status' => 'draft',
        'created_by' => $creator->id,
    ]);

    $bill->items()->create([
        'account_id' => $expense->id,
        'description' => 'Pembelian barang',
        'quantity' => '10',
        'unit_price' => $billUnitPrice,
        'discount_percent' => '0',
        'tax_percent' => '0',
        'line_total' => $total,
        'goods_receipt_item_id' => null,
        'purchase_order_item_id' => $poItem->id,
        'product_id' => $product->id,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'supplier' => $supplier,
        'product' => $product,
        'po' => $purchaseOrder,
        'po_item' => $poItem,
        'gr' => $goodsReceipt,
        'bill' => $bill->fresh(['items']),
        'expense' => $expense,
        'ap' => $ap,
        'variance' => $variance,
        'creator' => $creator,
    ];
}

test('SEC-04 pending_match_approval bill rejects financial mutations through PUT', function () {
    $fixture = twshFixture('110');
    $bill = $fixture['bill'];
    $editor = createTestUserWithPermissions(['supplier_bill', 'supplier_bill.edit']);
    Sanctum::actingAs($editor, ['*']);

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'pending_match_approval');

    $bill->refresh();

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'subtotal' => '9999.00',
        'tax_amount' => '1099.89',
        'discount_amount' => '10.00',
        'grand_total' => '11088.89',
        'items' => [[
            'account_id' => $fixture['expense']->id,
            'description' => 'Pembelian barang',
            'quantity' => '10',
            'unit_price' => '999',
            'discount_percent' => '0',
            'tax_percent' => '11',
            'goods_receipt_item_id' => null,
            'purchase_order_item_id' => $fixture['po_item']->id,
            'product_id' => $fixture['product']->id,
        ]],
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['items', 'subtotal', 'tax_amount', 'discount_amount', 'grand_total']);

    $otherSupplier = Supplier::factory()->create(['branch_id' => $fixture['branch']->id]);
    Currency::factory()->create([
        'company_id' => $fixture['company']->id,
        'code' => 'USD',
        'is_active' => true,
    ]);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'supplier_id' => $otherSupplier->id,
        'purchase_order_id' => null,
        'currency' => 'USD',
        'exchange_rate' => '16000',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['supplier_id', 'purchase_order_id', 'currency', 'exchange_rate']);

    $bill->refresh();
    $item = $bill->items()->firstOrFail();

    expect($bill->status)->toBe('pending_match_approval')
        ->and((string) $bill->getRawOriginal('grand_total'))->toBe('1100.00')
        ->and($bill->supplier_id)->toBe($fixture['supplier']->id)
        ->and($bill->purchase_order_id)->toBe($fixture['po']->id)
        ->and($bill->currency)->toBe('IDR')
        ->and((string) $bill->exchange_rate)->toBe('1.000000')
        ->and((string) $item->unit_price)->toBe('110.00')
        ->and((string) $item->line_total)->toBe('1100.00')
        ->and($bill->journal_entry_id)->toBeNull();
});

test('SEC-04 approver who edited and submitted another creator draft cannot self-approve variance', function () {
    $fixture = twshFixture('100');
    $bill = $fixture['bill'];
    $editor = createTestUserWithPermissions([
        'supplier_bill',
        'supplier_bill.edit',
        'supplier_bill.approve_match_variance',
    ]);
    Sanctum::actingAs($editor, ['*']);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'status' => 'confirmed',
        'items' => [[
            'account_id' => $fixture['expense']->id,
            'description' => 'Pembelian barang',
            'quantity' => '10',
            'unit_price' => '110',
            'discount_percent' => '0',
            'tax_percent' => '0',
            'goods_receipt_item_id' => null,
            'purchase_order_item_id' => $fixture['po_item']->id,
            'product_id' => $fixture['product']->id,
        ]],
    ])->assertOk()
        ->assertJsonPath('data.status', 'pending_match_approval');

    postJson("/api/supplier-bills/{$bill->ulid}/approve-match-variance", [
        'override_reason' => 'Selisih harga disetujui setelah koreksi data vendor',
    ])->assertStatus(422)
        ->assertJsonPath('error_code', 'three_way_match.sod_violation');

    $bill->refresh();

    expect($bill->status)->toBe('pending_match_approval')
        ->and($bill->journal_entry_id)->toBeNull()
        ->and(SupplierBillMatchException::query()
            ->where('supplier_bill_id', $bill->id)
            ->where('status', SupplierBillMatchException::STATUS_OPEN)
            ->count())->toBe(1);

    $approver = createTestUserWithPermissions([
        'supplier_bill',
        'supplier_bill.approve_match_variance',
    ]);
    Sanctum::actingAs($approver, ['*']);

    postJson("/api/supplier-bills/{$bill->ulid}/approve-match-variance", [
        'override_reason' => 'Selisih harga disetujui oleh direktur keuangan',
    ])->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.amount_due', '1100.00');
});
