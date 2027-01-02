<?php

use App\Actions\PeriodClosings\AssertPeriodOpenForPostingAction;
use App\Actions\RecurringDocuments\ExecuteRecurringDocumentAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Menu;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Product;
use App\Models\RecurringDocument;
use App\Models\RecurringDocumentLine;
use App\Models\RecurringDocumentRun;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\artisan;
use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('recurring-documents');

/**
 * @return list<string>
 */
function recurringDocumentPermissions(): array
{
    return [
        'recurring_document',
        'recurring_document.create',
        'recurring_document.edit',
        'recurring_document.delete',
        'recurring_document.run',
    ];
}

beforeEach(function () {
    Carbon::setTestNow('2026-06-15 09:00:00');

    $this->coa = createAccountingControlFixture('2026');
    $this->fiscalYear = FiscalYear::query()->where('name', '2026')->firstOrFail();

    $makeAccount = fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $this->coa->id,
        'code' => $code,
        'name' => "Akun {$code}",
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $this->arAccount = $makeAccount('11200', 'asset', 'debit');
    $this->apAccount = $makeAccount('21100', 'liability', 'credit');
    $this->outputVatAccount = $makeAccount('21300', 'liability', 'credit');
    $this->inputVatAccount = $makeAccount('11400', 'asset', 'debit');
    $this->revenueAccount = $makeAccount('41000', 'revenue', 'credit');
    $this->expenseAccount = $makeAccount('52000', 'expense', 'debit');
    $makeAccount('51000', 'expense', 'debit');

    $this->company = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->customer = Customer::factory()->active()->create(['branch_id' => $this->branch->id]);
    $this->supplier = Supplier::factory()->create(['branch_id' => $this->branch->id]);

    $this->taxGroup = TaxGroup::factory()->create([
        'company_id' => $this->company->id,
        'is_active' => true,
    ]);

    $this->outputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->taxGroup->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => false,
        'account_id' => $this->outputVatAccount->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);

    $this->inputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->company->id,
        'tax_group_id' => $this->taxGroup->id,
        'tax_type' => 'ppn_input',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $this->inputVatAccount->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);

    $this->user = createCompanyUser($this->company, recurringDocumentPermissions());
    Sanctum::actingAs($this->user, ['*']);
});

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recurringDocumentPayload(array $overrides = []): array
{
    $test = test();

    return array_replace_recursive([
        'document_type' => 'customer_invoice',
        'name' => 'Penagihan Layanan Pemeliharaan Bulanan',
        'branch_id' => $test->branch->id,
        'customer_id' => $test->customer->id,
        'supplier_id' => null,
        'currency' => 'IDR',
        'payment_term_days' => 30,
        'frequency' => 'monthly',
        'interval_count' => 1,
        'start_date' => '2026-06-01',
        'next_run_date' => '2026-06-15',
        'generation_mode' => 'draft',
        'notes' => 'Dokumen berulang untuk kontrak layanan.',
        'lines' => [
            [
                'product_id' => null,
                'account_id' => $test->revenueAccount->id,
                'unit_id' => null,
                'description' => 'Jasa pemeliharaan perangkat bulanan',
                'quantity' => 1,
                'unit_price' => 1000000,
                'discount_percent' => 0,
                'tax_rule_id' => null,
                'tax_percent' => 0,
                'notes' => null,
            ],
        ],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function recurringSupplierBillPayload(array $overrides = []): array
{
    $test = test();

    return recurringDocumentPayload(array_replace_recursive([
        'document_type' => 'supplier_bill',
        'name' => 'Tagihan Sewa Kantor Bulanan',
        'customer_id' => null,
        'supplier_id' => $test->supplier->id,
        'lines' => [
            [
                'account_id' => $test->expenseAccount->id,
                'description' => 'Sewa ruang kantor bulanan',
            ],
        ],
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function recurringDocumentCreate(array $overrides = []): RecurringDocument
{
    $response = postJson('/api/recurring-documents', recurringDocumentPayload($overrides))
        ->assertCreated();

    return RecurringDocument::query()
        ->where('ulid', $response->json('data.ulid'))
        ->firstOrFail();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function recurringSupplierBillCreate(array $overrides = []): RecurringDocument
{
    $response = postJson('/api/recurring-documents', recurringSupplierBillPayload($overrides))
        ->assertCreated();

    return RecurringDocument::query()
        ->where('ulid', $response->json('data.ulid'))
        ->firstOrFail();
}

test('permissions and menu are registered and not auto-granted', function () {
    Artisan::call('db:seed', ['--class' => PermissionSeeder::class, '--force' => true]);
    Artisan::call('db:seed', ['--class' => MenuSeeder::class, '--force' => true]);

    $parent = Permission::query()->where('name', 'recurring_document')->first();
    expect($parent)->not->toBeNull()
        ->and(Permission::query()->where('parent_id', $parent->id)->pluck('name')->sort()->values()->all())->toBe([
            'recurring_document.create',
            'recurring_document.delete',
            'recurring_document.edit',
            'recurring_document.run',
        ]);

    $menu = Menu::query()->where('name', 'recurring_documents')->first();
    expect($menu)->not->toBeNull()
        ->and($menu->icon)->toBe('CalendarSync')
        ->and($menu->url)->toBe('recurring-documents');

    Sanctum::actingAs(createCompanyUser($this->company, []), ['*']);
    getJson('/api/recurring-documents')
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
});

test('CRUD works for AR and AP using ULID route keys and rejects numeric ids', function () {
    $ar = recurringDocumentCreate([
        'lines' => [
            [
                'tax_rule_id' => $this->outputRule->id,
                'quantity' => 2,
                'unit_price' => 500000,
                'discount_percent' => 10,
            ],
        ],
    ]);

    expect($ar->code)->toBe('RCI-2026-0001')
        ->and($ar->ulid)->toHaveLength(26)
        ->and($ar->status)->toBe(RecurringDocument::STATUS_ACTIVE)
        ->and($ar->lines()->count())->toBe(1)
        ->and($ar->lines()->first()->tax_rule_id)->toBe($this->outputRule->id);

    $ap = recurringSupplierBillCreate();
    expect($ap->code)->toBe('RCB-2026-0001')
        ->and($ap->document_type)->toBe(RecurringDocument::TYPE_SUPPLIER_BILL)
        ->and($ap->supplier_id)->toBe($this->supplier->id);

    getJson('/api/recurring-documents?search=' . $ar->code)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $ar->ulid)
        ->assertJsonPath('data.0.customer.name', $this->customer->name);

    getJson("/api/recurring-documents/{$ar->ulid}")
        ->assertOk()
        ->assertJsonPath('data.code', $ar->code)
        ->assertJsonPath('data.lines.0.account.code', '41000');

    getJson("/api/recurring-documents/{$ar->id}")->assertNotFound();
    getJson('/api/recurring-documents/' . strtolower((string) Str::ulid()))->assertNotFound();

    putJson("/api/recurring-documents/{$ar->ulid}", [
        'name' => 'Penagihan Layanan Diperbarui',
        'lines' => [
            [
                'account_id' => $this->revenueAccount->id,
                'description' => 'Jasa pemeliharaan revisi',
                'quantity' => 1,
                'unit_price' => 750000,
                'discount_percent' => 0,
                'tax_percent' => 0,
            ],
        ],
    ])->assertOk()
        ->assertJsonPath('data.name', 'Penagihan Layanan Diperbarui')
        ->assertJsonPath('data.lines.0.description', 'Jasa pemeliharaan revisi');

    deleteJson("/api/recurring-documents/{$ap->ulid}")->assertNoContent();
    expect(RecurringDocument::query()->whereKey($ap->id)->exists())->toBeFalse();
    deleteJson("/api/recurring-documents/{$ar->id}")->assertNotFound();
});

test('permission denials cover every mutating action', function () {
    $document = recurringDocumentCreate();

    Sanctum::actingAs(createCompanyUser($this->company, ['recurring_document']), ['*']);

    getJson('/api/recurring-documents')->assertOk();
    postJson('/api/recurring-documents', recurringDocumentPayload())
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
    putJson("/api/recurring-documents/{$document->ulid}", ['name' => 'Diubah'])
        ->assertForbidden();
    deleteJson("/api/recurring-documents/{$document->ulid}")
        ->assertForbidden();
    postJson("/api/recurring-documents/{$document->ulid}/pause")
        ->assertForbidden();
    postJson("/api/recurring-documents/{$document->ulid}/run-now")
        ->assertForbidden();
});

test('cross-company and cross-branch references are rejected before validation', function () {
    $companyB = Company::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $customerB = Customer::factory()->active()->create(['branch_id' => $branchB->id]);
    $supplierB = Supplier::factory()->create(['branch_id' => $branchB->id]);
    $productB = Product::factory()->service()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
    ]);
    $groupB = TaxGroup::factory()->create(['company_id' => $companyB->id]);
    $ruleB = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $companyB->id,
        'tax_group_id' => $groupB->id,
        'tax_type' => 'ppn_output',
        'account_id' => $this->outputVatAccount->id,
        'effective_from' => '2026-01-01',
    ]);

    postJson('/api/recurring-documents', recurringDocumentPayload(['customer_id' => $customerB->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/recurring-documents', recurringSupplierBillPayload(['supplier_id' => $supplierB->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/recurring-documents', recurringDocumentPayload([
        'lines' => [['product_id' => $productB->id]],
    ]))->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/recurring-documents', recurringDocumentPayload([
        'lines' => [['tax_rule_id' => $ruleB->id]],
    ]))->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $documentB = RecurringDocument::factory()->create([
        'company_id' => $companyB->id,
        'branch_id' => $branchB->id,
    ]);
    getJson("/api/recurring-documents/{$documentB->ulid}")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $branchA2 = Branch::factory()->create(['company_id' => $this->company->id]);
    $customerA2 = Customer::factory()->active()->create(['branch_id' => $branchA2->id]);
    $documentA2 = RecurringDocument::factory()->create([
        'company_id' => $this->company->id,
        'branch_id' => $branchA2->id,
    ]);

    $branchUser = CreatesBranchScopedUser::make($this->branch->id, recurringDocumentPermissions());
    Sanctum::actingAs($branchUser, ['*']);

    postJson('/api/recurring-documents', recurringDocumentPayload(['customer_id' => $customerA2->id]))
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    getJson("/api/recurring-documents/{$documentA2->ulid}")->assertNotFound();

    $created = postJson('/api/recurring-documents', recurringDocumentPayload([
        'branch_id' => $branchA2->id,
    ]))->assertCreated();
    expect($created->json('data.branch_id'))->toBe($this->branch->id);
});

test('AR generation recomputes PMK 131/2024 tax snapshots and keeps tax rule on items', function () {
    $document = recurringDocumentCreate([
        'lines' => [
            [
                'tax_rule_id' => $this->outputRule->id,
                'quantity' => 2,
                'unit_price' => 500000,
                'discount_percent' => 10,
                'tax_percent' => 99,
            ],
        ],
    ]);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")
        ->assertCreated()
        ->assertJsonPath('data.status', RecurringDocumentRun::STATUS_GENERATED)
        ->assertJsonPath('data.scheduled_date', '2026-06-15');

    $run = RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->sole();
    $invoice = CustomerInvoice::query()->findOrFail($run->customer_invoice_id);

    expect($invoice->status)->toBe('draft')
        ->and($invoice->invoice_date->toDateString())->toBe('2026-06-15')
        ->and($invoice->due_date->toDateString())->toBe('2026-07-15')
        ->and((string) $invoice->subtotal)->toBe('1000000.00')
        ->and((string) $invoice->discount_amount)->toBe('100000.00')
        ->and((string) $invoice->tax_amount)->toBe('99000.00')
        ->and((string) $invoice->grand_total)->toBe('999000.00')
        ->and($invoice->journal_entry_id)->toBeNull();

    $item = $invoice->items()->sole();
    expect($item->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $item->tax_percent)->toBe('12.00')
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $item->dpp_amount)->toBe('825000.00')
        ->and((string) $item->tax_amount)->toBe('99000.00')
        ->and((string) $item->line_total)->toBe('999000.00');

    $taxLine = $invoice->taxDocumentLines()->sole();
    expect($taxLine->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $taxLine->base_amount)->toBe('900000.00')
        ->and((string) $taxLine->dpp_amount)->toBe('825000.00')
        ->and((string) $taxLine->tax_amount)->toBe('99000.00');
});

test('AP generation recomputes PMK 131/2024 tax snapshots from PurchaseLineTaxCalculator', function () {
    $document = recurringSupplierBillCreate([
        'lines' => [
            [
                'tax_rule_id' => $this->inputRule->id,
                'quantity' => 2,
                'unit_price' => 500000,
                'discount_percent' => 10,
                'tax_percent' => 99,
            ],
        ],
    ]);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();

    $run = RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->sole();
    $bill = SupplierBill::query()->findOrFail($run->supplier_bill_id);

    expect($bill->status)->toBe('draft')
        ->and((string) $bill->subtotal)->toBe('1000000.00')
        ->and((string) $bill->discount_amount)->toBe('100000.00')
        ->and((string) $bill->tax_amount)->toBe('99000.00')
        ->and((string) $bill->grand_total)->toBe('999000.00')
        ->and($bill->journal_entry_id)->toBeNull();

    $item = $bill->items()->sole();
    expect($item->tax_rule_id)->toBe($this->inputRule->id)
        ->and((string) $item->tax_percent)->toBe('12.00')
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $item->dpp_amount)->toBe('825000.00')
        ->and((string) $item->tax_amount)->toBe('99000.00')
        ->and((string) $item->line_total)->toBe('999000.00');
});

