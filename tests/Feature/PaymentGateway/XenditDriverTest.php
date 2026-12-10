<?php

use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\Exceptions\PaymentGateway\WebhookSignatureException;
use App\Models\Company;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\Setting;
use App\Services\PaymentGateway\Drivers\XenditPaymentGatewayDriver;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class)->group('payment-gateways');

/**
 * Konfigurasi tanpa baris DB (model tidak disimpan) sehingga test mandiri dan cepat.
 *
 * @param  array<string, mixed>  $credentials
 */
function xenditConfig(array $credentials = [], ?string $companyName = 'Perusahaan Contoh Sejahtera'): PaymentGatewayConfig
{
    $config = new PaymentGatewayConfig([
        'driver' => 'xendit',
        'credentials_encrypted' => ['secret_key' => 'xnd_development_rahasia', ...$credentials],
        'webhook_secret_encrypted' => 'token-callback-rahasia',
    ]);

    if ($companyName !== null) {
        $config->setRelation('company', new Company(['name' => $companyName]));
    } else {
        $config->setRelation('company', null);
    }

    return $config;
}

function xenditInput(string $category, string $code, string $amount = '1500000.00', string $currency = 'IDR'): CreatePaymentIntentInput
{
    return new CreatePaymentIntentInput(
        merchantReference: 'PI-01TESTREFERENCE',
        amount: $amount,
        currency: $currency,
        channelCategory: $category,
        channelCode: $code,
        expiresAt: Carbon::parse('2026-12-11 10:00:00', 'UTC'),
        description: 'Pembayaran faktur INV-2026-0001',
        customerName: 'Budi Santoso',
    );
}

