<?php

use App\Actions\CustomerDownPayments\CustomerDownPaymentAllocationWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Spatie\Activitylog\Models\Activity;

use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    $this->user = cdpUser($this->branch);
    Sanctum::actingAs($this->user);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/** Keadaan yang tidak boleh berubah saat sebuah pemakaian ditolak. */
function cdpState(CustomerDownPayment $downPayment, CustomerInvoice $invoice): array
{
    return [
        $downPayment->fresh()->getAttributes(),
        $invoice->fresh()->getAttributes(),
        CustomerDownPaymentAllocation::query()->count(),
        JournalEntry::query()->count(),
    ];
}

function cdpClosePeriod(CustomerDownPayment $downPayment, int $month): void
{
    PeriodClosing::factory()->closed()->create([
        'company_id' => $downPayment->company_id,
        'fiscal_year_id' => $downPayment->fiscal_year_id,
        'period_month' => $month,
        'period_year' => 2026,
    ]);
}

test('without VAT the application is Dr 21320 / Cr 11200 on the application date', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '4000000.00');

    cdpApply($downPayment, $invoice, '1500000.00', ['application_date' => '2026-06-12', 'notes' => 'Termin pertama'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'partially_applied')
        ->assertJsonPath('data.applied_amount', '1500000.00')
        ->assertJsonPath('data.remaining_amount', '8500000.00');

    $allocation = cdpLastAllocation();
    $journal = $allocation->journalEntry;

    expect($allocation->only(['company_id', 'amount', 'net_amount', 'tax_amount', 'status', 'notes', 'created_by']))->toBe([
        'company_id' => $downPayment->company_id,
        'amount' => '1500000.00',
        'net_amount' => '1500000.00',
        'tax_amount' => '0.00',
        'status' => 'active',
        'notes' => 'Termin pertama',
        'created_by' => $this->user->id,
    ])
        ->and($allocation->application_date->toDateString())->toBe('2026-06-12')
        ->and(cdpJournalLines($journal))->toBe([
            '21320' => ['1500000.00', '0.00'],
            '11200' => ['0.00', '1500000.00'],
        ])
        ->and($journal->status)->toBe('posted')
        ->and($journal->entry_date->toDateString())->toBe('2026-06-12')
        ->and($journal->reference)->toBe($downPayment->dp_number)
        ->and($journal->source_type)->toBe(CustomerDownPaymentAllocation::class)
        ->and((int) $journal->source_id)->toBe($allocation->id)
        ->and($invoice->fresh()->only(['down_payment_applied', 'amount_due', 'status']))->toBe([
            'down_payment_applied' => '1500000.00',
            'amount_due' => '2500000.00',
            'status' => 'partially_paid',
        ])
        ->and(Activity::query()->where('subject_type', $allocation->getMorphClass())->where('subject_id', $allocation->id)->exists())->toBeTrue();
});

test('with VAT the application also releases the VAT share', function () {
    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup()->id]);
    $invoice = cdpInvoice($downPayment, '5550000.00', ['tax_amount' => '550000.00']);

    cdpApply($downPayment, $invoice, '5550000.00')->assertCreated();

    expect(cdpJournalLines(cdpLastAllocation()->journalEntry))->toBe([
        '21320' => ['5000000.00', '0.00'],
        '21300' => ['550000.00', '0.00'],
        '11200' => ['0.00', '5550000.00'],
    ])
        ->and(cdpLastAllocation()->application_date->toDateString())->toBe('2026-06-15')
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and($invoice->fresh()->amount_due)->toBe('0.00');
});

test('three invoices with uneven cents use up the net and the VAT to the cent, also after a reversal in the middle', function () {
    // 1.000,01 + PPN 110,00 = 1.110,01.
    $downPayment = cdpConfirmed($this->branch, ['amount' => '1000.01', 'tax_group_id' => cdpTaxGroup()->id]);
    $invoices = array_map(
        fn (): CustomerInvoice => cdpInvoice($downPayment, '5000.00', ['tax_amount' => '500.00']),
        range(1, 3),
    );

    cdpApply($downPayment, $invoices[0], '333.33')->assertCreated();
    cdpApply($downPayment, $invoices[1], '333.37')->assertCreated();
    $middle = cdpLastAllocation();
    expect($middle->only(['net_amount', 'tax_amount']))->toBe(['net_amount' => '300.33', 'tax_amount' => '33.04']);

    cdpReverse($middle)->assertOk()->assertJsonPath('data.applied_amount', '333.33');
    cdpApply($downPayment, $invoices[1], '111.11')->assertCreated();
    cdpApply($downPayment, $invoices[1], '222.27')->assertCreated()->assertJsonPath('data.remaining_amount', '443.30');
    cdpApply($downPayment, $invoices[2], '443.30')->assertCreated()->assertJsonPath('data.status', 'fully_applied');

    $active = $downPayment->allocations()->active();

    expect((string) $active->sum('net_amount'))->toBe('1000.01')
        ->and((string) $active->sum('tax_amount'))->toBe('110.00')
        ->and(cdpLedgerBalance('21320', '2026-06-15'))->toBe('0.00')
        ->and(cdpLedgerBalance('21300', '2026-06-15'))->toBe('0.00')
        ->and($invoices[1]->fresh()->down_payment_applied)->toBe('333.38');
});

