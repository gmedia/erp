<?php

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerInvoiceItem;
use App\Models\DeliveryOrder;
use App\Models\FiscalYear;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PortalAccount;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Supplier;
use App\Models\TaxInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('portal');

/**
 * Driver tiruan tanpa merek penyedia: hanya mengembalikan instruksi VA/QRIS.
 */
function customerPortalFakeDriver(): PaymentGatewayDriver
{
    return new class implements PaymentGatewayDriver
    {
        public int $createCalls = 0;

        public function driverKey(): string
        {
            return 'portal_fake';
        }

        public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
        {
            $this->createCalls++;

            $presentation = $input->channelCategory === 'qris'
                ? ['qr_string' => '00020101021226670016COM.EXAMPLE.WWW0118' . $input->merchantReference]
                : ['va_number' => '8808123456789012'];

            return new GatewayIntentResult(
                providerIntentId: 'provider-' . $input->merchantReference,
                presentation: $presentation,
            );
        }

        public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void
        {
            // Tidak dipakai pada test portal.
        }

        public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
        {
            return new GatewayStatusInquiryResult(GatewayStatusInquiryResult::STATUS_PENDING);
        }

        public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
        {
            throw new LogicException('Webhook tidak dipakai pada test portal.');
        }
    };
}

/**
 * @return array{company: Company, branch: Branch, customer: Customer, account: PortalAccount, fiscal_year: FiscalYear, warehouse: Warehouse}
 */
function customerPortalWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'PT Pelanggan Utama',
        'status' => 'active',
    ]);

    $account = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'supplier_id' => null,
        'name' => 'Siti Rahmawati',
        'email' => 'portal-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $company->update(['portal_enabled' => true]);

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => $customer,
        'account' => $account,
        'fiscal_year' => FiscalYear::factory()->create(),
        'warehouse' => Warehouse::factory()->create(['branch_id' => $branch->id]),
    ];
}

/**
 * @param  array{company: Company, account: PortalAccount}  $world
 */
function customerPortalToken(array $world): string
{
    return postJson('/api/portal/v1/auth/login', [
        'company_code' => $world['company']->code,
        'email' => $world['account']->email,
        'password' => 'password',
    ])->assertOk()->json('access_token');
}

/**
 * @return array<string, string>
 */
