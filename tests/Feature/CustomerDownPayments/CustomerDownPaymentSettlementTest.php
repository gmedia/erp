<?php

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\Models\ArReceipt;
use App\Models\CreditNote;
use App\Models\CustomerDownPayment;
use App\Models\CustomerInvoice;
use App\Models\Kontrabon;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PortalAccount;
use App\Models\WithholdingTaxSlip;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    Sanctum::actingAs(cdpUser($this->branch, [
        ...CDP_PERMISSIONS,
        'customer_invoice', 'customer_invoice.edit',
        'ar_receipt', 'ar_receipt.create', 'ar_receipt.edit', 'ar_receipt.delete',
        'credit_note', 'credit_note.create', 'credit_note.edit',
        'kontrabon', 'kontrabon.create', 'kontrabon.edit', 'kontrabon.acknowledge',
    ]));
    $this->downPayment = cdpConfirmed($this->branch, ['amount' => '1000000.00']);
    $this->invoice = cdpInvoice($this->downPayment, '1000000.00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @param  array<string, mixed>  $allocation
 */
function cdpReceipt(CustomerInvoice $invoice, string $cash, array $allocation = [], string $status = 'confirmed'): TestResponse
{
    return postJson('/api/ar-receipts', [
        'customer_id' => $invoice->customer_id,
        'branch_id' => $invoice->branch_id,
        'fiscal_year_id' => $invoice->fiscal_year_id,
        'receipt_date' => '2026-06-14',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => cdpAccount('11110')->id,
        'currency' => 'IDR',
        'total_amount' => $cash,
        'status' => $status,
        'allocations' => [['customer_invoice_id' => $invoice->id, 'allocated_amount' => $cash, ...$allocation]],
    ]);
}

/**
 * Satu pelunasan 100.000 dan pembatalannya.
 *
 * @return array{0: Closure(): void, 1: Closure(): void}
 */
function cdpSettlement(string $kind, CustomerDownPayment $downPayment, CustomerInvoice $invoice): array
{
    return match ($kind) {
        'down payment' => [
            fn () => cdpApply($downPayment, $invoice, '100000.00')->assertCreated(),
            fn () => cdpReverse(cdpLastAllocation())->assertOk(),
        ],
        // Kas 70.000 + diskon 10.000 + PPh dipotong 20.000.
        'receipt' => [
            fn () => cdpReceipt($invoice, '70000.00', [
                'discount_given' => '10000.00',
                'withholding_amount' => '20000.00',
                'withholding_tax_slip_id' => WithholdingTaxSlip::factory()->issued()->create([
                    'branch_id' => $invoice->branch_id,
                    'company_id' => $invoice->company_id,
                    'withholding_amount' => '20000.00',
                    'account_id' => cdpAccount('11500')->id,
                ])->id,
            ])->assertCreated(),
            fn () => putJson('/api/ar-receipts/' . ArReceipt::query()->latest('id')->sole()->ulid, ['status' => 'void'])->assertOk(),
        ],
        'credit note' => [
            fn () => postJson('/api/credit-notes', [
                'customer_id' => $invoice->customer_id,
                'customer_invoice_id' => $invoice->id,
                'branch_id' => $invoice->branch_id,
                'fiscal_year_id' => $invoice->fiscal_year_id,
                'credit_note_date' => '2026-06-14',
                'reason' => 'correction',
                'status' => 'applied',
                'items' => [['account_id' => cdpAccount('41000')->id, 'description' => 'Koreksi harga', 'quantity' => 1, 'unit_price' => 100000]],
            ])->assertCreated(),
            fn () => putJson('/api/credit-notes/' . CreditNote::query()->latest('id')->sole()->ulid, ['status' => 'void'])->assertOk(),
        ],
    };
}

/**
 * Instruksi pembayaran online yang masih terbuka, lewat driver tiruan tanpa panggilan keluar.
 */
function cdpPaymentLink(CustomerInvoice $invoice, string $amount): PaymentIntent
{
    $driver = Mockery::mock(PaymentGatewayDriver::class);
    $driver->allows('cancelIntent');
    $driver->allows('createIntent')->andReturn(new GatewayIntentResult(
        providerIntentId: 'instruksi-1',
        presentation: ['va_number' => '8808123456789012'],
    ));
    app(PaymentGatewayManager::class)->extend('tiruan', fn () => $driver);

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $invoice->company_id,
        'driver' => 'tiruan',
        'display_label' => 'Pembayaran Online',
        'is_active' => true,
        'credentials_encrypted' => ['api_key' => 'kunci'],
        'webhook_secret_encrypted' => 'rahasia',
        'supported_channels' => ['virtual_account' => ['BCA' => []]],
        'clearing_account_id' => cdpAccount('11110')->id,
        'settlement_bank_account_id' => cdpAccount('11110')->id,
        'fee_expense_account_id' => cdpAccount('11110')->id,
    ]);

    return PaymentIntent::query()->create([
        'company_id' => $invoice->company_id,
        'branch_id' => $invoice->branch_id,
        'payment_gateway_config_id' => $config->id,
        'customer_id' => $invoice->customer_id,
        'customer_invoice_id' => $invoice->id,
        'merchant_reference' => 'PI-' . Str::ulid(),
        'idempotency_key' => (string) Str::ulid(),
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'requested_amount' => $amount,
        'customer_surcharge_amount' => '0.00',
        'status' => PaymentIntent::STATUS_AWAITING_PAYMENT,
        'expires_at' => now()->addDay(),
    ]);
}

