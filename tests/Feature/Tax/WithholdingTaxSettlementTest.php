<?php

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\Actions\CreditNotes\ApplyCreditNoteAction;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\CreditNoteItem;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('withholding-tax');

// Pembatalan/void memposting jurnal pembalik bertanggal now(); patok ke 2026 agar tetap di FY 2026 fixtur.
beforeEach(fn () => Carbon::setTestNow('2026-03-20 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

/**
 * User ber-izin faktur pajak yang terikat ke satu cabang (pola TaxInvoiceLifecycleTest).
 * Scope cabang berasal dari Employment->branch_id, bukan kolom users.
 */
function whtUser(?Branch $branch, array $extraPermissions = []): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch?->id,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    $names = ['tax_report', 'tax_report.create', 'tax_report.edit', 'tax_report.delete', ...$extraPermissions];
    foreach ($names as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '_'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Fixture mandiri: cabang, tahun fiskal terbuka, CoA aktif, dan akun kas/AR/AP/PPh.
 *
 * @return array<string, mixed>
 */
function whtFixture(): array
{
    $branch = Branch::factory()->create();
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['status' => 'active']);

    $account = fn (string $code, string $type, string $normal, string $name): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $accounts = [
        'ar' => $account('11200', 'asset', 'debit', 'Accounts Receivable'),
        'ap' => $account('21100', 'liability', 'credit', 'Accounts Payable'),
        'bank' => $account('11110', 'asset', 'debit', 'Cash in Bank'),
        'ar_discount' => $account('41900', 'revenue', 'debit', 'Sales Discount'),
        'ap_discount' => $account('51900', 'expense', 'credit', 'Purchase Discount'),
        'prepaid_pph' => $account('11500', 'asset', 'debit', 'Prepaid PPh 23'),
        'payable_pph' => $account('21500', 'liability', 'credit', 'PPh 23 Payable'),
    ];

    Setting::set('tax_pph_prepaid_default_account_id', (string) $accounts['prepaid_pph']->id);
    Setting::set('tax_pph_payable_default_account_id', (string) $accounts['payable_pph']->id);

    return [
        'branch' => $branch,
        'fiscal_year' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
    ];
}

function whtWithholdingRule(array $fixture): TaxRule
{
    return TaxRule::factory()->withholding()->create([
        'account_id' => $fixture['accounts']['prepaid_pph']->id,
        'rate_percent' => '2.0000',
    ]);
}

/**
 * @return array<string, mixed>
 */
function whtSlipPayload(array $fixture, array $overrides = []): array
{
    return [
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'slip_number' => 'BP-PPH23-2026-' . fake()->unique()->numerify('####'),
        'slip_date' => '2026-03-15',
        'tax_rule_id' => whtWithholdingRule($fixture)->getKey(),
        'dpp_amount' => 10000000,
        'counterparty_name' => 'PT Sinar Mandiri Abadi',
        'counterparty_npwp_16' => '0123456789012345',
        'tax_exchange_rate' => '1.000000',
        ...$overrides,
    ];
}

test('withholding slip is addressed by ULID and not by numeric id', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    // Kontrak ketat untuk entitas baru (seperti SalesQuotationTest): id numerik ditolak 404.
    config(['ulid.numeric_route_fallback' => false]);

    $slip = WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id]);

    getJson("/api/withholding-tax-slips/{$slip->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $slip->ulid);

    getJson("/api/withholding-tax-slips/{$slip->id}")->assertNotFound();
});

test('store computes withholding with bcmath and defaults rate and account from the tax rule', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $invoice = CustomerInvoice::factory()->sent()->create(['branch_id' => $fixture['branch']->id]);
    $payload = whtSlipPayload($fixture, [
        'tax_exchange_rate' => '15000.500000',
        'dpp_amount' => 10000000,
        'customer_invoice_id' => $invoice->id,
    ]);

    $response = postJson('/api/withholding-tax-slips', [...$payload, 'branch_id' => $fixture['branch']->id])
        ->assertCreated()
        ->assertJsonPath('data.status', WithholdingTaxSlip::STATUS_DRAFT);

    $rule = TaxRule::query()->findOrFail($payload['tax_rule_id']);
    expect($response->json('data.account_id'))->toBe((int) $rule->account_id)
        ->and($response->json('data.withholding_amount'))->toBe('200000.00')
        ->and($response->json('data.withholding_amount_idr'))->toBe('3000100000.00');
});