function customerPortalHeaders(string $token): array
{
    return ['Authorization' => 'Bearer ' . $token];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerPortalInvoice(array $world, array $overrides = []): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'customer_id' => $world['customer']->id,
        'invoice_number' => 'INV-' . strtoupper(Str::random(8)),
        'invoice_date' => now()->subDays(3)->toDateString(),
        'due_date' => now()->addDays(14)->toDateString(),
        'currency' => 'IDR',
        'subtotal' => '1000000.00',
        'tax_amount' => '110000.00',
        'discount_amount' => '0.00',
        'grand_total' => '1110000.00',
        'amount_received' => '0.00',
        'credit_note_amount' => '0.00',
        'amount_due' => '1110000.00',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerPortalOrder(array $world, array $overrides = []): SalesOrder
{
    return SalesOrder::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'customer_id' => $world['customer']->id,
        'default_warehouse_id' => $world['warehouse']->id,
        'order_number' => 'SO-' . strtoupper(Str::random(8)),
        'order_date' => now()->subDays(2)->toDateString(),
        'expected_delivery_date' => now()->addDays(5)->toDateString(),
        'status' => SalesOrder::STATUS_CONFIRMED,
        'currency' => 'IDR',
        'subtotal' => '2000000.00',
        'discount_amount' => '0.00',
        'tax_amount' => '0.00',
        'grand_total' => '2000000.00',
        'billed_amount' => '500000.00',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerPortalDelivery(array $world, SalesOrder $order, array $overrides = []): DeliveryOrder
{
    return DeliveryOrder::query()->create([
        'ulid' => (string) Str::ulid(),
        'delivery_number' => 'DO-' . strtoupper(Str::random(8)),
        'sales_order_id' => $order->id,
        'customer_id' => $order->customer_id,
        'branch_id' => $order->branch_id,
        'warehouse_id' => $world['warehouse']->id,
        'company_id' => $world['company']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'delivery_date' => now()->toDateString(),
        'status' => DeliveryOrder::STATUS_DISPATCHED,
        'dispatched_at' => now(),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerPortalReceipt(array $world, array $overrides = []): ArReceipt
{
    return ArReceipt::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'customer_id' => $world['customer']->id,
        'receipt_number' => 'RCP-' . strtoupper(Str::random(8)),
        'receipt_date' => now()->toDateString(),
        'currency' => 'IDR',
        'total_amount' => '500000.00',
        'total_allocated' => '500000.00',
        'total_unallocated' => '0.00',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function customerPortalGatewayConfig(Company $company, array $overrides = []): PaymentGatewayConfig
{
    $version = CoaVersion::factory()->create();
    $account = fn (string $code): Account => Account::factory()->create([
        'coa_version_id' => $version->id,
        'code' => $code,
    ]);

    return PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => 'portal_fake',
        'display_label' => 'Pembayaran Online',
        'is_active' => true,
        'is_sandbox' => true,
        'credentials_encrypted' => ['api_key' => 'kredensial-uji'],
        'webhook_secret_encrypted' => 'rahasia-webhook-uji',
        'supported_channels' => [
            'virtual_account' => ['BCA' => ['flat_fee' => '0', 'percent_fee' => '0']],
            'qris' => ['QRIS' => []],
        ],
        'clearing_account_id' => $account('CLR-PORTAL')->id,
        'settlement_bank_account_id' => $account('BNK-PORTAL')->id,
        'fee_expense_account_id' => $account('FEE-PORTAL')->id,
        ...$overrides,
    ]);
}

function customerPortalRegisterDriver(): PaymentGatewayDriver
{
    $driver = customerPortalFakeDriver();
    app(PaymentGatewayManager::class)->extend('portal_fake', fn () => $driver);

    return $driver;
}

/**
 * Pelanggan lain pada perusahaan yang sama (anti-IDOR same-tenant).
 *
 * @return array{company: Company, branch: Branch, customer: Customer, fiscal_year: FiscalYear, warehouse: Warehouse}
 */
function customerPortalSibling(array $world): array
{
    $customer = Customer::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'name' => 'PT Pelanggan Sama Perusahaan',
    ]);

    return [
        'company' => $world['company'],
        'branch' => $world['branch'],
        'customer' => $customer,
        'fiscal_year' => $world['fiscal_year'],
        'warehouse' => $world['warehouse'],
    ];
}

test('ringkasan pelanggan menghitung hanya dokumen miliknya dengan BCMath', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);

    customerPortalInvoice($world);
    customerPortalInvoice($world, [
        'status' => 'overdue',
        'grand_total' => '500000.00',
        'amount_due' => '500000.00',
        'due_date' => now()->subDays(5)->toDateString(),
    ]);
    customerPortalInvoice($world, [
        'status' => 'paid',
        'grand_total' => '700000.00',
        'amount_received' => '700000.00',
        'amount_due' => '0.00',
    ]);
    customerPortalInvoice($world, [
        'status' => 'draft',
        'grand_total' => '990000.00',
        'amount_due' => '0.00',
    ]);

    $sibling = customerPortalSibling($world);
    customerPortalInvoice($sibling, [
        'grand_total' => '8888888.00',
        'amount_due' => '8888888.00',
    ]);

    $crossTenant = customerPortalWorld();
    customerPortalInvoice($crossTenant, [
        'grand_total' => '7777777.00',
        'amount_due' => '7777777.00',
    ]);

    customerPortalReceipt($world);
    customerPortalReceipt($world, ['status' => 'draft', 'receipt_date' => now()->toDateString()]);
    customerPortalReceipt($sibling);

    customerPortalOrder($world);
    customerPortalOrder($world, ['status' => SalesOrder::STATUS_DRAFT]);
    customerPortalOrder($sibling);

    getJson('/api/portal/v1/customer/summary', customerPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.customer.id', $world['customer']->id)
        ->assertJsonPath('data.customer.ulid', $world['customer']->ulid)
        ->assertJsonPath('data.open_invoices_count', 2)
        ->assertJsonPath('data.total_outstanding_amount', '1610000.00')
        ->assertJsonPath('data.overdue_amount', '500000.00')
        ->assertJsonPath('data.active_sales_orders_count', 1)
        ->assertJsonPath('data.recent_receipts_count', 1)
        ->assertJsonPath('data.payment_gateway_available', false);
});

test('ringkasan menandai gateway aktif yang driver-nya terdaftar', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    customerPortalGatewayConfig($world['company']);
    customerPortalRegisterDriver();

    getJson('/api/portal/v1/customer/summary', customerPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.payment_gateway_available', true);
});

test('kanal pembayaran portal hanya dari konfigurasi aktif perusahaan sendiri', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    customerPortalGatewayConfig($world['company']);
    customerPortalRegisterDriver();

    $foreign = customerPortalWorld();
    customerPortalGatewayConfig($foreign['company'], [
        'supported_channels' => [
            'virtual_account' => ['BNI' => []],
            'qris' => [],
        ],
    ]);

    customerPortalGatewayConfig($world['company'], [
        'driver' => 'portal_fake_inactive',
        'is_active' => false,
        'supported_channels' => [
            'virtual_account' => ['BRI' => []],
            'qris' => [],
        ],
    ]);

    getJson('/api/portal/v1/customer/payment-channels', customerPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.virtual_account', ['BCA'])
        ->assertJsonPath('data.qris', ['QRIS'])
        ->assertJsonPath('data.sandbox', true)
        ->assertJsonPath('data.categories', ['virtual_account', 'qris']);
});

test('kanal pembayaran portal kosong saat tidak ada gateway aktif', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);

    getJson('/api/portal/v1/customer/payment-channels', customerPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.virtual_account', [])
        ->assertJsonPath('data.qris', [])
        ->assertJsonPath('data.sandbox', false);
});

