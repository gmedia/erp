<?php

use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\Exceptions\PaymentGateway\WebhookSignatureException;
use App\Models\Company;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Services\PaymentGateway\Drivers\DuitkuChannelCatalog;
use App\Services\PaymentGateway\Drivers\DuitkuPaymentGatewayDriver;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class)->group('payment-gateways');

/**
 * Konfigurasi tanpa baris DB (model tidak disimpan) sehingga test mandiri dan cepat.
 *
 * @param  array<string, mixed>  $credentials
 */
function duitkuConfig(array $credentials = [], bool $sandbox = true, ?string $companyName = 'Perusahaan Contoh Sejahtera'): PaymentGatewayConfig
{
    $config = new PaymentGatewayConfig([
        'driver' => 'duitku',
        'is_sandbox' => $sandbox,
        'credentials_encrypted' => ['merchant_code' => 'D0001', 'api_key' => 'kunci-api-rahasia', ...$credentials],
        'webhook_secret_encrypted' => 'kunci-api-rahasia',
    ]);
    $config->setRelation('company', $companyName !== null ? new Company(['name' => $companyName]) : null);

    return $config;
}

function duitkuInput(string $category, string $code, string $amount = '1500000.00', string $currency = 'IDR'): CreatePaymentIntentInput
{
    return new CreatePaymentIntentInput(
        merchantReference: 'PI-01TESTREFERENCE',
        amount: $amount,
        currency: $currency,
        channelCategory: $category,
        channelCode: $code,
        expiresAt: Carbon::now()->addDay(),
        description: 'Pembayaran faktur INV-2026-0001',
        customerName: 'Budi Santoso',
        customerEmail: 'budi@example.com',
    );
}

/**
 * @param  array<string, mixed>  $payload
 */
function duitkuWebhookRequest(array $payload): Request
{
    return Request::create('/webhook', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($payload));
}

/**
 * @return array<string, mixed>
 */
function duitkuCallbackPayload(string $resultCode = '00', string $amount = '1500000', string $key = 'kunci-api-rahasia', string $merchantCode = 'D0001'): array
{
    return [
        'merchantCode' => $merchantCode,
        'amount' => $amount,
        'merchantOrderId' => 'PI-01TESTREFERENCE',
        'resultCode' => $resultCode,
        'reference' => 'DS-REF-777',
        'fee' => '4440',
        'signature' => md5($merchantCode . $amount . 'PI-01TESTREFERENCE' . $key),
    ];
}

