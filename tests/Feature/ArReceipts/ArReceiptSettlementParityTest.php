<?php

use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\PostDatedCheck;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\WithholdingTaxSlip;
use App\Services\Finance\PostDatedCheck\PostDatedCheckService;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('ar-receipts');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array{company: Company, branch: Branch, customer: Customer}
 */
function arSettleWorld(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create(['branch_id' => $branch->id]);

    return ['company' => $company, 'branch' => $branch, 'customer' => $customer];
}

function arSettleUser(Branch $branch): User
{
    $user = cdpUser($branch, [
        'ar_receipt', 'ar_receipt.create', 'ar_receipt.edit', 'ar_receipt.delete',
        'post_dated_check', 'post_dated_check.create', 'post_dated_check.edit',
        'customer_down_payment', 'customer_down_payment.create', 'customer_down_payment.edit',
    ]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

/**
 * Faktur terkirim IDR dengan jurnal AR (Dr 11200 / Cr pendapatan) sebesar grand_total.
 *
 * @param  array<string, mixed>  $overrides
 */
function arSettleInvoice(Branch $branch, Customer $customer, string $grandTotal = '1000000.00', array $overrides = []): CustomerInvoice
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
 * @param  list<array<string, mixed>>  $allocations
 * @param  array<string, mixed>  $overrides
 */
function arSettleReceiptPayload(Branch $branch, Customer $customer, string $total, array $allocations, array $overrides = []): array
{
    return [
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => FiscalYear::query()->where('name', '2026')->value('id'),
        'receipt_date' => '2026-06-05',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => cdpAccount('11110')->id,
        'currency' => 'IDR',
        'total_amount' => $total,
        'status' => 'confirmed',
        'allocations' => $allocations,
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function arSettleCheckPayload(Branch $branch, Customer $customer, string $amount, int $invoiceId, array $overrides = []): array
{
    return [
        'direction' => 'receivable',
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'check_number' => 'CHK-' . fake()->unique()->numerify('######'),
        'issuer_bank_name' => 'Bank Contoh',
        'issue_date' => '2026-06-03',
        'maturity_date' => '2026-07-03',
        'currency_code' => 'IDR',
        'amount' => $amount,
        'allocations' => [
            ['customer_invoice_id' => $invoiceId, 'allocated_amount' => $amount],
        ],
        ...$overrides,
    ];
}

/**
 * @return array{amount_received: string, amount_due: string, withholding_tax_amount: string, status: string}
 */
function arSettleSnapshot(CustomerInvoice $invoice): array
{
    $fresh = $invoice->fresh();

    return [
        'amount_received' => (string) $fresh->amount_received,
        'amount_due' => (string) $fresh->amount_due,
        'withholding_tax_amount' => (string) $fresh->withholding_tax_amount,
        'status' => $fresh->status,
    ];
}

function arSettleSlip(Branch $branch, CustomerInvoice $invoice, string $amount): WithholdingTaxSlip
{
    return WithholdingTaxSlip::factory()->issued()->create([
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'direction' => WithholdingTaxSlip::DIRECTION_RECEIVABLE_CREDIT,
        'customer_invoice_id' => $invoice->id,
        'account_id' => cdpAccount('11500')->id,
        'tax_rule_id' => TaxRule::factory()->withholding()->create(['account_id' => cdpAccount('11500')->id])->id,
        'currency' => 'IDR',
        'tax_exchange_rate' => '1.000000',
        'dpp_amount' => $amount,
        'withholding_amount' => $amount,
        'withholding_amount_idr' => $amount,
        'slip_date' => '2026-06-01',
        'tax_period_month' => 6,
        'tax_period_year' => 2026,
    ]);
}

test('deleting or cancelling a draft receipt leaves posted receipt and check amounts unchanged', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    $slip = arSettleSlip($branch, $invoice, '10000.00');
    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '200000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '200000.00',
        'withholding_amount' => '10000.00',
        'withholding_tax_slip_id' => $slip->id,
    ]]))->assertCreated();

    postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '100000.00', $invoice->id))->assertCreated();

    $invoice = $invoice->fresh();
    expect($invoice->amount_received)->toBe('300000.00')
        ->and($invoice->withholding_tax_amount)->toBe('10000.00')
        ->and($invoice->amount_due)->toBe('690000.00')
        ->and($invoice->status)->toBe('partially_paid');

    $before = arSettleSnapshot($invoice);

    $draftUlid = postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '150000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '150000.00',
    ]], ['status' => 'draft', 'receipt_date' => '2026-06-10']))->assertCreated()->json('data.ulid');

    expect(arSettleSnapshot($invoice))->toBe($before);

    $draft = ArReceipt::query()->where('ulid', $draftUlid)->sole();
    $draftAllocationId = $draft->allocations()->sole()->id;

    deleteJson("/api/ar-receipts/{$draftUlid}")->assertNoContent();

    expect(ArReceipt::query()->whereKey($draft->id)->exists())->toBeFalse()
        ->and(ArReceiptAllocation::query()->whereKey($draftAllocationId)->exists())->toBeFalse()
        ->and(arSettleSnapshot($invoice))->toBe($before);

    $secondDraftUlid = postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '120000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '120000.00',
    ]], ['status' => 'draft', 'receipt_date' => '2026-06-11']))->assertCreated()->json('data.ulid');

    putJson("/api/ar-receipts/{$secondDraftUlid}", ['status' => 'cancelled'])->assertOk();

    expect(arSettleSnapshot($invoice))->toBe($before);
});