test('store rejects a tax rule that is not a withholding rule', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $nonWithholding = TaxRule::factory()->create(['is_withholding' => false]);

    postJson('/api/withholding-tax-slips', [
        ...whtSlipPayload($fixture, ['tax_rule_id' => $nonWithholding->getKey()]),
        'branch_id' => $fixture['branch']->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['tax_rule_id']);
});

test('slip lifecycle moves draft to issued to void and rejects delete when not draft', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id]);

    postJson("/api/withholding-tax-slips/{$slip->ulid}/issue")
        ->assertOk()
        ->assertJsonPath('data.status', WithholdingTaxSlip::STATUS_ISSUED);

    postJson("/api/withholding-tax-slips/{$slip->ulid}/void")
        ->assertOk()
        ->assertJsonPath('data.status', WithholdingTaxSlip::STATUS_VOID);

    postJson("/api/withholding-tax-slips/{$slip->ulid}/void")->assertUnprocessable();

    deleteJson("/api/withholding-tax-slips/{$slip->ulid}")->assertUnprocessable();
});

test('delete is allowed only for draft slips', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $draft = WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id]);

    deleteJson("/api/withholding-tax-slips/{$draft->ulid}")->assertNoContent();
    expect(WithholdingTaxSlip::query()->whereKey($draft->id)->exists())->toBeFalse();
});

test('slip update is rejected when the slip is not draft', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->issued()->create(['branch_id' => $fixture['branch']->id]);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_name' => 'PT Baru Sentosa'])
        ->assertUnprocessable();
});

test('slip lookup from another branch returns 404 even for an invalid payload', function () {
    $fixture = whtFixture();
    $otherBranch = Branch::factory()->create();
    $slip = WithholdingTaxSlip::factory()->create(['branch_id' => $otherBranch->id]);
    Sanctum::actingAs(whtUser($fixture['branch']));

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['dpp_amount' => 'bukan-angka'])
        ->assertNotFound();
});

test('a closed fiscal year blocks slip creation', function () {
    $fixture = whtFixture();
    $fixture['fiscal_year']->update(['status' => 'closed']);
    Sanctum::actingAs(whtUser($fixture['branch']));

    postJson('/api/withholding-tax-slips', [
        ...whtSlipPayload($fixture),
        'branch_id' => $fixture['branch']->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['tax_date']);
});

test('receivable slip must link to a customer invoice from the same branch', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $foreignInvoice = CustomerInvoice::factory()->create(['branch_id' => Branch::factory()->create()->id]);

    postJson('/api/withholding-tax-slips', [
        ...whtSlipPayload($fixture, ['customer_invoice_id' => $foreignInvoice->id]),
        'branch_id' => $fixture['branch']->id,
    ])->assertUnprocessable();
});

test('AR settlement with cash plus PPh 23 marks the invoice paid and posts a balanced journal', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_received' => 0,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $invoice->id,
        'account_id' => $fixture['accounts']['prepaid_pph']->id,
        'withholding_amount' => 200000,
        'withholding_amount_idr' => 200000,
        'dpp_amount' => 10000000,
    ]);

    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'receipt_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'total_amount' => 10900000,
    ]);

    app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 10900000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    $invoice->refresh();
    expect((float) $invoice->amount_due)->toBe(0.0)
        ->and($invoice->status)->toBe('paid');

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());
    $debit = (float) $journal->lines()->sum('debit');
    $credit = (float) $journal->lines()->sum('credit');

    expect(round($debit, 2))->toBe(round($credit, 2))
        ->and(round($debit, 2))->toBe(11100000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['bank']->id)->sum('debit'))->toBe(10900000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['prepaid_pph']->id)->sum('debit'))->toBe(200000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['ar']->id)->sum('credit'))->toBe(11100000.0);
});