function xenditWebhookRequest(array $payload, array $headers = []): Request
{
    $request = Request::create('/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }

    return $request;
}

function xenditPaidPayload(): array
{
    return [
        'event' => 'payment_request.succeeded',
        'data' => [
            'payment_request_id' => 'pr-123',
            'reference_id' => 'PI-01TESTREFERENCE',
            'status' => 'SUCCEEDED',
            'request_amount' => 1500000,
            'fee_amount' => 4440.5,
            'payment_id' => 'py-777',
            'updated' => '2026-12-10T08:00:00Z',
        ],
    ];
}

describe('XenditPaymentGatewayDriver createIntent', function () {
    test('is resolvable from the manager registry', function () {
        $driver = app(PaymentGatewayManager::class)->driver('xendit');

        expect($driver)->toBeInstanceOf(XenditPaymentGatewayDriver::class)
            ->and($driver->driverKey())->toBe('xendit');
    });

    test('creates a one-time virtual account using the dynamic company name', function () {
        Http::fake([
            'api.xendit.co/payment_requests' => Http::response([
                'id' => 'pr-va-1',
                'status' => 'REQUIRES_ACTION',
                'payment_method' => [
                    'virtual_account' => ['channel_properties' => ['virtual_account_number' => '8808123456789012']],
                ],
            ], 201),
        ]);

        $result = app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('virtual_account', 'bca', '1500000.00'));

        expect($result->providerIntentId)->toBe('pr-va-1')
            ->and($result->presentation)->toBe(['va_number' => '8808123456789012']);

        Http::assertSent(function (ClientRequest $request) {
            $data = $request->data();

            return $request->method() === 'POST'
                && $request->url() === 'https://api.xendit.co/payment_requests'
                && $request->hasHeader('api-version', '2022-07-31')
                && $request->hasHeader('Authorization', 'Basic ' . base64_encode('xnd_development_rahasia:'))
                && $data['reference_id'] === 'PI-01TESTREFERENCE'
                && $data['currency'] === 'IDR'
                && $data['amount'] === 1500000
                && $data['payment_method']['type'] === 'VIRTUAL_ACCOUNT'
                && $data['payment_method']['reusability'] === 'ONE_TIME_USE'
                && $data['payment_method']['virtual_account']['channel_code'] === 'BCA'
                && $data['payment_method']['virtual_account']['channel_properties']['customer_name'] === 'Perusahaan Contoh Sejahtera'
                && $data['payment_method']['virtual_account']['channel_properties']['expires_at'] === '2026-12-11T10:00:00Z';
        });
    });

    test('falls back to the company_name setting and sanitises the display name', function () {
        Setting::query()->updateOrCreate(['key' => 'company_name'], ['value' => 'PT Maju & Jaya (Persero) ' . str_repeat('X', 80), 'type' => 'string', 'group' => 'general']);
        Http::fake(['*' => Http::response(['id' => 'pr-va-2'], 201)]);

        app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(companyName: null), xenditInput('virtual_account', 'BNI'));

        Http::assertSent(function (ClientRequest $request) {
            $name = $request->data()['payment_method']['virtual_account']['channel_properties']['customer_name'];

            return str_starts_with($name, 'PT Maju Jaya Persero XXX')
                && strlen($name) <= 50
                && preg_match('/^[A-Za-z0-9 ]+$/', $name) === 1;
        });
    });

    test('creates a QRIS payment request and exposes the raw qr string', function () {
        Http::fake(['*' => Http::response([
            'id' => 'pr-qr-1',
            'payment_method' => ['qr_code' => ['channel_properties' => ['qr_string' => '00020101021226690014COM.EXAMPLE']]],
        ], 201)]);

        $result = app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('qris', ''));

        expect($result->providerIntentId)->toBe('pr-qr-1')
            ->and($result->presentation)->toBe(['qr_string' => '00020101021226690014COM.EXAMPLE']);

        Http::assertSent(function (ClientRequest $request) {
            $method = $request->data()['payment_method'];

            return $method['type'] === 'QR_CODE'
                && $method['reusability'] === 'ONE_TIME_USE'
                && $method['qr_code']['channel_code'] === 'QRIS'
                && isset($method['qr_code']['channel_properties']['expires_at']);
        });
    });

    test('creates an e-wallet payment request and exposes the redirect url', function () {
        Http::fake(['*' => Http::response([
            'id' => 'pr-ew-1',
            'actions' => [
                ['action' => 'AUTH', 'url_type' => 'WEB', 'url' => 'https://checkout.example.com/pay/abc'],
            ],
        ], 201)]);

        $config = xenditConfig(['success_return_url' => 'https://erp.example.com/pay/selesai']);
        $result = app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent($config, xenditInput('ewallet', 'ovo'));

        expect($result->presentation)->toBe(['redirect_url' => 'https://checkout.example.com/pay/abc']);

        Http::assertSent(function (ClientRequest $request) {
            $method = $request->data()['payment_method'];

            return $method['type'] === 'EWALLET'
                && $method['ewallet']['channel_code'] === 'OVO'
                && $method['ewallet']['channel_properties'] === ['success_return_url' => 'https://erp.example.com/pay/selesai'];
        });
    });

    test('uses custom base url and api version from credentials', function () {
        Http::fake(['*' => Http::response(['id' => 'pr-x'], 201)]);

        app(PaymentGatewayManager::class)->driver('xendit')->createIntent(
            xenditConfig(['base_url' => 'https://sandbox.example.com/', 'api_version' => '2024-11-11']),
            xenditInput('qris', 'QRIS'),
        );

        Http::assertSent(fn (ClientRequest $request) => $request->url() === 'https://sandbox.example.com/payment_requests'
            && $request->hasHeader('api-version', '2024-11-11'));
    });

    test('rejects a missing secret key without calling the provider', function () {
        Http::fake();

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(['secret_key' => '  ']), xenditInput('qris', 'QRIS')))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    });

    test('throws when the provider responds with an error', function () {
        Http::fake(['*' => Http::response(['error_code' => 'SERVER_ERROR'], 500)]);

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('qris', 'QRIS')))
            ->toThrow(RequestException::class);
    });

    test('keeps non-IDR decimals exact', function () {
        Http::fake(['*' => Http::response(['id' => 'pr-usd'], 201)]);

        app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('qris', 'QRIS', '12345678901234.56', 'USD'));

        Http::assertSent(fn (ClientRequest $request) => $request->data()['amount'] === '12345678901234.56'
            && $request->data()['currency'] === 'USD');
    });
});