describe('DuitkuPaymentGatewayDriver createIntent', function () {
    test('is resolvable from the manager registry', function () {
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        expect($driver)->toBeInstanceOf(DuitkuPaymentGatewayDriver::class)
            ->and($driver->driverKey())->toBe('duitku');
    });

    test('creates a virtual account with a v2 inquiry signature and dynamic company name', function () {
        Http::fake([
            'sandbox.duitku.com/webapi/api/merchant/v2/inquiry' => Http::response([
                'statusCode' => '00',
                'statusMessage' => 'SUCCESS',
                'reference' => 'DS-REF-1',
                'vaNumber' => '7007014001234567',
            ]),
        ]);

        $result = app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca'));

        expect($result->providerIntentId)->toBe('DS-REF-1')
            ->and($result->presentation)->toBe(['va_number' => '7007014001234567']);

        Http::assertSentCount(1);
        Http::assertSent(function (ClientRequest $request) {
            $data = $request->data();

            return $data['merchantCode'] === 'D0001'
                && $data['paymentAmount'] === 1500000
                && $data['paymentMethod'] === 'BC'
                && $data['merchantOrderId'] === 'PI-01TESTREFERENCE'
                && $data['customerVaName'] === 'Perusahaan Contoh Se'
                && $data['signature'] === md5('D0001' . 'PI-01TESTREFERENCE' . '1500000' . 'kunci-api-rahasia');
        });
    });

    test('creates a qris intent exposing the raw qr string', function () {
        Http::fake([
            'sandbox.duitku.com/*' => Http::response([
                'statusCode' => '00',
                'reference' => 'DS-REF-2',
                'qrString' => '00020101021226670016COM.EXAMPLE',
            ]),
        ]);

        $result = app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(), duitkuInput('qris', 'nobu'));

        expect($result->presentation)->toBe(['qr_string' => '00020101021226670016COM.EXAMPLE']);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['paymentMethod'] === 'NQ');
    });

    test('creates an ewallet payment link exposing only the structured payment url', function () {
        Http::fake([
            'sandbox.duitku.com/*' => Http::response([
                'statusCode' => '00',
                'reference' => 'DS-REF-3',
                'paymentUrl' => 'https://sandbox.duitku.com/topup/v2/DuitkuPay.aspx?ref=DS-REF-3',
            ]),
        ]);

        $result = app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(), duitkuInput('ewallet', 'ovo'));

        expect($result->presentation)->toBe(['redirect_url' => 'https://sandbox.duitku.com/topup/v2/DuitkuPay.aspx?ref=DS-REF-3']);
        // Tidak ada pengambilan HTML tambahan (anti scraping/SSRF): tepat satu panggilan keluar.
        Http::assertSentCount(1);
        Http::assertSent(fn (ClientRequest $request) => $request->data()['paymentMethod'] === 'OV');
    });

    test('uses the production base url when the config is not sandbox', function () {
        Http::fake(['passport.duitku.com/*' => Http::response(['statusCode' => '00', 'reference' => 'DS-REF-4', 'vaNumber' => '1'])]);

        app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(sandbox: false), duitkuInput('virtual_account', 'mandiri'));

        Http::assertSent(fn (ClientRequest $request) => str_starts_with($request->url(), 'https://passport.duitku.com/webapi/api/merchant/v2/inquiry'));
    });

    test('falls back to the company setting name when the config has no company', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response(['statusCode' => '00', 'reference' => 'DS-REF-5', 'vaNumber' => '1'])]);

        app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(companyName: null), duitkuInput('virtual_account', 'bni'));

        Http::assertSent(fn (ClientRequest $request) => $request->data()['customerVaName'] !== ''
            && $request->data()['paymentMethod'] === 'I1');
    });

    test('rejects a non-zero status code, non-idr currency, unknown channel and missing credentials', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response(['statusCode' => '02', 'statusMessage' => 'Invalid'])]);
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        expect(fn () => $driver->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca')))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $driver->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca', currency: 'USD')))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $driver->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'tidak-ada')))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $driver->createIntent(duitkuConfig(['api_key' => '']), duitkuInput('virtual_account', 'bca')))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('DuitkuChannelCatalog', function () {
    test('maps canonical codes and raw duitku codes to payment methods', function () {
        expect(DuitkuChannelCatalog::resolvePaymentMethod('virtual_account', 'BCA'))->toBe('BC')
            ->and(DuitkuChannelCatalog::resolvePaymentMethod('virtual_account', 'atm_bersama'))->toBe('A1')
            ->and(DuitkuChannelCatalog::resolvePaymentMethod('virtual_account', 'B1'))->toBe('B1')
            ->and(DuitkuChannelCatalog::resolvePaymentMethod('qris', 'gudang_voucher'))->toBe('GQ')
            ->and(DuitkuChannelCatalog::resolvePaymentMethod('ewallet', 'LinkAja'))->toBe('LA')
            ->and(DuitkuChannelCatalog::resolvePaymentMethod('payment_link', 'credit_card'))->toBe('VC');
    });
});

describe('DuitkuPaymentGatewayDriver cancelIntent', function () {
    test('is a safe no-op without any outbound http call', function () {
        Http::fake();

        app(PaymentGatewayManager::class)->driver('duitku')
            ->cancelIntent(duitkuConfig(), new PaymentIntent(['merchant_reference' => 'PI-1']));

        Http::assertNothingSent();
        expect(true)->toBeTrue();
    });
});