test('one cent at a time never takes more VAT or net than is left', function () {
    // 0,05 + PPN 0,01: bagian PPN tiap sen dibulatkan menjadi nol sampai sisa bersihnya habis.
    $downPayment = cdpConfirmed($this->branch, ['amount' => '0.05', 'tax_group_id' => cdpTaxGroup()->id]);
    $invoice = cdpInvoice($downPayment, '100.00', ['tax_amount' => '10.00']);
    expect($downPayment->tax_amount)->toBe('0.01');

    foreach (range(1, 6) as $cent) {
        cdpApply($downPayment, $invoice, '0.01')->assertCreated();
    }

    expect($downPayment->allocations()->pluck('tax_amount')->all())->toBe(['0.00', '0.00', '0.00', '0.00', '0.00', '0.01'])
        ->and(cdpFind($downPayment->ulid)->status)->toBe('fully_applied')
        ->and(cdpLedgerBalance('21320', '2026-06-15'))->toBe('0.00')
        ->and(cdpLedgerBalance('21300', '2026-06-15'))->toBe('0.00');
});

test('the VAT released against an invoice cannot exceed the VAT of that invoice', function () {
    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup()->id]);
    $invoice = cdpInvoice($downPayment, '5550000.00', ['tax_amount' => '200000.00']);

    cdpApply($downPayment, $invoice, '1110000.00')->assertCreated();
    $before = cdpState($downPayment, $invoice);

    cdpApply($downPayment, $invoice, '1110000.00')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.invoice_vat_exceeded')
        ->assertJsonPath('message', __('customer_down_payment.invoice_vat_exceeded', ['vat' => '110000.00', 'available' => '90000.00']));

    expect(cdpState($downPayment, $invoice))->toBe($before);

    // Setelah yang pertama dibalik, PPN faktur itu tersedia lagi.
    cdpReverse(cdpLastAllocation())->assertOk();
    cdpApply($downPayment, $invoice, '2000000.00')->assertCreated();
});

test('an application outside the limits is refused and changes nothing', function (array $invoice, array $payload, string $errorCode) {
    $downPayment = cdpConfirmed($this->branch, ['amount' => '1000000.00']);
    $target = cdpInvoice($downPayment, '600000.00', $invoice);
    $before = cdpState($downPayment, $target);

    cdpApply($downPayment, $target, $payload['amount'] ?? '100000.00', $payload)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', "customer_down_payment.{$errorCode}");

    expect(cdpState($downPayment, $target))->toBe($before);
})->with([
    'more than the invoice balance' => [[], ['amount' => '600000.01'], 'amount_exceeds_invoice'],
    'more than the down payment' => [['grand_total' => '2000000.00', 'amount_due' => '2000000.00'], ['amount' => '1000000.01'], 'amount_exceeds_remaining'],
    'before the down payment date' => [['invoice_date' => '2026-06-01'], ['application_date' => '2026-06-09'], 'application_date_invalid'],
    'before the invoice date' => [['invoice_date' => '2026-06-13'], ['application_date' => '2026-06-12'], 'application_date_invalid'],
    'in the future' => [[], ['application_date' => '2026-06-16'], 'application_date_invalid'],
    'draft invoice' => [['status' => 'draft'], [], 'invoice_not_open'],
    'paid invoice' => [['status' => 'paid'], [], 'invoice_not_open'],
    'cancelled invoice' => [['status' => 'cancelled'], [], 'invoice_not_open'],
    'void invoice' => [['status' => 'void'], [], 'invoice_not_open'],
    'invoice of another customer' => [['customer_id' => fn () => Customer::factory()], [], 'invoice_customer_mismatch'],
    'invoice in another currency' => [['currency' => 'USD', 'exchange_rate' => '15500'], [], 'invoice_currency_mismatch'],
]);