test('generation uses the live tax rule values rather than the saved template percent', function () {
    $document = recurringDocumentCreate([
        'lines' => [
            [
                'tax_rule_id' => $this->outputRule->id,
                'quantity' => 1,
                'unit_price' => 1000000,
                'discount_percent' => 0,
                'tax_percent' => 0,
            ],
        ],
    ]);

    DB::table('tax_rules')->where('id', $this->outputRule->id)->update([
        'rate_percent' => '10.0000',
        'dpp_multiplier' => '1.00000000',
    ]);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();

    $run = RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->sole();
    $invoice = CustomerInvoice::query()->findOrFail($run->customer_invoice_id);
    $item = $invoice->items()->sole();

    expect($item->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $item->tax_percent)->toBe('10.00')
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('1.00000000')
        ->and((string) $item->tax_amount)->toBe('100000.00')
        ->and((string) $invoice->tax_amount)->toBe('100000.00')
        ->and((string) $invoice->grand_total)->toBe('1100000.00');
});

test('draft creates an unposted document while auto_post posts AR and AP through existing actions', function () {
    $draft = recurringDocumentCreate();
    postJson("/api/recurring-documents/{$draft->ulid}/run-now")->assertCreated();

    $draftRun = RecurringDocumentRun::query()->where('recurring_document_id', $draft->id)->sole();
    $draftInvoice = CustomerInvoice::query()->findOrFail($draftRun->customer_invoice_id);
    expect($draftRun->status)->toBe(RecurringDocumentRun::STATUS_GENERATED)
        ->and($draftInvoice->status)->toBe('draft')
        ->and($draftInvoice->journal_entry_id)->toBeNull();

    $arAuto = recurringDocumentCreate(['generation_mode' => 'auto_post']);
    postJson("/api/recurring-documents/{$arAuto->ulid}/run-now")
        ->assertCreated()
        ->assertJsonPath('data.status', RecurringDocumentRun::STATUS_POSTED);

    $arRun = RecurringDocumentRun::query()->where('recurring_document_id', $arAuto->id)->sole();
    $arInvoice = CustomerInvoice::query()->findOrFail($arRun->customer_invoice_id);
    expect($arInvoice->status)->toBe('sent')
        ->and($arInvoice->journal_entry_id)->not->toBeNull()
        ->and(JournalEntry::query()->find($arInvoice->journal_entry_id)?->status)->toBe('posted')
        ->and($arAuto->fresh()->run_count)->toBe(1)
        ->and($arAuto->fresh()->next_run_date->toDateString())->toBe('2026-07-15');

    $apAuto = recurringSupplierBillCreate(['generation_mode' => 'auto_post']);
    postJson("/api/recurring-documents/{$apAuto->ulid}/run-now")
        ->assertCreated()
        ->assertJsonPath('data.status', RecurringDocumentRun::STATUS_POSTED);

    $apRun = RecurringDocumentRun::query()->where('recurring_document_id', $apAuto->id)->sole();
    $apBill = SupplierBill::query()->findOrFail($apRun->supplier_bill_id);
    expect($apBill->status)->toBe('confirmed')
        ->and($apBill->journal_entry_id)->not->toBeNull()
        ->and(JournalEntry::query()->find($apBill->journal_entry_id)?->status)->toBe('posted');
});