test('cancelling a posted receipt recalculates from remaining posted receipts and active checks', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    $firstUlid = postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '200000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '200000.00',
    ]], ['receipt_date' => '2026-06-04']))->assertCreated()->json('data.ulid');

    postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '400000.00', $invoice->id, [
        'issue_date' => '2026-06-06',
    ]))->assertCreated();

    $secondUlid = postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '100000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '100000.00',
    ]], ['receipt_date' => '2026-06-08']))->assertCreated()->json('data.ulid');

    expect($invoice->fresh()->amount_received)->toBe('700000.00');

    deleteJson("/api/ar-receipts/{$secondUlid}")->assertUnprocessable();

    putJson("/api/ar-receipts/{$firstUlid}", ['status' => 'cancelled'])->assertOk();

    expect($invoice->fresh()->amount_received)->toBe('500000.00')
        ->and($invoice->fresh()->amount_due)->toBe('500000.00')
        ->and($invoice->fresh()->status)->toBe('partially_paid');
});

test('check then receipt and receipt then check give the same amount_received and ledger balance', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    $checkUlid = postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '400000.00', $invoice->id, [
        'issue_date' => '2026-06-02',
    ]))->assertCreated()->json('data.ulid');

    expect($invoice->fresh()->amount_received)->toBe('400000.00');

    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '100000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '100000.00',
    ]], ['receipt_date' => '2026-06-04']))->assertCreated();

    expect($invoice->fresh()->amount_received)->toBe('500000.00')
        ->and($invoice->fresh()->amount_due)->toBe('500000.00')
        ->and(cdpLedgerBalance('11200', '2026-06-15'))->toBe('500000.00');

    // Deposit lalu clear setelah receipt tidak mengubah amount_received maupun saldo 11200.
    postJson("/api/post-dated-checks/{$checkUlid}/deposit", [
        'deposited_at' => '2026-06-06',
        'bank_account_id' => cdpAccount('11110')->id,
    ])->assertOk();
    postJson("/api/post-dated-checks/{$checkUlid}/clear", [
        'cleared_date' => '2026-06-07',
        'bank_account_id' => cdpAccount('11110')->id,
    ])->assertOk();

    expect($invoice->fresh()->amount_received)->toBe('500000.00')
        ->and(cdpLedgerBalance('11200', '2026-06-15'))->toBe('500000.00');

    // Urutan terbalik pada faktur kedua: receipt dulu, lalu giro, lalu clear.
    $secondInvoice = arSettleInvoice($branch, $customer);
    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '100000.00', [[
        'customer_invoice_id' => $secondInvoice->id,
        'allocated_amount' => '100000.00',
    ]], ['receipt_date' => '2026-06-04']))->assertCreated();

    $secondCheckUlid = postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '400000.00', $secondInvoice->id, [
        'issue_date' => '2026-06-06',
    ]))->assertCreated()->json('data.ulid');

    expect($secondInvoice->fresh()->amount_received)->toBe('500000.00')
        ->and($secondInvoice->fresh()->amount_due)->toBe('500000.00');

    postJson("/api/post-dated-checks/{$secondCheckUlid}/clear", [
        'cleared_date' => '2026-06-08',
        'bank_account_id' => cdpAccount('11110')->id,
    ])->assertOk();

    expect($secondInvoice->fresh()->amount_received)->toBe('500000.00');
});

