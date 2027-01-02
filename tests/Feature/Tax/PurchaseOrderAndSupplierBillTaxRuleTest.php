<?php

use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class)->group('tax-engine');

const POTAX_PERMISSIONS = [
    'purchase_order',
    'purchase_order.create',
    'purchase_order.edit',
    'goods_receipt',
    'goods_receipt.create',
    'supplier_bill',
    'supplier_bill.create',
    'supplier_bill.edit',
    'tax_report',
    'tax_master',
];

beforeEach(function (): void {
    travelTo('2026-04-15 09:00:00');

    $coa = createAccountingControlFixture('2026');
    $makeAccount = fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => "Akun {$code}",
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $this->ap = $makeAccount('21100', 'liability', 'credit');
    $this->inputVat = $makeAccount('11400', 'asset', 'debit');
    $this->expense = $makeAccount('52000', 'expense', 'debit');
    $this->variance = $makeAccount('51000', 'expense', 'debit');
    $this->grir = Account::query()->where('code', '21150')->firstOrFail();

    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->warehouse = Warehouse::factory()->create(['branch_id' => $this->branch->id, 'company_id' => $this->company->id]);
    $this->supplier = Supplier::factory()->create(['company_id' => $this->company->id]);
    $this->product = Product::factory()->create(['company_id' => $this->company->id, 'type' => 'service']);
    $this->unit = Unit::factory()->create();
    $this->fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    $this->group = TaxGroup::factory()->create([
        'company_id' => $this->company->id,
        'is_active' => true,
    ]);

    Sanctum::actingAs(createTestUserWithPermissions(POTAX_PERMISSIONS), ['*']);
});

function potaxRule(array $overrides = []): TaxRule
{
    $test = test();

    return TaxRule::factory()->create(array_merge([
        'company_id' => $test->company->id,
        'tax_group_id' => $test->group->id,
        'tax_type' => 'ppn_input',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $test->inputVat->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ], $overrides));
}

function potaxPoPayload(array $itemOverrides = [], array $overrides = []): array
{
    $test = test();

    return array_merge([
        'supplier_id' => $test->supplier->id,
        'warehouse_id' => $test->warehouse->id,
        'order_date' => '2026-03-10',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [array_merge([
            'product_id' => $test->product->id,
            'unit_id' => $test->unit->id,
            'quantity' => 1,
            'unit_price' => 1000000,
            'discount_percent' => 0,
            'tax_percent' => 0,
        ], $itemOverrides)],
    ], $overrides);
}

function potaxBillPayload(array $items, array $overrides = []): array
{
    $test = test();

    return array_merge([
        'supplier_id' => $test->supplier->id,
        'branch_id' => $test->branch->id,
        'fiscal_year_id' => $test->fiscalYear->id,
        'bill_date' => '2026-03-15',
        'due_date' => '2026-04-15',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => $items,
    ], $overrides);
}

function potaxBillItem(array $overrides = []): array
{
    $test = test();

    return array_merge([
        'product_id' => $test->product->id,
        'account_id' => $test->expense->id,
        'description' => 'Jasa konsultasi teknis',
        'quantity' => 1,
        'unit_price' => 1000000,
        'discount_percent' => 0,
        'tax_percent' => 0,
    ], $overrides);
}

/**
 * @return array<string, array{string, string}>
 */
function potaxJournalLines(int $journalEntryId): array
{
    return JournalEntryLine::query()
        ->with('account')
        ->where('journal_entry_id', $journalEntryId)
        ->orderBy('id')
        ->get()
        ->mapWithKeys(fn (JournalEntryLine $line): array => [
            $line->account->code => [(string) $line->debit, (string) $line->credit],
        ])
        ->all();
}