test('AP settlement with cash plus PPh 23 marks the bill paid and posts a balanced journal', function () {
    $fixture = whtFixture();
    $supplier = Supplier::factory()->create();
    $bill = SupplierBill::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_paid' => 0,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->payable()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_bill_id' => $bill->id,
        'account_id' => $fixture['accounts']['payable_pph']->id,
        'withholding_amount' => 200000,
        'withholding_amount_idr' => 200000,
        'dpp_amount' => 10000000,
    ]);

    $payment = ApPayment::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'payment_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'total_amount' => 10900000,
    ]);

    app(SyncApPaymentAllocationsAction::class)->execute($payment, [[
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => 10900000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    $bill->refresh();
    expect((float) $bill->amount_due)->toBe(0.0)
        ->and($bill->status)->toBe('paid');
    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED);

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());
    $debit = (float) $journal->lines()->sum('debit');
    $credit = (float) $journal->lines()->sum('credit');

    expect(round($debit, 2))->toBe(round($credit, 2))
        ->and(round($debit, 2))->toBe(11100000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['ap']->id)->sum('debit'))->toBe(11100000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['bank']->id)->sum('credit'))->toBe(10900000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['payable_pph']->id)->sum('credit'))->toBe(200000.0);
});

test('legacy receipt without withholding posts the same journal as before', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 1000000,
        'amount_received' => 0,
        'amount_due' => 1000000,
    ]);
    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'receipt_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'total_amount' => 1000000,
    ]);

    app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 1000000,
    ]]);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect($journal->lines()->count())->toBe(2)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['prepaid_pph']->id)->sum('debit'))->toBe(0.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['ar']->id)->sum('credit'))->toBe(1000000.0);
});

test('withholding without a slip is rejected with 422', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 1000000,
        'amount_due' => 1000000,
    ]);
    $receipt = ArReceipt::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
    ]);

    expect(fn () => app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 900000,
        'withholding_amount' => 100000,
    ]]))->toThrow(ValidationException::class);
});

test('a draft slip cannot be used to settle a receipt', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 1000000,
        'amount_due' => 1000000,
    ]);
    $draftSlip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoice->id,
        'withholding_amount' => 20000,
    ]);
    $receipt = ArReceipt::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
    ]);

    expect(fn () => app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 980000,
        'withholding_amount' => 20000,
        'withholding_tax_slip_id' => $draftSlip->id,
    ]]))->toThrow(ValidationException::class);
});

test('a payable slip cannot settle a receivable receipt (wrong direction)', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 1000000,
        'amount_due' => 1000000,
    ]);
    $payableSlip = WithholdingTaxSlip::factory()->payable()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'withholding_amount' => 20000,
    ]);
    $receipt = ArReceipt::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
    ]);

    expect(fn () => app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 980000,
        'withholding_amount' => 20000,
        'withholding_tax_slip_id' => $payableSlip->id,
    ]]))->toThrow(ValidationException::class);
});

test('settlement that exceeds the invoice outstanding amount is rejected', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 1000000,
        'amount_due' => 1000000,
    ]);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoice->id,
        'withholding_amount' => 500000,
    ]);
    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'total_amount' => 900000,
    ]);

    expect(fn () => app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 900000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]))->toThrow(ValidationException::class);
});

test('withholding that exceeds the slip amount is rejected', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoice->id,
        'withholding_amount' => 100000,
    ]);
    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'total_amount' => 10900000,
    ]);

    expect(fn () => app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 10800000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]))->toThrow(ValidationException::class);
});

test('removing a settled allocation releases the slip and restores the invoice amount due', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoice->id,
        'withholding_amount' => 200000,
    ]);
    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'total_amount' => 10900000,
    ]);

    $sync = app(SyncArReceiptAllocationsAction::class);
    $sync->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 10900000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED);

    $sync->execute($receipt->refresh(), []);

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
        ->and($slip->ar_receipt_id)->toBeNull();

    $invoice->refresh();
    expect((float) $invoice->amount_due)->toBe(11100000.0)
        ->and($invoice->status)->not->toBe('paid');
});

/**
 * Draft AR dengan satu alokasi berslip, siap dikonfirmasi lewat PUT status-only.
 *
 * @return array{receipt: ArReceipt, invoice: CustomerInvoice, slip: WithholdingTaxSlip}
 */
