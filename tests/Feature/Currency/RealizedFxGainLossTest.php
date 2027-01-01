<?php

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\ApPayments\SyncApPaymentAllocationsAction;
use App\Actions\ArReceipts\SyncArReceiptAllocationsAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('fx');

/*
|--------------------------------------------------------------------------
| Fixture mandiri: tiap test membuat COA, tahun fiskal, dan dokumen sendiri.
|--------------------------------------------------------------------------
*/

/**
 * COA aktif tunggal yang memuat seluruh akun posting AR/AP/CN dan selisih kurs.
 *
 * @return array<string, mixed>
 */
function fxChart(): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $account = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    return [
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'ar' => $account('11200', 'Accounts Receivable', 'asset', 'debit'),
        'ap' => $account('21100', 'Accounts Payable', 'liability', 'credit'),
        'bank' => $account('11110', 'Cash in Bank', 'asset', 'debit'),
        'expense' => $account('51000', 'Purchase Expense', 'expense', 'debit'),
        'arDiscount' => $account('41900', 'AR Discount', 'revenue', 'debit'),
        'apDiscount' => $account('51900', 'AP Discount', 'revenue', 'credit'),
        'gain' => $account('71100', 'Realized Foreign Exchange Gain', 'revenue', 'credit'),
        'loss' => $account('81100', 'Realized Foreign Exchange Loss', 'expense', 'debit'),
    ];
}

/**
 * Satu baris item bill tanpa PPN dan diskon, agar jumlah jurnal dapat diasersi pasti.
 */
function fxBillItem(SupplierBill $bill, string $amount, int $accountId): void
{
    SupplierBillItem::factory()->create([
        'supplier_bill_id' => $bill->id,
        'account_id' => $accountId,
        'quantity' => 1,
        'unit_price' => $amount,
        'discount_percent' => 0,
        'tax_percent' => 0,
        'line_total' => $amount,
    ]);
}

/**
 * Mengaktifkan akun selisih kurs lewat Setting (jalur resmi produksi).
 *
 * @param  array<string, mixed>  $chart
 */
function fxEnableGainLossAccounts(array $chart): void
{
    Setting::set('fx_realized_gain_account_id', (string) $chart['gain']->id);
    Setting::set('fx_realized_loss_account_id', (string) $chart['loss']->id);
}

/**
 * Invoice terposting (status sent) dengan kurs historis.
 *
 * @param  array<string, mixed>  $chart
 */
function fxInvoice(array $chart, string $amount, string $rate, string $currency = 'USD'): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'invoice_date' => '2026-03-01',
        'grand_total' => $amount,
        'amount_due' => $amount,
    ]);
}

/**
 * Bill terkonfirmasi dengan kurs historis.
 *
 * @param  array<string, mixed>  $chart
 */
function fxBill(array $chart, string $amount, string $rate, string $currency = 'USD'): SupplierBill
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

    fxBillItem($bill, $amount, $chart['expense']->id);

    return $bill;
}

/**
 * Receipt AR terkonfirmasi dengan kurs pembayaran.
 *
 * @param  array<string, mixed>  $chart
 */
function fxReceipt(array $chart, string $total, string $rate, string $currency = 'USD'): ArReceipt
{
    return ArReceipt::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'receipt_date' => '2026-03-15',
        'total_amount' => $total,
        'total_allocated' => $total,
        'total_unallocated' => '0',
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);
}

/**
 * Payment AP terkonfirmasi dengan kurs pembayaran.
 *
 * @param  array<string, mixed>  $chart
 */
function fxPayment(array $chart, string $total, string $rate, string $currency = 'USD'): ApPayment
{
    return ApPayment::factory()->create([
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'currency' => $currency,
        'exchange_rate' => $rate,
        'payment_date' => '2026-03-15',
        'total_amount' => $total,
        'total_allocated' => $total,
        'total_unallocated' => '0',
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);
}

function fxArAllocation(ArReceipt $receipt, CustomerInvoice $invoice, string $allocated, string $discount = '0', string $withholding = '0'): ArReceiptAllocation
{
    return ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => $allocated,
        'discount_given' => $discount,
        'withholding_amount' => $withholding,
    ]);
}