describe('XenditPaymentGatewayDriver cancel and inquiry', function () {
    test('cancels the provider payment request when a provider id exists', function () {
        Http::fake(['*' => Http::response([], 200)]);

        $driver = app(PaymentGatewayManager::class)->driver('xendit');
        $driver->cancelIntent(xenditConfig(), new PaymentIntent(['provider_intent_id' => 'pr-9']));
        $driver->cancelIntent(xenditConfig(), new PaymentIntent);

        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'POST'
            && $request->url() === 'https://api.xendit.co/payment_requests/pr-9/cancel');
    });

    test('maps only SUCCEEDED as paid', function (string $providerStatus, string $expected) {
        Http::fake(['*' => Http::response([
            'id' => 'pr-1',
            'status' => $providerStatus,
            'request_amount' => 1500000,
            'fee_amount' => 4440.5,
            'latest_payment_id' => 'py-1',
            'updated' => '2026-12-10T08:00:00Z',
        ], 200)]);

        $result = app(PaymentGatewayManager::class)->driver('xendit')
            ->inquireStatus(xenditConfig(), new PaymentIntent(['provider_intent_id' => 'pr-1']));

        expect($result->status)->toBe($expected);

        Http::assertSent(fn (ClientRequest $request) => $request->method() === 'GET'
            && $request->url() === 'https://api.xendit.co/payment_requests/pr-1');
    })->with([
        'accepting payments is not paid' => ['ACCEPTING_PAYMENTS', GatewayStatusInquiryResult::STATUS_PENDING],
        'pending' => ['PENDING', GatewayStatusInquiryResult::STATUS_PENDING],
        'requires action' => ['REQUIRES_ACTION', GatewayStatusInquiryResult::STATUS_PENDING],
        'succeeded' => ['SUCCEEDED', GatewayStatusInquiryResult::STATUS_PAID],
        'expired' => ['EXPIRED', GatewayStatusInquiryResult::STATUS_EXPIRED],
        'canceled' => ['CANCELED', GatewayStatusInquiryResult::STATUS_CANCELLED],
        'cancelled' => ['CANCELLED', GatewayStatusInquiryResult::STATUS_CANCELLED],
        'failed' => ['FAILED', GatewayStatusInquiryResult::STATUS_FAILED],
    ]);

    test('returns two-decimal amounts only for paid inquiries', function () {
        Http::fake(['*' => Http::sequence()
            ->push(['status' => 'SUCCEEDED', 'request_amount' => 1500000, 'fee_amount' => 4440.5, 'latest_payment_id' => 'py-1', 'updated' => '2026-12-10T08:00:00Z'])
            ->push(['status' => 'ACCEPTING_PAYMENTS', 'request_amount' => 1500000]),
        ]);

        $driver = app(PaymentGatewayManager::class)->driver('xendit');
        $intent = new PaymentIntent(['provider_intent_id' => 'pr-1']);

        $paid = $driver->inquireStatus(xenditConfig(), $intent);
        $pending = $driver->inquireStatus(xenditConfig(), $intent);

        expect($paid->paidGrossAmount)->toBe('1500000.00')
            ->and($paid->gatewayFeeAmount)->toBe('4440.50')
            ->and($paid->providerTransactionId)->toBe('py-1')
            ->and($paid->paidAt?->toIso8601ZuluString())->toBe('2026-12-10T08:00:00Z')
            ->and($pending->paidGrossAmount)->toBe('0.00')
            ->and($pending->paidAt)->toBeNull();
    });
});