function whtDraftReceiptWithSlip(array $fixture, float $withholding = 200000): array
{
    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_received' => 0,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $invoice->id,
        'account_id' => $fixture['accounts']['prepaid_pph']->id,
        'withholding_amount' => $withholding,
        'withholding_amount_idr' => $withholding,
        'dpp_amount' => 10000000,
    ]);
    $receipt = ArReceipt::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'receipt_number' => 'RCPT-2026-' . fake()->unique()->numerify('####'),
        'receipt_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
        'total_amount' => 10900000,
    ]);

    // Alokasi tersimpan lewat sync draft (tanpa konfirmasi): slip belum allocated.
    app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => 10900000,
        'withholding_amount' => $withholding,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    return ['receipt' => $receipt->refresh(), 'invoice' => $invoice, 'slip' => $slip];
}

test('confirming a draft receipt with status-only PUT allocates the slip and sets ar_receipt_id', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt, 'slip' => $slip] = whtDraftReceiptWithSlip($fixture);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])->assertOk();

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED)
        ->and((int) $slip->ar_receipt_id)->toBe((int) $receipt->id);
});

test('confirming two drafts that claim the same slip is rejected with 422 on the second', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'account_id' => $fixture['accounts']['prepaid_pph']->id,
        'withholding_amount' => 200000,
        'withholding_amount_idr' => 200000,
        'dpp_amount' => 10000000,
    ]);
    $customer = Customer::factory()->create();
    // Satu invoice bersama: slip terikat ke invoice ini, dan dua draft sama-sama mengklaim slip tsb.
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'invoice_date' => '2026-03-01',
        'grand_total' => 11100000,
        'amount_due' => 11100000,
    ]);
    $slip->update(['customer_invoice_id' => $invoice->id]);

    $makeDraft = function () use ($fixture, $customer, $slip, $invoice): ArReceipt {
        $receipt = ArReceipt::factory()->create([
            'branch_id' => $fixture['branch']->id,
            'customer_id' => $customer->id,
            'fiscal_year_id' => $fixture['fiscal_year']->id,
            'receipt_number' => 'RCPT-2026-' . fake()->unique()->numerify('####'),
            'receipt_date' => '2026-03-20',
            'bank_account_id' => $fixture['accounts']['bank']->id,
            'status' => 'draft',
            'confirmed_at' => null,
            'confirmed_by' => null,
            'total_amount' => 10900000,
        ]);
        app(SyncArReceiptAllocationsAction::class)->execute($receipt, [[
            'customer_invoice_id' => $invoice->id,
            'allocated_amount' => 10900000,
            'withholding_amount' => 200000,
            'withholding_tax_slip_id' => $slip->id,
        ]]);

        return $receipt->refresh();
    };

    $first = $makeDraft();
    $second = $makeDraft();

    putJson("/api/ar-receipts/{$first->id}", ['status' => 'confirmed'])->assertOk();
    putJson("/api/ar-receipts/{$second->id}", ['status' => 'confirmed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['allocations']);
});

test('confirming a draft whose slip was voided after drafting is rejected with 422', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt, 'slip' => $slip] = whtDraftReceiptWithSlip($fixture);

    $slip->update(['status' => WithholdingTaxSlip::STATUS_VOID]);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['allocations']);
});

test('cancelling a posted receipt releases the slip back to issued and clears ar_receipt_id', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt, 'slip' => $slip] = whtDraftReceiptWithSlip($fixture);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])->assertOk();
    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'cancelled'])->assertOk();

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
        ->and($slip->ar_receipt_id)->toBeNull();
});