function cdpExpectBalance(CustomerInvoice $invoice, string $balance, string $status): void
{
    $stored = $invoice->fresh();

    expect($stored->amount_due)->toBe($balance)
        ->and($stored->balance())->toBe($balance)
        ->and($stored->status)->toBe($status)
        ->and(cdpLedgerBalance('11200', '2026-06-15'))->toBe($balance);
}

test('down payment, receipt, and credit note settle one invoice in any order, and each can be undone', function (array $order) {
    $undo = [];

    foreach ($order as $index => $kind) {
        [$settle, $undo[$kind]] = cdpSettlement($kind, $this->downPayment, $this->invoice);
        $settle();
        cdpExpectBalance($this->invoice, bcsub('1000000.00', bcmul((string) ($index + 1), '100000', 2), 2), 'partially_paid');
    }

    // Dibatalkan dengan urutan yang sama, jadi setiap pembatalan masih bersama pelunasan jenis lain.
    foreach ($order as $index => $kind) {
        $undo[$kind]();
        cdpExpectBalance($this->invoice, bcadd('700000.00', bcmul((string) ($index + 1), '100000', 2), 2), $index === 2 ? 'sent' : 'partially_paid');
    }

    expect($this->invoice->fresh()->only(['amount_received', 'credit_note_amount', 'withholding_tax_amount', 'down_payment_applied']))->toBe([
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'withholding_tax_amount' => '0.00',
        'down_payment_applied' => '0.00',
    ]);
})->with([
    'down payment first' => [['down payment', 'receipt', 'credit note']],
    'receipt first' => [['receipt', 'credit note', 'down payment']],
    'credit note first' => [['credit note', 'down payment', 'receipt']],
]);

