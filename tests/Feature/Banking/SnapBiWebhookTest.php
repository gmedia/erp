<?php

use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\SnapBiConnection;
use App\Models\SnapBiWebhookEvent;
use App\Services\Banking\SnapBi\SnapBiSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;

uses(RefreshDatabase::class)->group('snap-bi');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00 UTC'));
    Cache::flush();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{private: string, public: string}
 */
function snapBiWhKeyPair(): array
{
    static $pair = null;

    if ($pair === null) {
        $resource = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($resource, $privateKey);
        $details = openssl_pkey_get_details($resource);
        $pair = ['private' => $privateKey, 'public' => $details['key']];
    }

    return $pair;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function snapBiWhPayload(string $merchantReference, array $overrides = []): array
{
    return array_merge([
        'originalPartnerReferenceNo' => $merchantReference,
        'originalReferenceNo' => 'BANK-REF-001',
        'virtualAccountNo' => '8808123456789012',
        'virtualAccountName' => 'PT Sinar Kencana Abadi',
        'paymentRequestId' => 'PR-2026-0001',
        'trxDateTime' => '2026-06-15T10:00:00+07:00',
        'amount' => ['value' => '1000000.00', 'currency' => 'IDR'],
    ], $overrides);
}

function snapBiWhSign(string $rawBody, string $timestamp, string $path, ?string $privateKey, ?string $secret): string
{
    $service = app(SnapBiSignatureService::class);
    $stringToSign = $service->buildServiceStringToSign(
        'POST',
        $path,
        '',
        $service->minifyJson($rawBody),
        $timestamp,
    );

    if ($privateKey !== null) {
        $key = openssl_pkey_get_private($privateKey);
        openssl_sign($stringToSign, $signature, $key, OPENSSL_ALGO_SHA256);

        return base64_encode($signature);
    }

    return base64_encode(hash_hmac('sha512', $stringToSign, (string) $secret, true));
}

/**
 * @param  array<string, mixed>|string  $payload
 * @param  array<string, mixed>  $overrides
 */
function snapBiWhPost(SnapBiConnection $connection, array|string $payload, array $overrides = []): TestResponse
{
    $rawBody = is_string($payload)
        ? $payload
        : json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    $timestamp = $overrides['timestamp'] ?? app(SnapBiSignatureService::class)->formatTimestamp();
    $externalId = $overrides['external_id'] ?? '123456789012345';
    $path = $overrides['path'] ?? "/api/webhooks/snap-bi/{$connection->ulid}/va-payment";

    if (array_key_exists('signature', $overrides)) {
        $signature = $overrides['signature'];
    } elseif ($connection->inbound_signature_mode === SnapBiConnection::INBOUND_MODE_ASYMMETRIC_RSA) {
        $signature = snapBiWhSign(
            $rawBody,
            $timestamp,
            $path,
            $overrides['private_key'] ?? snapBiWhKeyPair()['private'],
            null,
        );
    } else {
        $signature = snapBiWhSign(
            $rawBody,
            $timestamp,
            $path,
            null,
            $overrides['secret'] ?? $connection->webhook_secret_encrypted,
        );
    }

    $headers = array_merge([
        'X-TIMESTAMP' => $timestamp,
        'X-EXTERNAL-ID' => $externalId,
        'X-SIGNATURE' => $signature,
    ], $overrides['headers'] ?? []);

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
    ];

    foreach ($headers as $name => $value) {
        if ($value === null) {
            continue;
        }

        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = (string) $value;
    }

    return test()->call('POST', $path, [], [], [], $server, $rawBody);
}

/**
 * @param  array<string, mixed>  $connectionOverrides
 * @param  array<string, mixed>  $intentOverrides
 * @return array<string, mixed>
 */