describe('DuitkuPaymentGatewayDriver inquireStatus', function () {
    test('maps statusCode 00 to paid with the transaction status signature', function () {
        Http::fake([
            'sandbox.duitku.com/webapi/api/merchant/transactionStatus' => Http::response([
                'statusCode' => '00', 'reference' => 'DS-REF-1', 'amount' => '1500000', 'fee' => '4440',
            ]),
        ]);

        $result = app(PaymentGatewayManager::class)->driver('duitku')
            ->inquireStatus(duitkuConfig(), new PaymentIntent(['merchant_reference' => 'PI-01TESTREFERENCE']));

        expect($result->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID)
            ->and($result->paidGrossAmount)->toBe('1500000.00')
            ->and($result->gatewayFeeAmount)->toBe('4440.00')
            ->and($result->providerTransactionId)->toBe('DS-REF-1');

        Http::assertSent(fn (ClientRequest $request) => $request->data()['signature'] === md5('D0001' . 'PI-01TESTREFERENCE' . 'kunci-api-rahasia'));
    });

    test('maps 01 to pending and 02 to expired with zero amounts', function () {
        $driver = app(PaymentGatewayManager::class)->driver('duitku');
        $intent = new PaymentIntent(['merchant_reference' => 'PI-01TESTREFERENCE']);

        Http::fake(['sandbox.duitku.com/*' => Http::sequence()
            ->push(['statusCode' => '01', 'amount' => '1500000'])
            ->push(['statusCode' => '02', 'amount' => '1500000'])]);
        $pending = $driver->inquireStatus(duitkuConfig(), $intent);
        $expired = $driver->inquireStatus(duitkuConfig(), $intent);

        expect($pending->status)->toBe(GatewayStatusInquiryResult::STATUS_PENDING)
            ->and($pending->paidGrossAmount)->toBe('0.00')
            ->and($expired->status)->toBe(GatewayStatusInquiryResult::STATUS_EXPIRED)
            ->and($expired->paidGrossAmount)->toBe('0.00');
    });

    test('requires a merchant reference', function () {
        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')->inquireStatus(duitkuConfig(), new PaymentIntent))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('DuitkuPaymentGatewayDriver verifyAndParseWebhook', function () {
    test('accepts a valid signed paid callback and normalizes amounts', function () {
        $payload = app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest(duitkuCallbackPayload()));

        expect($payload->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID)
            ->and($payload->merchantReference)->toBe('PI-01TESTREFERENCE')
            ->and($payload->providerIntentId)->toBe('DS-REF-777')
            ->and($payload->paidGrossAmount)->toBe('1500000.00')
            ->and($payload->gatewayFeeAmount)->toBe('4440.00')
            ->and($payload->providerEventId)->toHaveLength(64);

        $again = app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest(duitkuCallbackPayload()));
        expect($again->providerEventId)->toBe($payload->providerEventId);
    });

    test('maps non-zero result codes to non-paid statuses with zero amounts', function () {
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        $failed = $driver->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest(duitkuCallbackPayload('01')));
        $expired = $driver->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest(duitkuCallbackPayload('02')));

        expect($failed->status)->toBe(GatewayStatusInquiryResult::STATUS_FAILED)
            ->and($failed->paidGrossAmount)->toBe('0.00')
            ->and($expired->status)->toBe(GatewayStatusInquiryResult::STATUS_EXPIRED);
    });

    test('rejects a wrong signature', function () {
        $payload = duitkuCallbackPayload();
        $payload['signature'] = md5('salah');

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload)))
            ->toThrow(WebhookSignatureException::class);
    });

    test('rejects a tampered amount even with a previously valid signature', function () {
        $payload = duitkuCallbackPayload();
        $payload['amount'] = '1';

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload)))
            ->toThrow(WebhookSignatureException::class);
    });

    test('rejects a callback signed for another company merchant code', function () {
        $payload = duitkuCallbackPayload(merchantCode: 'D9999');

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload)))
            ->toThrow(WebhookSignatureException::class);
    });

    test('rejects non-scalar and empty fields (type juggling attack)', function (string $field, mixed $value) {
        $payload = duitkuCallbackPayload();
        $payload[$field] = $value;

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload)))
            ->toThrow(WebhookSignatureException::class);
    })->with([
        'signature array' => ['signature', []],
        'signature array filled' => ['signature', ['a' => 'b']],
        'merchantCode array' => ['merchantCode', ['D0001']],
        'amount array' => ['amount', ['1500000']],
        'amount integer' => ['amount', 1500000],
        'merchantOrderId array' => ['merchantOrderId', ['x']],
        'signature empty' => ['signature', ''],
        'signature true' => ['signature', true],
    ]);

    test('falls back to the api key when no separate callback key is stored', function () {
        $config = duitkuConfig();
        $config->webhook_secret_encrypted = '';

        $payload = app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook($config, duitkuWebhookRequest(duitkuCallbackPayload()));

        expect($payload->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID);
    });
});