test('closed-period failure is recorded cleanly without partial document and can be retried', function () {
    $document = recurringDocumentCreate(['generation_mode' => 'auto_post']);

    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_month' => 6,
        'period_year' => 2026,
        'company_id' => $this->company->id,
        'closing_type' => 'monthly',
    ]);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.generation_failed');

    expect(CustomerInvoice::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    $run = RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->sole();
    expect($run->status)->toBe(RecurringDocumentRun::STATUS_FAILED)
        ->and($run->customer_invoice_id)->toBeNull()
        ->and($run->error_message)->not->toBeNull();

    $fresh = $document->fresh();
    expect($fresh->run_count)->toBe(0)
        ->and($fresh->next_run_date->toDateString())->toBe('2026-06-15')
        ->and($fresh->status)->toBe(RecurringDocument::STATUS_ACTIVE);

    PeriodClosing::query()->where('company_id', $this->company->id)->update(['status' => 'reopened']);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();

    expect(CustomerInvoice::query()->count())->toBe(1)
        ->and(RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->count())->toBe(1)
        ->and($run->fresh()->status)->toBe(RecurringDocumentRun::STATUS_POSTED)
        ->and($document->fresh()->run_count)->toBe(1)
        ->and($document->fresh()->next_run_date->toDateString())->toBe('2026-07-15');
});