test('posted AP payment cancel releases its slip and clears ap_payment_id', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    $supplier = Supplier::factory()->create();
    $bill = SupplierBill::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 11100000,
        'amount_paid' => 0,
        'amount_due' => 11100000,
    ]);
    $slip = WithholdingTaxSlip::factory()->payable()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_bill_id' => $bill->id,
        'account_id' => $fixture['accounts']['payable_pph']->id,
        'withholding_amount' => 200000,
        'withholding_amount_idr' => 200000,
        'dpp_amount' => 10000000,
    ]);
    $payment = ApPayment::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'supplier_id' => $supplier->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'payment_number' => 'PAY-2026-0001',
        'payment_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'status' => 'draft',
        'confirmed_at' => null,
        'confirmed_by' => null,
        'total_amount' => 10900000,
    ]);
    app(SyncApPaymentAllocationsAction::class)->execute($payment, [[
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => 10900000,
        'withholding_amount' => 200000,
        'withholding_tax_slip_id' => $slip->id,
    ]]);

    putJson("/api/ap-payments/{$payment->id}", ['status' => 'confirmed'])->assertOk();
    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ALLOCATED)
        ->and((int) $slip->ap_payment_id)->toBe((int) $payment->id);

    putJson("/api/ap-payments/{$payment->id}", ['status' => 'void'])->assertOk();

    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED)
        ->and($slip->ap_payment_id)->toBeNull();
});

test('receipt and invoice API resources expose withholding fields', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt, 'invoice' => $invoice, 'slip' => $slip] = whtDraftReceiptWithSlip($fixture);

    getJson("/api/ar-receipts/{$receipt->id}")
        ->assertOk()
        ->assertJsonPath('data.allocations.0.withholding_amount', '200000.00')
        ->assertJsonPath('data.allocations.0.withholding_tax_slip_id', $slip->id);

    getJson("/api/customer-invoices/{$invoice->id}")
        ->assertOk()
        ->assertJsonStructure(['data' => ['withholding_tax_amount']]);
});

test('posted receipt lock rejects a PUT that drops withholding from an allocation', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'ap_payment', 'ap_payment.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt] = whtDraftReceiptWithSlip($fixture);
    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])->assertOk();

    $allocation = $receipt->refresh()->allocations()->firstOrFail();

    putJson("/api/ar-receipts/{$receipt->id}", [
        'allocations' => [[
            'customer_invoice_id' => $allocation->customer_invoice_id,
            'allocated_amount' => (float) $allocation->allocated_amount,
            'discount_given' => 0,
        ]],
    ])->assertUnprocessable();

    expect((float) $allocation->refresh()->withholding_amount)->toBe(200000.0);
});

test('posted customer invoice PUT with identical items is accepted when withholding keys are absent', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['customer_invoice', 'customer_invoice.edit']));
    $journal = JournalEntry::factory()->create(['branch_id' => $fixture['branch']->id]);
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'journal_entry_id' => $journal->id,
    ]);
    $item = $invoice->items()->create([
        'account_id' => $fixture['accounts']['ar_discount']->id,
        'description' => 'Jasa konsultasi',
        'quantity' => 1,
        'unit_price' => 100000,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => 100000,
    ]);

    // Item tanpa key withholding: CustomerInvoiceItem tidak punya kolom kredit potong,
    // sehingga lock tidak boleh memakai default withholding untuk baris ini.
    putJson("/api/customer-invoices/{$invoice->id}", [
        'items' => [[
            'account_id' => $item->account_id,
            'description' => $item->description,
            'quantity' => 1,
            'unit_price' => 100000,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => 100000,
        ]],
    ])->assertOk();
});

test('posted receipt PUT that omits withholding keys is still rejected with 422', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch'], ['ar_receipt', 'ar_receipt.edit', 'customer_invoice', 'customer_invoice.edit']));
    ['receipt' => $receipt] = whtDraftReceiptWithSlip($fixture);
    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])->assertOk();

    $allocation = $receipt->refresh()->allocations()->firstOrFail();

    // Baris tersimpan memiliki withholding_amount = 200.000: key yang di-omit wajib tetap ditolak.
    putJson("/api/ar-receipts/{$receipt->id}", [
        'allocations' => [[
            'customer_invoice_id' => $allocation->customer_invoice_id,
            'allocated_amount' => (float) $allocation->allocated_amount,
            'discount_given' => 0,
        ]],
    ])->assertUnprocessable();
});

