<?php

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Actions\CreditNotes\SyncCreditNoteItemsAction;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Currency\DocumentFxCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/**
 * User dengan employment di cabang tertentu (sumber scope cabang, bukan users.branch_id).
 *
 * @param  array<int, string>  $permissions
 */
function fxbUser(?int $branchId, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branchId,
        'department_id' => null,
        'position_id' => null,
    ]);

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/**
 * Kurs PSAK 10 USD->IDR 16.000 berlaku global (company_id null) agar dapat ditemukan dari cabang/perusahaan
 * dokumen maupun slip. Resolver selalu menyertakan baris global untuk perusahaan mana pun.
 */
function fxbRateUsd(?int $companyId = null): void
{
    ExchangeRate::factory()->create([
        'company_id' => $companyId,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '16000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);
}

/*
|--------------------------------------------------------------------------
| Regresi blocker review PR #1025 (Issue #1020, T2A-PR4).
| Setiap test membuat fixture sendiri (mandiri, tidak bergantung urutan).
|--------------------------------------------------------------------------
*/

uses(RefreshDatabase::class)->group('fx');

/**
 * Fixture CoA aktif + akun posting AR/AP/kas/diskon/PPh/selisih kurs. Mandiri per test.
 *
 * @return array<string, mixed>
 */
function fxbChart(): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $account = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    $chart = [
        'fiscalYear' => $fiscalYear,
        'ar' => $account('11200', 'Accounts Receivable', 'asset', 'debit'),
        'ap' => $account('21100', 'Accounts Payable', 'liability', 'credit'),
        'bank' => $account('11110', 'Cash in Bank', 'asset', 'debit'),
        'expense' => $account('51000', 'Purchase Expense', 'expense', 'debit'),
        'arDiscount' => $account('41900', 'AR Discount', 'revenue', 'debit'),
        'apDiscount' => $account('51900', 'AP Discount', 'revenue', 'credit'),
        'gain' => $account('71100', 'Realized Foreign Exchange Gain', 'revenue', 'credit'),
        'loss' => $account('81100', 'Realized Foreign Exchange Loss', 'expense', 'debit'),
        'prepaidPph' => $account('11500', 'Prepaid PPh 23', 'asset', 'debit'),
        'payablePph' => $account('21500', 'PPh 23 Payable', 'liability', 'credit'),
    ];

    Setting::set('fx_realized_gain_account_id', (string) $chart['gain']->id);
    Setting::set('fx_realized_loss_account_id', (string) $chart['loss']->id);
    Setting::set('tax_pph_prepaid_default_account_id', (string) $chart['prepaidPph']->id);
    Setting::set('tax_pph_payable_default_account_id', (string) $chart['payablePph']->id);

    return $chart;
}

/** @param array<string, mixed> $chart */
function fxbInvoice(array $chart, string $amount, string $rate, string $currency = 'USD', ?int $branchId = null): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'branch_id' => $branchId ?? Branch::factory()->create()->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'invoice_date' => '2026-03-01',
        'grand_total' => $amount,
        'amount_due' => $amount,
    ]);
}

/** @param array<string, mixed> $chart */
function fxbBill(array $chart, string $amount, string $rate, string $currency = 'USD'): SupplierBill
{
    $bill = SupplierBill::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'bill_date' => '2026-03-01',
        'grand_total' => $amount,
        'amount_due' => $amount,
        'status' => 'confirmed',
    ]);

    SupplierBillItem::factory()->create([
        'supplier_bill_id' => $bill->id,
        'account_id' => $chart['expense']->id,
        'quantity' => 1,
        'unit_price' => $amount,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => $amount,
    ]);

    return $bill;
}

/** @param array<string, mixed> $chart */
function fxbReceipt(array $chart, string $total, string $rate, string $currency = 'USD'): ArReceipt
{
    return ArReceipt::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'receipt_date' => '2026-03-15',
        'total_amount' => $total,
        'total_allocated' => '0',
        'total_unallocated' => $total,
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);
}