test('daftar dan detail faktur pelanggan tidak membocorkan draf maupun faktur pelanggan lain', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $invoice = customerPortalInvoice($world);
    customerPortalInvoice($world, [
        'status' => 'paid',
        'grand_total' => '400000.00',
        'amount_received' => '400000.00',
        'amount_due' => '0.00',
    ]);
    $draft = customerPortalInvoice($world, ['status' => 'draft', 'amount_due' => '0.00']);

    $sibling = customerPortalSibling($world);
    $siblingInvoice = customerPortalInvoice($sibling);

    CustomerInvoiceItem::factory()->create([
        'customer_invoice_id' => $invoice->id,
        'description' => 'Lisensi perangkat lunak',
        'quantity' => '2.00',
        'unit_price' => '500000.00',
        'discount_percent' => '0.00',
        'tax_percent' => '11.00',
        'line_total' => '1110000.00',
    ]);

    TaxInvoice::factory()->ready()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'status' => TaxInvoice::STATUS_EXPORTED,
    ]);
    TaxInvoice::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'status' => TaxInvoice::STATUS_DRAFT,
    ]);

    getJson('/api/portal/v1/customer/invoices', $headers)
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonMissing(['ulid' => $draft->ulid])
        ->assertJsonMissing(['ulid' => $siblingInvoice->ulid]);

    getJson('/api/portal/v1/customer/invoices/' . $invoice->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.ulid', $invoice->ulid)
        ->assertJsonPath('data.invoice_number', $invoice->invoice_number)
        ->assertJsonPath('data.outstanding_amount', '1110000.00')
        ->assertJsonCount(1, 'data.items')
        ->assertJsonPath('data.items.0.tax_amount', '110000.00')
        ->assertJsonCount(1, 'data.tax_invoices')
        ->assertJsonPath('data.tax_invoices.0.status', TaxInvoice::STATUS_EXPORTED)
        ->assertJsonCount(0, 'data.active_payment_intents');

    getJson('/api/portal/v1/customer/invoices/' . $draft->ulid, $headers)->assertStatus(404);
    getJson('/api/portal/v1/customer/invoices/' . $invoice->id, $headers)->assertStatus(404);
});