function snapBiWhWorld(array $connectionOverrides = [], array $intentOverrides = [], bool $withOpenPeriod = true): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $bankAccount = Account::factory()->create();

    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => $withOpenPeriod ? 'open' : 'closed',
    ]);
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $accounts = [];

    foreach (['11130' => 'asset', '52210' => 'expense', '11200' => 'asset'] as $code => $type) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $type,
            'normal_balance' => 'debit',
            'is_active' => true,
        ]);
    }

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => 'snap_bi_va',
        'display_label' => 'SNAP BI Virtual Account',
        'is_active' => true,
        'credentials_encrypted' => ['api_key' => 'kredensial-va-001'],
        'webhook_secret_encrypted' => 'rahasia-webhook-va-001',
        'supported_channels' => [
            'virtual_account' => ['BANK' => ['flat_fee' => '0', 'percent_fee' => '0']],
        ],
        'clearing_account_id' => $accounts['11130']->id,
        'settlement_bank_account_id' => $accounts['11130']->id,
        'fee_expense_account_id' => $accounts['52210']->id,
    ]);

    $customer = Customer::factory()->create();
    $invoice = CustomerInvoice::factory()->sent()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'fiscal_year_id' => $fiscalYear->id,
        'currency' => 'IDR',
        'grand_total' => '1000000.00',
        'amount_received' => '0.00',
        'amount_due' => '1000000.00',
    ]);

    $merchantReference = 'PI-' . strtoupper((string) Str::ulid());
    $intent = PaymentIntent::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'payment_gateway_config_id' => $config->id,
        'customer_id' => $customer->id,
        'customer_invoice_id' => $invoice->id,
        'merchant_reference' => $merchantReference,
        'provider_intent_id' => 'BANK-REF-001',
        'idempotency_key' => (string) Str::ulid(),
        'channel_category' => 'virtual_account',
        'channel_code' => 'BANK',
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'requested_amount' => '1000000.00',
        'customer_surcharge_amount' => '0.00',
        'status' => PaymentIntent::STATUS_AWAITING_PAYMENT,
        'expires_at' => now()->addDay(),
        'presentation_payload' => ['va_number' => '8808123456789012'],
    ], $intentOverrides));

    $connection = SnapBiConnection::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'bank_account_id' => $bankAccount->id,
        'name' => 'Koneksi Bank Operasional',
        'provider_code' => 'snap_bi_generic',
        'environment' => 'sandbox',
        'base_url' => 'https://snap-bi.example.test',
        'account_no' => '1234567890',
        'partner_id' => 'PARTNER-001',
        'channel_id' => '95221',
        'client_id' => 'client-001',
        'client_secret_encrypted' => 'secret-uji-001',
        'private_key_pem_encrypted' => snapBiWhKeyPair()['private'],
        'bank_public_key_pem' => snapBiWhKeyPair()['public'],
        'inbound_signature_mode' => 'symmetric_hmac',
        'webhook_secret_encrypted' => 'rahasia-webhook-va-001',
        'allowed_webhook_cidrs' => null,
        'is_active' => true,
    ], $connectionOverrides));

    return [
        'company' => $company,
        'branch' => $branch,
        'bankAccount' => $bankAccount,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'config' => $config,
        'customer' => $customer,
        'invoice' => $invoice,
        'intent' => $intent,
        'merchantReference' => $merchantReference,
        'connection' => $connection,
    ];
}

test('settles a matched payment intent from a valid HMAC webhook over minified raw JSON', function () {
    $world = snapBiWhWorld();
    $payload = snapBiWhPayload($world['merchantReference']);
    $rawBody = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    snapBiWhPost($world['connection'], $rawBody)
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500')
        ->assertJsonPath('responseMessage', 'Successful');

    $intent = $world['intent']->refresh();
    $event = SnapBiWebhookEvent::query()->sole();
    $receipt = ArReceipt::query()->sole();

    expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
        ->and($intent->ar_receipt_id)->toBe($receipt->id)
        ->and($intent->paid_gross_amount)->toBe('1000000.00')
        ->and($intent->gateway_fee_amount)->toBe('0.00')
        ->and($intent->paid_at)->not->toBeNull()
        ->and($event->status)->toBe('processed')
        ->and($event->payment_intent_id)->toBe($intent->id)
        ->and($event->external_id)->toBe('123456789012345')
        ->and($event->event_date_wib->toDateString())->toBe('2026-06-15')
        ->and($event->virtual_account_no)->toBe('8808123456789012')
        ->and($event->payment_request_id)->toBe('PR-2026-0001')
        ->and($event->signature_mode)->toBe('symmetric_hmac')
        ->and($event->response_code)->toBe('2005500')
        ->and($event->error_message)->toBeNull()
        ->and($event->processed_at)->not->toBeNull()
        ->and($event->payload['virtualAccountNo'])->toBe('8808123456789012')
        ->and(JournalEntry::query()->where('status', 'posted')->count())->toBe(1);
});