test('a receipt cannot take the part of the invoice a down payment has settled', function () {
    cdpReceipt($this->invoice, '1000000.00', status: 'draft')->assertCreated();
    $draft = ArReceipt::query()->sole();
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();

    cdpReceipt($this->invoice, '600000.01')->assertUnprocessable();
    putJson("/api/ar-receipts/{$draft->ulid}", ['status' => 'confirmed'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('allocations');
    cdpReceipt($this->invoice, '600000.00')->assertCreated();

    cdpExpectBalance($this->invoice, '0.00', 'paid');
});

test('reversing a down payment on a paid invoice reopens only its own part', function () {
    cdpReceipt($this->invoice, '600000.00')->assertCreated();
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    cdpExpectBalance($this->invoice, '0.00', 'paid');

    cdpReverse(cdpLastAllocation())->assertOk();

    cdpExpectBalance($this->invoice, '400000.00', 'partially_paid');
});

test('reversing works on an overdue invoice and keeps it overdue', function () {
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    putJson("/api/customer-invoices/{$this->invoice->ulid}", ['status' => 'overdue'])->assertOk();

    cdpReverse(cdpLastAllocation())->assertOk();

    cdpExpectBalance($this->invoice, '1000000.00', 'overdue');
});

test('a paid invoice past its due date becomes overdue again after the reversal', function () {
    cdpApply($this->downPayment, $this->invoice, '1000000.00')->assertCreated();
    Carbon::setTestNow('2026-07-20 09:00:00');

    cdpReverse(cdpLastAllocation())->assertOk();

    expect($this->invoice->fresh()->status)->toBe('overdue');
});

test('deleting a draft receipt keeps the applied down payment', function () {
    cdpReceipt($this->invoice, '300000.00', status: 'draft')->assertCreated();
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();

    deleteJson('/api/ar-receipts/' . ArReceipt::query()->sole()->ulid)->assertNoContent();

    cdpExpectBalance($this->invoice, '600000.00', 'partially_paid');
});

test('an invoice with an active down payment cannot be cancelled until the application is reversed', function (string $target) {
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    $url = "/api/customer-invoices/{$this->invoice->ulid}";

    // Dibayar sebagian: transisinya sendiri sudah ditolak. Jatuh tempo: ditolak karena uang mukanya.
    putJson($url, ['status' => $target])->assertUnprocessable()->assertJsonValidationErrors('status');
    putJson($url, ['status' => 'overdue'])->assertOk();
    putJson($url, ['status' => $target])
        ->assertUnprocessable()
        ->assertJsonPath('errors.status.0', __('customer_down_payment.invoice_has_active_allocation'));

    cdpExpectBalance($this->invoice, '600000.00', 'overdue');

    cdpReverse(cdpLastAllocation())->assertOk();
    putJson($url, ['status' => $target])->assertOk()->assertJsonPath('data.status', $target);
    expect(cdpLedgerBalance('11200', '2026-06-15'))->toBe('0.00');
})->with(['cancelled', 'void']);

test('a down payment can be voided only after all its applications are reversed', function () {
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    $url = "/api/customer-down-payments/{$this->downPayment->ulid}/void";

    postJson($url, ['void_reason' => 'Pesanan batal'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.already_applied');

    cdpReverse(cdpLastAllocation())->assertOk();
    postJson($url, ['void_reason' => 'Pesanan batal'])->assertOk()->assertJsonPath('data.status', 'void');
    expect(cdpLedgerBalance('21320', '2026-06-15'))->toBe('0.00');
});

test('a down payment settles a kontrabon document like a receipt does', function () {
    $kontrabon = fn (): string => postJson('/api/kontrabons', [
        'type' => 'receivable',
        'branch_id' => $this->invoice->branch_id,
        'customer_id' => $this->invoice->customer_id,
        'items' => [['customer_invoice_id' => $this->invoice->id]],
    ])->assertCreated()->json('data.ulid');
    $acknowledge = fn (string $ulid) => postJson("/api/kontrabons/{$ulid}/acknowledge", [
        'receipt_date' => '2026-06-15',
        'agreed_due_date' => '2026-07-31',
        'recipient_name' => 'Siti Rahmawati',
    ])->assertOk();

    $ulid = $kontrabon();
    $acknowledge($ulid);
    Carbon::setTestNow('2026-06-16 10:00:00');
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    postJson("/api/kontrabons/{$ulid}/cancel")->assertUnprocessable()->assertJsonPath('error_code', 'kontrabon.document_settled');

    cdpReverse(cdpLastAllocation())->assertOk();
    postJson("/api/kontrabons/{$ulid}/cancel")->assertOk();

    $ulid = $kontrabon();
    $acknowledge($ulid);
    cdpApply($this->downPayment, $this->invoice, '1000000.00')->assertCreated();
    expect(Kontrabon::query()->where('ulid', $ulid)->sole()->status)->toBe('completed');
});

test('the customer portal and its payment link use the balance after the down payment', function () {
    $company = $this->branch->company;
    $company->update(['portal_enabled' => true]);
    $account = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $this->invoice->customer_id,
        'name' => 'Siti Rahmawati',
        'email' => 'siti.rahmawati@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);
    $open = cdpPaymentLink($this->invoice, '1000000.00');

    // Terbayar sebagian: instruksi lama tetap terbuka, sama seperti pada penerimaan AR.
    cdpApply($this->downPayment, $this->invoice, '400000.00')->assertCreated();
    expect($open->fresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);

    $token = postJson('/api/portal/v1/auth/login', [
        'company_code' => $company->code,
        'email' => $account->email,
        'password' => 'password',
    ])->assertOk()->json('access_token');
    $headers = ['Authorization' => "Bearer {$token}"];
    // Lepas pengguna internal dari actingAs(), supaya token portal yang dipakai.
    $this->app['auth']->forgetGuards();

    getJson('/api/portal/v1/customer/summary', $headers)->assertOk()->assertJsonPath('data.total_outstanding_amount', '600000.00');
    getJson("/api/portal/v1/customer/invoices/{$this->invoice->ulid}", $headers)
        ->assertOk()
        ->assertJsonPath('data.down_payment_applied', '400000.00')
        ->assertJsonPath('data.amount_due', '600000.00')
        ->assertJsonPath('data.outstanding_amount', '600000.00');
    postJson("/api/portal/v1/customer/invoices/{$this->invoice->ulid}/pay", [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
    ], $headers)->assertCreated();

    $new = PaymentIntent::query()->latest('id')->firstOrFail();
    expect($new->requested_amount)->toBe('600000.00')
        ->and($open->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED);
});

test('an open payment link is cancelled when the down payment settles the whole invoice', function () {
    $intent = cdpPaymentLink($this->invoice, '1000000.00');

    cdpApply($this->downPayment, $this->invoice, '1000000.00')->assertCreated();

    expect($intent->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED);
});