test('faktur lunas menampilkan sisa tagihan nol', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $paid = customerPortalInvoice($world, [
        'status' => 'paid',
        'grand_total' => '250000.00',
        'amount_received' => '250000.00',
        'amount_due' => '0.00',
    ]);

    getJson('/api/portal/v1/customer/invoices/' . $paid->ulid, customerPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.outstanding_amount', '0.00')
        ->assertJsonPath('data.is_overdue', false);
});

test('faktur pajak hanya menampilkan dokumen terbit milik faktur pelanggan', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $invoice = customerPortalInvoice($world);
    $taxInvoice = TaxInvoice::factory()->ready()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $invoice->id,
        'tax_invoice_number' => '010-26.00000001',
    ]);

    getJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/tax-invoice', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.tax_invoice_number', $taxInvoice->tax_invoice_number)
        ->assertJsonPath('data.0.status', TaxInvoice::STATUS_READY_TO_EXPORT)
        ->assertJsonPath('data.0.dpp_idr', bcadd((string) $taxInvoice->dpp_idr, '0', 2));

    $draftOnly = customerPortalInvoice($world);
    TaxInvoice::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $draftOnly->id,
        'status' => TaxInvoice::STATUS_DRAFT,
    ]);

    getJson('/api/portal/v1/customer/invoices/' . $draftOnly->ulid . '/tax-invoice', $headers)
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'portal.tax_invoice_not_available');
});

test('pelacakan pesanan menampilkan status pengiriman milik pelanggan', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $order = customerPortalOrder($world);
    SalesOrderItem::factory()->create([
        'sales_order_id' => $order->id,
        'warehouse_id' => $world['warehouse']->id,
        'quantity' => '4.00',
        'unit_price' => '500000.00',
        'line_total' => '2000000.00',
    ]);

    $dispatched = customerPortalDelivery($world, $order);
    $delivered = customerPortalDelivery($world, $order, [
        'status' => DeliveryOrder::STATUS_DELIVERED,
        'delivery_date' => now()->toDateString(),
        'dispatched_at' => now()->subDay(),
    ]);

    $draftOrder = customerPortalOrder($world, ['status' => SalesOrder::STATUS_DRAFT]);
    $sibling = customerPortalSibling($world);
    $siblingOrder = customerPortalOrder($sibling);

    getJson('/api/portal/v1/customer/orders', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $order->ulid)
        ->assertJsonCount(2, 'data.0.deliveries')
        ->assertJsonMissing(['ulid' => $draftOrder->ulid])
        ->assertJsonMissing(['ulid' => $siblingOrder->ulid]);

    getJson('/api/portal/v1/customer/orders/' . $order->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.ulid', $order->ulid)
        ->assertJsonPath('data.unbilled_amount', '1500000.00')
        ->assertJsonCount(1, 'data.items')
        ->assertJsonCount(2, 'data.deliveries')
        ->assertJsonPath('data.deliveries.0.ulid', $dispatched->ulid)
        ->assertJsonPath('data.deliveries.1.ulid', $delivered->ulid)
        ->assertJsonPath('data.deliveries.1.status', DeliveryOrder::STATUS_DELIVERED)
        ->assertJsonPath('data.deliveries.1.delivered_at', $delivered->delivery_date->toDateString());

    getJson('/api/portal/v1/customer/orders/' . $draftOrder->ulid, $headers)->assertStatus(404);
});