test('settles a matched payment intent from a valid RSA webhook matched by VA number', function () {
    $world = snapBiWhWorld([
        'inbound_signature_mode' => SnapBiConnection::INBOUND_MODE_ASYMMETRIC_RSA,
        'webhook_secret_encrypted' => null,
    ]);
    $payload = snapBiWhPayload('UNKNOWN-REFERENCE', [
        'originalPartnerReferenceNo' => null,
        'originalReferenceNo' => null,
        'virtualAccountNo' => '8808123456789012',
        'amount' => ['value' => '1000000', 'currency' => 'IDR'],
    ]);

    snapBiWhPost($world['connection'], $payload)
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $intent = $world['intent']->refresh();
    $event = SnapBiWebhookEvent::query()->sole();

    expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
        ->and($event->status)->toBe('processed')
        ->and($event->signature_mode)->toBe('asymmetric_rsa')
        ->and($event->payment_intent_id)->toBe($intent->id)
        ->and(ArReceipt::query()->count())->toBe(1);
});

test('matches an open payment intent by bank provider reference', function () {
    $world = snapBiWhWorld();
    $payload = snapBiWhPayload('UNKNOWN-REFERENCE', [
        'originalPartnerReferenceNo' => null,
        'originalReferenceNo' => 'BANK-REF-001',
        'virtualAccountNo' => '9999000011112222',
    ]);

    snapBiWhPost($world['connection'], $payload)->assertOk();

    $intent = $world['intent']->refresh();

    expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
        ->and(SnapBiWebhookEvent::query()->sole()->payment_intent_id)->toBe($intent->id);
});

test('rejects invalid signatures, headers, timestamps, and malformed payloads without side effects', function () {
    $world = snapBiWhWorld();
    $payload = snapBiWhPayload($world['merchantReference']);

    snapBiWhPost($world['connection'], $payload, ['signature' => base64_encode('bad-signature')])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['signature' => 'not-base64!!!'])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['secret' => 'wrong-secret'])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['external_id' => 'ABC-123'])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['external_id' => str_repeat('1', 37)])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['timestamp' => '2026-06-15T09:00:00.000Z'])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['timestamp' => 'not-a-timestamp'])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['headers' => ['X-SIGNATURE' => null]])->assertUnauthorized();
    snapBiWhPost($world['connection'], $payload, ['headers' => ['X-TIMESTAMP' => null]])->assertUnauthorized();
    snapBiWhPost($world['connection'], '{broken-json', ['signature' => base64_encode('x')])->assertUnauthorized();

    $rsa = snapBiWhWorld([
        'inbound_signature_mode' => SnapBiConnection::INBOUND_MODE_ASYMMETRIC_RSA,
        'bank_public_key_pem' => null,
    ]);
    snapBiWhPost($rsa['connection'], snapBiWhPayload($rsa['merchantReference']))->assertUnauthorized();

    $noSecret = snapBiWhWorld(['webhook_secret_encrypted' => null]);
    snapBiWhPost($noSecret['connection'], snapBiWhPayload($noSecret['merchantReference']))->assertUnauthorized();

    snapBiWhPost($world['connection'], json_encode('not-an-object', JSON_THROW_ON_ERROR))->assertStatus(400);

    expect(SnapBiWebhookEvent::query()->count())->toBe(0)
        ->and(ArReceipt::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
});

