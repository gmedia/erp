<?php

use App\Actions\AccountingPosting\PostCustomerDownPaymentAllocationJournalAction;
use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Models\CustomerDownPayment;
use App\Models\CustomerDownPaymentAllocation;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\TaxRule;
use App\Services\Currency\DocumentFxCalculator;
use App\Support\Accounting\BcMath;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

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

/**
 * Faktur USD dengan baris jurnal pendapatan (+ PPN bila ada) pada kurs historisnya sendiri.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<array{account_id: int, amount: string}>|null  $itemSpecs
 */
function fxCdpInvoice(
    CustomerDownPayment $downPayment,
    string $netAmount,
    string $taxAmount,
    string $exchangeRate,
    array $overrides = [],
    ?array $itemSpecs = null,
    bool $postJournal = true,
): CustomerInvoice {
    $gross = bcadd($netAmount, $taxAmount, 2);
    $fx = app(DocumentFxCalculator::class);
    $currency = strtoupper((string) ($overrides['currency'] ?? $downPayment->currency));

    $invoice = CustomerInvoice::factory()->sent()->create([
        'invoice_number' => 'INV-2026-' . fake()->unique()->numerify('######'),
        'company_id' => $downPayment->company_id,
        'customer_id' => $downPayment->customer_id,
        'branch_id' => $downPayment->branch_id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_date' => '2026-06-11',
        'due_date' => '2026-07-11',
        'currency' => $currency,
        'exchange_rate' => $exchangeRate,
        'subtotal' => $netAmount,
        'tax_amount' => $taxAmount,
        'discount_amount' => '0.00',
        'grand_total' => $gross,
        'amount_received' => '0.00',
        'amount_due' => $gross,
        'base_subtotal' => $fx->toBaseAmount($netAmount, $exchangeRate),
        'base_tax_amount' => $fx->toBaseAmount($taxAmount, $exchangeRate),
        'base_grand_total' => $fx->toBaseAmount($gross, $exchangeRate),
        ...$overrides,
    ]);

    $specs = $itemSpecs ?? [['account_id' => cdpAccount('41000')->id, 'amount' => $netAmount]];
    $items = [];
    foreach ($specs as $spec) {
        $items[] = $invoice->items()->create([
            'account_id' => $spec['account_id'],
            'description' => 'Jasa instalasi',
            'quantity' => 1,
            'unit_price' => $spec['amount'],
            'line_total' => $spec['amount'],
        ]);
    }

    if (bccomp($taxAmount, '0', 2) > 0) {
        $group = cdpTaxGroup();
        $rule = TaxRule::query()->where('tax_group_id', $group->id)->sole();
        $taxAccount = cdpAccount('21300');
        $remainingTax = $taxAmount;
        $lastIndex = count($items) - 1;

        foreach ($items as $index => $item) {
            $itemTax = $remainingTax;
            if ($index !== $lastIndex) {
                $itemNet = bcadd((string) $item->line_total, '0', 2);
                $itemTax = BcMath::round(bcdiv(bcmul($taxAmount, $itemNet, 8), $netAmount, 8), 2);
                $remainingTax = bcsub($remainingTax, $itemTax, 2);
            }

            $invoice->taxDocumentLines()->create([
                'branch_id' => $invoice->branch_id,
                'company_id' => $invoice->company_id,
                'taxable_item_type' => $item->getMorphClass(),
                'taxable_item_id' => $item->id,
                'tax_rule_id' => $rule->id,
                'account_id' => $taxAccount->id,
                'tax_type' => 'ppn_output',
                'is_withholding' => false,
                'is_creditable' => true,
                'base_amount' => (string) $item->line_total,
                'dpp_multiplier_snapshot' => '1.00000000',
                'dpp_amount' => (string) $item->line_total,
                'rate_percent_snapshot' => '11.0000',
                'tax_amount' => $itemTax,
                'transaction_currency' => $currency,
                'tax_exchange_rate' => $exchangeRate,
                'dpp_idr' => $fx->toBaseAmount((string) $item->line_total, $exchangeRate),
                'tax_amount_idr' => $fx->toBaseAmount($itemTax, $exchangeRate),
            ]);
        }
    }

    if ($postJournal) {
        app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());
    }

    return $invoice->fresh();
}