describe('XenditPaymentGatewayDriver verifyAndParseWebhook', function () {
    test('accepts a matching callback token and normalises the payload', function () {
        $payload = app(PaymentGatewayManager::class)->driver('xendit')->verifyAndParseWebhook(
            xenditConfig(),
            xenditWebhookRequest(xenditPaidPayload(), [
                'x-callback-token' => 'token-callback-rahasia',
                'webhook-id' => 'evt-1',
                'webhook-timestamp' => (string) now()->timestamp,
            ]),
        );

        expect($payload->providerEventId)->toBe('evt-1')
            ->and($payload->merchantReference)->toBe('PI-01TESTREFERENCE')
            ->and($payload->providerIntentId)->toBe('pr-123')
            ->and($payload->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID)
            ->and($payload->paidGrossAmount)->toBe('1500000.00')
            ->and($payload->gatewayFeeAmount)->toBe('4440.50')
            ->and($payload->providerTransactionId)->toBe('py-777')
            ->and($payload->rawPayload['event'])->toBe('payment_request.succeeded');
    });

    test('derives a deterministic event id when headers are absent', function () {
        $driver = app(PaymentGatewayManager::class)->driver('xendit');
        $make = fn () => $driver->verifyAndParseWebhook(
            xenditConfig(),
            xenditWebhookRequest(xenditPaidPayload(), ['x-callback-token' => 'token-callback-rahasia']),
        );

        expect($make()->providerEventId)->toBe(hash('sha256', 'xendit:pr-123:py-777:paid:1500000.00'))
            ->and($make()->providerEventId)->toBe($make()->providerEventId);
    });

    test('does not treat a pending webhook as paid', function () {
        $payload = xenditPaidPayload();
        $payload['event'] = 'payment_request.pending';
        $payload['data']['status'] = 'ACCEPTING_PAYMENTS';

        $result = app(PaymentGatewayManager::class)->driver('xendit')->verifyAndParseWebhook(
            xenditConfig(),
            xenditWebhookRequest($payload, ['x-callback-token' => 'token-callback-rahasia']),
        );

        expect($result->status)->toBe(GatewayStatusInquiryResult::STATUS_PENDING)
            ->and($result->paidGrossAmount)->toBe('0.00')
            ->and($result->paidAt)->toBeNull();
    });

    test('maps expired and failed webhook statuses', function (string $status, string $expected) {
        $payload = xenditPaidPayload();
        $payload['data']['status'] = $status;
        $payload['event'] = 'payment_request.' . strtolower($status);

        $result = app(PaymentGatewayManager::class)->driver('xendit')->verifyAndParseWebhook(
            xenditConfig(),
            xenditWebhookRequest($payload, ['x-callback-token' => 'token-callback-rahasia']),
        );

        expect($result->status)->toBe($expected);
    })->with([
        'expired' => ['EXPIRED', GatewayStatusInquiryResult::STATUS_EXPIRED],
        'failed' => ['FAILED', GatewayStatusInquiryResult::STATUS_FAILED],
    ]);

    test('rejects invalid callback tokens', function (?string $token) {
        $headers = $token === null ? [] : ['x-callback-token' => $token];

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')
            ->verifyAndParseWebhook(xenditConfig(), xenditWebhookRequest(xenditPaidPayload(), $headers)))
            ->toThrow(WebhookSignatureException::class);
    })->with([
        'missing' => [null],
        'empty' => [''],
        'wrong' => ['token-callback-salah!'],
        'different length' => ['token'],
        'longer' => ['token-callback-rahasia-ekstra'],
    ]);

    test('rejects a webhook when the stored secret is empty', function () {
        $config = xenditConfig();
        $config->webhook_secret_encrypted = '';

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')->verifyAndParseWebhook(
            $config,
            xenditWebhookRequest(xenditPaidPayload(), ['x-callback-token' => '']),
        ))->toThrow(WebhookSignatureException::class);
    });

    test('rejects stale or malformed webhook timestamps but accepts the tolerance edge', function () {
        $driver = app(PaymentGatewayManager::class)->driver('xendit');
        $attempt = fn (string $timestamp) => $driver->verifyAndParseWebhook(
            xenditConfig(),
            xenditWebhookRequest(xenditPaidPayload(), [
                'x-callback-token' => 'token-callback-rahasia',
                'webhook-timestamp' => $timestamp,
            ]),
        );

        expect(fn () => $attempt((string) (now()->timestamp - 301)))->toThrow(WebhookSignatureException::class)
            ->and(fn () => $attempt((string) (now()->timestamp + 301)))->toThrow(WebhookSignatureException::class)
            ->and(fn () => $attempt('not-a-number'))->toThrow(WebhookSignatureException::class)
            ->and($attempt((string) (now()->timestamp - 60))->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID);
    });
});