test('fails closed for inactive connections and enforces allowed webhook CIDRs', function () {
    $inactive = snapBiWhWorld(['is_active' => false]);
    snapBiWhPost($inactive['connection'], snapBiWhPayload($inactive['merchantReference']))->assertNotFound();

    $allowed = snapBiWhWorld(['allowed_webhook_cidrs' => ['203.0.113.0/24']]);
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10']);
    snapBiWhPost($allowed['connection'], snapBiWhPayload($allowed['merchantReference']))->assertOk();

    $blocked = snapBiWhWorld(['allowed_webhook_cidrs' => ['203.0.113.0/24']]);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7']);
    snapBiWhPost($blocked['connection'], snapBiWhPayload($blocked['merchantReference']))->assertForbidden();

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    foreach ([
        ['127.0.0.1'],
        ['127.0.0.0/8'],
        ['127.0.0.0/8', '::1/128'],
    ] as $cidrs) {
        $world = snapBiWhWorld(['allowed_webhook_cidrs' => $cidrs]);
        snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference']))->assertOk();
    }

    foreach ([
        ['::1/128'],
        ['127.0.0.1/33'],
        ['127.0.0.1/abc'],
        ['not-an-ip'],
        ['127.0.0.0/8/9'],
        [''],
        [123],
        ['127.0.0.1', 'bad'],
    ] as $cidrs) {
        $world = snapBiWhWorld(['allowed_webhook_cidrs' => $cidrs]);
        snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference']))->assertForbidden();
    }

    $unrestricted = snapBiWhWorld(['allowed_webhook_cidrs' => []]);
    snapBiWhPost($unrestricted['connection'], snapBiWhPayload($unrestricted['merchantReference']))->assertOk();
});

test('returns idempotent SNAP acknowledgement on event replay, business replay, and lock contention', function () {
    $world = snapBiWhWorld();
    $payload = snapBiWhPayload($world['merchantReference']);

    snapBiWhPost($world['connection'], $payload)->assertOk();
    snapBiWhPost($world['connection'], $payload)->assertOk();

    snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference'], [
        'trxDateTime' => '2026-06-16T10:00:00+07:00',
    ]), ['external_id' => '999999999999999'])->assertOk();

    $lock = Cache::lock("snap_bi:wh:{$world['connection']->id}:777777777777777", 15);
    expect($lock->get())->toBeTrue();

    try {
        snapBiWhPost($world['connection'], $payload, ['external_id' => '777777777777777'])
            ->assertOk()
            ->assertJsonPath('responseCode', '2005500');
    } finally {
        $lock->release();
    }

    expect(SnapBiWebhookEvent::query()->count())->toBe(1)
        ->and(ArReceipt::query()->count())->toBe(1)
        ->and(JournalEntry::query()->where('status', 'posted')->count())->toBe(1);
});