test('scheduler and run-now are idempotent and never duplicate the same scheduled occurrence', function () {
    $document = recurringDocumentCreate();

    artisan('recurring-documents:run')->assertSuccessful();

    expect(CustomerInvoice::query()->count())->toBe(1)
        ->and(RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->count())->toBe(1)
        ->and($document->fresh()->next_run_date->toDateString())->toBe('2026-07-15');

    artisan('recurring-documents:run')->assertSuccessful();
    expect(CustomerInvoice::query()->count())->toBe(1);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertOk();
    expect(CustomerInvoice::query()->count())->toBe(1)
        ->and(RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->count())->toBe(1);
});

test('month-end schedules advance without overflow', function () {
    $document = recurringDocumentCreate([
        'start_date' => '2026-01-01',
        'next_run_date' => '2026-01-31',
    ]);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();

    $fresh = $document->fresh();
    expect($fresh->next_run_date->toDateString())->toBe('2026-02-28');

    $run = RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->sole();
    $invoice = CustomerInvoice::query()->findOrFail($run->customer_invoice_id);
    expect($invoice->invoice_date->toDateString())->toBe('2026-01-31');
});

test('pause and resume guard schedule execution and reject invalid transitions', function () {
    $document = recurringDocumentCreate();

    postJson("/api/recurring-documents/{$document->ulid}/pause")
        ->assertOk()
        ->assertJsonPath('data.status', RecurringDocument::STATUS_PAUSED);

    postJson("/api/recurring-documents/{$document->ulid}/pause")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.invalid_status');

    postJson("/api/recurring-documents/{$document->ulid}/run-now")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.not_active');

    artisan('recurring-documents:run')->assertSuccessful();
    expect(CustomerInvoice::query()->count())->toBe(0);

    postJson("/api/recurring-documents/{$document->ulid}/resume")
        ->assertOk()
        ->assertJsonPath('data.status', RecurringDocument::STATUS_ACTIVE);

    postJson("/api/recurring-documents/{$document->ulid}/resume")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.invalid_status');

    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();
    expect(CustomerInvoice::query()->count())->toBe(1);
});