test('the payload is validated', function (array $payload, string $field) {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');

    cdpApply($downPayment, $invoice, '1.00', $payload)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(CustomerDownPaymentAllocation::query()->exists())->toBeFalse();
})->with([
    'zero amount' => [['amount' => 0], 'amount'],
    'negative amount' => [['amount' => '-5.00'], 'amount'],
    'three decimals' => [['amount' => '1.001'], 'amount'],
    'no amount' => [['amount' => null], 'amount'],
    'unknown invoice' => [['customer_invoice_id' => 999999], 'customer_invoice_id'],
    'boolean invoice' => [['customer_invoice_id' => true], 'customer_invoice_id'],
    'date format' => [['application_date' => '12-06-2026'], 'application_date'],
]);

test('only a confirmed or partially applied down payment can be applied', function (string $status) {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');
    $downPayment->update(['status' => $status]);

    cdpApply($downPayment, $invoice, '1000.00')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.not_applicable');
})->with(['draft', 'fully_applied', 'void']);

test('a foreign currency down payment applies to a same-currency invoice and adjusts revenue', function () {
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15500', 'amount' => '100.00']);
    $invoice = cdpInvoice($downPayment, '100.00', ['currency' => 'USD', 'exchange_rate' => '15800']);

    cdpApply($downPayment, $invoice, '50.00')->assertCreated();

    $allocation = cdpLastAllocation();
    expect($allocation->net_base_amount)->toBe('775000.00')
        ->and($allocation->ar_base_amount)->toBe('790000.00')
        ->and($allocation->revenue_adjustment_base)->toBe('15000.00')
        ->and($invoice->fresh()->only(['down_payment_applied', 'amount_due', 'status']))->toBe([
            'down_payment_applied' => '50.00',
            'amount_due' => '50.00',
            'status' => 'partially_paid',
        ]);
});

test('applying into a closed period is refused and changes nothing', function () {
    $downPayment = cdpConfirmed($this->branch, ['dp_date' => '2026-05-10']);
    $invoice = cdpInvoice($downPayment, '600000.00', ['invoice_date' => '2026-05-11']);
    cdpClosePeriod($downPayment, 5);
    $before = cdpState($downPayment, $invoice);

    cdpApply($downPayment, $invoice, '1000.00', ['application_date' => '2026-05-20'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('entry_date');

    expect(cdpState($downPayment, $invoice))->toBe($before);
    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
});

test('a reversal is dated today, mirrors the journal, and restores both balances', function () {
    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup()->id]);
    $invoice = cdpInvoice($downPayment, '1110000.00', ['tax_amount' => '110000.00']);
    cdpApply($downPayment, $invoice, '1110000.00', ['application_date' => '2026-06-12'])->assertCreated();
    $allocation = cdpLastAllocation();
    // Bulan pemakaian sudah ditutup: pembalikan tetap bisa karena jurnalnya bertanggal hari ini.
    Carbon::setTestNow('2026-07-03 09:00:00');
    cdpClosePeriod($downPayment, 6);

    cdpReverse($allocation)
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.applied_amount', '0.00')
        ->assertJsonPath('data.allocations.0.status', 'reversed')
        ->assertJsonPath('data.allocations.0.reversal_date', '2026-07-03');

    $reversed = $allocation->fresh();

    expect($reversed->reversal_reason)->toBe('Salah pilih faktur')
        ->and($reversed->reversed_by)->toBe($this->user->id)
        ->and($reversed->reversed_at)->not->toBeNull()
        ->and($reversed->reversalJournalEntry->entry_date->toDateString())->toBe('2026-07-03')
        ->and(cdpJournalLines($reversed->reversalJournalEntry))->toBe([
            '21320' => ['0.00', '1000000.00'],
            '21300' => ['0.00', '110000.00'],
            '11200' => ['1110000.00', '0.00'],
        ])
        ->and($invoice->fresh()->only(['down_payment_applied', 'amount_due', 'status']))->toBe([
            'down_payment_applied' => '0.00',
            'amount_due' => '1110000.00',
            'status' => 'sent',
        ]);
});

test('a reversal into a closed period is refused and changes nothing', function () {
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00');
    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    cdpClosePeriod($downPayment, 6);
    $before = cdpState($downPayment, $invoice);

    cdpReverse(cdpLastAllocation())->assertUnprocessable()->assertJsonValidationErrors('entry_date');

    expect(cdpState($downPayment, $invoice))->toBe($before)
        ->and(cdpLastAllocation()->status)->toBe('active');
});