/**
 * @return array{debit: string, credit: string}
 */
function fxCdpAccountTotals(JournalEntry $journal, string $code): array
{
    $debit = '0.00';
    $credit = '0.00';

    $lines = $journal->lines()->whereHas('account', fn ($query) => $query->where('code', $code))->get();
    foreach ($lines as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    return ['debit' => $debit, 'credit' => $credit];
}

function fxCdpAssertBalanced(JournalEntry $journal): void
{
    $debit = '0.00';
    $credit = '0.00';
    foreach ($journal->lines as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    expect(bccomp($debit, $credit, 2))->toBe(0);
}

test('USD down payment without VAT adjusts revenue when applied to a USD invoice at another rate', function (string $dpRate, string $invoiceRate, string $expectedArBase, string $expectedAdjustment, bool $adjustmentIsDebit) {
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => $dpRate, 'amount' => '1000.00']);
    $invoice = fxCdpInvoice($downPayment, '1000.00', '0.00', $invoiceRate);
    $dpNetBase = app(DocumentFxCalculator::class)->toBaseAmount('1000.00', $dpRate);

    cdpApply($downPayment, $invoice, '1000.00', [
        'net_base_amount' => '1.00',
        'ar_base_amount' => '2.00',
        'revenue_adjustment_base' => '3.00',
    ])->assertCreated()
        ->assertJsonPath('data.status', 'fully_applied')
        ->assertJsonPath('data.applied_amount', '1000.00');

    $allocation = cdpLastAllocation();
    expect($allocation->net_base_amount)->toBe($dpNetBase)
        ->and($allocation->tax_base_amount)->toBe('0.00')
        ->and($allocation->ar_base_amount)->toBe($expectedArBase)
        ->and($allocation->revenue_adjustment_base)->toBe($expectedAdjustment);

    $journal = $allocation->journalEntry;
    fxCdpAssertBalanced($journal);
    $lines = cdpJournalLines($journal);

    expect($lines['21320'])->toBe([$dpNetBase, '0.00'])
        ->and($lines['11200'])->toBe(['0.00', $expectedArBase])
        ->and(isset($lines['21300']))->toBeFalse();

    $expectedRevenueDebit = $adjustmentIsDebit ? $expectedAdjustment : '0.00';
    $expectedRevenueCredit = $adjustmentIsDebit ? '0.00' : ltrim($expectedAdjustment, '-');
    expect($lines['41000'])->toBe([$expectedRevenueDebit, $expectedRevenueCredit]);

    // Pendapatan bersih faktur setelah penyesuaian = nilai dasar uang muka pada kurs DP.
    expect(cdpLedgerBalance('41000', '2026-06-15'))->toBe(bcsub('0', $dpNetBase, 2))
        ->and($invoice->fresh()->only(['down_payment_applied', 'amount_due', 'status']))->toBe([
            'down_payment_applied' => '1000.00',
            'amount_due' => '0.00',
            'status' => 'paid',
        ]);

    $detail = $this->getJson("/api/customer-down-payments/{$downPayment->ulid}")->assertOk();
    $detail->assertJsonPath('data.allocations.0.net_base_amount', $dpNetBase)
        ->assertJsonPath('data.allocations.0.tax_base_amount', '0.00')
        ->assertJsonPath('data.allocations.0.ar_base_amount', $expectedArBase)
        ->assertJsonPath('data.allocations.0.revenue_adjustment_base', $expectedAdjustment);
})->with([
    'invoice rate above DP rate debits revenue' => ['15000', '16000', '16000000.00', '1000000.00', true],
    'invoice rate below DP rate credits revenue' => ['16000', '15000', '15000000.00', '-1000000.00', false],
]);