test('credit note apply keeps invoice amount due net of withheld tax', function () {
    $fixture = whtFixture();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'grand_total' => 1000000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 20000,
        'amount_due' => 980000,
    ]);
    $creditNote = CreditNote::factory()->confirmed()->create([
        'customer_invoice_id' => $invoice->id,
        'branch_id' => $fixture['branch']->id,
        'credit_note_number' => 'CN-2026-0001',
        'credit_note_date' => '2026-03-20',
        'grand_total' => 100000,
    ]);
    // Posting credit note menolak dokumen tanpa item; satu baris dengan akun pendapatan fixture.
    CreditNoteItem::factory()->create([
        'credit_note_id' => $creditNote->id,
        'account_id' => $fixture['accounts']['ar_discount']->id,
        'quantity' => 1,
        'unit_price' => 100000,
        'tax_percent' => 0,
        'line_total' => 100000,
    ]);

    app(ApplyCreditNoteAction::class)->execute($creditNote);

    // 1.000.000 - 0 diterima - 100.000 retur - 20.000 PPh dipotong = 880.000
    expect((float) $invoice->refresh()->amount_due)->toBe(880000.0);
});

test('multi-slip posting with two PPh accounts balances and splits lines per account', function () {
    $fixture = whtFixture();
    $customer = Customer::factory()->create();
    // Skema: satu alokasi per (receipt, invoice), jadi dua slip memakai dua invoice berbeda.
    $invoice = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 5550000,
        'amount_due' => 5550000,
    ]);
    $invoiceB = CustomerInvoice::factory()->sent()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'grand_total' => 5550000,
        'amount_due' => 5550000,
    ]);
    $slipExplicit = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoice->id,
        'account_id' => $fixture['accounts']['payable_pph']->id,
        'withholding_amount' => 100000,
        'withholding_amount_idr' => 100000,
        'dpp_amount' => 5000000,
    ]);
    // Kolom account_id slip NOT NULL di skema, jadi dua slip diuji dengan dua akun PPh berbeda.
    $slipNull = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_invoice_id' => $invoiceB->id,
        'account_id' => $fixture['accounts']['prepaid_pph']->id,
        'withholding_amount' => 100000,
        'withholding_amount_idr' => 100000,
        'dpp_amount' => 5000000,
    ]);
    $receipt = ArReceipt::factory()->confirmed()->create([
        'branch_id' => $fixture['branch']->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'receipt_date' => '2026-03-20',
        'bank_account_id' => $fixture['accounts']['bank']->id,
        'total_amount' => 10900000,
    ]);

    app(SyncArReceiptAllocationsAction::class)->execute($receipt, [
        ['customer_invoice_id' => $invoice->id, 'allocated_amount' => 5450000, 'withholding_amount' => 100000, 'withholding_tax_slip_id' => $slipExplicit->id],
        ['customer_invoice_id' => $invoiceB->id, 'allocated_amount' => 5450000, 'withholding_amount' => 100000, 'withholding_tax_slip_id' => $slipNull->id],
    ]);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());
    $debit = (float) $journal->lines()->sum('debit');
    $credit = (float) $journal->lines()->sum('credit');

    expect(round($debit, 2))->toBe(round($credit, 2))
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['payable_pph']->id)->sum('debit'))->toBe(100000.0)
        ->and((float) $journal->lines()->where('account_id', $fixture['accounts']['prepaid_pph']->id)->sum('debit'))->toBe(100000.0);
});

test('partial PUT keeps stored tax period and rejects a closed target period', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_name' => 'PT Baru Sentosa'])
        ->assertOk()
        ->assertJsonPath('data.tax_period_month', 3)
        ->assertJsonPath('data.tax_period_year', 2026);

    FiscalYear::query()->whereKey($fixture['fiscal_year']->id)->update(['status' => 'closed']);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_name' => 'PT Lain'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tax_date']);
});

test('partial PUT rejects invalid NPWP, NIK and NITKU with 422 instead of 500', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id]);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_npwp_16' => '123'])
        ->assertUnprocessable()->assertJsonValidationErrors(['counterparty_npwp_16']);
    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_nik' => str_repeat('1', 17)])
        ->assertUnprocessable()->assertJsonValidationErrors(['counterparty_nik']);
    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_nitku_22' => str_repeat('1', 23)])
        ->assertUnprocessable()->assertJsonValidationErrors(['counterparty_nitku_22']);
});