test('max occurrences and end date mark the schedule completed and block further runs', function () {
    $limited = recurringDocumentCreate(['max_occurrences' => 2]);

    postJson("/api/recurring-documents/{$limited->ulid}/run-now")->assertCreated();
    expect($limited->fresh()->run_count)->toBe(1)
        ->and($limited->fresh()->status)->toBe(RecurringDocument::STATUS_ACTIVE)
        ->and($limited->fresh()->next_run_date->toDateString())->toBe('2026-07-15');

    Carbon::setTestNow('2026-07-15 09:00:00');
    postJson("/api/recurring-documents/{$limited->ulid}/run-now")->assertCreated();

    $fresh = $limited->fresh();
    expect($fresh->run_count)->toBe(2)
        ->and($fresh->status)->toBe(RecurringDocument::STATUS_COMPLETED)
        ->and($fresh->next_run_date->toDateString())->toBe('2026-08-15');

    postJson("/api/recurring-documents/{$limited->ulid}/run-now")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.not_active');

    $ending = recurringDocumentCreate([
        'start_date' => '2026-06-01',
        'next_run_date' => '2026-06-15',
        'end_date' => '2026-06-30',
    ]);

    postJson("/api/recurring-documents/{$ending->ulid}/run-now")->assertCreated();
    expect($ending->fresh()->status)->toBe(RecurringDocument::STATUS_COMPLETED)
        ->and(CustomerInvoice::query()->count())->toBe(3);

    deleteJson("/api/recurring-documents/{$limited->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.in_use');
    expect(RecurringDocument::query()->whereKey($limited->id)->exists())->toBeTrue();
});

test('runs endpoint returns history scoped to the document and company', function () {
    $document = recurringDocumentCreate();
    postJson("/api/recurring-documents/{$document->ulid}/run-now")->assertCreated();

    getJson("/api/recurring-documents/{$document->ulid}/runs")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', RecurringDocumentRun::STATUS_GENERATED)
        ->assertJsonPath('data.0.scheduled_date', '2026-06-15')
        ->assertJsonPath('data.0.customer_invoice.invoice_number', CustomerInvoice::query()->sole()->invoice_number);

    $companyB = Company::factory()->create();
    Sanctum::actingAs(createCompanyUser($companyB, recurringDocumentPermissions()), ['*']);
    getJson("/api/recurring-documents/{$document->ulid}/runs")
        ->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
});

test('cross-company unit references are rejected on create and update while shared units stay allowed', function () {
    $companyB = Company::factory()->create();
    $branchB = Branch::factory()->create(['company_id' => $companyB->id]);
    $customerB = Customer::factory()->active()->create(['branch_id' => $branchB->id]);
    $unitB = Unit::factory()->create(['company_id' => $companyB->id]);
    $ownUnit = Unit::factory()->create(['company_id' => $this->company->id]);
    $sharedUnit = Unit::factory()->create(['company_id' => null]);

    postJson('/api/recurring-documents', recurringDocumentPayload([
        'lines' => [['unit_id' => $unitB->id]],
    ]))->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/recurring-documents', recurringDocumentPayload([
        'lines' => [['unit_id' => "0{$unitB->id}"]],
    ]))->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $sharedDocument = recurringDocumentCreate([
        'lines' => [['unit_id' => $sharedUnit->id]],
    ]);
    expect($sharedDocument->lines()->first()->unit_id)->toBe($sharedUnit->id);

    $ownDocument = recurringDocumentCreate([
        'lines' => [['unit_id' => $ownUnit->id]],
    ]);

    putJson("/api/recurring-documents/{$ownDocument->ulid}", [
        'lines' => [
            [
                'account_id' => $this->revenueAccount->id,
                'unit_id' => $unitB->id,
                'description' => 'Baris dengan satuan perusahaan lain',
                'quantity' => 1,
                'unit_price' => 100000,
                'discount_percent' => 0,
                'tax_percent' => 0,
            ],
        ],
    ])->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    expect($ownDocument->lines()->first()->unit_id)->toBe($ownUnit->id);

    Sanctum::actingAs(createCompanyUser($companyB, recurringDocumentPermissions()), ['*']);

    postJson('/api/recurring-documents', recurringDocumentPayload([
        'branch_id' => $branchB->id,
        'customer_id' => $customerB->id,
        'lines' => [['unit_id' => $ownUnit->id]],
    ]))->assertForbidden()
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $sharedResponse = postJson('/api/recurring-documents', recurringDocumentPayload([
        'branch_id' => $branchB->id,
        'customer_id' => $customerB->id,
        'lines' => [['unit_id' => $sharedUnit->id]],
    ]))->assertCreated();

    expect(
        RecurringDocument::query()
            ->where('ulid', $sharedResponse->json('data.ulid'))
            ->firstOrFail()
            ->lines()
            ->first()
            ->unit_id
    )->toBe($sharedUnit->id);

    Sanctum::actingAs($this->user, ['*']);

    $foreignDocument = RecurringDocument::factory()->create([
        'company_id' => $this->company->id,
        'branch_id' => $this->branch->id,
        'customer_id' => $this->customer->id,
        'document_type' => RecurringDocument::TYPE_CUSTOMER_INVOICE,
        'next_run_date' => '2026-06-15',
        'status' => RecurringDocument::STATUS_ACTIVE,
    ]);
    RecurringDocumentLine::factory()->create([
        'recurring_document_id' => $foreignDocument->id,
        'account_id' => $this->revenueAccount->id,
        'unit_id' => $unitB->id,
    ]);

    postJson("/api/recurring-documents/{$foreignDocument->ulid}/run-now")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'recurring_document.generation_failed');

    expect(CustomerInvoice::query()->count())->toBe(0)
        ->and(RecurringDocumentRun::query()->where('recurring_document_id', $foreignDocument->id)->sole()->status)
        ->toBe(RecurringDocumentRun::STATUS_FAILED);
});