describe('XenditPaymentGatewayDriver review regressions', function () {
    function xenditParse(array $payload, array $headers = ['x-callback-token' => 'token-callback-rahasia'])
    {
        return app(PaymentGatewayManager::class)->driver('xendit')
            ->verifyAndParseWebhook(xenditConfig(), xenditWebhookRequest($payload, $headers));
    }

    test('non-scalar webhook fields do not raise a TypeError', function (string $field) {
        $payload = xenditPaidPayload();
        if ($field === 'data') {
            $payload['data'] = ['nested' => ['x' => 1]];
        } elseif ($field === 'id') {
            $payload['id'] = ['a' => 1];
        } else {
            $payload['data'][$field] = ['unexpected' => (object) ['k' => 'v']];
        }

        $result = xenditParse($payload);

        expect($result->status)->toBeString()
            ->and($result->paidGrossAmount)->toMatch('/^\d+\.\d{2}$/');
    })->with(['amount', 'request_amount', 'reference_id', 'status', 'id', 'data']);

    test('refund and payout events are never mapped to paid', function (string $event) {
        $payload = xenditPaidPayload();
        $payload['event'] = $event;
        $payload['data']['status'] = 'SUCCEEDED';

        $result = xenditParse($payload);

        expect($result->status)->toBe(GatewayStatusInquiryResult::STATUS_PENDING)
            ->and($result->status)->not->toBe('paid')
            ->and($result->paidGrossAmount)->toBe('0.00')
            ->and($result->paidAt)->toBeNull();
    })->with(['refund.succeeded', 'payout.succeeded', 'disbursement.completed']);

    test('payment capture and payment succeeded events remain paid', function (string $event) {
        $payload = xenditPaidPayload();
        $payload['event'] = $event;

        expect(xenditParse($payload)->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID);
    })->with(['payment.succeeded', 'payment.capture', 'payment_request.succeeded']);

    test('two partial payments with the same amount get distinct provider event ids', function () {
        $first = xenditPaidPayload();
        $first['data']['payment_id'] = 'py-1';
        $second = xenditPaidPayload();
        $second['data']['payment_id'] = 'py-2';

        $a = xenditParse($first);
        $b = xenditParse($second);

        expect($a->providerEventId)->not->toBe($b->providerEventId)
            ->and($a->providerEventId)->toBe(hash('sha256', 'xendit:pr-123:py-1:paid:1500000.00'));
    });

    test('falls back to the merchant reference when the provider intent id is missing', function () {
        $payload = xenditPaidPayload();
        unset($payload['data']['payment_request_id']);

        expect(xenditParse($payload)->providerEventId)
            ->toBe(hash('sha256', 'xendit:PI-01TESTREFERENCE:py-777:paid:1500000.00'));
    });

    test('hashes explicit webhook ids longer than 191 characters', function () {
        $long = str_repeat('a', 192);

        $result = xenditParse(xenditPaidPayload(), ['x-callback-token' => 'token-callback-rahasia', 'webhook-id' => $long]);

        expect($result->providerEventId)->toBe('xendit:wh:' . hash('sha256', $long))
            ->and(strlen($result->providerEventId))->toBeLessThanOrEqual(191);
    });

    test('rejects fractional IDR amounts and non-positive amounts', function (string $amount) {
        Http::fake();

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('qris', 'QRIS', $amount)))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    })->with(['fractional cents' => ['151553.50'], 'tiny cents' => ['100.01'], 'zero' => ['0.00'], 'too many digits' => ['12345678901234567']]);

    test('accepts whole IDR amounts written with zero cents', function () {
        Http::fake(['*' => Http::response(['id' => 'pr-whole'], 201)]);

        app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(), xenditInput('qris', 'QRIS', '151553.00'));

        Http::assertSent(fn (ClientRequest $request) => $request->data()['amount'] === 151553);
    });

    test('rounds fractional provider amounts half up instead of truncating', function () {
        $payload = xenditPaidPayload();
        $payload['data']['fee_amount'] = 4440.556;

        expect(xenditParse($payload)->gatewayFeeAmount)->toBe('4440.56');
    });

    test('reads the paid amount from captures when the amount fields are empty', function () {
        $payload = xenditPaidPayload();
        unset($payload['data']['request_amount']);
        $payload['event'] = 'payment.capture';
        $payload['data']['captured_amount'] = 0;
        $payload['data']['captures'] = [['capture_amount' => 1000000.5], ['capture_amount' => '499999.50']];

        expect(xenditParse($payload)->paidGrossAmount)->toBe('1500000.00');
    });

    test('redacts the secret key from provider error messages', function (int $status) {
        $secret = 'xnd_development_rahasia';
        Http::fake(['*' => Http::response([
            'message' => "bad key {$secret} auth Basic " . base64_encode($secret . ':'),
        ], $status)]);

        $driver = app(PaymentGatewayManager::class)->driver('xendit');
        $calls = [
            fn () => $driver->createIntent(xenditConfig(), xenditInput('qris', 'QRIS')),
            fn () => $driver->cancelIntent(xenditConfig(), new PaymentIntent(['provider_intent_id' => 'pr-1'])),
            fn () => $driver->inquireStatus(xenditConfig(), new PaymentIntent(['provider_intent_id' => 'pr-1'])),
        ];

        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Expected a RequestException.');
            } catch (RequestException $e) {
                expect($e->getMessage())->not->toContain($secret)
                    ->and($e->getMessage())->not->toContain(base64_encode($secret . ':'))
                    ->and($e->getMessage())->toContain('[REDACTED]')
                    ->and($e->response->status())->toBe($status)
                    ->and($e->response->body())->not->toContain($secret);
            }
        }
    })->with([401, 500]);

    test('redacts the secret key from connection failures', function () {
        Http::fake(fn () => throw new ConnectionException('cURL error for https://xnd_development_rahasia:@api.xendit.co'));

        try {
            app(PaymentGatewayManager::class)->driver('xendit')
                ->createIntent(xenditConfig(), xenditInput('qris', 'QRIS'));
            $this->fail('Expected a ConnectionException.');
        } catch (ConnectionException $e) {
            expect($e->getMessage())->not->toContain('xnd_development_rahasia')
                ->and($e->getMessage())->toContain('[REDACTED]');
        }
    });

    test('rejects insecure or credential-bearing base urls', function (string $baseUrl) {
        Http::fake();

        expect(fn () => app(PaymentGatewayManager::class)->driver('xendit')
            ->createIntent(xenditConfig(['base_url' => $baseUrl]), xenditInput('qris', 'QRIS')))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    })->with([
        'plain http' => ['http://api.xendit.co'],
        'userinfo' => ['https://user:pass@api.xendit.co'],
        'no scheme' => ['api.xendit.co'],
    ]);

    test('rejects an empty or non-numeric webhook timestamp header but allows an absent one', function (string $timestamp) {
        expect(fn () => xenditParse(xenditPaidPayload(), [
            'x-callback-token' => 'token-callback-rahasia',
            'webhook-timestamp' => $timestamp,
        ]))->toThrow(WebhookSignatureException::class);
    })->with(['empty' => [''], 'letters' => ['abc'], 'negative' => ['-5']]);

    test('accepts a webhook without any timestamp header', function () {
        expect(xenditParse(xenditPaidPayload())->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID);
    });
});