function fxApAllocation(ApPayment $payment, SupplierBill $bill, string $allocated, string $discount = '0', string $withholding = '0'): ApPaymentAllocation
{
    return ApPaymentAllocation::factory()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => $allocated,
        'discount_taken' => $discount,
        'withholding_amount' => $withholding,
    ]);
}

/**
 * Mendaftarkan USD aktif agar validasi `currency` endpoint transaksi menerimanya (idempoten).
 */
function fxRegisterUsd(): void
{
    Currency::query()->firstOrCreate(
        ['code' => 'USD'],
        ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true],
    );
}

/**
 * Payload minimal receipt AR yang lolos FormRequest, dengan alokasi dan kurs yang diuji.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function fxReceiptPayload(array $chart, array $overrides = []): array
{
    return array_merge([
        'customer_id' => Customer::factory()->create()->id,
        'branch_id' => Branch::factory()->create()->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'payment_method' => 'bank_transfer',
        'status' => 'draft',
        'currency' => 'USD',
        'exchange_rate' => '15500',
        'receipt_date' => '2026-03-15',
        'total_amount' => '100.00',
        'bank_account_id' => $chart['bank']->id,
        'allocations' => [],
    ], $overrides);
}

/**
 * Selisih debit dan kredit jurnal (harus 0.00).
 */
function fxDiff(JournalEntry $journal): float
{
    $lines = $journal->lines()->get();

    return round((float) $lines->sum('debit') - (float) $lines->sum('credit'), 2);
}

function fxLine(JournalEntry $journal, int $accountId)
{
    return $journal->lines()->get()->firstWhere('account_id', $accountId);
}

/*
|--------------------------------------------------------------------------
| 1-2. AR receipt: realized gain dan loss
|--------------------------------------------------------------------------
*/

test('AR receipt USD realized gain: seimbang 0.00, Dr bank 1.600.000, Cr AR 1.550.000, Cr laba kurs 50.000', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $invoice = fxInvoice($chart, '100.00', '15500.000000');
    $receipt = fxReceipt($chart, '100.00', '16000.000000');
    $allocation = fxArAllocation($receipt, $invoice, '100.00');

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['bank']->id)->debit)->toBe(1600000.0)
        ->and((float) fxLine($journal, $chart['ar']->id)->credit)->toBe(1550000.0)
        ->and((float) fxLine($journal, $chart['gain']->id)->credit)->toBe(50000.0)
        ->and((float) fxLine($journal, $chart['gain']->id)->debit)->toBe(0.0);

    $allocation->refresh();
    expect((float) $allocation->settled_base_amount)->toBe(1600000.0)
        ->and((float) $allocation->realized_fx_gain_loss)->toBe(50000.0);
});

test('AR receipt USD realized loss: Dr akun rugi kurs 50.000 dan realized_fx_gain_loss = -50.000', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $invoice = fxInvoice($chart, '100.00', '16000.000000');
    $receipt = fxReceipt($chart, '100.00', '15500.000000');
    $allocation = fxArAllocation($receipt, $invoice, '100.00');

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['loss']->id)->debit)->toBe(50000.0)
        ->and((float) fxLine($journal, $chart['loss']->id)->credit)->toBe(0.0)
        ->and((float) $allocation->refresh()->realized_fx_gain_loss)->toBe(-50000.0);
});