describe('DuitkuPaymentGatewayDriver base url hardening', function () {
    test('rejects unsafe sandbox and production base urls before any http request', function (string $key, bool $sandbox, string $url) {
        Http::fake();
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        expect(fn () => $driver->createIntent(duitkuConfig([$key => $url], $sandbox), duitkuInput('virtual_account', 'bca')))
            ->toThrow(InvalidArgumentException::class)
            ->and(fn () => $driver->inquireStatus(duitkuConfig([$key => $url], $sandbox), new PaymentIntent(['merchant_reference' => 'PI-1'])))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    })->with([
        'sandbox http' => ['sandbox_base_url', true, 'http://sandbox.duitku.com/webapi'],
        'sandbox userinfo' => ['sandbox_base_url', true, 'https://user:pass@sandbox.duitku.com/webapi'],
        'sandbox username only' => ['sandbox_base_url', true, 'https://user@sandbox.duitku.com/webapi'],
        'sandbox query' => ['sandbox_base_url', true, 'https://sandbox.duitku.com/webapi?x=1'],
        'sandbox fragment' => ['sandbox_base_url', true, 'https://sandbox.duitku.com/webapi#frag'],
        'production http' => ['production_base_url', false, 'http://passport.duitku.com/webapi'],
        'production userinfo' => ['production_base_url', false, 'https://user:pass@passport.duitku.com/webapi'],
        'production no host' => ['production_base_url', false, 'https:///webapi'],
        'generic base_url http' => ['base_url', true, 'http://sandbox.duitku.com/webapi'],
    ]);

    test('does not leak userinfo in the exception message', function () {
        Http::fake();

        try {
            app(PaymentGatewayManager::class)->driver('duitku')
                ->createIntent(duitkuConfig(['sandbox_base_url' => 'https://admin:hunter2@evil.example.com']), duitkuInput('virtual_account', 'bca'));
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->not->toContain('hunter2');
        }

        Http::assertNothingSent();
    });

    test('accepts a clean https custom base url', function () {
        Http::fake(['gateway.example.com/*' => Http::response(['statusCode' => '00', 'reference' => 'DS-REF-9', 'vaNumber' => '1'])]);

        app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(['sandbox_base_url' => 'https://gateway.example.com/webapi/']), duitkuInput('virtual_account', 'bca'));

        Http::assertSent(fn (ClientRequest $request) => str_starts_with($request->url(), 'https://gateway.example.com/webapi/api/merchant/v2/inquiry'));
    });
});

describe('DuitkuPaymentGatewayDriver secret redaction', function () {
    test('does not leak api key or webhook secret when the http call fails', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response(['statusMessage' => 'bad key kunci-api-rahasia / hook-rahasia-xyz'], 500)]);
        $config = duitkuConfig();
        $config->webhook_secret_encrypted = 'hook-rahasia-xyz';
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        foreach ([
            fn () => $driver->createIntent($config, duitkuInput('virtual_account', 'bca')),
            fn () => $driver->inquireStatus($config, new PaymentIntent(['merchant_reference' => 'PI-1'])),
        ] as $call) {
            try {
                $call();
                $this->fail('Expected exception.');
            } catch (Throwable $e) {
                $chain = [];
                for ($t = $e; $t !== null; $t = $t->getPrevious()) {
                    $chain[] = $t->getMessage();
                }
                expect(implode(' | ', $chain))->not->toContain('kunci-api-rahasia')->not->toContain('hook-rahasia-xyz');
            }
        }
    });

    test('redacts secrets reflected by statusMessage and connection errors', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response(['statusCode' => '02', 'statusMessage' => 'invalid kunci-api-rahasia'])]);
        $driver = app(PaymentGatewayManager::class)->driver('duitku');

        try {
            $driver->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca'));
            $this->fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            expect($e->getMessage())->not->toContain('kunci-api-rahasia')->toContain('[REDACTED]')
                ->and($e->getPrevious())->toBeNull();
        }

        Http::fake(fn () => throw new ConnectionException('cURL error for kunci-api-rahasia'));

        try {
            $driver->inquireStatus(duitkuConfig(), new PaymentIntent(['merchant_reference' => 'PI-1']));
            $this->fail('Expected exception.');
        } catch (Throwable $e) {
            expect($e->getMessage())->not->toContain('kunci-api-rahasia')->toContain('[REDACTED]')
                ->and($e->getPrevious())->toBeNull();
        }
    });
});

