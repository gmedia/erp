<?php

use App\Actions\AccountingPosting\PostApPaymentJournalAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Setting;
use App\Models\SupplierBill;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('ap-realized-fx');

/**
 * COA aktif mandiri untuk satu tes (AP, kas, diskon, laba & rugi kurs).
 *
 * @return array{ap: Account, bank: Account, gain: Account, loss: Account}
 */
function makeApRealizedFxChart(): array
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
        'ap' => $account('21100', 'Accounts Payable', 'liability', 'credit'),
        'bank' => $account('11110', 'Cash in Bank', 'asset', 'debit'),
        'gain' => $account('71100', 'Realized Foreign Exchange Gain', 'revenue', 'credit'),
        'loss' => $account('81100', 'Realized Foreign Exchange Loss', 'expense', 'debit'),
    ];
}

/**
 * Bill USD (kurs historis $billRate) dilunasi payment USD (kurs $paymentRate).
 *
 * @return array{payment: ApPayment, allocation: ApPaymentAllocation, chart: array}
 */
function makeUsdApPaymentFixture(string $billRate, string $paymentRate): array
{
    $chart = makeApRealizedFxChart();
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    Setting::set('fx_realized_gain_account_id', (string) $chart['gain']->id);
    Setting::set('fx_realized_loss_account_id', (string) $chart['loss']->id);

    $bill = SupplierBill::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'currency' => 'USD',
        'exchange_rate' => $billRate,
        'bill_date' => '2026-03-01',
        'grand_total' => '100.00',
        'amount_due' => '100.00',
    ]);

    $payment = ApPayment::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'currency' => 'USD',
        'exchange_rate' => $paymentRate,
        'payment_date' => '2026-03-15',
        'total_amount' => '100.00',
        'total_allocated' => '100.00',
        'total_unallocated' => '0',
        'status' => 'confirmed',
        'bank_account_id' => $chart['bank']->id,
    ]);

    $allocation = ApPaymentAllocation::factory()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => '100.00',
        'discount_taken' => 0,
        'withholding_amount' => 0,
    ]);

    return ['payment' => $payment, 'allocation' => $allocation, 'chart' => $chart];
}

test('valas payment posts realized FX gain when settled below the bill book rate', function () {
    // Bill dibukukan 15.000, dibayar 14.000: kewajiban IDR turun -> laba kurs (Cr) 100.000.
    $fixture = makeUsdApPaymentFixture(billRate: '15000.000000', paymentRate: '14000.000000');

    $journal = app(PostApPaymentJournalAction::class)->execute($fixture['payment']->refresh());

    expect($journal)->toBeInstanceOf(JournalEntry::class);

    $lines = $journal->lines()->get();
    expect(round((float) $lines->sum('debit'), 2))->toBe(round((float) $lines->sum('credit'), 2));

    $gain = $lines->firstWhere('account_id', $fixture['chart']['gain']->id);
    expect($gain)->not->toBeNull()
        ->and((float) $gain->credit)->toBe(100000.0)
        ->and((float) $gain->debit)->toBe(0.0);

    expect((float) $fixture['allocation']->refresh()->realized_fx_gain_loss)->toBe(100000.0);
});

test('valas payment posts realized FX loss when settled above the bill book rate', function () {
    // Bill 14.000, dibayar 15.000: kewajiban IDR naik -> rugi kurs (Dr) 100.000.
    $fixture = makeUsdApPaymentFixture(billRate: '14000.000000', paymentRate: '15000.000000');

    $journal = app(PostApPaymentJournalAction::class)->execute($fixture['payment']->refresh());

    $lines = $journal->lines()->get();
    expect(round((float) $lines->sum('debit'), 2))->toBe(round((float) $lines->sum('credit'), 2));

    $loss = $lines->firstWhere('account_id', $fixture['chart']['loss']->id);
    expect($loss)->not->toBeNull()
        ->and((float) $loss->debit)->toBe(100000.0)
        ->and((float) $loss->credit)->toBe(0.0);

    expect((float) $fixture['allocation']->refresh()->realized_fx_gain_loss)->toBe(-100000.0);
});

test('valas payment fails closed with fx.gl_account_not_configured when FX accounts are unset', function () {
    $fixture = makeUsdApPaymentFixture(billRate: '15000.000000', paymentRate: '14000.000000');
    Setting::set('fx_realized_loss_account_id', null);
    Setting::set('fx_realized_gain_account_id', null);

    expect(fn () => app(PostApPaymentJournalAction::class)->execute($fixture['payment']->refresh()))
        ->toThrow(ApiErrorException::class);

    expect(ApPayment::query()->find($fixture['payment']->id)->journal_entry_id)->toBeNull();
});