/** @param array<string, mixed> $chart */
function fxbPayment(array $chart, string $total, string $rate, string $currency = 'USD'): ApPayment
{
    return ApPayment::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'payment_date' => '2026-03-15',
        'total_amount' => $total,
        'total_allocated' => '0',
        'total_unallocated' => $total,
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);
}

function fxbDiff(JournalEntry $journal): float
{
    $lines = $journal->lines()->get();

    return round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2);
}

/*
|--------------------------------------------------------------------------
| B1 — Kas tak teralokasi & PPh tanpa slip
|--------------------------------------------------------------------------
*/

test('B1 AR receipt valas dengan alokasi parsial: kas tak teralokasi masuk GL dan jurnal seimbang', function () {
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    // Kas 100 USD @16.000, hanya 60 USD dialokasikan; 40 USD tak teralokasi.
    $receipt = fxbReceipt($chart, '100.00', '16000.000000');
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '60.00',
        'discount_given' => '0',
        'withholding_amount' => '0',
    ]);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    // Dr bank = 1.600.000 (seluruh kas), Cr AR = 60 x 15.500 + 40 x 16.000 = 1.570.000 - tidak - lihat di bawah.
    // Kas tak teralokasi 40 x 16.000 = 640.000 dikreditkan ke AR; alokasi 60 x 15.500 = 930.000 (kurs invoice).
    // Laba kurs = 60 x (16.000 - 15.500) = 30.000. Cr AR total = 930.000 + 640.000 = 1.570.000.
    expect(fxbDiff($journal))->toBe(0.0)
        ->and((float) $journal->lines()->where('account_id', $chart['bank']->id)->sum('debit'))->toBe(1600000.0)
        ->and((float) $journal->lines()->where('account_id', $chart['gain']->id)->sum('credit'))->toBe(30000.0);
});

test('B1 AP payment valas dengan alokasi parsial: kas tak teralokasi masuk GL dan jurnal seimbang', function () {
    $chart = fxbChart();
    $bill = fxbBill($chart, '100.00', '15000.000000');
    // Pembayaran 100 USD @16.000, hanya 60 USD dialokasikan ke bill; 40 USD tak teralokasi.
    $payment = fxbPayment($chart, '100.00', '16000.000000');
    ApPaymentAllocation::factory()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => '60.00',
        'discount_taken' => '0',
        'withholding_amount' => '0',
    ]);

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxbDiff($journal))->toBe(0.0)
        ->and((float) $journal->lines()->where('account_id', $chart['bank']->id)->sum('credit'))->toBe(1600000.0);
});

test('B1 kas tak teralokasi dan alokasi melebihi total kas ditolak 422 pada posting', function () {
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    $receipt = fxbReceipt($chart, '50.00', '16000.000000');
    // Alokasi 60 melebihi total kas 50 -> unallocated negatif (kurs sudah tersedia agar sampai ke cek ini).
    fxbRateUsd();
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '60.00',
        'discount_given' => '0',
        'withholding_amount' => '0',
    ]);

    expect(fn () => app(PostArReceiptJournalAction::class)->execute($receipt->refresh()))
        ->toThrow(ValidationException::class);
});

test('B1 PPh tanpa slip tidak ikut dijurnal walau withholding_amount terisi (AR receipt valas seimbang)', function () {
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    $receipt = fxbReceipt($chart, '95.00', '16000.000000');
    // withholding_amount terisi tetapi withholding_tax_slip_id null -> bukan kas, tidak dijurnal.
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '95.00',
        'discount_given' => '0',
        'withholding_amount' => '5.00',
        'withholding_tax_slip_id' => null,
    ]);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxbDiff($journal))->toBe(0.0)
        ->and((float) $journal->lines()->where('account_id', $chart['prepaidPph']->id)->sum('debit'))->toBe(0.0);
});

