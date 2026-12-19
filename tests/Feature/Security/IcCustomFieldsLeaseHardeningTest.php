<?php

use App\Actions\Leases\PostLeaseCommencementAction;
use App\Actions\Leases\PostLeasePeriodicAccrualAction;
use App\Models\Account;
use App\Models\AccountingBook;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomFieldDefinition;
use App\Models\CustomFieldValue;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\JournalEntry;
use App\Models\LeaseContract;
use App\Models\LeaseSchedule;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomFields\CustomFieldEntityLocator;
use App\Services\Leases\LeasePresentValueCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('security');

/**
 * @param  list<string>  $permissions
 */
function sechUser(Company $company, ?Branch $branch, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function sechCompany(array $attributes = []): Company
{
    return Company::factory()->create([
        'is_active' => true,
        'consolidation_method' => Company::CONSOLIDATION_FULL,
        'ownership_percentage' => '100.00',
        ...$attributes,
    ]);
}

function sechFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => 'FY-2026-SECH',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * @return array<string, mixed>
 */
function sechLeaseFixture(bool $withTaxBook = false): array
{
    $company = Company::query()->orderByDesc('is_default')->orderBy('id')->first()
        ?? Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $makeAccount = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $accounts = [
        'rou' => $makeAccount('14000', 'Right-of-Use Asset', 'asset', 'debit'),
        'accum_depr' => $makeAccount('14900', 'Accumulated Depreciation ROU', 'asset', 'credit'),
        'liability' => $makeAccount('24000', 'Lease Liability', 'liability', 'credit'),
        'interest' => $makeAccount('71000', 'Lease Interest Expense', 'expense', 'debit'),
        'depreciation' => $makeAccount('72000', 'ROU Depreciation Expense', 'expense', 'debit'),
        'rent_clearing' => $makeAccount('21000', 'Rent Clearing', 'liability', 'credit'),
        'restoration' => $makeAccount('24500', 'Restoration Provision', 'liability', 'credit'),
        'fiscal_rent' => $makeAccount('73000', 'Fiscal Rent Expense', 'expense', 'debit'),
        'fx' => $makeAccount('81000', 'Realized FX Loss', 'expense', 'debit'),
    ];

    $taxBook = null;

    if ($withTaxBook) {
        $taxBook = AccountingBook::query()->create([
            'company_id' => $company->id,
            'code' => AccountingBook::CODE_TAX,
            'name' => 'Tax Ledger',
            'standard' => 'TAX_ID',
            'ledger_mode' => AccountingBook::MODE_EXTENSION,
            'base_book_code' => AccountingBook::CODE_STATUTORY,
            'is_active' => true,
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'taxBook' => $taxBook,
    ];
}

/**
 * @param  array<string, mixed>  $fixture
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function sechLeasePayload(array $fixture, array $overrides = []): array
{
    $accounts = $fixture['accounts'];

    return array_merge([
        'company_id' => $fixture['company']->id,
        'branch_id' => $fixture['branch']->id,
        'contract_number' => 'SEWA-2027-0001',
        'asset_description' => 'Gudang distribusi Cikarang',
        'currency_code' => 'IDR',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
        'end_date' => '2029-12-31',
        'term_months' => 36,
        'payment_timing' => LeaseContract::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'is_short_term_exempt' => false,
        'is_low_value_exempt' => false,
        'tax_book_treatment' => LeaseContract::TAX_TREATMENT_OPERATING_STRAIGHT_LINE,
        'rou_account_id' => $accounts['rou']->id,
        'accum_depr_account_id' => $accounts['accum_depr']->id,
        'liability_account_id' => $accounts['liability']->id,
        'interest_expense_account_id' => $accounts['interest']->id,
        'depreciation_expense_account_id' => $accounts['depreciation']->id,
        'rent_clearing_account_id' => $accounts['rent_clearing']->id,
        'restoration_provision_account_id' => $accounts['restoration']->id,
        'fiscal_rent_expense_account_id' => $accounts['fiscal_rent']->id,
        'status' => LeaseContract::STATUS_DRAFT,
        'version' => 1,
    ], $overrides);
}

it('hardens IC inventory eliminations company/product scope, lock field, quantity, and parent-scoped lot uniqueness', function () {
    $parent = sechCompany();
    $sub = sechCompany(['parent_company_id' => $parent->id]);
    $foreign = sechCompany();
    $foreignSub = sechCompany(['parent_company_id' => $foreign->id]);
    $product = Product::factory()->create(['branch_id' => null, 'company_id' => $parent->id]);
    $foreignProduct = Product::factory()->create(['branch_id' => null, 'company_id' => $foreign->id]);
    $fiscalYear = sechFiscalYear();
    $idr = Currency::query()->firstOrCreate(
        ['code' => 'IDR'],
        ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
    );
    $run = ConsolidationRun::query()->create([
        'run_number' => 'CNS-2026-SECH-001',
        'parent_company_id' => $parent->id,
        'fiscal_year_id' => $fiscalYear->id,
        'as_of_date' => '2026-06-30',
        'reporting_currency_id' => $idr->id,
        'status' => ConsolidationRun::STATUS_LOCKED,
        'rate_snapshots' => [],
    ]);

    Sanctum::actingAs(sechUser($parent, null, [
        'ic_inventory_elimination',
        'ic_inventory_elimination.create',
        'ic_inventory_elimination.edit',
        'ic_inventory_elimination.delete',
    ]));

    $payload = [
        'seller_company_id' => $parent->id,
        'buyer_company_id' => $sub->id,
        'product_id' => $product->id,
        'lot_code' => 'LOT-SEC-0001',
        'transfer_reference' => 'TR-SEC-0001',
        'transfer_date' => '2026-03-15',
        'quantity_transferred' => '100.0000',
        'quantity_on_hand' => '100.0000',
        'seller_unit_cost_functional' => '100.0000',
        'buyer_unit_cost_functional' => '150.0000',
    ];

    $created = postJson('/api/ic-inventory-eliminations', [...$payload, 'locked_consolidation_run_id' => $run->id])
        ->assertCreated()
        ->assertJsonPath('data.locked_consolidation_run_id', null);
    $ulid = (string) $created->json('data.ulid');

    expect(IntercompanyInventoryLotLedger::query()->where('ulid', $ulid)->value('locked_consolidation_run_id'))->toBeNull();

    postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-SEC-FOREIGN-SELLER', 'seller_company_id' => $foreign->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['seller_company_id']);
    postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-SEC-FOREIGN-BUYER', 'buyer_company_id' => $foreignSub->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['buyer_company_id']);
    postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-SEC-FOREIGN-PRODUCT', 'product_id' => $foreignProduct->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['product_id']);
    postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-SEC-QTY', 'quantity_on_hand' => '150.0000'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quantity_on_hand']);

    putJson("/api/ic-inventory-eliminations/{$ulid}", ['quantity_on_hand' => '120.0000'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['quantity_on_hand']);
    putJson("/api/ic-inventory-eliminations/{$ulid}", [
        'locked_consolidation_run_id' => $run->id,
        'notes' => 'Tetap tidak terkunci',
    ])->assertOk()->assertJsonPath('data.locked_consolidation_run_id', null);

    expect(IntercompanyInventoryLotLedger::query()->where('ulid', $ulid)->value('locked_consolidation_run_id'))->toBeNull();

    $crossParent = IntercompanyInventoryLotLedger::query()->create([
        ...$payload,
        'parent_company_id' => $foreign->id,
        'seller_company_id' => $foreign->id,
        'transfer_reference' => 'TR-SEC-CROSS-PARENT',
    ]);

    expect($crossParent->exists)->toBeTrue()
        ->and(Schema::hasIndex('intercompany_inventory_lot_ledgers', ['parent_company_id', 'buyer_company_id', 'product_id', 'lot_code']))->toBeTrue()
        ->and(Schema::hasIndex('intercompany_inventory_lot_ledgers', 'ic_inv_lot_buyer_product_lot_unique'))->toBeFalse();
});

it('filters custom field records for purchase orders and goods receipts by warehouse branch', function () {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    config()->set('filesystems.export_disk', 'local');
    Storage::fake('local');

    $company = Company::factory()->create();
    $branchA = Branch::factory()->create(['company_id' => $company->id]);
    $branchB = Branch::factory()->create(['company_id' => $company->id]);
    $warehouseA = Warehouse::factory()->create(['branch_id' => $branchA->id, 'company_id' => $company->id]);
    $warehouseB = Warehouse::factory()->create(['branch_id' => $branchB->id, 'company_id' => $company->id]);

    $user = sechUser($company, $branchA, [
        'custom_field',
        'custom_field.value.view',
        'custom_field.value.edit',
    ]);
    Sanctum::actingAs($user);
    $poA = PurchaseOrder::factory()->create(['warehouse_id' => $warehouseA->id, 'company_id' => $company->id]);
    $poB = PurchaseOrder::factory()->create(['warehouse_id' => $warehouseB->id, 'company_id' => $company->id]);
    $grA = GoodsReceipt::factory()->create(['warehouse_id' => $warehouseA->id, 'company_id' => $company->id]);
    $grB = GoodsReceipt::factory()->create(['warehouse_id' => $warehouseB->id, 'company_id' => $company->id]);

    $poDefinition = CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'purchase_orders',
        'code' => 'catatan',
        'type' => CustomFieldDefinition::TYPE_TEXT,
    ]);
    CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'goods_receipts',
        'code' => 'catatan',
        'type' => CustomFieldDefinition::TYPE_TEXT,
    ]);

    putJson("/api/custom-field-values/purchase_orders/{$poA->id}", ['values' => [['code' => 'catatan', 'value' => 'PO-A']]])->assertOk();
    putJson("/api/custom-field-values/goods_receipts/{$grA->id}", ['values' => [['code' => 'catatan', 'value' => 'GR-A']]])->assertOk();
    getJson("/api/custom-field-values/purchase_orders/{$poA->id}")->assertOk()->assertJsonPath('data.values.catatan', 'PO-A');
    getJson("/api/custom-field-values/goods_receipts/{$grA->id}")->assertOk()->assertJsonPath('data.values.catatan', 'GR-A');

    getJson("/api/custom-field-values/purchase_orders/{$poB->id}")->assertNotFound();
    putJson("/api/custom-field-values/purchase_orders/{$poB->id}", ['values' => [['code' => 'catatan', 'value' => 'BOCOR']]])->assertNotFound();
    getJson("/api/custom-field-values/goods_receipts/{$grB->id}")->assertNotFound();
    putJson("/api/custom-field-values/goods_receipts/{$grB->id}", ['values' => [['code' => 'catatan', 'value' => 'BOCOR']]])->assertNotFound();

    CustomFieldValue::query()->create([
        'custom_field_definition_id' => $poDefinition->id,
        'entity' => 'purchase_orders',
        'entity_id' => $poB->id,
        'value_text' => 'RAHASIA-BRANCH-B',
    ]);

    getJson('/api/custom-field-values/export?entity=purchase_orders')->assertOk();

    $visibleIds = collect(app(CustomFieldEntityLocator::class)
        ->visibleRecords('purchase_orders', $company->id, $user, null, 100))
        ->pluck('id')
        ->all();

    expect($visibleIds)->toContain($poA->id)->not->toContain($poB->id);
});

it('requires target-entity module permission for sensitive lookup/calculated fields and normalizes numeric bounds', function () {
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'company_id' => $company->id]);
    $po = PurchaseOrder::factory()->create([
        'warehouse_id' => $warehouse->id,
        'company_id' => $company->id,
        'grand_total' => '123456.78',
    ]);

    CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'purchase_orders',
        'code' => 'po_ref',
        'type' => CustomFieldDefinition::TYPE_RELATION,
        'options' => ['entity' => 'purchase_orders'],
    ]);
    $lookupDefinition = CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'purchase_orders',
        'code' => 'po_total',
        'type' => CustomFieldDefinition::TYPE_LOOKUP,
        'options' => ['source_field_code' => 'po_ref', 'target_attribute' => 'grand_total'],
    ]);
    CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'purchase_orders',
        'code' => 'total_copy',
        'type' => CustomFieldDefinition::TYPE_CALCULATED,
        'options' => ['formula' => '{grand_total} * 1', 'scale' => 2],
    ]);

    Sanctum::actingAs(sechUser($company, $branch, [
        'custom_field',
        'custom_field.value.view',
        'custom_field.value.edit',
        'view_all_branches',
    ]));

    getJson("/api/custom-field-values/purchase_orders/{$po->id}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    getJson('/api/custom-field-values/export?entity=purchase_orders')->assertForbidden();
    getJson("/api/custom-field-definitions/{$lookupDefinition->ulid}/values")->assertForbidden();

    Sanctum::actingAs(sechUser($company, $branch, [
        'custom_field',
        'custom_field.value.view',
        'custom_field.value.edit',
        'purchase_order',
        'view_all_branches',
    ]));

    getJson("/api/custom-field-values/purchase_orders/{$po->id}")
        ->assertOk()
        ->assertJsonPath('data.values.total_copy', '123456.78');

    putJson("/api/custom-field-values/purchase_orders/{$po->id}", [
        'values' => [['code' => 'po_ref', 'value' => $po->id]],
    ])->assertOk();

    getJson("/api/custom-field-values/purchase_orders/{$po->id}")
        ->assertOk()
        ->assertJsonPath('data.values.po_total', '123456.78');

    $customer = Customer::factory()->create(['branch_id' => $branch->id]);
    CustomFieldDefinition::factory()->create([
        'company_id' => $company->id,
        'entity' => 'customers',
        'code' => 'qty_bound',
        'type' => CustomFieldDefinition::TYPE_NUMBER,
        'validation' => ['min' => '1e2', 'max' => '1e3'],
    ]);

    putJson("/api/custom-field-values/customers/{$customer->id}", [
        'values' => [['code' => 'qty_bound', 'value' => 50]],
    ])->assertUnprocessable()->assertJsonValidationErrors(['values.qty_bound']);

    putJson("/api/custom-field-values/customers/{$customer->id}", [
        'values' => [['code' => 'qty_bound', 'value' => 500]],
    ])->assertOk()->assertJsonPath('data.values.qty_bound', 500);
});

it('scopes lease lessor supplier and rejects oversized or scientific-notation lease inputs', function () {
    $fixture = sechLeaseFixture();
    $company = $fixture['company'];
    $branch = $fixture['branch'];
    $foreignCompany = Company::factory()->create();
    $foreignBranch = Branch::factory()->create(['company_id' => $foreignCompany->id]);
    $foreignSupplier = Supplier::factory()->create(['branch_id' => $foreignBranch->id]);
    $ownSupplier = Supplier::factory()->create(['branch_id' => $branch->id]);

    Sanctum::actingAs(sechUser($company, null, [
        'lease',
        'lease.create',
        'lease.edit',
        'lease.delete',
        'lease.post',
        'lease.remeasure',
    ]));

    $payload = sechLeasePayload($fixture);
    unset($payload['company_id'], $payload['status'], $payload['version']);

    postJson('/api/leases', [...$payload, 'lessor_supplier_id' => $foreignSupplier->id])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['lessor_supplier_id']);

    postJson('/api/leases', [
        ...$payload,
        'contract_number' => 'SEWA-SEC-OWN',
        'lessor_supplier_id' => $ownSupplier->id,
    ])->assertCreated();

    postJson('/api/leases/preview', [
        'term_months' => 601,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'commencement_date' => '2027-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['term_months']);

    postJson('/api/leases/preview', [
        'term_months' => 12,
        'monthly_payment_amount' => '1e5',
        'annual_ibr_percent' => '8.0000',
        'commencement_date' => '2027-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['monthly_payment_amount']);

    postJson('/api/leases/preview', [
        'term_months' => 12,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '1e2',
        'commencement_date' => '2027-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['annual_ibr_percent']);

    postJson('/api/leases/preview', [
        'term_months' => 12,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '1001',
        'commencement_date' => '2027-01-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['annual_ibr_percent']);

    postJson('/api/leases', [...$payload, 'contract_number' => 'SEWA-SEC-601', 'term_months' => 601])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['term_months']);

    postJson('/api/leases', [...$payload, 'contract_number' => 'SEWA-SEC-IBR', 'annual_ibr_percent' => '1001'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['annual_ibr_percent']);

    $draft = LeaseContract::query()->where('contract_number', 'SEWA-SEC-OWN')->firstOrFail();

    putJson("/api/leases/{$draft->ulid}", ['term_months' => 601])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['term_months']);
    putJson("/api/leases/{$draft->ulid}", ['exchange_rate' => '1e2'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['exchange_rate']);

    postJson("/api/leases/{$draft->ulid}/remeasure", [
        'new_monthly_payment_amount' => '1e5',
        'new_annual_ibr_percent' => '8.0000',
        'new_term_months' => 12,
        'remeasurement_date' => '2027-02-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['new_monthly_payment_amount']);

    postJson("/api/leases/{$draft->ulid}/remeasure", [
        'new_monthly_payment_amount' => '1000000.00',
        'new_annual_ibr_percent' => '8.0000',
        'new_term_months' => 601,
        'remeasurement_date' => '2027-02-01',
    ])->assertUnprocessable()->assertJsonValidationErrors(['new_term_months']);
});

it('bounds lease calculator inputs, normalizes scientific notation, and posts TAX journals with book_code on creation', function () {
    $calculator = new LeasePresentValueCalculator;
    $base = [
        'term_months' => 12,
        'payment_timing' => LeasePresentValueCalculator::TIMING_ARREARS,
        'monthly_payment_amount' => '1000000.00',
        'annual_ibr_percent' => '8.0000',
        'initial_direct_cost' => '0.00',
        'restoration_provision' => '0.00',
        'residual_guarantee' => '0.00',
        'exchange_rate' => '1.000000',
        'commencement_date' => '2027-01-01',
    ];

    expect(fn () => $calculator->calculate([...$base, 'term_months' => 601]))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $calculator->calculate([...$base, 'annual_ibr_percent' => '1000.0001']))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => $calculator->calculate([...$base, 'monthly_payment_amount' => '1e']))
        ->toThrow(InvalidArgumentException::class);

    $scientific = $calculator->calculate([
        ...$base,
        'monthly_payment_amount' => '1e6',
        'annual_ibr_percent' => '8e0',
        'exchange_rate' => '1e0',
    ]);
    $plain = $calculator->calculate($base);

    expect($scientific['initial_liability_amount'])->toBe($plain['initial_liability_amount']);

    $fixture = sechLeaseFixture(true);
    $contract = LeaseContract::query()->create(sechLeasePayload($fixture, [
        'currency_code' => 'USD',
        'exchange_rate' => '15000.000000',
        'term_months' => 12,
        'end_date' => '2027-12-31',
        'monthly_payment_amount' => '1000.00',
        'annual_ibr_percent' => '6.0000',
    ]));
    $contract = app(PostLeaseCommencementAction::class)->execute($contract);

    $taxJournal = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $contract->id)
        ->where('book_code', AccountingBook::CODE_TAX)
        ->first();

    expect($taxJournal)->not->toBeNull()
        ->and($taxJournal->entry_number)->toStartWith('TAX-JV-');

    $activity = Activity::query()
        ->where('subject_type', JournalEntry::class)
        ->where('subject_id', $taxJournal->id)
        ->where('event', 'created')
        ->latest('id')
        ->first();

    expect($activity)->not->toBeNull()
        ->and($activity->attribute_changes['attributes']['book_code'] ?? null)->toBe(AccountingBook::CODE_TAX);

    $schedule = $contract->schedules()->orderBy('period_number')->firstOrFail();
    $posted = app(PostLeasePeriodicAccrualAction::class)->execute($schedule, '1e4');

    expect($posted->status)->toBe(LeaseSchedule::STATUS_POSTED);

    $taxPeriodic = JournalEntry::query()
        ->where('source_type', LeaseContract::class)
        ->where('source_id', $contract->id)
        ->where('book_code', AccountingBook::CODE_TAX)
        ->where('reference', $contract->contract_number . '-P1')
        ->first();

    expect($taxPeriodic)->not->toBeNull()
        ->and($taxPeriodic->entry_number)->toStartWith('TAX-JV-');
});