describe('DuitkuPaymentGatewayDriver amount integrity', function () {
    test('rejects fractional idr cents, zero and oversized amounts without calling duitku', function (string $amount) {
        Http::fake();

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca', $amount)))
            ->toThrow(InvalidArgumentException::class);

        Http::assertNothingSent();
    })->with([
        'fractional cents' => ['1500000.50'],
        'tiny fraction' => ['1500000.01'],
        'zero' => ['0.00'],
        'seventeen digits' => ['12345678901234567'],
    ]);

    test('accepts a whole idr amount expressed with zero cents', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response(['statusCode' => '00', 'reference' => 'DS-REF-6', 'vaNumber' => '1'])]);

        app(PaymentGatewayManager::class)->driver('duitku')
            ->createIntent(duitkuConfig(), duitkuInput('virtual_account', 'bca', '1500000.000'));

        Http::assertSent(fn (ClientRequest $request) => $request->data()['paymentAmount'] === 1500000);
    });

    test('rounds provider fee half away from zero instead of truncating', function () {
        Http::fake(['sandbox.duitku.com/*' => Http::response([
            'statusCode' => '00', 'reference' => 'DS-REF-1', 'amount' => 1500000, 'fee' => 4440.556,
        ])]);

        $result = app(PaymentGatewayManager::class)->driver('duitku')
            ->inquireStatus(duitkuConfig(), new PaymentIntent(['merchant_reference' => 'PI-01TESTREFERENCE']));

        expect($result->gatewayFeeAmount)->toBe('4440.56')
            ->and($result->paidGrossAmount)->toBe('1500000.00');
    });

    test('rounds a string fee in a callback', function () {
        $payload = duitkuCallbackPayload();
        $payload['fee'] = '4440.556';

        $parsed = app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload));

        expect($parsed->gatewayFeeAmount)->toBe('4440.56');
    });
});

describe('DuitkuPaymentGatewayDriver partial payment callbacks', function () {
    test('two same-amount partial payments with different publisherOrderId have distinct event ids', function () {
        $driver = app(PaymentGatewayManager::class)->driver('duitku');
        $first = duitkuCallbackPayload(amount: '500000');
        $first['publisherOrderId'] = 'PUB-AAA';
        $second = duitkuCallbackPayload(amount: '500000');
        $second['publisherOrderId'] = 'PUB-BBB';

        $a = $driver->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($first));
        $b = $driver->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($second));
        $replay = $driver->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($first));

        expect($a->providerEventId)->not->toBe($b->providerEventId)
            ->and($a->providerEventId)->toBe($replay->providerEventId)
            ->and($a->providerEventId)->toBe(hash('sha256', 'duitku:PI-01TESTREFERENCE:DS-REF-777:PUB-AAA:00:500000.00'))
            ->and($a->providerTransactionId)->toBe('PUB-AAA');
    });

    test('rejects a non-numeric callback amount even when correctly signed', function (string $amount) {
        $payload = duitkuCallbackPayload(amount: $amount);

        expect(fn () => app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook(duitkuConfig(), duitkuWebhookRequest($payload)))
            ->toThrow(WebhookSignatureException::class);
    })->with(['letters' => ['abc'], 'scientific' => ['1e5'], 'negative' => ['-100'], 'trailing dot' => ['100.'], 'spaces' => [' 100']]);

    test('rejects a whitespace-only callback key and falls back to api key', function () {
        $config = duitkuConfig();
        $config->webhook_secret_encrypted = '   ';

        $payload = app(PaymentGatewayManager::class)->driver('duitku')
            ->verifyAndParseWebhook($config, duitkuWebhookRequest(duitkuCallbackPayload()));

        expect($payload->status)->toBe(GatewayStatusInquiryResult::STATUS_PAID);
    });
});