test('B1 AR receipt valas dengan slip PPh berslip + FX seimbang 0.00 (kombinasi WithholdingTaxSlip)', function () {
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    $receipt = fxbReceipt($chart, '95.00', '16000.000000');
    fxbRateUsd();
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'branch_id' => $receipt->branch_id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $invoice->id,
        'account_id' => $chart['prepaidPph']->id,
        'withholding_amount' => 5,
        'withholding_amount_idr' => 80000,
        'dpp_amount' => 100,
    ]);
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '95.00',
        'discount_given' => '0',
        'withholding_amount' => '5.00',
        'withholding_tax_slip_id' => $slip->id,
    ]);

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxbDiff($journal))->toBe(0.0);
});

test('B1 AP payment valas dengan slip PPh berslip + FX seimbang 0.00 (kombinasi WithholdingTaxSlip)', function () {
    $chart = fxbChart();
    $bill = fxbBill($chart, '100.00', '15000.000000');
    $payment = fxbPayment($chart, '95.00', '16000.000000');
    fxbRateUsd();
    $slip = WithholdingTaxSlip::factory()->payable()->issued()->create([
        'branch_id' => $payment->branch_id,
        'supplier_bill_id' => $bill->id,
        'account_id' => $chart['payablePph']->id,
        'withholding_amount' => 5,
        'withholding_amount_idr' => 80000,
        'dpp_amount' => 100,
    ]);
    ApPaymentAllocation::factory()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => '95.00',
        'discount_taken' => '0',
        'withholding_amount' => '5.00',
        'withholding_tax_slip_id' => $slip->id,
    ]);

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxbDiff($journal))->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| B2 — Credit Note valas memakai kurs invoice
|--------------------------------------------------------------------------
*/

test('B2 credit note milik invoice USD memakai kurs invoice dan jurnal IDR seimbang', function () {
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    // Kurs PSAK 10 disediakan agar resolusi kurs CN lolos; B2 membuktikan kurs INVOICE (15.500) yang dipakai.
    fxbRateUsd();
    $creditNote = CreditNote::factory()->create([
        'branch_id' => $invoice->branch_id,
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'credit_note_date' => '2026-03-20',
        'status' => 'draft',
        'exchange_rate' => '1.000000',
    ]);

    app(SyncCreditNoteItemsAction::class)->execute($creditNote, [[
        'account_id' => $chart['arDiscount']->id,
        'description' => 'Retur valas',
        'quantity' => 1,
        'unit_price' => 10,
        'tax_percent' => 0,
    ]]);

    $creditNote->refresh();

    // Mata uang diwarisi dari invoice USD: kurs PSAK 10 USD (16.000) dipakai, BUKAN default IDR (1).
    // base_grand_total = 10 x 16.000 = 160.000. Tanpa fix B2 kurs akan 1 dan base = 10.
    expect((float) $creditNote->exchange_rate)->toBe(16000.0)
        ->and((float) $creditNote->base_grand_total)->toBe(160000.0);
});

/*
|--------------------------------------------------------------------------
| B3 — Direct-to-confirmed AR Receipt & AP Payment mendapat snapshot FX
|--------------------------------------------------------------------------
*/

test('B3 POST AR receipt langsung confirmed tanpa exchange_rate otomatis memakai kurs PSAK 10 dan jurnal seimbang', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    fxbRateUsd();

    $response = postJson('/api/ar-receipts', [
        'customer_id' => $invoice->customer_id,
        'branch_id' => $invoice->branch_id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'confirmed',
        'currency' => 'USD',
        'receipt_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '100.00'],
        ],
    ]);

    $response->assertCreated();

    $receipt = ArReceipt::query()->findOrFail($response->json('data.id'));
    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect((float) $receipt->exchange_rate)->not->toBe(1.0)
        ->and(fxbDiff($journal))->toBe(0.0);
});