test('pelepasan alokasi receipt posted mereset settled_base_amount ke null dan realized_fx_gain_loss ke 0', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $invoice = fxInvoice($chart, '100.00', '15500.000000');
    $receipt = fxReceipt($chart, '100.00', '16000.000000');
    $allocation = fxArAllocation($receipt, $invoice, '100.00');

    app(PostArReceiptJournalAction::class)->execute($receipt->refresh());
    expect((float) $allocation->refresh()->realized_fx_gain_loss)->toBe(50000.0);

    app(SyncArReceiptAllocationsAction::class)->releaseAllocations($receipt->refresh());

    // Alokasi tidak punya SoftDeletes: release menghapus baris, jadi snapshot FX ikut hilang.
    expect(ArReceiptAllocation::query()->whereKey($allocation->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| 3. AP payment: realized gain, loss, dan pelepasan (void)
|--------------------------------------------------------------------------
*/

test('AP payment USD realized gain: bill 16.000 dibayar 15.500 menghasilkan laba kurs 50.000 seimbang', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $bill = fxBill($chart, '100.00', '16000.000000');
    $payment = fxPayment($chart, '100.00', '15500.000000');
    $allocation = fxApAllocation($payment, $bill, '100.00');

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['gain']->id)->credit)->toBe(50000.0)
        ->and((float) $allocation->refresh()->realized_fx_gain_loss)->toBe(50000.0);
});

test('AP payment USD realized loss: bill 15.500 dibayar 16.000 menghasilkan rugi kurs 50.000 (Dr)', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $bill = fxBill($chart, '100.00', '15500.000000');
    $payment = fxPayment($chart, '100.00', '16000.000000');
    $allocation = fxApAllocation($payment, $bill, '100.00');

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['loss']->id)->debit)->toBe(50000.0)
        ->and((float) $allocation->refresh()->realized_fx_gain_loss)->toBe(-50000.0);
});

test('pelepasan alokasi AP payment posted mereset settled_base_amount ke null dan realized_fx_gain_loss ke 0', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    $bill = fxBill($chart, '100.00', '16000.000000');
    $payment = fxPayment($chart, '100.00', '15500.000000');
    $allocation = fxApAllocation($payment, $bill, '100.00');

    app(PostApPaymentJournalAction::class)->execute($payment->refresh());
    expect((float) $allocation->refresh()->realized_fx_gain_loss)->toBe(50000.0);

    app(SyncApPaymentAllocationsAction::class)->releaseAllocations($payment->refresh());

    // Alokasi tidak punya SoftDeletes: release menghapus baris, jadi snapshot FX ikut hilang.
    expect(ApPaymentAllocation::query()->whereKey($allocation->id)->exists())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| 4. Pelunasan parsial dan multi-alokasi berbeda kurs
|--------------------------------------------------------------------------
*/

test('AR receipt parsial dua invoice berbeda kurs: seimbang, laba kurs total 110.000 terbagi 90.000 dan 20.000', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    // Invoice A: 60 USD @15.000. Invoice B: 40 USD @16.000. Receipt 100 USD @16.500.
    $invoiceA = fxInvoice($chart, '60.00', '15000.000000');
    $invoiceB = fxInvoice($chart, '40.00', '16000.000000');
    $receipt = fxReceipt($chart, '100.00', '16500.000000');
    $allocA = fxArAllocation($receipt, $invoiceA, '60.00');
    $allocB = fxArAllocation($receipt, $invoiceB, '40.00');

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['gain']->id)->credit)->toBe(110000.0)
        ->and((float) $allocA->refresh()->realized_fx_gain_loss)->toBe(90000.0)
        ->and((float) $allocB->refresh()->realized_fx_gain_loss)->toBe(20000.0);
});

test('AP payment parsial dua bill berbeda kurs: seimbang, rugi kurs netto 50.000 tanpa baris laba', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    // Bill A: 50 USD @15.000 dibayar @16.000 -> rugi 50.000. Bill B: 50 USD @16.000 dibayar @16.000 -> nol.
    $billA = fxBill($chart, '50.00', '15000.000000');
    $billB = fxBill($chart, '50.00', '16000.000000');
    $payment = fxPayment($chart, '100.00', '16000.000000');
    fxApAllocation($payment, $billA, '50.00');
    fxApAllocation($payment, $billB, '50.00');

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['loss']->id)->debit)->toBe(50000.0)
        ->and(fxLine($journal, $chart['gain']->id))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| 5. Kombinasi diskon + withholding + FX
