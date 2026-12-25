<?php

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('ar-aging-report');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{branch: Branch, customer: Customer}
 */
function agingTieWorld(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    $user = cdpUser($branch, [
        'ar_aging_report', 'aging_dashboard',
        'ar_receipt', 'ar_receipt.create', 'ar_receipt.edit',
        'post_dated_check', 'post_dated_check.create', 'post_dated_check.edit',
        'credit_note', 'credit_note.create', 'credit_note.edit',
        'customer_down_payment', 'customer_down_payment.create', 'customer_down_payment.edit',
    ]);
    Sanctum::actingAs($user, ['*']);

    return ['branch' => $branch, 'customer' => $customer];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function agingTieInvoice(Branch $branch, Customer $customer, string $grandTotal = '1000000.00', array $overrides = []): CustomerInvoice
{
    $invoice = CustomerInvoice::factory()->sent()->create([
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'invoice_number' => 'INV-2026-' . fake()->unique()->numerify('######'),
        'invoice_date' => '2026-06-01',
        'due_date' => '2026-12-31',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'subtotal' => $grandTotal,
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => $grandTotal,
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'withholding_tax_amount' => '0.00',
        'down_payment_applied' => '0.00',
        'amount_due' => $grandTotal,
        'status' => 'sent',
        ...$overrides,
    ]);
    $invoice->items()->create([
        'account_id' => cdpAccount('41000')->id,
        'description' => 'Jasa layanan',
        'quantity' => 1,
        'unit_price' => $grandTotal,
        'line_total' => $grandTotal,
    ]);
    app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    return $invoice->fresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function agingTieReceipt(Branch $branch, Customer $customer, string $receiptDate, string $amount, int $invoiceId, array $allocationOverrides = [], array $overrides = []): void
{
    postJson('/api/ar-receipts', [
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'receipt_date' => $receiptDate,
        'payment_method' => 'bank_transfer',
        'bank_account_id' => cdpAccount('11110')->id,
        'currency' => 'IDR',
        'total_amount' => $amount,
        'status' => 'confirmed',
        'allocations' => [[
            'customer_invoice_id' => $invoiceId,
            'allocated_amount' => $amount,
            ...$allocationOverrides,
        ]],
        ...$overrides,
    ])->assertCreated();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function agingTieCheck(Branch $branch, Customer $customer, string $issueDate, string $amount, int $invoiceId, array $overrides = []): string
{
    return postJson('/api/post-dated-checks', [
        'direction' => 'receivable',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'check_number' => 'CHK-' . fake()->unique()->numerify('######'),
        'issuer_bank_name' => 'Bank Contoh',
        'issue_date' => $issueDate,
        'maturity_date' => '2026-07-15',
        'currency_code' => 'IDR',
        'amount' => $amount,
        'allocations' => [
            ['customer_invoice_id' => $invoiceId, 'allocated_amount' => $amount],
        ],
        ...$overrides,
    ])->assertCreated()->json('data.ulid');
}

/**
 * Asserts aging report (original + base), dashboard, and ledger 11200 agree on a date.
 */
function agingTieAssertMatchesLedger(string $asOf): void
{
    $ledger = cdpLedgerBalance('11200', $asOf);

    foreach (['original', 'base'] as $mode) {
        getJson("/api/reports/ar-aging?as_of_date={$asOf}&currency_mode={$mode}")
            ->assertOk()
            ->assertJsonPath('summary.totals.amount_due', $ledger);
    }

    $dashboard = getJson("/api/aging-dashboard?as_of_date={$asOf}")->assertOk();
    expect((float) $dashboard->json('ar_summary.total_outstanding'))->toBe((float) $ledger);
}

test('aging per as_of ties to ledger 11200 for receipts with discount and with slip withholding', function () {
    ['branch' => $branch, 'customer' => $customer] = agingTieWorld();

    $discountInvoice = agingTieInvoice($branch, $customer, '1000000.00');
    agingTieReceipt($branch, $customer, '2026-06-05', '800000.00', $discountInvoice->id, [
        'discount_given' => '20000.00',
    ]);

    $withholdingInvoice = agingTieInvoice($branch, $customer, '1000000.00');
    $slip = WithholdingTaxSlip::factory()->issued()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $withholdingInvoice->id,
        'account_id' => cdpAccount('11500')->id,
        'tax_rule_id' => TaxRule::factory()->withholding()->create(['account_id' => cdpAccount('11500')->id])->id,
        'currency' => 'IDR',
        'tax_exchange_rate' => '1.000000',
        'dpp_amount' => '20000.00',
        'withholding_amount' => '20000.00',
        'withholding_amount_idr' => '20000.00',
        'slip_date' => '2026-06-01',
        'tax_period_month' => 6,
        'tax_period_year' => 2026,
    ]);
    agingTieReceipt($branch, $customer, '2026-06-06', '80000.00', $withholdingInvoice->id, [
        'withholding_amount' => '20000.00',
        'withholding_tax_slip_id' => $slip->id,
    ]);
    agingTieReceipt($branch, $customer, '2026-06-20', '100000.00', $withholdingInvoice->id);

    // Sebelum receipt: hanya faktur (1.000.000 + 1.000.000).
    agingTieAssertMatchesLedger('2026-06-04');
    expect(cdpLedgerBalance('11200', '2026-06-04'))->toBe('2000000.00');

    // Setelah diskon (880.000 sisa -> 180.000) dan PPh (900.000 sisa), sebelum receipt tanggal 20.
    expect(cdpLedgerBalance('11200', '2026-06-10'))->toBe('1080000.00');
    agingTieAssertMatchesLedger('2026-06-10');

    // Sesudah receipt tanggal 20 ikut terhitung.
    expect(cdpLedgerBalance('11200', '2026-06-21'))->toBe('980000.00');
    agingTieAssertMatchesLedger('2026-06-21');

    $rows = getJson('/api/reports/ar-aging?as_of_date=2026-06-10')->assertOk()->json('data');
    $byInvoice = collect($rows)->keyBy(fn (array $row) => $row['customer_invoice']['invoice_number']);
    $discountRow = $byInvoice[$discountInvoice->invoice_number]['amounts'] ?? null;
    $whRow = $byInvoice[$withholdingInvoice->invoice_number]['amounts'] ?? null;

    expect($discountRow['amount_due'] ?? null)->toBe('180000.00')
        ->and($whRow['amount_due'] ?? null)->toBe('900000.00');
});

test('aging per as_of ties to ledger 11200 for applied credit note and down payment apply/reversal', function () {
    ['branch' => $branch, 'customer' => $customer] = agingTieWorld();
    $invoice = agingTieInvoice($branch, $customer, '1000000.00');

    $downPayment = cdpConfirmed($branch, [
        'customer_id' => $customer->id,
        'dp_date' => '2026-06-02',
        'amount' => '500000.00',
    ]);
    cdpApply($downPayment, $invoice, '300000.00', ['application_date' => '2026-06-05'])->assertCreated();

    $creditNote = CreditNote::factory()->confirmed()->create([
        'company_id' => $branch->company_id,
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'customer_invoice_id' => $invoice->id,
        'credit_note_date' => '2026-06-08',
        'subtotal' => '200000.00',
        'tax_amount' => '0.00',
        'grand_total' => '200000.00',
    ]);
    $creditNote->items()->create([
        'account_id' => cdpAccount('41000')->id,
        'description' => 'Potongan penjualan',
        'quantity' => 1,
        'unit_price' => '200000.00',
        'tax_percent' => 0,
        'line_total' => '200000.00',
    ]);
    postJson("/api/credit-notes/{$creditNote->ulid}/apply")->assertOk();

    $allocation = cdpLastAllocation();
    Carbon::setTestNow('2026-06-12 10:00:00');
    cdpReverse($allocation)->assertOk();
    Carbon::setTestNow('2026-06-15 10:00:00');

    foreach ([
        '2026-06-01' => '1000000.00',
        '2026-06-04' => '1000000.00',
        '2026-06-06' => '700000.00',
        '2026-06-08' => '500000.00',
        '2026-06-11' => '500000.00',
        '2026-06-12' => '800000.00',
        '2026-06-13' => '800000.00',
    ] as $asOf => $expected) {
        expect(cdpLedgerBalance('11200', $asOf))->toBe($expected, "ledger 11200 per {$asOf}");
        agingTieAssertMatchesLedger($asOf);
    }
});

test('aging per as_of ties to ledger 11200 for post-dated check then receipt and later bounce', function () {
    ['branch' => $branch, 'customer' => $customer] = agingTieWorld();
    $invoice = agingTieInvoice($branch, $customer, '1000000.00');

    $checkUlid = agingTieCheck($branch, $customer, '2026-06-03', '400000.00', $invoice->id);
    agingTieReceipt($branch, $customer, '2026-06-05', '100000.00', $invoice->id);

    postJson("/api/post-dated-checks/{$checkUlid}/bounce", [
        'bounced_date' => '2026-06-12',
        'bounce_reason' => 'Cek ditolak bank',
    ])->assertOk();

    foreach ([
        '2026-06-02' => '1000000.00',
        '2026-06-03' => '600000.00',
        '2026-06-04' => '600000.00',
        '2026-06-05' => '500000.00',
        '2026-06-11' => '500000.00',
        '2026-06-12' => '900000.00',
        '2026-06-13' => '900000.00',
    ] as $asOf => $expected) {
        expect(cdpLedgerBalance('11200', $asOf))->toBe($expected, "ledger 11200 per {$asOf}");
        agingTieAssertMatchesLedger($asOf);
    }
});