test('PO stores PMK 131/2024 tax rule snapshot with discount and computes server totals', function (): void {
    $rule = potaxRule(['code' => 'PPN-IN-12-NL', 'name' => 'PPN Masukan 12% DPP 11/12']);

    $response = postJson('/api/purchase-orders', potaxPoPayload([
        'quantity' => 2,
        'unit_price' => 500000,
        'discount_percent' => 10,
        'tax_percent' => 99,
        'tax_rule_id' => $rule->id,
    ]))->assertCreated();

    $response
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.discount_amount', '100000.00')
        ->assertJsonPath('data.tax_amount', '99000.00')
        ->assertJsonPath('data.grand_total', '999000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $rule->id)
        ->assertJsonPath('data.items.0.tax_rule.code', 'PPN-IN-12-NL')
        ->assertJsonPath('data.items.0.tax_percent', '12.00')
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '825000.00')
        ->assertJsonPath('data.items.0.tax_amount', '99000.00')
        ->assertJsonPath('data.items.0.line_total', '999000.00');

    $poUlid = $response->json('data.ulid');

    // Update draft back to manual (null tax_rule_id) clears snapshot fields.
    putJson("/api/purchase-orders/{$poUlid}", [
        'items' => [[
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_percent' => 11,
            'tax_rule_id' => null,
        ]],
    ])->assertOk()
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', null)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', null)
        ->assertJsonPath('data.items.0.dpp_amount', null)
        ->assertJsonPath('data.items.0.tax_amount', null);
});

test('PO handles inclusive PMK 131/2024 tax rule with balanced header', function (): void {
    $rule = potaxRule(['is_inclusive' => true]);

    postJson('/api/purchase-orders', potaxPoPayload([
        'quantity' => 1,
        'unit_price' => 100000,
        'tax_rule_id' => $rule->id,
    ]))->assertCreated()
        ->assertJsonPath('data.subtotal', '90090.09')
        ->assertJsonPath('data.discount_amount', '0.00')
        ->assertJsonPath('data.tax_amount', '9909.91')
        ->assertJsonPath('data.grand_total', '100000.00')
        ->assertJsonPath('data.items.0.dpp_amount', '82582.58')
        ->assertJsonPath('data.items.0.tax_amount', '9909.91')
        ->assertJsonPath('data.items.0.line_total', '100000.00');
});

test('billable PO item options expose tax rule metadata and bill inherits snapshot for full and partial qty', function (): void {
    $rule = potaxRule(['code' => 'PPN-IN-12-PO', 'name' => 'PPN Masukan PMK']);

    $poResponse = postJson('/api/purchase-orders', potaxPoPayload([
        'quantity' => 10,
        'unit_price' => 100000,
        'tax_rule_id' => $rule->id,
    ]))->assertCreated();

    $poId = $poResponse->json('data.id');
    $poUlid = $poResponse->json('data.ulid');
    $poItemId = $poResponse->json('data.items.0.id');

    $po = PurchaseOrder::query()->findOrFail($poId);
    $po->update(['status' => 'confirmed']);

    getJson("/api/purchase-orders/{$poUlid}/item-options?for=supplier_bill")
        ->assertOk()
        ->assertJsonPath('data.0.tax_rule_id', $rule->id)
        ->assertJsonPath('data.0.tax_rule_code', 'PPN-IN-12-PO')
        ->assertJsonPath('data.0.tax_rule_name', 'PPN Masukan PMK')
        ->assertJsonPath('data.0.dpp_multiplier_snapshot', '0.91666667');

    // Mutate live TaxRule multiplier after PO snapshot; inherited bill must keep PO snapshot.
    $rule->update(['dpp_multiplier' => '1.00000000']);

    // Partial billing (3 of 10): inherits tax_rule_id and dpp_multiplier_snapshot proportionally.
    postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'purchase_order_item_id' => $poItemId,
            'quantity' => 3,
            'unit_price' => 100000,
        ]),
    ], ['purchase_order_id' => $poId]))->assertCreated()
        ->assertJsonPath('data.subtotal', '300000.00')
        ->assertJsonPath('data.tax_amount', '33000.00')
        ->assertJsonPath('data.grand_total', '333000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $rule->id)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '275000.00')
        ->assertJsonPath('data.items.0.tax_amount', '33000.00')
        ->assertJsonPath('data.items.0.line_total', '333000.00');

    // Explicit null override opts out of PO rule inheritance.
    postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'purchase_order_item_id' => $poItemId,
            'quantity' => 2,
            'unit_price' => 100000,
            'tax_percent' => 11,
            'tax_rule_id' => null,
        ]),
    ], ['purchase_order_id' => $poId]))->assertCreated()
        ->assertJsonPath('data.tax_amount', '22000.00')
        ->assertJsonPath('data.grand_total', '222000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', null)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', null)
        ->assertJsonPath('data.items.0.dpp_amount', null)
        ->assertJsonPath('data.items.0.tax_amount', null);
});