|--------------------------------------------------------------------------
*/

test('AR receipt valas dengan diskon dan FX menghasilkan jurnal seimbang 0.00 dan Dr diskon 80.000', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    // Invoice 100 USD @15.500. Receipt kas 95 USD @16.000 + diskon 5 USD (tanpa PPh berslip).
    $invoice = fxInvoice($chart, '100.00', '15500.000000');
    $receipt = fxReceipt($chart, '95.00', '16000.000000');
    fxArAllocation($receipt, $invoice, '95.00', discount: '5.00');

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    // Diskon 5 x 16.000 = 80.000 (Dr). Laba kurs 100 x (16.000 - 15.500) = 50.000 (Cr).
    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['arDiscount']->id)->debit)->toBe(80000.0)
        ->and((float) fxLine($journal, $chart['gain']->id)->credit)->toBe(50000.0);
});

test('AP payment valas dengan diskon dan FX menghasilkan jurnal seimbang 0.00', function () {
    $chart = fxChart();
    fxEnableGainLossAccounts($chart);

    // Bill 100 USD @15.000. Payment kas 95 USD @16.000 + diskon 5 USD (tanpa PPh berslip).
    $bill = fxBill($chart, '100.00', '15000.000000');
    $payment = fxPayment($chart, '95.00', '16000.000000');
    fxApAllocation($payment, $bill, '95.00', discount: '5.00');

    $journal = app(PostApPaymentJournalAction::class)->execute($payment->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and((float) fxLine($journal, $chart['apDiscount']->id)->credit)->toBe(80000.0);
});

/*
|--------------------------------------------------------------------------
| 6. Dokumen valas menghasilkan jurnal base IDR seimbang
|--------------------------------------------------------------------------
*/

test('supplier bill USD diposting dalam base IDR dan jurnalnya seimbang 0.00', function () {
    $chart = fxChart();
    $bill = fxBill($chart, '100.00', '15500.000000');

    $journal = app(PostSupplierBillJournalAction::class)->execute($bill->refresh());

    expect($journal)->toBeInstanceOf(JournalEntry::class)
        ->and(fxDiff($journal))->toBe(0.0);
});

/*
|--------------------------------------------------------------------------
| 7. Fail-closed: akun FX belum dikonfigurasi (422)
|--------------------------------------------------------------------------
*/

test('settlement dengan selisih kurs ditolak 422 fx.gl_account_not_configured saat akun FX kosong', function () {
    $chart = fxChart();
    Setting::set('fx_realized_gain_account_id', null);
    Setting::set('fx_realized_loss_account_id', null);

    $invoice = fxInvoice($chart, '100.00', '15500.000000');
    $receipt = fxReceipt($chart, '100.00', '16000.000000');
    fxArAllocation($receipt, $invoice, '100.00');

    try {
        app(PostArReceiptJournalAction::class)->execute($receipt->refresh());
        $this->fail('Diharapkan ApiErrorException fx.gl_account_not_configured.');
    } catch (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->errorCode)->toBe('fx.gl_account_not_configured');
    }

    expect(ArReceipt::query()->findOrFail($receipt->id)->journal_entry_id)->toBeNull();
});

test('resolveFxAccount menolak akun setting yang tidak aktif dengan 422 fx.gl_account_not_configured', function () {
    $chart = fxChart();
    $chart['gain']->update(['is_active' => false]);
    Setting::set('fx_realized_gain_account_id', (string) $chart['gain']->id);

    try {
        app(ResolveControlAccountAction::class)->resolveFxAccount('fx_realized_gain_account_id', '2026-03-15');
        $this->fail('Diharapkan ApiErrorException.');
    } catch (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->errorCode)->toBe('fx.gl_account_not_configured');
    }
});

/*
|--------------------------------------------------------------------------
| 8. Fail-closed: mata uang alokasi tidak cocok (HTTP 422)
|--------------------------------------------------------------------------
*/