test('USD down payment with VAT releases exact base pools across partial applications, reversal, and final full application', function () {
    $downPayment = cdpConfirmed($this->branch, [
        'currency' => 'USD',
        'exchange_rate' => '15000',
        'amount' => '1000.01',
        'tax_group_id' => cdpTaxGroup()->id,
    ]);
    expect($downPayment->tax_amount)->toBe('110.00')
        ->and($downPayment->total_amount)->toBe('1110.01');

    $invoice1 = fxCdpInvoice($downPayment, '500.00', '50.00', '16000');
    $invoice2 = fxCdpInvoice($downPayment, '500.00', '50.00', '15500');
    $invoice3 = fxCdpInvoice($downPayment, '500.00', '50.00', '16500');

    cdpApply($downPayment, $invoice1, '333.33', ['application_date' => '2026-06-12'])->assertCreated();
    cdpApply($downPayment, $invoice2, '333.37', ['application_date' => '2026-06-12'])->assertCreated();
    $middle = cdpLastAllocation();
    cdpReverse($middle)->assertOk();

    cdpApply($downPayment, $invoice2, '111.11', ['application_date' => '2026-06-13'])->assertCreated();
    cdpApply($downPayment, $invoice2, '222.27', ['application_date' => '2026-06-13'])->assertCreated();
    cdpApply($downPayment, $invoice3, '443.30', ['application_date' => '2026-06-14'])
        ->assertCreated()
        ->assertJsonPath('data.status', 'fully_applied')
        ->assertJsonPath('data.applied_amount', '1110.01');

    $dp = $downPayment->fresh();
    $active = $dp->allocations()->active()->get();
    $fx = app(DocumentFxCalculator::class);

    expect(bcadd((string) $active->sum('net_amount'), '0', 2))->toBe('1000.01')
        ->and(bcadd((string) $active->sum('tax_amount'), '0', 2))->toBe('110.00')
        ->and(bcadd((string) $active->sum('net_base_amount'), '0', 2))->toBe('15000150.00')
        ->and(bcadd((string) $active->sum('tax_base_amount'), '0', 2))->toBe('1650000.00');

    // 21320 dan PPN dari siklus uang muka bersih nol setelah seluruhnya dipakai (jurnal balik bertanggal hari ini).
    expect(cdpLedgerBalance('21320', '2026-06-15'))->toBe('0.00');

    $expectedInvoicePpnBase = '0.00';
    foreach ([$invoice1, $invoice2, $invoice3] as $index => $invoice) {
        $rate = ['16000', '15500', '16500'][$index];
        $expectedInvoicePpnBase = bcadd($expectedInvoicePpnBase, $fx->toBaseAmount((string) $invoice->tax_amount, $rate), 2);
    }

    // Saldo PPN buku besar (kredit bersih) = PPN faktur yang masih diakui dari jurnal faktur.
    $netPpnCredit = bcmul(cdpLedgerBalance('21300', '2026-06-15'), '-1', 2);
    expect($netPpnCredit)->toBe($expectedInvoicePpnBase);

    $allocations = $dp->allocations()->whereIn('id', $active->pluck('id'))->get();
    $totalAdjustment = '0.00';
    foreach ($allocations as $allocation) {
        fxCdpAssertBalanced($allocation->journalEntry);
        $released = bcadd((string) $allocation->net_base_amount, (string) $allocation->tax_base_amount, 2);
        expect(bcadd($released, (string) $allocation->revenue_adjustment_base, 2))->toBe((string) $allocation->ar_base_amount);
        $totalAdjustment = bcadd($totalAdjustment, (string) $allocation->revenue_adjustment_base, 2);
    }

    // Pendapatan bersih faktur turun sebesar total penyesuaian selisih kurs yang didebit.
    $expectedRevenueTotalBase = '0.00';
    foreach ([$invoice1, $invoice2, $invoice3] as $invoice) {
        $expectedRevenueTotalBase = bcadd($expectedRevenueTotalBase, $fx->toBaseAmount((string) $invoice->subtotal, (string) $invoice->exchange_rate), 2);
    }
    $netRevenueCredit = bcmul(cdpLedgerBalance('41000', '2026-06-15'), '-1', 2);
    expect(bcadd($netRevenueCredit, $totalAdjustment, 2))->toBe($expectedRevenueTotalBase);

    // Invoice 2 hanya mempertahankan dua pemakaian aktifnya setelah pembalikan tengah.
    expect($invoice2->fresh()->down_payment_applied)->toBe('333.38')
        ->and($invoice2->fresh()->amount_due)->toBe('216.62');
});