test('partial PUT with tax_period_month only is rejected with 422 because the period pair is required', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);

    // Hanya bulan dikirim tanpa tahun: required_with pada tax_period_year harus tetap menolak.
    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['tax_period_month' => 7])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['tax_period_year']);
});

test('partial PUT can change the tax rule to another withholding rate without a false 422', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'dpp_amount' => 10000000,
    ]);
    $otherRule = TaxRule::factory()->withholding()->create(['rate_percent' => '4.0000']);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['tax_rule_id' => $otherRule->id])
        ->assertOk()
        ->assertJsonPath('data.tax_rule_id', $otherRule->id);
});

test('partial PUT rejects a direction change that collides with an existing slip number', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id, 'slip_number' => 'BP-PPH23-2026-0001']);
    WithholdingTaxSlip::factory()->payable()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_number' => 'BP-PPH23-2026-0001',
    ]);

    putJson("/api/withholding-tax-slips/{$slip->ulid}", ['direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['slip_number']);
});

test('an unbound withholding slip can be created with a null customer invoice', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));

    postJson('/api/withholding-tax-slips', [
        ...whtSlipPayload($fixture, ['customer_invoice_id' => null]),
        'branch_id' => $fixture['branch']->id,
    ])->assertCreated()->assertJsonPath('data.customer_invoice_id', null);
});

test('withholding slip query guard ignores array tax period filters', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    WithholdingTaxSlip::factory()->create(['branch_id' => $fixture['branch']->id]);

    getJson('/api/withholding-tax-slips?tax_period_year[]=2026')->assertOk();
});

/**
 * Tutup periode bulanan (Maret 2026) pada fixture: jurnal & dokumen bertanggal Maret ditolak.
 */
function whtCloseMarch(array $fixture): void
{
    PeriodClosing::factory()->closed()->create([
        'fiscal_year_id' => $fixture['fiscal_year']->id,
        'closing_type' => 'monthly',
        'period_year' => 2026,
        'period_month' => 3,
    ]);
}

test('a closed month blocks slip creation dated in that month', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    whtCloseMarch($fixture);

    postJson('/api/withholding-tax-slips', [
        ...whtSlipPayload($fixture, ['slip_date' => '2026-03-15']),
        'branch_id' => $fixture['branch']->id,
    ])->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);
});

test('a closed month blocks moving a slip into it via tax period override on update', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_date' => '2026-04-10',
        'tax_period_month' => 4,
        'tax_period_year' => 2026,
    ]);
    whtCloseMarch($fixture);

    // Tanggal April terbuka, tetapi masa pajak dipindah ke Maret yang tertutup.
    putJson("/api/withholding-tax-slips/{$slip->ulid}", [
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ])->assertUnprocessable()->assertJsonValidationErrors(['entry_date']);

    expect($slip->refresh()->tax_period_month)->toBe(4);
});

test('a closed month blocks issuing a slip whose stored period is in that month', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);
    whtCloseMarch($fixture);

    postJson("/api/withholding-tax-slips/{$slip->ulid}/issue")->assertUnprocessable();
    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_DRAFT);
});

test('a closed month blocks voiding an issued slip in that month', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);
    whtCloseMarch($fixture);

    postJson("/api/withholding-tax-slips/{$slip->ulid}/void")->assertUnprocessable();
    expect($slip->refresh()->status)->toBe(WithholdingTaxSlip::STATUS_ISSUED);
});

test('a closed month blocks deleting a draft slip in that month', function () {
    $fixture = whtFixture();
    Sanctum::actingAs(whtUser($fixture['branch']));
    $slip = WithholdingTaxSlip::factory()->create([
        'branch_id' => $fixture['branch']->id,
        'slip_date' => '2026-03-15',
        'tax_period_month' => 3,
        'tax_period_year' => 2026,
    ]);
    whtCloseMarch($fixture);

    deleteJson("/api/withholding-tax-slips/{$slip->ulid}")->assertUnprocessable();
    expect(WithholdingTaxSlip::query()->whereKey($slip->id)->exists())->toBeTrue();
});