test('riwayat penerimaan piutang hanya menampilkan dokumen final milik pelanggan', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $invoice = customerPortalInvoice($world);
    $receipt = customerPortalReceipt($world);
    ArReceiptAllocation::query()->create([
        'ar_receipt_id' => $receipt->id,
        'customer_invoice_id' => $invoice->id,
        'allocated_amount' => '500000.00',
        'discount_given' => '0.00',
        'withholding_amount' => '0.00',
    ]);

    $draftReceipt = customerPortalReceipt($world, ['status' => 'draft']);
    $sibling = customerPortalSibling($world);
    $siblingReceipt = customerPortalReceipt($sibling);

    getJson('/api/portal/v1/customer/receipts', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $receipt->ulid)
        ->assertJsonMissing(['ulid' => $draftReceipt->ulid])
        ->assertJsonMissing(['ulid' => $siblingReceipt->ulid]);

    getJson('/api/portal/v1/customer/receipts/' . $receipt->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.ulid', $receipt->ulid)
        ->assertJsonCount(1, 'data.allocations')
        ->assertJsonPath('data.allocations.0.customer_invoice_ulid', $invoice->ulid)
        ->assertJsonPath('data.allocations.0.allocated_amount', '500000.00');

    getJson('/api/portal/v1/customer/receipts/' . $draftReceipt->ulid, $headers)->assertStatus(404);
});

test('pembayaran online VA/QRIS idempoten dan tercatat atas nama pelanggan portal', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    customerPortalGatewayConfig($world['company']);
    customerPortalRegisterDriver();
    $invoice = customerPortalInvoice($world);

    $first = postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'idempotency_key' => 'portal-va-key-0001',
    ], $headers)->assertCreated()
        ->assertJsonPath('data.channel_category', 'virtual_account')
        ->assertJsonPath('data.channel_code', 'BCA')
        ->assertJsonPath('data.status', PaymentIntent::STATUS_AWAITING_PAYMENT)
        ->assertJsonPath('data.requested_amount', '1110000.00')
        ->assertJsonPath('data.presentation_payload.va_number', '8808123456789012')
        ->assertJsonPath('reused', false);

    $intentUlid = $first->json('data.ulid');

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'idempotency_key' => 'portal-va-key-0001',
    ], $headers)->assertOk()
        ->assertJsonPath('data.ulid', $intentUlid)
        ->assertJsonPath('reused', true);

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'qris',
        'channel_code' => 'QRIS',
    ], $headers)->assertCreated()
        ->assertJsonPath('data.channel_category', 'qris')
        ->assertJsonPath('data.presentation_payload.qr_string', fn (string $value): bool => str_starts_with($value, '000201'));

    $intents = PaymentIntent::query()->where('customer_invoice_id', $invoice->id)->orderBy('id')->get();

    expect($intents)->toHaveCount(2)
        ->and($intents->every(fn (PaymentIntent $intent): bool => (int) $intent->company_id === $world['company']->id
            && (int) $intent->customer_id === $world['customer']->id
            && $intent->created_by === null))->toBeTrue();

    $vaIntent = $intents->firstWhere('channel_category', 'virtual_account');
    $qrisIntent = $intents->firstWhere('channel_category', 'qris');

    expect($vaIntent->status)->toBe(PaymentIntent::STATUS_CANCELLED)
        ->and($qrisIntent->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);

    getJson('/api/portal/v1/customer/invoices/' . $invoice->ulid, $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data.active_payment_intents')
        ->assertJsonPath('data.active_payment_intents.0.channel_category', 'qris');

    // Idempotency key yang sudah terikat ke kanal lain adalah konflik eksplisit (422).
    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'qris',
        'channel_code' => 'QRIS',
        'idempotency_key' => 'portal-va-key-0001',
    ], $headers)->assertStatus(422)
        ->assertJsonPath('error_code', 'payment_gateway.idempotency_key_conflict');
});

test('pembayaran online tanpa gateway aktif menjawab 422 bersih', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);
    $invoice = customerPortalInvoice($world);

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
    ], $headers)->assertStatus(422)
        ->assertJsonPath('error_code', 'portal.payment_gateway_unavailable');

    $inactive = customerPortalGatewayConfig($world['company'], ['is_active' => false]);

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
    ], $headers)->assertStatus(422)
        ->assertJsonPath('error_code', 'portal.payment_gateway_unavailable');

    // Konfigurasi aktif dengan driver yang tidak terdaftar di manager juga tidak bisa dipakai.
    $inactive->update(['is_active' => true]);

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
    ], $headers)->assertStatus(422)
        ->assertJsonPath('error_code', 'portal.payment_gateway_unavailable');
});