test('two FX down payments applied to one invoice give order-independent transaction balances', function () {
    $makeDps = function (): array {
        $dp1 = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '300.00']);
        $dp2 = cdpConfirmed($this->branch, ['customer_id' => $dp1->customer_id, 'currency' => 'USD', 'exchange_rate' => '15500', 'amount' => '400.00']);

        return [$dp1, $dp2];
    };

    [$dp1a, $dp2a] = $makeDps();
    [$dp1b, $dp2b] = $makeDps();
    $invoiceA = fxCdpInvoice($dp1a, '600.00', '0.00', '16000');
    $invoiceB = fxCdpInvoice($dp1b, '600.00', '0.00', '16000');

    cdpApply($dp1a, $invoiceA, '300.00')->assertCreated();
    cdpApply($dp2a, $invoiceA, '200.00')->assertCreated();

    cdpApply($dp2b, $invoiceB, '200.00')->assertCreated();
    cdpApply($dp1b, $invoiceB, '300.00')->assertCreated();

    foreach (['down_payment_applied', 'amount_due', 'status'] as $key) {
        expect($invoiceA->fresh()->{$key})->toBe($invoiceB->fresh()->{$key});
    }
    expect($invoiceA->fresh()->down_payment_applied)->toBe('500.00')
        ->and($invoiceA->fresh()->amount_due)->toBe('100.00')
        ->and($invoiceA->fresh()->status)->toBe('partially_paid')
        ->and($dp1a->fresh()->applied_amount)->toBe($dp1b->fresh()->applied_amount)
        ->and($dp2a->fresh()->applied_amount)->toBe($dp2b->fresh()->applied_amount);
});

test('reversing an FX allocation restores balances and mirrors the revenue adjustment line', function () {
    $department = Department::factory()->create();
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '400.00']);
    $invoice = fxCdpInvoice($downPayment, '1000.00', '0.00', '16000', ['department_id' => $department->id]);

    cdpApply($downPayment, $invoice, '400.00', ['application_date' => '2026-06-12'])->assertCreated();
    $allocation = cdpLastAllocation();
    expect(bccomp((string) $allocation->revenue_adjustment_base, '0', 2))->not->toBe(0);

    Carbon::setTestNow('2026-06-16 09:00:00');
    cdpReverse($allocation)->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.applied_amount', '0.00');

    $reversed = $allocation->fresh();
    $originalLines = $reversed->journalEntry->lines()->orderBy('id')->get();
    $reversalLines = $reversed->reversalJournalEntry->lines()->orderBy('id')->get();

    expect($originalLines)->toHaveCount($reversalLines->count());
    foreach ($originalLines as $index => $original) {
        $mirror = $reversalLines[$index];
        expect($mirror->account_id)->toBe($original->account_id)
            ->and((string) $mirror->debit)->toBe((string) $original->credit)
            ->and((string) $mirror->credit)->toBe((string) $original->debit)
            ->and($mirror->branch_id)->toBe($original->branch_id)
            ->and($mirror->department_id)->toBe($original->department_id);
    }

    $revenueLine = $originalLines->first(fn (JournalEntryLine $line): bool => $line->account->type === 'revenue');
    expect($revenueLine)->not->toBeNull()
        ->and($revenueLine->department_id)->toBe($department->id)
        ->and($invoice->fresh()->only(['down_payment_applied', 'amount_due', 'status']))->toBe([
            'down_payment_applied' => '0.00',
            'amount_due' => '1000.00',
            'status' => 'sent',
        ]);
});