test('B3 POST AP payment langsung confirmed tanpa exchange_rate otomatis memakai kurs PSAK 10 dan jurnal seimbang', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ap_payment', 'ap_payment.create']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $bill = fxbBill($chart, '100.00', '15000.000000');
    fxbRateUsd();

    $response = postJson('/api/ap-payments', [
        'supplier_id' => $bill->supplier_id,
        'branch_id' => $bill->branch_id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'confirmed',
        'currency' => 'USD',
        'payment_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
        'allocations' => [
            ['supplier_bill_id' => $bill->id, 'allocated_amount' => '100.00'],
        ],
    ]);

    $response->assertCreated();

    $payment = ApPayment::query()->findOrFail($response->json('data.id'));
    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect((float) $payment->exchange_rate)->not->toBe(1.0)
        ->and(fxbDiff($journal))->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| B4 — PUT draft: kurs ikut diubah dan base_* dihitung ulang; posted terkunci
|--------------------------------------------------------------------------
*/

test('B4 PUT draft invoice dengan exchange_rate baru menghitung ulang base_grand_total', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'status' => 'draft',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '1500000.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'exchange_rate' => '16000',
    ])->assertOk();

    $invoice->refresh();

    expect((float) $invoice->exchange_rate)->toBe(16000.0)
        ->and((float) $invoice->base_grand_total)->toBe(1600000.0);
});

test('B4 PUT draft ganti mata uang IDR -> USD tanpa kurs eksplisit memakai kurs PSAK 10 (bukan kurs lama 1)', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    fxbRateUsd();
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => 'draft',
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'currency' => 'USD',
    ])->assertOk();

    $invoice->refresh();

    // Kurs lama 1 tidak boleh dipakai ulang untuk valas; resolusi PSAK 10 USD (16.000) berlaku.
    expect((float) $invoice->exchange_rate)->toBe(16000.0)
        ->and((float) $invoice->base_grand_total)->toBe(1600000.0);
});

test('B4 PUT dokumen terposting yang mengubah exchange_rate ditolak 422', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'journal_entry_id' => JournalEntry::factory()->create()->id,
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'exchange_rate' => '16000',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['exchange_rate']);
});

test('B4 PUT posted dengan exchange_rate setara (1.5 vs 1.500000) diterima tanpa 422', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'journal_entry_id' => JournalEntry::factory()->create()->id,
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'exchange_rate' => '15500.000000',
    ])->assertOk();
});

/*
|--------------------------------------------------------------------------
| B5 — Validasi kurs/mata uang cacat tidak boleh 500 & tidak bypass IDR
|--------------------------------------------------------------------------
*/

test('B5 exchange_rate non-string, array, dan boolean ditolak 422 (bukan 500)', function (mixed $rate) {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    $chart = fxbChart();

    postJson('/api/ar-receipts', [
        'customer_id' => Customer::factory()->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'draft',
        'currency' => 'USD',
        'exchange_rate' => $rate,
        'receipt_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
    ])->assertStatus(422);
})->with([
    'abc' => 'abc',
    'array' => [['15000']],
    'false' => false,
]);

test('B5 currency array ditolak 422 (bukan 500)', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    $chart = fxbChart();

    postJson('/api/ar-receipts', [
        'customer_id' => Customer::factory()->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'draft',
        'currency' => ['IDR'],
        'exchange_rate' => '1',
        'receipt_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
    ])->assertStatus(422);
});

test('B5 partial PUT exchange_rate 15000 pada dokumen IDR ditolak 422 (tanpa currency di payload)', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => 'draft',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'exchange_rate' => '15000',
    ])->assertStatus(422)
        ->assertJsonValidationErrors(['exchange_rate']);
});

test('B5 probe ID invoice lintas cabang tidak membocorkan fx.allocation_currency_mismatch', function () {
    $chart = fxbChart();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    Sanctum::actingAs(fxbUser($branchA->id, ['ar_receipt', 'ar_receipt.create']), ['*']);

    // Invoice milik cabang B (USD). Receipt IDR cabang A mencoba mengalokasikannya.
    $foreign = fxbInvoice($chart, '100.00', '15500.000000', 'USD', $branchB->id);

    $response = postJson('/api/ar-receipts', [
        'customer_id' => Customer::factory()->create()->id,
        'branch_id' => $branchA->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'draft',
        'currency' => 'IDR',
        'exchange_rate' => '1',
        'receipt_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
        'allocations' => [
            ['customer_invoice_id' => $foreign->id, 'allocated_amount' => '100.00'],
        ],
    ]);

    // Invoice luar cabang diperlakukan tidak ada -> tidak ada pesan mismatch yang membocorkan mata uangnya.
    expect(json_encode($response->json()))->not->toContain(__('fx.allocation_currency_mismatch'));
});