test('failure handler never overwrites an existing successful run for the same scheduled date', function (string $status) {
    $document = recurringDocumentCreate(['generation_mode' => 'auto_post']);
    $winner = null;

    $mock = Mockery::mock(AssertPeriodOpenForPostingAction::class);
    $mock->shouldReceive('execute')
        ->once()
        ->andReturnUsing(function () use ($document, $status, &$winner): void {
            DB::afterRollBack(function () use ($document, $status, &$winner): void {
                $winner = RecurringDocumentRun::factory()->create([
                    'recurring_document_id' => $document->id,
                    'company_id' => $document->company_id,
                    'scheduled_date' => '2026-06-15',
                    'status' => $status,
                    'customer_invoice_id' => null,
                    'supplier_bill_id' => null,
                    'idempotency_key' => ExecuteRecurringDocumentAction::idempotencyKey($document->id, '2026-06-15'),
                    'error_message' => null,
                    'executed_by' => null,
                    'executed_at' => now(),
                ]);
            });

            throw ValidationException::withMessages([
                'entry_date' => __('period_closings.posting_locked', ['date' => '2026-06-15']),
            ]);
        });

    app()->instance(AssertPeriodOpenForPostingAction::class, $mock);

    postJson("/api/recurring-documents/{$document->ulid}/run-now")
        ->assertOk()
        ->assertJsonPath('data.status', $status)
        ->assertJsonPath('data.scheduled_date', '2026-06-15');

    expect($winner)->not->toBeNull();
    $fresh = $winner->fresh();
    expect($fresh->status)->toBe($status)
        ->and($fresh->error_message)->toBeNull()
        ->and(RecurringDocumentRun::query()->where('recurring_document_id', $document->id)->count())->toBe(1);
})->with([
    'generated' => [RecurringDocumentRun::STATUS_GENERATED],
    'posted' => [RecurringDocumentRun::STATUS_POSTED],
]);