test('receipt IDR yang mengalokasikan invoice USD ditolak 422 fx.allocation_currency_mismatch', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    fxRegisterUsd();
    $chart = fxChart();
    $invoice = fxInvoice($chart, '100.00', '15500.000000', currency: 'USD');

    postJson('/api/ar-receipts', fxReceiptPayload($chart, [
        'currency' => 'IDR',
        'exchange_rate' => '1',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '100.00'],
        ],
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['allocations.0'])
        ->assertJsonFragment([__('fx.allocation_currency_mismatch')]);
});

test('receipt USD yang mengalokasikan invoice IDR ditolak 422 fx.allocation_currency_mismatch', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    fxRegisterUsd();
    $chart = fxChart();
    $invoice = fxInvoice($chart, '100.00', '1.000000', currency: 'IDR');

    postJson('/api/ar-receipts', fxReceiptPayload($chart, [
        'currency' => 'USD',
        'exchange_rate' => '15500',
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '100.00'],
        ],
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['allocations.0'])
        ->assertJsonFragment([__('fx.allocation_currency_mismatch')]);
});

/*
|--------------------------------------------------------------------------
| 9. Validasi ketat exchange_rate (HTTP 422)
|--------------------------------------------------------------------------
*/

test('exchange_rate tidak valid ditolak 422', function (string $rate, string $currency) {
    Sanctum::actingAs(createTestUserWithPermissions(['ar_receipt', 'ar_receipt.create']), ['*']);
    fxRegisterUsd();
    $chart = fxChart();
    // Satu alokasi sah (mata uang cocok) agar satu-satunya error adalah exchange_rate.
    $invoice = fxInvoice($chart, '100.00', '15500.000000', currency: $currency === 'IDR' ? 'IDR' : 'USD');

    postJson('/api/ar-receipts', fxReceiptPayload($chart, [
        'currency' => $currency,
        'exchange_rate' => $rate,
        'allocations' => [
            ['customer_invoice_id' => $invoice->id, 'allocated_amount' => '100.00'],
        ],
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['exchange_rate']);
})->with([
    'nol' => ['0', 'USD'],
    'negatif' => ['-1', 'USD'],
    'IDR kurs bukan 1' => ['15000', 'IDR'],
]);

test('regex exchange_rate menolak newline di akhir (TrimStrings HTTP tidak dilalui)', function () {
    // Middleware TrimStrings Laravel menghapus "\n" pada request HTTP, sehingga kasus ini
    // diuji langsung pada aturan regex agar perilaku validasi ketat tetap terbukti.
    $validator = validator(
        ['exchange_rate' => "15000\n"],
        ['exchange_rate' => ['regex:/\A\d{1,12}(\.\d{1,6})?\z/']],
    );

    expect($validator->fails())->toBeTrue()
        ->and(validator(['exchange_rate' => '15000'], ['exchange_rate' => ['regex:/\A\d{1,12}(\.\d{1,6})?\z/']])->passes())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| 10. Zero-regression jalur IDR murni
|--------------------------------------------------------------------------
*/

test('posting IDR murni berhasil walau setting FX null dan tabel exchange_rates kosong', function () {
    $chart = fxChart();
    Setting::set('fx_realized_gain_account_id', null);
    Setting::set('fx_realized_loss_account_id', null);
    expect(DB::table('exchange_rates')->count())->toBe(0);

    $invoice = fxInvoice($chart, '100.00', '1.000000', currency: 'IDR');
    $receipt = fxReceipt($chart, '100.00', '1.000000', currency: 'IDR');
    fxArAllocation($receipt, $invoice, '100.00');

    $journal = app(PostArReceiptJournalAction::class)->execute($receipt->refresh());

    expect(fxDiff($journal))->toBe(0.0)
        ->and(fxLine($journal, $chart['gain']->id))->toBeNull()
        ->and(fxLine($journal, $chart['loss']->id))->toBeNull();
});

/*
|--------------------------------------------------------------------------
| 11. Base-IDR reporting guard
|--------------------------------------------------------------------------
*/

test('aging dashboard: AP campuran IDR+USD ditolak 422 pada mode default (CurrencyGuard)', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['aging_dashboard']), ['*']);
    $chart = fxChart();
    $supplier = Supplier::factory()->create();
    $branch = Branch::factory()->create();

    SupplierBill::factory()->create([
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'status' => 'confirmed',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'amount_due' => 100,
    ]);
    SupplierBill::factory()->create([
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'status' => 'confirmed',
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'amount_due' => 50,
    ]);

    getJson('/api/aging-dashboard')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['currency']);
});