test('a reversal needs a reason and works only once', function () {
    $downPayment = cdpConfirmed($this->branch);
    cdpApply($downPayment, cdpInvoice($downPayment, '600000.00'), '1000.00')->assertCreated();
    $allocation = cdpLastAllocation();

    postJson("/api/customer-down-payments/{$downPayment->ulid}/allocations/{$allocation->ulid}/reverse")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('reason');

    cdpReverse($allocation)->assertOk();
    $journals = JournalEntry::query()->count();

    cdpReverse($allocation)
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.allocation_already_reversed');
    expect(JournalEntry::query()->count())->toBe($journals);
});

test('apply and reverse read the locked rows, not the stale models of a parallel request', function () {
    $downPayment = cdpConfirmed($this->branch, ['amount' => '1000.00']);
    $invoice = cdpInvoice($downPayment, '5000.00');
    $stale = cdpFind($downPayment->ulid);
    $workflow = app(CustomerDownPaymentAllocationWorkflowAction::class);

    $allocation = $workflow->apply($stale, $invoice->id, '700.00', null, null, null);

    expect($stale->applied_amount)->toBe('0.00')
        ->and(fn () => $workflow->apply($stale, $invoice->id, '700.00', null, null, null))
        ->toThrow(ApiErrorException::class, __('customer_down_payment.amount_exceeds_remaining', ['max' => '300.00']));

    $staleAllocation = CustomerDownPaymentAllocation::query()->sole();
    $workflow->reverse($stale, $allocation, 'Salah pilih faktur', null);

    expect($staleAllocation->status)->toBe('active')
        ->and(fn () => $workflow->reverse($stale, $staleAllocation, 'Salah pilih faktur', null))
        ->toThrow(ApiErrorException::class, __('customer_down_payment.allocation_already_reversed'));
});

test('an invoice of another branch is balanced per branch through the clearing account', function () {
    $other = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch, [...CDP_PERMISSIONS, 'view_all_branches']));
    $downPayment = cdpConfirmed($this->branch, ['tax_group_id' => cdpTaxGroup()->id]);
    $invoice = cdpInvoice($downPayment, '1110000.00', ['branch_id' => $other->id, 'tax_amount' => '110000.00']);

    cdpApply($downPayment, $invoice, '1110000.00')->assertCreated();
    $lines = cdpLastAllocation()->journalEntry->lines()->with('account')->get()
        ->map(fn ($line): array => [$line->account->code, $line->branch_id, (string) $line->debit, (string) $line->credit])
        ->all();

    expect($lines)->toEqualCanonicalizing([
        ['21320', $this->branch->id, '1000000.00', '0.00'],
        ['21300', $this->branch->id, '110000.00', '0.00'],
        ['1999-IBC', $this->branch->id, '0.00', '1110000.00'],
        ['1999-IBC', $other->id, '1110000.00', '0.00'],
        ['11200', $other->id, '0.00', '1110000.00'],
    ]);

    cdpReverse(cdpLastAllocation())->assertOk();

    foreach ([$this->branch->id, $other->id] as $branchId) {
        expect(cdpLedgerBalance('1999-IBC', '2026-06-15', $branchId))->toBe('0.00');
    }
});

test('without a clearing account an invoice of another branch is a 422, not a server error', function () {
    Sanctum::actingAs(cdpUser($this->branch, [...CDP_PERMISSIONS, 'view_all_branches']));
    $downPayment = cdpConfirmed($this->branch);
    $invoice = cdpInvoice($downPayment, '600000.00', ['branch_id' => cdpBranch()->id]);
    Account::query()->where('code', '1999-IBC')->update(['code' => '1998-IBC']);
    $before = cdpState($downPayment, $invoice);

    cdpApply($downPayment, $invoice, '1000.00')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.clearing_account_missing');

    expect(cdpState($downPayment, $invoice))->toBe($before);
});

test('an application in the next year posts to the chart of accounts of that year', function () {
    (require glob(database_path('migrations/*_ensure_customer_down_payment_account.php'))[0])->up();
    $downPayment = cdpConfirmed($this->branch, [
        'dp_date' => '2025-12-20',
        'bank_account_id' => cdpAccount('11100', 'COA 2025 Standard')->id,
    ]);
    $invoice = cdpInvoice($downPayment, '600000.00');

    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    $journal = cdpLastAllocation()->journalEntry;

    expect($journal->fiscal_year_id)->toBe(FiscalYear::query()->where('name', '2026')->value('id'))
        ->and($journal->lines()->pluck('account_id')->all())->toEqualCanonicalizing([cdpAccount('21320')->id, cdpAccount('11200')->id]);
});