test('supplier bill keeps PO snapshot when UI sends explicit matching tax_rule_id after rule mutation', function (): void {
    $rule = potaxRule(['code' => 'PPN-IN-12-UI', 'name' => 'PPN Masukan UI']);

    $poResponse = postJson('/api/purchase-orders', potaxPoPayload([
        'quantity' => 10,
        'unit_price' => 100000,
        'tax_rule_id' => $rule->id,
    ]))->assertCreated();

    $poId = $poResponse->json('data.id');
    $poItemId = $poResponse->json('data.items.0.id');
    $po = PurchaseOrder::query()->findOrFail($poId);
    $po->update(['status' => 'confirmed']);

    $rule->update(['dpp_multiplier' => '1.00000000']);

    postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'purchase_order_item_id' => $poItemId,
            'quantity' => 3,
            'unit_price' => 100000,
            'tax_percent' => 12,
            'tax_rule_id' => $rule->id,
        ]),
    ], ['purchase_order_id' => $poId]))->assertCreated()
        ->assertJsonPath('data.subtotal', '300000.00')
        ->assertJsonPath('data.tax_amount', '33000.00')
        ->assertJsonPath('data.grand_total', '333000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $rule->id)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '275000.00')
        ->assertJsonPath('data.items.0.tax_amount', '33000.00')
        ->assertJsonPath('data.items.0.line_total', '333000.00');
});

test('purchase order and supplier bill list rows expose tax rule snapshot metadata', function (): void {
    $rule = potaxRule(['code' => 'PPN-IN-12-IDX', 'name' => 'PPN Masukan Index']);

    $po = postJson('/api/purchase-orders', potaxPoPayload([
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_rule_id' => $rule->id,
    ]))->assertCreated();

    getJson('/api/purchase-orders?search=' . urlencode((string) $po->json('data.po_number')))
        ->assertOk()
        ->assertJsonPath('data.0.items.0.tax_rule.code', 'PPN-IN-12-IDX')
        ->assertJsonPath('data.0.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.0.items.0.dpp_amount', '916666.67');

    $bill = postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_rule_id' => $rule->id,
        ]),
    ]))->assertCreated();

    getJson('/api/supplier-bills?search=' . urlencode((string) $bill->json('data.bill_number')))
        ->assertOk()
        ->assertJsonPath('data.0.items.0.tax_rule.code', 'PPN-IN-12-IDX')
        ->assertJsonPath('data.0.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.0.items.0.dpp_amount', '916666.67');
});

test('supplier bill GL posting splits creditable PMK 131/2024 input VAT to VAT input account', function (): void {
    $rule = potaxRule();

    $billData = postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_rule_id' => $rule->id,
        ]),
    ], ['status' => 'confirmed']))->assertCreated()->json('data');

    expect($billData['journal_entry_id'])->not->toBeNull()
        ->and(potaxJournalLines($billData['journal_entry_id']))->toBe([
            '52000' => ['1000000.00', '0.00'],
            '11400' => ['110000.00', '0.00'],
            '21100' => ['0.00', '1110000.00'],
        ]);
});

test('supplier bill GL posting keeps legacy, non-creditable, and non-VAT rules capitalized to expense', function (array $ruleOverrides): void {
    $item = potaxBillItem([
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
    ]);

    if ($ruleOverrides !== []) {
        $rule = potaxRule($ruleOverrides);
        $item['tax_rule_id'] = $rule->id;
    }

    $billData = postJson('/api/supplier-bills', potaxBillPayload([$item], ['status' => 'confirmed']))
        ->assertCreated()
        ->json('data');

    expect(potaxJournalLines($billData['journal_entry_id']))->toBe([
        '52000' => ['1110000.00', '0.00'],
        '21100' => ['0.00', '1110000.00'],
    ]);
})->with([
    'legacy null tax_rule_id' => [[]],
    'non-creditable ppn_input' => [['tax_type' => 'ppn_input', 'rate_percent' => '11.0000', 'dpp_multiplier' => '1.00000000', 'is_creditable' => false]],
    'non-VAT ppnbm rule' => [['tax_type' => 'ppnbm', 'rate_percent' => '11.0000', 'dpp_multiplier' => '1.00000000', 'is_creditable' => true]],
]);