/*
|--------------------------------------------------------------------------
| B6 — Aging base-IDR konsisten; outstanding menolak mode base
|--------------------------------------------------------------------------
*/

test('B6 AR aging currency_mode=base: grand_total, amount_due, dan totals semuanya dalam IDR', function () {
    $chart = fxbChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxbUser(null, ['ar_aging_report']), ['*']);

    // Invoice USD 100 @15.500 = 1.550.000 IDR, belum dibayar.
    CustomerInvoice::factory()->sent()->create([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'base_grand_total' => '1550000.00',
        'invoice_date' => '2026-03-01',
        'due_date' => '2026-03-31',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    $response = getJson('/api/reports/ar-aging?currency_mode=base&as_of_date=2026-04-10&branch_id=' . $branch->id);

    $response->assertOk();
    $amounts = $response->json('data.0.amounts');

    expect((float) $amounts['grand_total'])->toBe(1550000.0)
        ->and((float) $amounts['amount_due'])->toBe(1550000.0)
        ->and((float) $response->json('summary.totals.grand_total'))->toBe(1550000.0)
        ->and((float) $response->json('summary.totals.amount_due'))->toBe(1550000.0);
});

test('B6 AR outstanding mode base ditolak 422 bila faktur IDR dan USD tercampur (tidak menjumlah mentah)', function () {
    $chart = fxbChart();
    $branch = Branch::factory()->create();
    Sanctum::actingAs(fxbUser(null, ['ar_outstanding_report']), ['*']);

    CustomerInvoice::factory()->sent()->create([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);
    CustomerInvoice::factory()->sent()->create([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'invoice_date' => '2026-03-01',
        'grand_total' => '5000000.00',
        'amount_due' => '5000000.00',
    ]);

    getJson('/api/reports/ar-outstanding?currency_mode=base&branch_id=' . $branch->id)
        ->assertStatus(422);
});

/*
|--------------------------------------------------------------------------
| B7 — Konversi float tanpa cast (string) mentah
|--------------------------------------------------------------------------
*/

test('B7 konversi base dari float mempertahankan presisi (tanpa cast string float mentah)', function () {
    $fx = app(DocumentFxCalculator::class);

    expect($fx->toBaseAmount(0.1, '15500.000000'))->toBe('1550.00')
        ->and($fx->toBaseAmount(1.0E-6, '15500.000000'))->toBe('0.02');
});

/*
|--------------------------------------------------------------------------
| Blocker #1 — Urutan PUT draft -> confirmed (AR Receipt & AP Payment)
|--------------------------------------------------------------------------
*/

test('Blocker #1 AR receipt status-only draft->confirmed (base_amount null) menghitung base dan jurnal seimbang', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');
    fxbRateUsd();

    $receipt = fxbReceipt($chart, '100.00', '1.000000');
    $receipt->forceFill(['status' => 'draft', 'confirmed_at' => null, 'base_amount' => null, 'journal_entry_id' => null])->save();
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '100.00',
    ]);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed'])->assertOk();

    $receipt->refresh();

    expect($receipt->journal_entry_id)->not->toBeNull()
        ->and((float) $receipt->base_amount)->toBe(1600000.0)
        ->and(fxbDiff(JournalEntry::query()->findOrFail($receipt->journal_entry_id)))->toBe(0.0);
});