test('token staf internal ditolak 403 di endpoint pelanggan', function () {
    $world = customerPortalWorld();
    $staff = User::factory()->create();
    $pat = $staff->createToken('internal', ['*']);

    getJson('/api/portal/v1/customer/summary', customerPortalHeaders($pat->plainTextToken))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.external_account_required');
});

test('faktur yang tidak bisa dibayar menjawab 422 sebelum menyentuh gateway', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $invoices = [
        customerPortalInvoice($world, [
            'status' => 'paid',
            'grand_total' => '1110000.00',
            'amount_received' => '1110000.00',
            'amount_due' => '0.00',
        ]),
        customerPortalInvoice($world, ['status' => 'draft', 'amount_due' => '0.00']),
        customerPortalInvoice($world, ['status' => 'cancelled', 'amount_due' => '0.00']),
        customerPortalInvoice($world, ['status' => 'void', 'amount_due' => '0.00']),
    ];

    foreach ($invoices as $invoice) {
        postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
            'channel_category' => 'virtual_account',
            'channel_code' => 'BCA',
        ], $headers)->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.invoice_not_payable');
    }

    expect(PaymentIntent::query()->count())->toBe(0);
});

test('PPh 23 withholding mengurangi sisa tagihan ringkasan dan detail faktur', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $invoice = customerPortalInvoice($world, [
        'grand_total' => '1110000.00',
        'withholding_tax_amount' => '20000.00',
        'amount_due' => '1090000.00',
    ]);

    getJson('/api/portal/v1/customer/summary', $headers)
        ->assertOk()
        ->assertJsonPath('data.total_outstanding_amount', '1090000.00');

    getJson('/api/portal/v1/customer/invoices/' . $invoice->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.outstanding_amount', '1090000.00')
        ->assertJsonPath('data.withholding_tax_amount', '20000.00');
});