test('supplier bill GL posting merges tax_document_lines and inline tax_rule_id on mixed bills', function (): void {
    $docRule = potaxRule(['rate_percent' => '11.0000', 'dpp_multiplier' => '1.00000000']);
    $inlineGroup = TaxGroup::factory()->create([
        'company_id' => $this->company->id,
        'is_active' => true,
    ]);
    $inlineRule = potaxRule([
        'tax_group_id' => $inlineGroup->id,
        'rate_percent' => '12.0000',
        'dpp_multiplier' => '0.91666667',
    ]);

    $bill = SupplierBill::factory()->confirmed()->create([
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'supplier_id' => $this->supplier->id,
        'bill_date' => '2026-03-15',
        'due_date' => '2026-04-15',
        'subtotal' => 2000000,
        'tax_amount' => 220000,
        'grand_total' => 2220000,
        'amount_due' => 2220000,
    ]);

    $docItem = $bill->items()->create([
        'account_id' => $this->expense->id,
        'description' => 'Item dengan tax_document_lines',
        'quantity' => 1,
        'unit_price' => 1000000,
        'discount_percent' => 0,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]);

    // Sync only docItem via a separate tax group containing $docRule.
    app(SyncDocumentTaxLinesAction::class)->execute($bill, $docRule->tax_group_id);
    $bill->taxDocumentLines()->where('taxable_item_id', '!=', $docItem->id)->delete();

    // Add second item using inline tax_rule_id snapshot (no tax_document_lines row).
    $bill->items()->create([
        'account_id' => $this->expense->id,
        'description' => 'Item dengan snapshot tax_rule_id',
        'quantity' => 1,
        'unit_price' => 1000000,
        'discount_percent' => 0,
        'tax_percent' => 12,
        'tax_rule_id' => $inlineRule->id,
        'dpp_multiplier_snapshot' => '0.91666667',
        'dpp_amount' => '916666.67',
        'tax_amount' => '110000.00',
        'line_total' => '1110000.00',
    ]);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    expect(potaxJournalLines($entry->id))->toBe([
        '52000' => ['2000000.00', '0.00'],
        '11400' => ['220000.00', '0.00'],
        '21100' => ['0.00', '2220000.00'],
    ]);
});

test('supplier bill GL posting handles goods receipt clearing, price variance, and creditable input VAT', function (): void {
    $stockProduct = Product::factory()->create(['company_id' => $this->company->id, 'type' => 'finished_good']);
    $rule = potaxRule();

    $po = PurchaseOrder::query()->findOrFail(postJson('/api/purchase-orders', [
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouse->id,
        'order_date' => '2026-03-01',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [[
            'product_id' => $stockProduct->id,
            'unit_id' => $this->unit->id,
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_rule_id' => $rule->id,
        ]],
    ])->assertCreated()->json('data.id'));
    $po->update(['status' => 'confirmed']);
    $poItemId = $po->items()->firstOrFail()->id;

    $receipt = postJson('/api/goods-receipts', [
        'purchase_order_id' => $po->id,
        'warehouse_id' => $this->warehouse->id,
        'receipt_date' => '2026-03-05',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $poItemId,
            'product_id' => $stockProduct->id,
            'unit_id' => $this->unit->id,
            'quantity_received' => 1,
            'quantity_accepted' => 1,
            'quantity_rejected' => 0,
            'unit_price' => 1000000,
        ]],
    ])->assertCreated()->json('data');

    // Bill carries a Rp100.000 price variance above GR (base 1.100.000, VAT 121.000, AP 1.221.000).
    // Disable variance hold by checking direct posting after confirmation via factory-free update.
    $billId = postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'purchase_order_item_id' => $poItemId,
            'goods_receipt_item_id' => $receipt['items'][0]['id'],
            'product_id' => $stockProduct->id,
            'account_id' => $this->variance->id,
            'quantity' => 1,
            'unit_price' => 1100000,
        ]),
    ], [
        'purchase_order_id' => $po->id,
        'goods_receipt_id' => $receipt['id'],
        'status' => 'draft',
    ]))->assertCreated()->json('data.id');

    $bill = SupplierBill::query()->findOrFail($billId);
    $bill->update(['status' => 'confirmed']);
    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    expect(potaxJournalLines($entry->id))->toBe([
        '21150' => ['1000000.00', '0.00'],
        '51000' => ['100000.00', '0.00'],
        '11400' => ['121000.00', '0.00'],
        '21100' => ['0.00', '1221000.00'],
    ]);
});