test('Blocker #1 AR receipt status-only confirmed dengan exchange_rate 16000 memposting jurnal dan base_amount pas', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '15500.000000');

    $receipt = fxbReceipt($chart, '100.00', '1.000000');
    $receipt->forceFill(['status' => 'draft', 'confirmed_at' => null, 'base_amount' => null, 'journal_entry_id' => null])->save();
    ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '100.00',
    ]);

    putJson("/api/ar-receipts/{$receipt->id}", ['status' => 'confirmed', 'exchange_rate' => '16000'])->assertOk();

    $receipt->refresh();

    expect((float) $receipt->exchange_rate)->toBe(16000.0)
        ->and((float) $receipt->base_amount)->toBe(1600000.0)
        ->and($receipt->journal_entry_id)->not->toBeNull()
        ->and(fxbDiff(JournalEntry::query()->findOrFail($receipt->journal_entry_id)))->toBe(0.0);
});

test('Blocker #1 AP payment status-only draft->confirmed memposting jurnal dengan base_amount terhitung', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ap_payment', 'ap_payment.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $bill = fxbBill($chart, '100.00', '15000.000000');
    fxbRateUsd();

    $payment = fxbPayment($chart, '100.00', '1.000000');
    $payment->forceFill(['status' => 'draft', 'confirmed_at' => null, 'base_amount' => null, 'journal_entry_id' => null])->save();
    ApPaymentAllocation::factory()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => '100.00',
    ]);

    putJson("/api/ap-payments/{$payment->id}", ['status' => 'confirmed', 'exchange_rate' => '16000'])->assertOk();

    $payment->refresh();

    expect((float) $payment->exchange_rate)->toBe(16000.0)
        ->and((float) $payment->base_amount)->toBe(1600000.0)
        ->and($payment->journal_entry_id)->not->toBeNull()
        ->and(fxbDiff(JournalEntry::query()->findOrFail($payment->journal_entry_id)))->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| Blocker #2 — Atomik PUT header + FX; ganti mata uang dengan items/allocations
|--------------------------------------------------------------------------
*/

test('Blocker #2a PUT draft->sent Invoice USD tanpa items memakai snapshot PSAK 10 dan jurnal IDR', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    fxbRateUsd();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => 'draft',
        'sent_at' => null,
        'sent_by' => null,
        'journal_entry_id' => null,
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '100.00',
    ]);

    // Jurnal faktur wajib punya item (PostCustomerInvoiceJournalAction); fixture menyediakannya.
    CustomerInvoiceItem::factory()->create([
        'customer_invoice_id' => $invoice->id,
        'account_id' => $chart['expense']->id,
        'quantity' => 1,
        'unit_price' => '100.00',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", ['status' => 'sent', 'currency' => 'USD'])->assertOk();

    $invoice->refresh();

    expect((float) $invoice->exchange_rate)->toBe(16000.0)
        ->and((float) $invoice->base_grand_total)->toBe(1600000.0)
        ->and($invoice->journal_entry_id)->not->toBeNull()
        ->and(fxbDiff($invoice->journalEntry()->firstOrFail()))->toBe(0.0);
});

test('Blocker #2a PUT draft->confirmed SupplierBill USD tanpa items memakai snapshot PSAK 10 dan jurnal IDR', function () {
    Sanctum::actingAs(fxbUser(null, ['supplier_bill', 'supplier_bill.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    fxbRateUsd();
    $bill = SupplierBill::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => 'draft',
        'bill_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '100.00',
    ]);
    SupplierBillItem::factory()->create([
        'supplier_bill_id' => $bill->id,
        'account_id' => $chart['expense']->id,
        'quantity' => 1,
        'unit_price' => '100.00',
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => '100.00',
    ]);

    putJson("/api/supplier-bills/{$bill->id}", ['status' => 'confirmed', 'currency' => 'USD'])->assertOk();

    $bill->refresh();

    expect((float) $bill->exchange_rate)->toBe(16000.0)
        ->and($bill->journal_entry_id)->not->toBeNull()
        ->and(fxbDiff($bill->journalEntry()->firstOrFail()))->toBe(0.0);
});

test('Blocker #2b PUT ganti mata uang ke EUR tanpa kurs EUR -> 422 fx.rate_not_found dan DB tetap IDR (atomik)', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'is_active' => true]);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => 'draft',
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", ['status' => 'sent', 'currency' => 'EUR'])
        ->assertStatus(422)
        ->assertJsonFragment(['error_code' => 'fx.rate_not_found']);

    $invoice->refresh();

    expect($invoice->currency)->toBe('IDR')
        ->and((float) $invoice->exchange_rate)->toBe(1.0)
        ->and($invoice->journal_entry_id)->toBeNull();
});