test('changing document_type without lines revalidates existing lines against tax direction', function () {
    $document = recurringDocumentCreate([
        'lines' => [
            [
                'tax_rule_id' => $this->outputRule->id,
                'quantity' => 1,
                'unit_price' => 1000000,
                'discount_percent' => 0,
                'tax_percent' => 0,
            ],
        ],
    ]);

    putJson("/api/recurring-documents/{$document->ulid}", [
        'document_type' => 'supplier_bill',
        'supplier_id' => $this->supplier->id,
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.tax_rule_id']);

    $fresh = $document->fresh();
    expect($fresh->document_type)->toBe(RecurringDocument::TYPE_CUSTOMER_INVOICE)
        ->and($fresh->customer_id)->toBe($this->customer->id)
        ->and($fresh->supplier_id)->toBeNull();
});

test('scheduler due query uses composite index and chunked processing', function () {
    expect(Schema::hasIndex('recurring_documents', 'rd_status_next_run_idx'))->toBeTrue();

    recurringDocumentCreate();
    $queries = [];

    DB::listen(function (QueryExecuted $query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    artisan('recurring-documents:run')->assertSuccessful();

    $dueQuery = collect($queries)->first(
        fn (string $sql): bool => str_contains($sql, 'recurring_documents')
            && str_contains($sql, 'next_run_date')
            && str_contains($sql, 'limit 100'),
    );

    expect($dueQuery)->not->toBeNull()
        ->and(strtolower($dueQuery))->not->toContain('date(');
});

test('updating with null nullable numeric fields falls back to defaults', function () {
    $document = recurringDocumentCreate([
        'payment_term_days' => 45,
        'interval_count' => 2,
    ]);

    putJson("/api/recurring-documents/{$document->ulid}", [
        'payment_term_days' => null,
        'interval_count' => null,
    ])->assertOk()
        ->assertJsonPath('data.payment_term_days', 30)
        ->assertJsonPath('data.interval_count', 1);
});