test('surat jalan draf dan batal tidak bocor ke pelacakan pesanan', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    $order = customerPortalOrder($world);
    $dispatched = customerPortalDelivery($world, $order);
    $draftDelivery = customerPortalDelivery($world, $order, ['status' => DeliveryOrder::STATUS_DRAFT]);
    $cancelledDelivery = customerPortalDelivery($world, $order, ['status' => DeliveryOrder::STATUS_CANCELLED]);

    getJson('/api/portal/v1/customer/orders', $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonCount(1, 'data.0.deliveries')
        ->assertJsonPath('data.0.deliveries.0.ulid', $dispatched->ulid)
        ->assertJsonMissing(['ulid' => $draftDelivery->ulid])
        ->assertJsonMissing(['ulid' => $cancelledDelivery->ulid]);

    getJson('/api/portal/v1/customer/orders/' . $order->ulid, $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data.deliveries')
        ->assertJsonMissing(['ulid' => $draftDelivery->ulid])
        ->assertJsonMissing(['ulid' => $cancelledDelivery->ulid]);

    $cancelledOrder = customerPortalOrder($world, ['status' => SalesOrder::STATUS_CANCELLED]);

    getJson('/api/portal/v1/customer/orders/' . $cancelledOrder->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.unbilled_amount', '0.00');

    // Selesai dengan sebagian barang diretur sebelum ditagih: sisanya tidak akan pernah ditagih.
    $completedOrder = customerPortalOrder($world, [
        'status' => SalesOrder::STATUS_COMPLETED,
        'grand_total' => '1000000.00',
        'billed_amount' => '600000.00',
    ]);

    getJson('/api/portal/v1/customer/orders/' . $completedOrder->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.unbilled_amount', '0.00');
});

test('anti-IDOR: ULID pelanggan lain pada perusahaan sama dan lintas perusahaan selalu 404', function () {
    $world = customerPortalWorld();
    $token = customerPortalToken($world);
    $headers = customerPortalHeaders($token);

    customerPortalGatewayConfig($world['company']);
    customerPortalRegisterDriver();

    $sibling = customerPortalSibling($world);
    $siblingInvoice = customerPortalInvoice($sibling);
    TaxInvoice::factory()->ready()->create([
        'company_id' => $sibling['company']->id,
        'branch_id' => $sibling['branch']->id,
        'source_type' => CustomerInvoice::class,
        'source_id' => $siblingInvoice->id,
    ]);
    $siblingOrder = customerPortalOrder($sibling);
    $siblingReceipt = customerPortalReceipt($sibling);

    $crossTenant = customerPortalWorld();
    $crossInvoice = customerPortalInvoice($crossTenant);
    $crossOrder = customerPortalOrder($crossTenant);
    $crossReceipt = customerPortalReceipt($crossTenant);

    $targets = [
        [$siblingInvoice->ulid, $crossInvoice->ulid],
        [$siblingOrder->ulid, $crossOrder->ulid],
        [$siblingReceipt->ulid, $crossReceipt->ulid],
    ];

    foreach ($targets[0] as $invoiceUlid) {
        getJson('/api/portal/v1/customer/invoices/' . $invoiceUlid, $headers)
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'portal.resource_not_found');

        getJson('/api/portal/v1/customer/invoices/' . $invoiceUlid . '/tax-invoice', $headers)
            ->assertStatus(404)
            ->assertJsonPath('error_code', 'portal.resource_not_found');

        postJson('/api/portal/v1/customer/invoices/' . $invoiceUlid . '/pay', [
            'channel_category' => 'virtual_account',
            'channel_code' => 'BCA',
        ], $headers)->assertStatus(404)
            ->assertJsonPath('error_code', 'portal.resource_not_found');
    }

    foreach ($targets[1] as $orderUlid) {
        getJson('/api/portal/v1/customer/orders/' . $orderUlid, $headers)->assertStatus(404);
    }

    foreach ($targets[2] as $receiptUlid) {
        getJson('/api/portal/v1/customer/receipts/' . $receiptUlid, $headers)->assertStatus(404);
    }

    getJson('/api/portal/v1/customer/invoices', $headers)
        ->assertOk()
        ->assertJsonMissing(['ulid' => $siblingInvoice->ulid])
        ->assertJsonMissing(['ulid' => $crossInvoice->ulid]);

    getJson('/api/portal/v1/customer/orders', $headers)
        ->assertOk()
        ->assertJsonMissing(['ulid' => $siblingOrder->ulid])
        ->assertJsonMissing(['ulid' => $crossOrder->ulid]);

    getJson('/api/portal/v1/customer/receipts', $headers)
        ->assertOk()
        ->assertJsonMissing(['ulid' => $siblingReceipt->ulid])
        ->assertJsonMissing(['ulid' => $crossReceipt->ulid]);
});

test('token portal vendor ditolak 403 di seluruh endpoint pelanggan', function () {
    $world = customerPortalWorld();
    $supplier = Supplier::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);

    $supplierAccount = PortalAccount::query()->create([
        'company_id' => $world['company']->id,
        'portal_type' => PortalAccount::TYPE_SUPPLIER,
        'customer_id' => null,
        'supplier_id' => $supplier->id,
        'name' => 'Vendor Eksternal',
        'email' => 'vendor-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $token = customerPortalToken(['company' => $world['company'], 'account' => $supplierAccount]);
    $headers = customerPortalHeaders($token);
    $invoice = customerPortalInvoice($world);

    getJson('/api/portal/v1/customer/summary', $headers)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.type_mismatch');

    getJson('/api/portal/v1/customer/invoices', $headers)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.type_mismatch');

    getJson('/api/portal/v1/customer/payment-channels', $headers)
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.type_mismatch');

    postJson('/api/portal/v1/customer/invoices/' . $invoice->ulid . '/pay', [
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
    ], $headers)->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.type_mismatch');
});