test('cross-currency application is still rejected for an FX down payment', function () {
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '1000.00']);
    $invoice = fxCdpInvoice($downPayment, '1000.00', '0.00', '15000', ['currency' => 'IDR', 'exchange_rate' => '1']);

    cdpApply($downPayment, $invoice, '100.00')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.invoice_currency_mismatch');

    expect($downPayment->fresh()->applied_amount)->toBe('0.00')
        ->and(CustomerDownPaymentAllocation::query()->count())->toBe(0);
});

test('revenue adjustment falls back to the first invoice item account when the invoice has no journal', function () {
    $department = Department::factory()->create();
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '1000.00']);
    $invoice = fxCdpInvoice(
        $downPayment,
        '1000.00',
        '0.00',
        '16000',
        ['journal_entry_id' => null, 'department_id' => $department->id],
        postJournal: false,
    );

    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    $journal = cdpLastAllocation()->journalEntry;

    fxCdpAssertBalanced($journal);
    expect(cdpJournalLines($journal))->toBe([
        '21320' => ['15000000.00', '0.00'],
        '11200' => ['0.00', '16000000.00'],
        '41000' => ['1000000.00', '0.00'],
    ]);
    $revenueLine = $journal->lines()->where('account_id', cdpAccount('41000')->id)->sole();
    expect($revenueLine->department_id)->toBe($department->id);
});

function fxCdpState(CustomerDownPayment $downPayment, CustomerInvoice $invoice): array
{
    return [
        $downPayment->fresh()->getAttributes(),
        $invoice->fresh()->getAttributes(),
        CustomerDownPaymentAllocation::query()->count(),
        JournalEntry::query()->count(),
    ];
}

test('an FX application without a journal revenue line or fallback item account is 422 and changes nothing', function () {
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '1000.00']);
    $invoice = CustomerInvoice::factory()->sent()->create([
        'customer_id' => $downPayment->customer_id,
        'company_id' => $downPayment->company_id,
        'branch_id' => $downPayment->branch_id,
        'fiscal_year_id' => $downPayment->fiscal_year_id,
        'invoice_date' => '2026-06-11',
        'due_date' => '2026-07-11',
        'currency' => 'USD',
        'exchange_rate' => '16000',
        'subtotal' => '1000.00',
        'tax_amount' => '0.00',
        'grand_total' => '1000.00',
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'amount_due' => '1000.00',
        'status' => 'sent',
        'journal_entry_id' => null,
    ]);
    $before = fxCdpState($downPayment, $invoice);

    cdpApply($downPayment, $invoice, '500.00')
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.revenue_account_missing');

    expect(fxCdpState($downPayment, $invoice))->toBe($before);
});