test('logs unmatched VA payments as processed_unmatched without posting any journal', function () {
    $world = snapBiWhWorld();
    $payload = snapBiWhPayload('UNKNOWN-REFERENCE', [
        'originalReferenceNo' => 'UNKNOWN-BANK-REF',
        'virtualAccountNo' => '7777000011112222',
        'paymentRequestId' => 'PR-UNKNOWN-001',
        'amount' => ['value' => '250000.00', 'currency' => 'IDR'],
    ]);

    snapBiWhPost($world['connection'], $payload)
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $event = SnapBiWebhookEvent::query()->sole();

    expect($event->status)->toBe('processed_unmatched')
        ->and($event->payment_intent_id)->toBeNull()
        ->and($event->processed_at)->not->toBeNull()
        ->and(ArReceipt::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
});

test('quarantines a matched payment in late_period_review when no open fiscal period exists', function () {
    $world = snapBiWhWorld([], [], false);

    snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference']))
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $intent = $world['intent']->refresh();
    $event = SnapBiWebhookEvent::query()->sole();

    expect($intent->status)->toBe(PaymentIntent::STATUS_LATE_PERIOD_REVIEW)
        ->and($intent->ar_receipt_id)->toBeNull()
        ->and($intent->paid_gross_amount)->toBe('1000000.00')
        ->and($event->status)->toBe('quarantined_period_closed')
        ->and($event->payment_intent_id)->toBe($intent->id)
        ->and($event->error_message)->toBeNull()
        ->and(ArReceipt::query()->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('marks a matched event failed_retryable for an invalid amount and retries it on replay', function () {
    $world = snapBiWhWorld();
    $invalidPayload = snapBiWhPayload($world['merchantReference'], [
        'amount' => ['value' => '0', 'currency' => 'IDR'],
    ]);

    snapBiWhPost($world['connection'], $invalidPayload)
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $event = SnapBiWebhookEvent::query()->sole();

    expect($event->status)->toBe('failed_retryable')
        ->and($event->error_message)->toBe('invalid_paid_amount')
        ->and($event->payment_intent_id)->toBe($world['intent']->id)
        ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);

    snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference']))
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $event->refresh();
    $intent = $world['intent']->refresh();

    expect(SnapBiWebhookEvent::query()->count())->toBe(1)
        ->and($event->status)->toBe('processed')
        ->and($event->error_message)->toBeNull()
        ->and($event->payment_intent_id)->toBe($intent->id)
        ->and($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
        ->and(ArReceipt::query()->count())->toBe(1);
});

test('parses alternative payload field names, amounts, and fallback dates', function () {
    $world = snapBiWhWorld();
    $payload = [
        'reference' => $world['merchantReference'],
        'customerNo' => '8808123456789012',
        'payment_request_id' => 'PR-ALT-001',
        'transactionDate' => '2026-06-15',
        'totalAmount' => '1,000,000.50',
        'fee' => 2500,
        'paidAt' => '2026-06-15T10:00:00+07:00',
    ];

    snapBiWhPost($world['connection'], $payload)
        ->assertOk()
        ->assertJsonPath('responseCode', '2005500');

    $intent = $world['intent']->refresh();

    expect($intent->status)->toBe(PaymentIntent::STATUS_OVERPAID_SETTLED)
        ->and($intent->paid_gross_amount)->toBe('1000000.50')
        ->and($intent->gateway_fee_amount)->toBe('2500.00')
        ->and(SnapBiWebhookEvent::query()->sole()->payment_request_id)->toBe('PR-ALT-001');

    $fallback = snapBiWhWorld([], [], true);
    $fallbackPayload = [
        'originalPartnerReferenceNo' => $fallback['merchantReference'],
        'virtualAccountNo' => '8808123456789012',
        'amount' => ['amount' => 1000000.0],
        'transactionDate' => 'not-a-date',
    ];

    snapBiWhPost($fallback['connection'], $fallbackPayload)->assertOk();

    $event = SnapBiWebhookEvent::query()
        ->where('snap_bi_connection_id', $fallback['connection']->id)
        ->sole();

    expect($event->event_date_wib->toDateString())->toBe('2026-06-15')
        ->and($fallback['intent']->refresh()->paid_at)->not->toBeNull();
});

test('lists inbound webhook events for a connection with pagination, permission, and ULID routing', function () {
    $world = snapBiWhWorld();

    foreach (['111111111111111' => '1', '222222222222222' => '2'] as $externalId => $suffix) {
        snapBiWhPost($world['connection'], snapBiWhPayload($world['merchantReference'], [
            'virtualAccountNo' => "880812345678901{$suffix}",
            'paymentRequestId' => "PR-2026-000{$suffix}",
        ]), ['external_id' => $externalId])->assertOk();
    }

    $user = CreatesBranchScopedUser::make($world['branch']->id, ['snap_bi']);
    Sanctum::actingAs($user, ['*']);

    getJson("/api/snap-bi/connections/{$world['connection']->ulid}/webhook-events")
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.external_id', '222222222222222')
        ->assertJsonPath('data.0.payload.originalPartnerReferenceNo', $world['merchantReference']);

    getJson("/api/snap-bi/connections/{$world['connection']->ulid}/webhook-events?per_page=1")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.per_page', 1)
        ->assertJsonPath('meta.last_page', 2);

    getJson("/api/snap-bi/connections/{$world['connection']->id}/webhook-events")->assertNotFound();

    $viewer = CreatesBranchScopedUser::make($world['branch']->id, ['employee']);
    Sanctum::actingAs($viewer, ['*']);

    getJson("/api/snap-bi/connections/{$world['connection']->ulid}/webhook-events")->assertForbidden();
});