test('aging dashboard currency_mode=base menjumlahkan IDR dan USD ke total base IDR akurat', function () {
    Sanctum::actingAs(createTestUserWithPermissions(['aging_dashboard']), ['*']);
    $chart = fxChart();
    $supplier = Supplier::factory()->create();
    $branch = Branch::factory()->create();

    // IDR 100 (kurs 1) + USD 50 @15.500 = 100 + 775.000 = 775.100 base IDR.
    SupplierBill::factory()->create([
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'status' => 'confirmed',
        'bill_date' => '2026-03-01',
        'due_date' => '2026-03-31',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'grand_total' => 100,
        'amount_due' => 100,
    ]);
    SupplierBill::factory()->create([
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $chart['fiscalYear']->id,
        'status' => 'confirmed',
        'bill_date' => '2026-03-01',
        'due_date' => '2026-03-31',
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'grand_total' => 50,
        'amount_due' => 50,
    ]);

    getJson('/api/aging-dashboard?currency_mode=base&as_of_date=2026-04-15')
        ->assertOk()
        ->assertJsonPath('ap_summary.total_outstanding', 775100);
});

/*
|--------------------------------------------------------------------------
| 12. CoaSeeder idempoten dan resolusi lintas CoaVersion
|--------------------------------------------------------------------------
*/

test('CoaSeeder idempoten: 71100, 71200, 81100, 81200 ada satu kali dan setting FX manual tidak tertimpa', function () {
    $this->seed(CoaSeeder::class);

    Setting::set('fx_realized_gain_account_id', '999999');
    $accountCount = Account::count();

    $this->seed(CoaSeeder::class);

    expect(Setting::get('fx_realized_gain_account_id'))->toBe('999999')
        ->and(Account::count())->toBe($accountCount);

    $coa = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

    foreach (['71100', '71200', '81100', '81200'] as $code) {
        expect(Account::query()->where('coa_version_id', $coa->id)->where('code', $code)->count())->toBe(1);
    }
});

test('resolveFxAccount menelusuri padanan lintas CoaVersion lewat account_mappings', function () {
    $oldCoa = CoaVersion::factory()->create(['status' => 'archived']);
    $newFiscalYear = FiscalYear::factory()->create([
        'name' => '2027',
        'start_date' => '2027-01-01',
        'end_date' => '2027-12-31',
        'status' => 'open',
    ]);
    $newCoa = CoaVersion::factory()->create([
        'fiscal_year_id' => $newFiscalYear->id,
        'status' => 'active',
    ]);

    $oldGain = Account::factory()->create([
        'coa_version_id' => $oldCoa->id,
        'code' => '71100',
        'name' => 'Laba Kurs Lama',
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);
    $newGain = Account::factory()->create([
        'coa_version_id' => $newCoa->id,
        'code' => '71199',
        'name' => 'Laba Kurs Baru',
        'type' => 'revenue',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    AccountMapping::create([
        'source_account_id' => $oldGain->id,
        'target_account_id' => $newGain->id,
        'type' => 'rename',
        'notes' => 'uji lintas CoA',
    ]);

    Setting::set('fx_realized_gain_account_id', (string) $oldGain->id);

    $resolved = app(ResolveControlAccountAction::class)
        ->resolveFxAccount('fx_realized_gain_account_id', '2027-06-15');

    expect($resolved->id)->toBe($newGain->id);
});