test('bouncing a check restores receipt-only amount and a new check can be cleared afterwards', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    $checkUlid = postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '400000.00', $invoice->id, [
        'issue_date' => '2026-06-02',
    ]))->assertCreated()->json('data.ulid');

    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '100000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '100000.00',
    ]], ['receipt_date' => '2026-06-04']))->assertCreated();

    expect($invoice->fresh()->amount_received)->toBe('500000.00');

    postJson("/api/post-dated-checks/{$checkUlid}/bounce", [
        'bounced_date' => '2026-06-10',
        'bounce_reason' => 'Dana tidak cukup',
    ])->assertOk();

    expect($invoice->fresh()->amount_received)->toBe('100000.00')
        ->and($invoice->fresh()->amount_due)->toBe('900000.00')
        ->and(cdpLedgerBalance('11200', '2026-06-15'))->toBe('900000.00');

    // Giro pengganti dapat diterima dan dicairkan; amount_received tetap hasil recompute.
    $replacementUlid = postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '200000.00', $invoice->id, [
        'issue_date' => '2026-06-11',
        'check_number' => 'CHK-REPL-001',
    ]))->assertCreated()->json('data.ulid');

    expect($invoice->fresh()->amount_received)->toBe('300000.00');

    postJson("/api/post-dated-checks/{$replacementUlid}/clear", [
        'cleared_date' => '2026-06-12',
        'bank_account_id' => cdpAccount('11110')->id,
    ])->assertOk();

    expect($invoice->fresh()->amount_received)->toBe('300000.00')
        ->and($invoice->fresh()->amount_due)->toBe('700000.00');
});

test('receipt limit respects remaining invoice balance after checks and down payments', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    $downPayment = cdpConfirmed($branch, [
        'customer_id' => $customer->id,
        'dp_date' => '2026-06-04',
        'amount' => '500000.00',
    ]);
    cdpApply($downPayment, $invoice, '300000.00', ['application_date' => '2026-06-05'])->assertCreated();

    expect($invoice->fresh()->amount_due)->toBe('700000.00');

    // Draft 400.000 dibuat saat sisa setelah DP masih 700.000, sebelum giro diterima.
    $draftUlid = postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '400000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '400000.00',
    ]], ['status' => 'draft', 'receipt_date' => '2026-06-08']))->assertCreated()->json('data.ulid');

    postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '400000.00', $invoice->id, [
        'issue_date' => '2026-06-06',
    ]))->assertCreated();

    expect($invoice->fresh()->amount_received)->toBe('400000.00')
        ->and($invoice->fresh()->down_payment_applied)->toBe('300000.00')
        ->and($invoice->fresh()->amount_due)->toBe('300000.00');

    // Alokasi 400.000 melebihi sisa 300.000 setelah DP 300.000 dan giro 400.000 -> 422 (maxInvoiceAllocation).
    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '400000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '400000.00',
    ]], ['receipt_date' => '2026-06-08']))->assertUnprocessable();

    // Konfirmasi status-only pada draft 400.000 yang sudah tersimpan ditolak 422 (assertWithinOutstanding).
    putJson("/api/ar-receipts/{$draftUlid}", ['status' => 'confirmed'])->assertUnprocessable();

    // Alokasi tepat sebesar sisa 300.000 berhasil dan menggabungkan giro + receipt di amount_received.
    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '300000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '300000.00',
    ]], ['receipt_date' => '2026-06-09']))->assertCreated();

    expect($invoice->fresh()->amount_received)->toBe('700000.00')
        ->and($invoice->fresh()->amount_due)->toBe('0.00')
        ->and($invoice->fresh()->status)->toBe('paid');
});

test('clearing check after receipt refresh uses shared calculation and status transition is consistent', function () {
    ['branch' => $branch, 'customer' => $customer] = arSettleWorld();
    arSettleUser($branch);
    $invoice = arSettleInvoice($branch, $customer);

    postJson('/api/ar-receipts', arSettleReceiptPayload($branch, $customer, '150000.00', [[
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '150000.00',
    ]]))->assertCreated();

    $checkUlid = postJson('/api/post-dated-checks', arSettleCheckPayload($branch, $customer, '250000.00', $invoice->id))->assertCreated()->json('data.ulid');
    $check = PostDatedCheck::query()->where('ulid', $checkUlid)->sole();

    expect($invoice->fresh()->amount_received)->toBe('400000.00');

    app(PostDatedCheckService::class)->clear($check, [
        'cleared_date' => '2026-06-12',
        'bank_account_id' => cdpAccount('11110')->id,
    ]);

    expect($invoice->fresh()->amount_received)->toBe('400000.00')
        ->and($invoice->fresh()->amount_due)->toBe('600000.00');
});