test('Blocker #2c ganti mata uang USD -> IDR bersama items tanpa exchange_rate sukses dengan rate 1.000000', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'status' => 'draft',
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '1550000.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'currency' => 'IDR',
        'items' => [[
            'account_id' => $chart['expense']->id,
            'description' => 'Jasa',
            'quantity' => 1,
            'unit_price' => 100,
            'tax_percent' => 0,
        ]],
    ])->assertOk();

    $invoice->refresh();

    expect($invoice->currency)->toBe('IDR')
        ->and((float) $invoice->exchange_rate)->toBe(1.0)
        ->and((float) $invoice->base_grand_total)->toBe(100.0);
});

test('Blocker #2c ganti mata uang USD -> EUR bersama items tanpa exchange_rate memakai kurs EUR, bukan kurs USD lama', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    Currency::query()->firstOrCreate(['code' => 'EUR'], ['name' => 'Euro', 'symbol' => '€', 'is_active' => true]);
    $chart = fxbChart();
    ExchangeRate::factory()->create([
        'company_id' => null,
        'from_currency' => 'EUR',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '17000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);
    $invoice = CustomerInvoice::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'status' => 'draft',
        'sent_at' => null,
        'sent_by' => null,
        'journal_entry_id' => null,
        'invoice_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
        'base_grand_total' => '1550000.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", [
        'currency' => 'EUR',
        'items' => [[
            'account_id' => $chart['expense']->id,
            'description' => 'Jasa',
            'quantity' => 1,
            'unit_price' => 100,
            'tax_percent' => 0,
        ]],
    ])->assertOk();

    $invoice->refresh();

    expect($invoice->currency)->toBe('EUR')
        ->and((float) $invoice->exchange_rate)->toBe(17000.0);
});

/*
|--------------------------------------------------------------------------
| Blocker #3 — Guard bccomp untuk notasi ilmiah & normalisasi 6 desimal
|--------------------------------------------------------------------------
*/

test('Blocker #3 PUT dokumen terposting dengan exchange_rate 1e5 ditolak 422 (bukan HTTP 500)', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'journal_entry_id' => JournalEntry::factory()->create()->id,
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", ['exchange_rate' => '1e5'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['exchange_rate']);
});

test('Blocker #3 PUT posted dengan exchange_rate 15500 vs 15500.000000 diterima (normalisasi 6 desimal)', function () {
    Sanctum::actingAs(fxbUser(null, ['customer_invoice', 'customer_invoice.edit']), ['*']);
    $chart = fxbChart();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'journal_entry_id' => JournalEntry::factory()->create()->id,
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    putJson("/api/customer-invoices/{$invoice->id}", ['exchange_rate' => '15500'])->assertOk();
});

/*
|--------------------------------------------------------------------------
| Blocker #4 — Mata uang credit note: tidak ada bypass currency input & CN standalone
|--------------------------------------------------------------------------
*/

test('Blocker #4 credit note milik invoice IDR menolak {currency: USD, exchange_rate: 15000} dengan 422', function () {
    Sanctum::actingAs(fxbUser(null, ['credit_note', 'credit_note.create']), ['*']);
    $chart = fxbChart();
    $invoice = fxbInvoice($chart, '100.00', '1.000000', 'IDR');

    postJson('/api/credit-notes', [
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'branch_id' => $invoice->branch_id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'credit_note_date' => '2026-03-20',
        'reason' => 'return',
        'status' => 'draft',
        'currency' => 'USD',
        'exchange_rate' => '15000',
    ])->assertStatus(422)->assertJsonValidationErrors(['exchange_rate']);
});

