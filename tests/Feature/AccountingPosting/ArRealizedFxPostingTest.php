<?php

use App\Actions\AccountingPosting\PostArReceiptJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\CoaVersion;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('ar-realized-fx');

/**
 * Membuat COA aktif mandiri untuk satu tes (AR, kas, diskon, laba & rugi kurs).
 *
 * @return array{coa: CoaVersion, ar: Account, bank: Account, gain: Account, loss: Account}
 */
function makeArRealizedFxChart(): array
{
    $coa = CoaVersion::factory()->create(['status' => 'active']);

    $account = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    return [
        'coa' => $coa,
        'ar' => $account('11200', 'Accounts Receivable', 'asset', 'debit'),
        'bank' => $account('11110', 'Cash in Bank', 'asset', 'debit'),
        'gain' => $account('71100', 'Realized Foreign Exchange Gain', 'revenue', 'credit'),
        'loss' => $account('81100', 'Realized Foreign Exchange Loss', 'expense', 'debit'),
    ];
}

/**
 * Invoice USD (kurs historis 15.000) yang dilunasi receipt USD (kurs 16.000) pada tanggal yang sama.
 *
 * @return array{receipt: ArReceipt, allocation: ArReceiptAllocation, chart: array}
 */
function makeUsdReceiptFixture(string $allocated, string $receiptTotal, string $paymentRate): array
{
    $chart = makeArRealizedFxChart();
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    Setting::set('fx_realized_gain_account_id', (string) $chart['gain']->id);
    Setting::set('fx_realized_loss_account_id', (string) $chart['loss']->id);

    $invoice = CustomerInvoice::factory()->sent()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'invoice_date' => '2026-03-01',
        'grand_total' => $allocated,
        'amount_due' => $allocated,
    ]);

    $receipt = ArReceipt::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'currency' => 'USD',
        'exchange_rate' => $paymentRate,
        'receipt_date' => '2026-03-15',
        'total_amount' => $receiptTotal,
        'total_allocated' => $allocated,
        'total_unallocated' => '0',
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);

    $allocation = ArReceiptAllocation::factory()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => $allocated,
        'discount_given' => 0,
        'withholding_amount' => 0,
    ]);

    return ['receipt' => $receipt, 'allocation' => $allocation, 'chart' => $chart];
}

test('valas receipt posts realized FX gain to the gain account and stays balanced', function () {
    $fixture = makeUsdReceiptFixture(allocated: '100.00', receiptTotal: '100.00', paymentRate: '16000.000000');

    $journal = app(PostArReceiptJournalAction::class)->execute($fixture['receipt']->refresh());

    expect($journal)->toBeInstanceOf(JournalEntry::class);

    $lines = $journal->lines()->get();
    expect(round((float) $lines->sum('debit'), 2))->toBe(round((float) $lines->sum('credit'), 2));

    // Kas = 100 x 16.000 = 1.600.000; AR = 100 x 15.000 = 1.500.000; laba kurs = 100.000 (Cr).
    $gain = $lines->firstWhere('account_id', $fixture['chart']['gain']->id);
    expect($gain)->not->toBeNull()
        ->and((float) $gain->credit)->toBe(100000.0)
        ->and((float) $gain->debit)->toBe(0.0);

    $allocation = $fixture['allocation']->refresh();
    expect((float) $allocation->settled_base_amount)->toBe(1600000.0)
        ->and((float) $allocation->realized_fx_gain_loss)->toBe(100000.0);
});

test('valas receipt posts realized FX loss to the loss account when settled below book rate', function () {
    $fixture = makeUsdReceiptFixture(allocated: '100.00', receiptTotal: '100.00', paymentRate: '14000.000000');

    $journal = app(PostArReceiptJournalAction::class)->execute($fixture['receipt']->refresh());

    $lines = $journal->lines()->get();
    expect(round((float) $lines->sum('debit'), 2))->toBe(round((float) $lines->sum('credit'), 2));

    // Rugi kurs = 1.500.000 - 1.400.000 = 100.000 (Dr).
    $loss = $lines->firstWhere('account_id', $fixture['chart']['loss']->id);
    expect($loss)->not->toBeNull()
        ->and((float) $loss->debit)->toBe(100000.0)
        ->and((float) $loss->credit)->toBe(0.0);

    expect((float) $fixture['allocation']->refresh()->realized_fx_gain_loss)->toBe(-100000.0);
});

test('valas receipt fails closed with fx.gl_account_not_configured when FX accounts are unset', function () {
    $fixture = makeUsdReceiptFixture(allocated: '100.00', receiptTotal: '100.00', paymentRate: '16000.000000');
    Setting::set('fx_realized_gain_account_id', null);

    expect(fn () => app(PostArReceiptJournalAction::class)->execute($fixture['receipt']->refresh()))
        ->toThrow(ApiErrorException::class);

    expect(ArReceipt::query()->find($fixture['receipt']->id)->journal_entry_id)->toBeNull();
});