test('supplier bill GL posting handles FX conversion and inclusive VAT with balanced Dr === Cr', function (): void {
    Currency::query()->firstOrCreate(
        ['code' => 'USD'],
        ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true],
    );

    ExchangeRate::factory()->create([
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate' => '16000.000000',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'effective_from' => '2026-03-01',
    ]);

    $fxRule = potaxRule(['rate_percent' => '11.0000', 'dpp_multiplier' => '1.00000000']);
    $fxBill = postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'quantity' => 1,
            'unit_price' => 100,
            'tax_rule_id' => $fxRule->id,
        ]),
    ], [
        'currency' => 'USD',
        'exchange_rate' => '16000.000000',
        'status' => 'confirmed',
    ]))->assertCreated()->json('data');

    expect(potaxJournalLines($fxBill['journal_entry_id']))->toBe([
        '52000' => ['1600000.00', '0.00'],
        '11400' => ['176000.00', '0.00'],
        '21100' => ['0.00', '1776000.00'],
    ]);

    $inclusiveRule = potaxRule(['is_inclusive' => true]);
    $inclusiveBill = postJson('/api/supplier-bills', potaxBillPayload([
        potaxBillItem([
            'quantity' => 1,
            'unit_price' => 100000,
            'tax_rule_id' => $inclusiveRule->id,
        ]),
    ], ['status' => 'confirmed']))->assertCreated()->json('data');

    expect(potaxJournalLines($inclusiveBill['journal_entry_id']))->toBe([
        '52000' => ['90090.09', '0.00'],
        '11400' => ['9909.91', '0.00'],
        '21100' => ['0.00', '100000.00'],
    ]);
});

test('cross-company and invalid tax_rule_id are rejected and tax rule picker excludes ppn_output', function (): void {
    $otherCompany = Company::factory()->create();
    $otherGroup = TaxGroup::factory()->create(['company_id' => $otherCompany->id, 'is_active' => true]);
    $foreignRule = TaxRule::factory()->create([
        'company_id' => $otherCompany->id,
        'tax_group_id' => $otherGroup->id,
        'tax_type' => 'ppn_input',
        'is_active' => true,
    ]);

    postJson('/api/purchase-orders', potaxPoPayload(['tax_rule_id' => $foreignRule->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/supplier-bills', potaxBillPayload([potaxBillItem(['tax_rule_id' => $foreignRule->id])]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    foreach ([999999, 'abc', true] as $invalidId) {
        postJson('/api/purchase-orders', potaxPoPayload(['tax_rule_id' => $invalidId]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.tax_rule_id');

        postJson('/api/supplier-bills', potaxBillPayload([potaxBillItem(['tax_rule_id' => $invalidId])]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('items.0.tax_rule_id');
    }

    $inputRule = potaxRule(['code' => 'PICK-IN', 'tax_type' => 'ppn_input', 'is_withholding' => false]);
    potaxRule(['code' => 'PICK-OUT', 'tax_type' => 'ppn_output', 'is_withholding' => false]);
    potaxRule(['code' => 'PICK-WHT', 'tax_type' => 'pph_23', 'is_withholding' => true]);

    $codes = collect(
        getJson('/api/tax-rules?owned=1&is_active=1&is_withholding=0&exclude_tax_type=ppn_output')
            ->assertOk()
            ->json('data')
    )->pluck('code')->all();

    expect($codes)->toContain($inputRule->code)
        ->not->toContain('PICK-OUT')
        ->not->toContain('PICK-WHT');

    expect(JournalEntry::query()->count())->toBe(0);
});