test('revenue adjustment is split proportionally across the invoice revenue lines with departments preserved', function () {
    $department = Department::factory()->create();
    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '1000.00']);
    $invoice = fxCdpInvoice(
        $downPayment,
        '1000.00',
        '0.00',
        '16000',
        ['department_id' => $department->id],
        [
            ['account_id' => cdpAccount('41000')->id, 'amount' => '600.00'],
            ['account_id' => cdpAccount('41200')->id, 'amount' => '400.00'],
        ],
    );

    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    $allocation = cdpLastAllocation();
    $journal = $allocation->journalEntry;
    $lines = $journal->lines()->with('account')->get();

    fxCdpAssertBalanced($journal);
    expect((string) $allocation->revenue_adjustment_base)->toBe('1000000.00');

    $rev41000 = $lines->first(fn (JournalEntryLine $line): bool => $line->account->code === '41000' && bccomp((string) $line->debit, '0', 2) > 0);
    $rev41200 = $lines->first(fn (JournalEntryLine $line): bool => $line->account->code === '41200' && bccomp((string) $line->debit, '0', 2) > 0);

    expect($rev41000)->not->toBeNull()
        ->and($rev41200)->not->toBeNull()
        ->and((string) $rev41000->debit)->toBe('600000.00')
        ->and((string) $rev41200->debit)->toBe('400000.00')
        ->and($rev41000->department_id)->toBe($department->id)
        ->and($rev41200->department_id)->toBe($department->id);
});

test('an FX application across branches balances each branch through 1999-IBC', function () {
    $other = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch, [...CDP_PERMISSIONS, 'view_all_branches']));

    $downPayment = cdpConfirmed($this->branch, ['currency' => 'USD', 'exchange_rate' => '15000', 'amount' => '1000.00']);
    $invoice = fxCdpInvoice($downPayment, '1000.00', '0.00', '16000', ['branch_id' => $other->id]);

    cdpApply($downPayment, $invoice, '1000.00')->assertCreated();
    $allocation = cdpLastAllocation();
    $journal = $allocation->journalEntry;

    fxCdpAssertBalanced($journal);
    $lines = $journal->lines()->with('account')->get()
        ->map(fn (JournalEntryLine $line): array => [$line->account->code, $line->branch_id, (string) $line->debit, (string) $line->credit])
        ->all();

    expect($lines)->toEqualCanonicalizing([
        ['21320', $this->branch->id, '15000000.00', '0.00'],
        ['1999-IBC', $this->branch->id, '0.00', '15000000.00'],
        ['1999-IBC', $other->id, '15000000.00', '0.00'],
        ['11200', $other->id, '0.00', '16000000.00'],
        ['41000', $other->id, '1000000.00', '0.00'],
    ]);

    cdpReverse($allocation)->assertOk();

    foreach ([$this->branch->id, $other->id] as $branchId) {
        expect(cdpLedgerBalance('1999-IBC', '2026-06-15', $branchId))->toBe('0.00');
    }
    expect(cdpLedgerBalance('21320', '2026-06-15', $this->branch->id))->toBe('-15000000.00')
        ->and(cdpLedgerBalance('21320', '2026-06-15', $other->id))->toBe('0.00');
});

test('legacy IDR rows with null base columns are treated as their transaction amounts', function () {
    $downPayment = cdpConfirmed($this->branch, ['amount' => '1000000.00']);
    $invoice = cdpInvoice($downPayment, '1000000.00');
    $legacy = CustomerDownPaymentAllocation::factory()->create([
        'customer_down_payment_id' => $downPayment->id,
        'customer_invoice_id' => $invoice->id,
        'company_id' => $downPayment->company_id,
        'application_date' => '2026-06-12',
        'amount' => '200000.00',
        'net_amount' => '200000.00',
        'tax_amount' => '0.00',
        'net_base_amount' => null,
        'tax_base_amount' => null,
        'ar_base_amount' => null,
        'revenue_adjustment_base' => null,
    ]);

    $journal = app(PostCustomerDownPaymentAllocationJournalAction::class)->execute($legacy);

    expect(cdpJournalLines($journal))->toBe([
        '21320' => ['200000.00', '0.00'],
        '11200' => ['0.00', '200000.00'],
    ]);

    // Sisa pool base uang muka mengurangi alokasi lama yang base-nya masih NULL sebesar nilai transaksinya.
    $rest = cdpInvoice($downPayment, '800000.00');
    cdpApply($downPayment, $rest, '800000.00')->assertCreated();
    expect(cdpLastAllocation()->net_base_amount)->toBe('800000.00');
});