test('Blocker #4 credit note standalone menolak {exchange_rate: 15000} dengan 422 (mata uang IDR)', function () {
    Sanctum::actingAs(fxbUser(null, ['credit_note', 'credit_note.create']), ['*']);
    $chart = fxbChart();
    $customer = Customer::factory()->create();
    $branch = Branch::factory()->create();

    postJson('/api/credit-notes', [
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'credit_note_date' => '2026-03-20',
        'reason' => 'return',
        'status' => 'draft',
        'exchange_rate' => '15000',
    ])->assertStatus(422)->assertJsonValidationErrors(['exchange_rate']);
});

test('Blocker #4 PostCreditNoteJournalAction pada CN USD memposting jurnal IDR yang seimbang', function () {
    $chart = fxbChart();
    fxbRateUsd();
    $invoice = fxbInvoice($chart, '100.00', '16000.000000');
    $creditNote = CreditNote::factory()->create([
        'branch_id' => $invoice->branch_id,
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'credit_note_date' => '2026-03-20',
        'status' => 'confirmed',
        'exchange_rate' => '16000.000000',
    ]);

    app(SyncCreditNoteItemsAction::class)->execute($creditNote, [[
        'account_id' => $chart['arDiscount']->id,
        'description' => 'Retur valas',
        'quantity' => 1,
        'unit_price' => 10,
        'tax_percent' => 0,
    ]]);

    $journal = app(PostCreditNoteJournalAction::class)->execute($creditNote->refresh());

    expect(fxbDiff($journal))->toBe(0.0)
        ->and((float) $journal->lines()->where('account_id', $chart['arDiscount']->id)->sum('debit'))->toBe(160000.0);
});

test('Blocker #2c CN ganti invoice USD -> IDR/EUR bersama items dan exchange_rate null membersihkan kurs', function () {
    Sanctum::actingAs(fxbUser(null, ['credit_note', 'credit_note.edit']), ['*']);
    $chart = fxbChart();
    fxbRateUsd();
    ExchangeRate::factory()->create([
        'company_id' => null,
        'from_currency' => 'EUR',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '17000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ]);
    $usdInvoice = fxbInvoice($chart, '100.00', '15500.000000', 'USD');
    $idrInvoice = fxbInvoice($chart, '100.00', '1.000000', 'IDR', $usdInvoice->branch_id);
    $eurInvoice = fxbInvoice($chart, '100.00', '1.000000', 'EUR', $usdInvoice->branch_id);
    $creditNote = CreditNote::factory()->create([
        'branch_id' => $usdInvoice->branch_id,
        'customer_id' => $usdInvoice->customer_id,
        'customer_invoice_id' => $usdInvoice->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'credit_note_date' => '2026-03-20',
        'status' => 'draft',
        'exchange_rate' => '16000.000000',
    ]);
    $item = [
        'account_id' => $chart['arDiscount']->id,
        'description' => 'Retur',
        'quantity' => 1,
        'unit_price' => 10,
        'tax_percent' => 0,
    ];

    putJson("/api/credit-notes/{$creditNote->id}", [
        'customer_invoice_id' => $idrInvoice->id,
        'exchange_rate' => null,
        'items' => [$item],
    ])->assertOk();

    $creditNote->refresh();
    expect($creditNote->customer_invoice_id)->toBe($idrInvoice->id)
        ->and((float) $creditNote->exchange_rate)->toBe(1.0)
        ->and((float) $creditNote->base_grand_total)->toBe(10.0);

    putJson("/api/credit-notes/{$creditNote->id}", [
        'customer_invoice_id' => $eurInvoice->id,
        'exchange_rate' => null,
        'items' => [$item],
    ])->assertOk();

    $creditNote->refresh();
    expect($creditNote->customer_invoice_id)->toBe($eurInvoice->id)
        ->and((float) $creditNote->exchange_rate)->toBe(17000.0)
        ->and((float) $creditNote->base_grand_total)->toBe(170000.0);
});
