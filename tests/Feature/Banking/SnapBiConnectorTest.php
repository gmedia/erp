<?php

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Branch;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\SnapBiConnection;
use App\Models\SnapBiWebhookEvent;
use App\Services\Banking\SnapBi\PullSnapBiBankStatementAction;
use App\Services\Banking\SnapBi\SnapBiClient;
use App\Services\Banking\SnapBi\SnapBiSignatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;
use Tests\Traits\WebhookTestSupport;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('snap-bi');

beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00 UTC'));
    Cache::flush();

    $this->dns = WebhookTestSupport::fakeDns([
        'snap-bi.example.test' => ['93.184.216.34'],
        'private.snap-bi.example.test' => ['127.0.0.1'],
    ]);

    $this->company = Company::factory()->create(['is_default' => false]);
    $this->branch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->otherBranch = Branch::factory()->create(['company_id' => $this->company->id]);
    $this->account = Account::factory()->create();
    $this->otherAccount = Account::factory()->create();
    $this->fiscalYear = FiscalYear::factory()->create(['status' => 'open']);

    $this->user = CreatesBranchScopedUser::make($this->branch->id, [
        'snap_bi',
        'snap_bi.manage',
        'snap_bi.sync',
        'bank_reconciliation',
        'bank_reconciliation.edit',
    ]);

    $this->reconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'status' => 'in_progress',
        'journal_entry_id' => null,
    ]);

    Sanctum::actingAs($this->user, ['*']);
});

afterEach(function () {
    Carbon::setTestNow();
});

/**
 * @return array{private: string, public: string}
 */
function snapBiKeyPair(): array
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
 * @return array{private: string, public: string}
 */
function snapBiWeakKeyPair(): array
{
    static $pair = null;

    if ($pair === null) {
        $resource = openssl_pkey_new([
            'private_key_bits' => 1024,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        openssl_pkey_export($resource, $privateKey);
        $details = openssl_pkey_get_details($resource);
        $pair = ['private' => $privateKey, 'public' => $details['key']];
    }

    return $pair;
}

function snapBiExpectApiError(callable $callback, int $status, string $errorCode): void
{
    try {
        $callback();
    } catch (ApiErrorException $exception) {
        expect($exception->getStatusCode())->toBe($status)
            ->and($exception->errorCode)->toBe($errorCode);

        return;
    }

    throw new RuntimeException("Expected ApiErrorException [{$errorCode}] was not thrown.");
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function snapBiConnectionPayload(Account $account, array $overrides = []): array
{
    $keys = snapBiKeyPair();

    return array_merge([
        'bank_account_id' => $account->id,
        'name' => 'SNAP BI Sandbox',
        'base_url' => 'https://snap-bi.example.test/',
        'account_no' => '1234567890',
        'partner_id' => 'PARTNER-001',
        'client_id' => 'client-001',
        'client_secret' => 'secret-uji-001',
        'private_key_pem' => $keys['private'],
        'bank_public_key_pem' => $keys['public'],
        'webhook_secret' => 'webhook-secret-001',
        'allowed_webhook_cidrs' => ['203.0.113.0/24'],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function snapBiCreateConnection(
    Company $company,
    Branch $branch,
    Account $account,
    array $overrides = [],
): SnapBiConnection {
    $keys = snapBiKeyPair();

    return SnapBiConnection::query()->create(array_merge([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'bank_account_id' => $account->id,
        'name' => 'SNAP BI Sandbox',
        'provider_code' => 'snap_bi_generic',
        'environment' => 'sandbox',
        'base_url' => 'https://snap-bi.example.test',
        'account_no' => '1234567890',
        'partner_id' => 'PARTNER-001',
        'channel_id' => '95221',
        'client_id' => 'client-001',
        'client_secret_encrypted' => 'secret-uji-001',
        'private_key_pem_encrypted' => $keys['private'],
        'bank_public_key_pem' => $keys['public'],
        'inbound_signature_mode' => 'symmetric_hmac',
        'webhook_secret_encrypted' => 'webhook-secret-001',
        'is_active' => true,
    ], $overrides));
}

/**
 * @param  list<array<string, mixed>>  $statements
 * @param  array<string, mixed>  $balance
 */
function snapBiFakeHttp(array $statements = [], array $balance = [], string $token = 'access-token-001'): void
{
    Http::fake([
        'https://snap-bi.example.test/openapi/v1.0/access-token/b2b' => Http::response([
            'responseCode' => '2007300',
            'responseMessage' => 'Successful',
            'accessToken' => $token,
            'tokenType' => 'Bearer',
            'expiresIn' => '900',
        ], 200),
        'https://snap-bi.example.test/openapi/v1.0/balance-inquiry' => Http::response($balance !== [] ? $balance : [
            'responseCode' => '2001100',
            'responseMessage' => 'Successful',
            'accountNo' => '1234567890',
            'balance' => [
                'availableBalance' => '1500000.00',
                'ledgerBalance' => '1600000.00',
                'currency' => 'IDR',
            ],
        ], 200),
        'https://snap-bi.example.test/openapi/v1.0/bank-statement' => Http::response([
            'responseCode' => '2005500',
            'responseMessage' => 'Successful',
            'data' => ['details' => $statements],
        ], 200),
    ]);
}

/**
 * @return list<array<string, mixed>>
 */
function snapBiStatementRows(): array
{
    return [
        [
            'transactionDate' => '2026-06-10',
            'valueDate' => '2026-06-10',
            'referenceNumber' => 'TRX-001',
            'description' => 'Customer Transfer',
            'creditAmount' => '2500000.00',
            'debitAmount' => '0',
            'runningBalance' => '5000000.00',
        ],
        [
            'transactionDate' => '2026-06-11',
            'valueDate' => null,
            'referenceNumber' => 'TRX-002',
            'description' => 'Bank Fee',
            'creditAmount' => 0,
            'debitAmount' => '15000',
            'runningBalance' => 4985000,
        ],
    ];
}

test('signs B2B token with RSA-SHA256 and rejects invalid or weak private keys', function () {
    $service = app(SnapBiSignatureService::class);
    $keys = snapBiKeyPair();
    $timestamp = $service->formatTimestamp();

    expect($timestamp)->toBe('2026-06-15T10:00:00.000Z');

    $signature = $service->signB2bToken('client-001', $timestamp, $keys['private']);
    $decoded = base64_decode($signature, true);

    expect($decoded)->toBeString()
        ->and(openssl_verify('client-001|' . $timestamp, (string) $decoded, $keys['public'], OPENSSL_ALGO_SHA256))->toBe(1);

    $service->assertValidPrivateKey($keys['private']);

    snapBiExpectApiError(
        fn () => $service->signB2bToken('client-001', $timestamp, 'not-a-private-key'),
        422,
        'snap_bi.invalid_private_key',
    );

    snapBiExpectApiError(
        fn () => $service->assertValidPrivateKey(snapBiWeakKeyPair()['private']),
        422,
        'snap_bi.invalid_private_key',
    );

    $ecKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

    if ($ecKey !== false) {
        openssl_pkey_export($ecKey, $ecPem);
        snapBiExpectApiError(
            fn () => $service->assertValidPrivateKey($ecPem),
            422,
            'snap_bi.invalid_private_key',
        );
    }
});

test('validates strict ISO-8601 timestamps within 300 seconds and numeric external ids', function () {
    $service = app(SnapBiSignatureService::class);

    $service->assertValidTimestamp('2026-06-15T10:00:00Z');
    $service->assertValidTimestamp('2026-06-15T17:00:00+07:00');
    $service->assertValidTimestamp('2026-06-15T10:00:00.123456Z');
    $service->assertValidTimestamp('2026-06-15T09:55:00Z');
    $service->assertValidTimestamp('2026-06-15T10:05:00Z');

    foreach ([
        '2026-06-15T09:54:59Z',
        '2026-06-15T10:05:01Z',
        '2026-06-15T10:00:00',
        'not-a-timestamp',
        '2026-13-40T10:00:00Z',
    ] as $invalid) {
        snapBiExpectApiError(
            fn () => $service->assertValidTimestamp($invalid),
            422,
            'snap_bi.invalid_timestamp',
        );
    }

    $externalId = $service->generateExternalId();
    expect($externalId)->toMatch('/\A\d{1,36}\z/');

    $service->assertValidExternalId($externalId);

    foreach (['', 'ABC123', str_repeat('1', 37)] as $invalid) {
        snapBiExpectApiError(
            fn () => $service->assertValidExternalId($invalid),
            422,
            'snap_bi.invalid_external_id',
        );
    }
});

test('minifies JSON preserving empty objects and signs service requests with canonical query strings', function () {
    $service = app(SnapBiSignatureService::class);
    $keys = snapBiKeyPair();
    $timestamp = '2026-06-15T10:00:00.000Z';

    expect($service->serializeOutboundBody(null))->toBe('')
        ->and($service->serializeOutboundBody([]))->toBe('{}')
        ->and($service->serializeOutboundBody([
            'additionalInfo' => (object) [],
            'path' => 'https://example.com/a/b',
            'name' => 'Ü',
        ]))->toBe('{"additionalInfo":{},"path":"https://example.com/a/b","name":"Ü"}')
        ->and($service->minifyJson(''))->toBe('')
        ->and($service->minifyJson("  \n"))->toBe('')
        ->and($service->minifyJson('{ "additionalInfo" : {} , "nested" : { "a" : 1 } }'))
        ->toBe('{"additionalInfo":{},"nested":{"a":1}}')
        ->and($service->minifyJson('{"list":[]}'))->toBe('{"list":[]}');

    expect(fn () => $service->minifyJson('{not-json'))->toThrow(JsonException::class);

    expect($service->canonicalizeRelativeUrl('openapi/v1.0/test?b=2&a=3&a=1&name=hello%20world&empty='))
        ->toBe('/openapi/v1.0/test?a=1&a=3&b=2&empty=&name=hello%20world')
        ->and($service->canonicalizeRelativeUrl('/path'))->toBe('/path')
        ->and($service->canonicalizeRelativeUrl('path?'))->toBe('/path')
        ->and($service->canonicalizeRelativeUrl('/path?&&'))->toBe('/path');

    $minified = $service->minifyJson(' { "additionalInfo" : {} } ');
    $stringToSign = $service->buildServiceStringToSign(
        'post',
        '/openapi/v1.0/test?b=2&a=1',
        'access-token-001',
        $minified,
        $timestamp,
    );

    expect($stringToSign)->toBe(
        'POST:/openapi/v1.0/test?a=1&b=2:access-token-001:'
        . strtolower(hash('sha256', $minified))
        . ':' . $timestamp,
    );

    $signature = $service->signServiceSignature(
        'POST',
        '/openapi/v1.0/test?b=2&a=1',
        'access-token-001',
        $minified,
        $timestamp,
        'secret-uji-001',
    );

    expect($signature)->toBe(base64_encode(hash_hmac('sha512', $stringToSign, 'secret-uji-001', true)));

    $rawBody = ' { "additionalInfo" : {} } ';

    expect($service->verifyInboundRequest(
        'symmetric_hmac',
        'POST',
        '/openapi/v1.0/test?b=2&a=1',
        $rawBody,
        $timestamp,
        $signature,
        'access-token-001',
        null,
        'secret-uji-001',
    ))->toBeTrue()
        ->and($service->verifyInboundRequest(
            'symmetric_hmac',
            'POST',
            '/openapi/v1.0/test?b=2&a=1',
            $rawBody,
            $timestamp,
            $signature,
            'access-token-001',
            null,
            'wrong-secret',
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'symmetric_hmac',
            'POST',
            '/openapi/v1.0/test?b=2&a=1',
            $rawBody,
            $timestamp,
            $signature,
            'access-token-001',
            null,
            null,
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'unknown',
            'POST',
            '/openapi/v1.0/test?b=2&a=1',
            $rawBody,
            $timestamp,
            $signature,
            'access-token-001',
            null,
            'secret-uji-001',
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'symmetric_hmac',
            'POST',
            '/openapi/v1.0/test?b=2&a=1',
            '{broken-json',
            $timestamp,
            $signature,
            'access-token-001',
            null,
            'secret-uji-001',
        ))->toBeFalse();

    // Webhook tanpa bearer token: accessToken null menjadi string kosong pada StringToSign.
    $webhookStringToSign = $service->buildServiceStringToSign(
        'POST',
        '/webhooks/snap-bi',
        '',
        '{"additionalInfo":{}}',
        $timestamp,
    );
    $webhookRawSignature = '';
    openssl_sign($webhookStringToSign, $webhookRawSignature, $keys['private'], OPENSSL_ALGO_SHA256);
    $webhookSignature = base64_encode($webhookRawSignature);

    expect($service->verifyInboundRequest(
        'asymmetric_rsa',
        'POST',
        '/webhooks/snap-bi',
        '{"additionalInfo":{}}',
        $timestamp,
        $webhookSignature,
        null,
        $keys['public'],
        null,
    ))->toBeTrue()
        ->and($service->verifyInboundRequest(
            'asymmetric_rsa',
            'POST',
            '/webhooks/snap-bi',
            '{"additionalInfo":{}}',
            $timestamp,
            base64_encode('bad-signature'),
            null,
            $keys['public'],
            null,
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'asymmetric_rsa',
            'POST',
            '/webhooks/snap-bi',
            '{"additionalInfo":{}}',
            $timestamp,
            'not-base64!!!',
            null,
            $keys['public'],
            null,
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'asymmetric_rsa',
            'POST',
            '/webhooks/snap-bi',
            '{"additionalInfo":{}}',
            $timestamp,
            $webhookSignature,
            null,
            'not-a-public-key',
            null,
        ))->toBeFalse()
        ->and($service->verifyInboundRequest(
            'asymmetric_rsa',
            'POST',
            '/webhooks/snap-bi',
            '{"additionalInfo":{}}',
            $timestamp,
            $webhookSignature,
            null,
            null,
            null,
        ))->toBeFalse();
});

test('encrypts connection secrets, hides them from serialization, and persists webhook event schema', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    $raw = DB::table('snap_bi_connections')->where('id', $connection->id)->first();

    expect($connection->ulid)->toHaveLength(26)
        ->and($connection->client_secret_encrypted)->toBe('secret-uji-001')
        ->and($raw->client_secret_encrypted)->not->toBe('secret-uji-001')
        ->and($raw->private_key_pem_encrypted)->not->toBe(snapBiKeyPair()['private'])
        ->and($connection->toArray())->not->toHaveKeys([
            'client_secret_encrypted',
            'private_key_pem_encrypted',
            'webhook_secret_encrypted',
        ])
        ->and($connection->company->id)->toBe($this->company->id)
        ->and($connection->branch->id)->toBe($this->branch->id)
        ->and($connection->bankAccount->id)->toBe($this->account->id);

    $event = SnapBiWebhookEvent::query()->create([
        'company_id' => $this->company->id,
        'snap_bi_connection_id' => $connection->id,
        'external_id' => '123456',
        'event_date_wib' => '2026-06-15',
        'virtual_account_no' => '8800123456789',
        'payment_request_id' => 'PR-001',
        'signature_mode' => 'symmetric_hmac',
        'status' => 'processed',
        'payload' => ['amount' => '100000.00'],
        'response_code' => '2005500',
        'processed_at' => now(),
    ]);

    expect($event->ulid)->toHaveLength(26)
        ->and($event->event_date_wib->toDateString())->toBe('2026-06-15')
        ->and($event->payload)->toBe(['amount' => '100000.00'])
        ->and($event->company->id)->toBe($this->company->id)
        ->and($event->snapBiConnection->id)->toBe($connection->id)
        ->and($event->paymentIntent)->toBeNull()
        ->and($connection->webhookEvents()->count())->toBe(1);
});

test('caches encrypted B2B access token and reuses it across calls', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    snapBiFakeHttp();
    $client = app(SnapBiClient::class);
    $service = app(SnapBiSignatureService::class);
    $keys = snapBiKeyPair();

    expect($client->fetchAccessToken($connection))->toBe('access-token-001')
        ->and($client->fetchAccessToken($connection))->toBe('access-token-001');

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request) use ($service, $keys): bool {
        if (! str_ends_with($request->url(), '/access-token/b2b')) {
            return false;
        }

        $timestamp = $request->header('X-TIMESTAMP')[0] ?? '';
        $signature = $request->header('X-SIGNATURE')[0] ?? '';
        $decoded = base64_decode($signature, true);

        return $request->method() === 'POST'
            && ($request->header('X-CLIENT-KEY')[0] ?? null) === 'client-001'
            && $request->body() === '{"grantType":"client_credentials"}'
            && $decoded !== false
            && openssl_verify('client-001|' . $timestamp, $decoded, $keys['public'], OPENSSL_ALGO_SHA256) === 1
            && $service->formatTimestamp() === $timestamp;
    });

    $cacheKey = "snap_bi:b2b_token:{$this->company->id}:{$connection->id}";
    $cached = Cache::get($cacheKey);

    expect($cached)->toBeString()
        ->and($cached)->not->toBe('access-token-001')
        ->and(Crypt::decryptString($cached))->toBe('access-token-001');

    Cache::put($cacheKey, 'corrupt-cache-value', 60);

    expect($client->fetchAccessToken($connection))->toBe('access-token-001');
    Http::assertSentCount(2);
});

test('calls balance inquiry with mandatory SNAP headers and valid HMAC signature', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account, ['base_url' => 'https://snap-bi.example.test/']);
    snapBiFakeHttp();
    $service = app(SnapBiSignatureService::class);

    $payload = app(SnapBiClient::class)->inquireBalance($connection);

    expect($payload['responseCode'])->toBe('2001100')
        ->and($payload['balance']['availableBalance'])->toBe('1500000.00');

    Http::assertSent(function (HttpRequest $request) use ($service): bool {
        if (! str_ends_with($request->url(), '/balance-inquiry')) {
            return false;
        }

        $timestamp = $request->header('X-TIMESTAMP')[0] ?? '';
        $signature = $request->header('X-SIGNATURE')[0] ?? '';
        $externalId = $request->header('X-EXTERNAL-ID')[0] ?? '';
        $body = $request->body();
        $decodedBody = json_decode($body, true);
        $stringToSign = $service->buildServiceStringToSign(
            'POST',
            '/openapi/v1.0/balance-inquiry',
            'access-token-001',
            $body,
            $timestamp,
        );

        return $request->method() === 'POST'
            && ($request->header('X-PARTNER-ID')[0] ?? null) === 'PARTNER-001'
            && ($request->header('CHANNEL-ID')[0] ?? null) === '95221'
            && ($request->header('Authorization')[0] ?? null) === 'Bearer access-token-001'
            && preg_match('/\A\d{1,36}\z/', $externalId) === 1
            && is_array($decodedBody)
            && ($decodedBody['accountNo'] ?? null) === '1234567890'
            && $signature === base64_encode(hash_hmac('sha512', $stringToSign, 'secret-uji-001', true));
    });
});

test('pulls statement entries across supported response shapes and rejects malformed entries', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    Http::fake([
        'https://snap-bi.example.test/openapi/v1.0/access-token/b2b' => Http::response([
            'accessToken' => 'access-token-001',
            'expiresIn' => 'not-a-number',
        ], 200),
        'https://snap-bi.example.test/openapi/v1.0/bank-statement' => Http::sequence()
            ->push([
                'responseCode' => '2005500',
                'transactions' => [
                    [
                        'transaction_date' => '2026-06-12',
                        'value_date' => '2026-06-12',
                        'reference_number' => 'REF-SNAKE',
                        'description' => 'Snake Case Row',
                        'debit_amount' => '1000.50',
                        'credit_amount' => '',
                        'running_balance' => '',
                    ],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'records' => [
                    [
                        'date' => '2026-06-13',
                        'reference' => '',
                        'remark' => 'Record Row',
                        'debit' => 0,
                        'credit' => '2000.25',
                        'balance' => '9000.00',
                    ],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'data' => [
                    [
                        'date' => '2026-06-14',
                        'reference' => str_repeat('R', 130),
                        'narrative' => 'Data List Row',
                        'debit' => 0,
                        'credit' => '3000.00',
                        'balance' => '12000.00',
                    ],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'details' => [
                    [
                        'transactionDate' => '2026-06-15',
                        'description' => 'Missing Amounts',
                        'debitAmount' => 'not-a-number',
                    ],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'details' => [
                    ['description' => 'Missing Date'],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'details' => [
                    ['transactionDate' => '2026-06-15', 'valueDate' => 'not-a-date'],
                ],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'details' => ['not-an-array'],
            ], 200)
            ->push([
                'responseCode' => '2005500',
                'details' => [],
            ], 200),
    ]);

    $client = app(SnapBiClient::class);

    $first = $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15');
    expect($first)->toHaveCount(1)
        ->and($first[0]['transaction_date'])->toBe('2026-06-12')
        ->and($first[0]['value_date'])->toBe('2026-06-12')
        ->and($first[0]['reference_number'])->toBe('REF-SNAKE')
        ->and($first[0]['description'])->toBe('Snake Case Row')
        ->and($first[0]['debit_amount'])->toBe('1000.50')
        ->and($first[0]['credit_amount'])->toBe('0.00')
        ->and($first[0]['running_balance'])->toBeNull();

    $second = $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15');
    expect($second[0]['transaction_date'])->toBe('2026-06-13')
        ->and($second[0]['reference_number'])->toBeNull()
        ->and($second[0]['credit_amount'])->toBe('2000.25')
        ->and($second[0]['running_balance'])->toBe('9000.00');

    $third = $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15');
    expect($third[0]['transaction_date'])->toBe('2026-06-14')
        ->and($third[0]['reference_number'])->toBe(str_repeat('R', 120))
        ->and($third[0]['description'])->toBe('Data List Row');

    snapBiExpectApiError(
        fn () => $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15'),
        502,
        'snap_bi.invalid_response',
    );

    snapBiExpectApiError(
        fn () => $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15'),
        502,
        'snap_bi.invalid_response',
    );

    snapBiExpectApiError(
        fn () => $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15'),
        502,
        'snap_bi.invalid_response',
    );

    snapBiExpectApiError(
        fn () => $client->pullStatementEntries($connection, '2026-06-01', '2026-06-15'),
        502,
        'snap_bi.invalid_response',
    );

    expect($client->pullStatementEntries($connection, '2026-06-01', '2026-06-15'))->toBe([]);
});

test('fails closed on SSRF private addresses and inactive connections before any outbound call', function () {
    $client = app(SnapBiClient::class);

    $private = snapBiCreateConnection($this->company, $this->branch, $this->account, ['base_url' => 'https://private.snap-bi.example.test']);
    Http::fake();
    snapBiExpectApiError(
        fn () => $client->inquireBalance($private),
        422,
        'webhook.url_ip_not_allowed',
    );
    Http::assertNothingSent();

    $inactive = snapBiCreateConnection($this->company, $this->branch, $this->account, ['is_active' => false]);
    snapBiExpectApiError(
        fn () => $client->fetchAccessToken($inactive),
        422,
        'snap_bi.connection_inactive',
    );
    Http::assertNothingSent();
});

test('fails closed on token upstream errors, malformed responses, and transport failures', function () {
    $client = app(SnapBiClient::class);
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);

    $tokenSequence = Http::sequence()
        ->push(['message' => 'down'], 500)
        ->push('', 302)
        ->push(['responseCode' => '2007300'], 200)
        ->push(['responseCode' => '4017300', 'accessToken' => 'token'], 200)
        ->push(['responseCode' => ['invalid'], 'accessToken' => 'token'], 200)
        ->push('not-json', 200)
        ->pushFailedConnection('Connection timed out')
        ->push(['accessToken' => 'access-token-001', 'expiresIn' => 0], 200);

    Http::fake([
        'https://snap-bi.example.test/openapi/v1.0/access-token/b2b' => $tokenSequence,
        'https://snap-bi.example.test/openapi/v1.0/balance-inquiry' => Http::response([
            'responseCode' => '5001100',
            'responseMessage' => 'Failed',
        ], 200),
    ]);

    foreach ([
        ['snap_bi.upstream_error', 502],
        ['snap_bi.upstream_error', 502],
        ['snap_bi.invalid_response', 502],
        ['snap_bi.upstream_error', 502],
        ['snap_bi.invalid_response', 502],
        ['snap_bi.invalid_response', 502],
        ['snap_bi.transport_error', 502],
    ] as [$code, $status]) {
        snapBiExpectApiError(
            fn () => $client->fetchAccessToken($connection),
            $status,
            $code,
        );
    }

    snapBiExpectApiError(
        fn () => $client->inquireBalance($connection),
        502,
        'snap_bi.upstream_error',
    );
});

test('pulls intraday statement into non-destructive BankStatementImport and deduplicates on repeat', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    snapBiFakeHttp(snapBiStatementRows());

    $response = postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ]);

    $response->assertCreated()
        ->assertJsonPath('data.import.driver', 'snap_bi')
        ->assertJsonPath('data.import.imported_rows_count', 2)
        ->assertJsonPath('data.import.skipped_duplicates_count', 0)
        ->assertJsonPath('data.import.total_debit', '15000.00')
        ->assertJsonPath('data.import.total_credit', '2500000.00')
        ->assertJsonPath('data.import.original_filename', 'snap-bi-2026-06-01-2026-06-15.json')
        ->assertJsonPath('data.imported_rows', 2)
        ->assertJsonPath('data.skipped_duplicates', 0)
        ->assertJsonPath('data.connection.last_sync_status', 'success')
        ->assertJsonPath('data.connection.last_sync_summary', 'Imported 2 row(s), skipped 0 duplicate(s).');

    $import = BankStatementImport::query()->firstOrFail();

    expect($import->driver)->toBe('snap_bi')
        ->and($import->file_path)->toStartWith("snap-bi://{$connection->ulid}/")
        ->and($import->imported_by_user_id)->toBe($this->user->id)
        ->and($import->bank_reconciliation_id)->toBe($this->reconciliation->id)
        ->and($import->bank_account_id)->toBe($this->account->id)
        ->and($import->ulid)->toHaveLength(26)
        ->and($response->json('data.import.ulid'))->toBe($import->ulid);

    $lines = BankStatementLine::query()->orderBy('transaction_date')->get();

    expect($lines)->toHaveCount(2)
        ->and($lines->pluck('bank_statement_import_id')->unique()->all())->toBe([$import->id])
        ->and($lines->pluck('match_status')->unique()->all())->toBe([BankStatementLine::MATCH_STATUS_UNMATCHED])
        ->and($lines->pluck('matched_journal_entry_line_id')->filter()->all())->toBe([])
        ->and(JournalEntry::count())->toBe(0);

    $identity = implode("\x1F", [
        (string) $this->company->id,
        (string) $this->account->id,
        '2026-06-10',
        'TRX-001',
        '0.00',
        '2500000.00',
        'customer transfer',
    ]);

    expect($lines[0]->line_hash)->toBe(hash('sha256', $identity . "\x1F" . 0))
        ->and($lines[0]->net_amount)->toBe('2500000.00')
        ->and($lines[1]->line_hash)->toHaveLength(64)
        ->and($lines[1]->net_amount)->toBe('-15000.00');

    $connection->refresh();
    expect($connection->last_synced_at)->not->toBeNull()
        ->and($connection->last_sync_status)->toBe('success');

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])
        ->assertCreated()
        ->assertJsonPath('data.imported_rows', 0)
        ->assertJsonPath('data.skipped_duplicates', 2)
        ->assertJsonPath('data.import.total_debit', '0.00')
        ->assertJsonPath('data.import.total_credit', '0.00');

    expect(BankStatementImport::count())->toBe(2)
        ->and(BankStatementLine::count())->toBe(2);

    Http::assertSentCount(3);

    getJson("/api/bank-reconciliations/{$this->reconciliation->ulid}/statement-lines")
        ->assertOk()
        ->assertJsonPath('meta.total', 2)
        ->assertJsonPath('data.0.bank_statement_import_ulid', $import->ulid);
});

test('imports identical rows in one pull using occurrence index and skips on repeat', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    $duplicateRows = [
        [
            'transactionDate' => '2026-06-10',
            'referenceNumber' => 'SAME-REF',
            'description' => 'Duplicate Row',
            'creditAmount' => '500.00',
            'debitAmount' => '0',
        ],
        [
            'transactionDate' => '2026-06-10',
            'referenceNumber' => 'SAME-REF',
            'description' => 'Duplicate Row',
            'creditAmount' => '500.00',
            'debitAmount' => '0',
        ],
    ];
    snapBiFakeHttp($duplicateRows);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertCreated()->assertJsonPath('data.imported_rows', 2);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertCreated()
        ->assertJsonPath('data.imported_rows', 0)
        ->assertJsonPath('data.skipped_duplicates', 2);

    expect(BankStatementLine::count())->toBe(2)
        ->and(BankStatementLine::query()->distinct()->count('line_hash'))->toBe(2);
});

test('records failed sync status and returns 502 when upstream pull fails', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    Http::fake([
        'https://snap-bi.example.test/openapi/v1.0/access-token/b2b' => Http::response(['message' => 'down'], 500),
    ]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'snap_bi.upstream_error');

    $connection->refresh();

    expect($connection->last_sync_status)->toBe('failed')
        ->and($connection->last_synced_at)->not->toBeNull()
        ->and($connection->last_sync_summary)->toContain('HTTP 500')
        ->and(BankStatementImport::count())->toBe(0);
});

test('rejects closed reconciliation, mismatched account, and foreign reconciliation before outbound calls', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    Http::fake();

    $this->reconciliation->update(['status' => 'completed']);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.reconciliation_closed');

    $mismatch = BankReconciliation::factory()->create([
        'account_id' => $this->otherAccount->id,
        'branch_id' => $this->branch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'status' => 'in_progress',
        'journal_entry_id' => null,
    ]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $mismatch->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.account_mismatch');

    $foreignBranch = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $this->otherBranch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_start' => '2026-07-01',
        'period_end' => '2026-07-31',
        'status' => 'in_progress',
        'journal_entry_id' => null,
    ]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $foreignBranch->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertNotFound();

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $foreignCompany = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $otherCompanyBranch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_start' => '2026-08-01',
        'period_end' => '2026-08-31',
        'status' => 'in_progress',
        'journal_entry_id' => null,
    ]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $foreignCompany->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertNotFound();

    Http::assertNothingSent();
});

test('pull action rejects a reconciliation with journal entry and cross-company connection', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    $action = app(PullSnapBiBankStatementAction::class);

    $closed = $this->reconciliation->replicate(['ulid']);
    $closed->journal_entry_id = 123;

    snapBiExpectApiError(
        fn () => $action->execute($connection, $closed, '2026-06-01', '2026-06-15', $this->user->id),
        422,
        'snap_bi.reconciliation_closed',
    );

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $foreignReconciliation = BankReconciliation::factory()->create([
        'account_id' => $this->account->id,
        'branch_id' => $otherBranch->id,
        'fiscal_year_id' => $this->fiscalYear->id,
        'period_start' => '2026-09-01',
        'period_end' => '2026-09-30',
        'status' => 'in_progress',
        'journal_entry_id' => null,
    ]);

    snapBiExpectApiError(
        fn () => $action->execute($connection, $foreignReconciliation, '2026-06-01', '2026-06-15', $this->user->id),
        422,
        'snap_bi.account_mismatch',
    );
});

test('creates, lists, shows, updates, and deletes a SNAP BI connection with secrets redacted', function () {
    $keys = snapBiKeyPair();
    $payload = snapBiConnectionPayload($this->account);

    $createdResponse = postJson('/api/snap-bi/connections', $payload);

    $createdResponse->assertCreated()
        ->assertJsonPath('data.name', 'SNAP BI Sandbox')
        ->assertJsonPath('data.provider_code', 'snap_bi_generic')
        ->assertJsonPath('data.environment', 'sandbox')
        ->assertJsonPath('data.base_url', 'https://snap-bi.example.test')
        ->assertJsonPath('data.token_path', '/openapi/v1.0/access-token/b2b')
        ->assertJsonPath('data.balance_inquiry_path', '/openapi/v1.0/balance-inquiry')
        ->assertJsonPath('data.bank_statement_path', '/openapi/v1.0/bank-statement')
        ->assertJsonPath('data.channel_id', '95221')
        ->assertJsonPath('data.inbound_signature_mode', 'symmetric_hmac')
        ->assertJsonPath('data.allowed_webhook_cidrs', ['203.0.113.0/24'])
        ->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.has_client_secret', true)
        ->assertJsonPath('data.has_private_key', true)
        ->assertJsonPath('data.has_bank_public_key', true)
        ->assertJsonPath('data.has_webhook_secret', true)
        ->assertJsonMissingPath('data.client_secret_encrypted')
        ->assertJsonMissingPath('data.private_key_pem_encrypted')
        ->assertJsonMissingPath('data.webhook_secret_encrypted')
        ->assertJsonMissingPath('data.client_secret')
        ->assertJsonMissingPath('data.private_key_pem');

    $content = (string) $createdResponse->getContent();
    expect($content)->not->toContain('secret-uji-001')
        ->and($content)->not->toContain('webhook-secret-001')
        ->and($content)->not->toContain('BEGIN PRIVATE KEY');

    $created = $createdResponse->json('data');
    $ulid = $created['ulid'];

    expect($ulid)->toHaveLength(26)
        ->and($created['branch_id'])->toBe($this->branch->id);

    $connection = SnapBiConnection::query()->where('ulid', $ulid)->firstOrFail();
    $raw = DB::table('snap_bi_connections')->where('id', $connection->id)->first();

    expect($raw->client_secret_encrypted)->not->toBe('secret-uji-001')
        ->and($connection->client_secret_encrypted)->toBe('secret-uji-001')
        ->and(trim($connection->private_key_pem_encrypted))->toBe(trim($keys['private']));

    getJson('/api/snap-bi/connections')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.ulid', $ulid);

    getJson("/api/snap-bi/connections/{$ulid}")
        ->assertOk()
        ->assertJsonPath('data.id', $connection->id);

    getJson("/api/snap-bi/connections/{$connection->id}")->assertNotFound();

    putJson("/api/snap-bi/connections/{$ulid}", [
        'name' => 'SNAP BI Production',
        'environment' => 'production',
        'is_active' => false,
        'token_path' => 'openapi/v1.1/token',
        'inbound_signature_mode' => 'asymmetric_rsa',
    ])
        ->assertOk()
        ->assertJsonPath('data.name', 'SNAP BI Production')
        ->assertJsonPath('data.environment', 'production')
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.token_path', '/openapi/v1.1/token')
        ->assertJsonPath('data.inbound_signature_mode', 'asymmetric_rsa')
        ->assertJsonPath('data.has_client_secret', true)
        ->assertJsonPath('data.has_private_key', true)
        ->assertJsonPath('data.has_webhook_secret', true);

    $connection->refresh();
    expect($connection->client_secret_encrypted)->toBe('secret-uji-001')
        ->and($connection->webhook_secret_encrypted)->toBe('webhook-secret-001');

    putJson("/api/snap-bi/connections/{$ulid}", [
        'client_secret' => 'secret-baru',
        'webhook_secret' => 'webhook-baru',
        'private_key_pem' => $keys['private'],
        'branch_id' => null,
    ])->assertOk()
        ->assertJsonPath('data.has_client_secret', true)
        ->assertJsonPath('data.has_webhook_secret', true);

    $connection->refresh();
    expect($connection->client_secret_encrypted)->toBe('secret-baru')
        ->and($connection->webhook_secret_encrypted)->toBe('webhook-baru')
        ->and(trim($connection->private_key_pem_encrypted))->toBe(trim($keys['private']));

    deleteJson("/api/snap-bi/connections/{$ulid}")->assertNoContent();
    expect(SnapBiConnection::query()->whereKey($connection->id)->exists())->toBeFalse();
});

test('rejects deleting a SNAP BI connection that still has webhook events', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    SnapBiWebhookEvent::query()->create([
        'company_id' => $this->company->id,
        'snap_bi_connection_id' => $connection->id,
        'external_id' => '123456',
        'event_date_wib' => '2026-06-15',
        'signature_mode' => 'symmetric_hmac',
        'status' => 'processed',
        'payload' => ['status' => 'ok'],
    ]);

    deleteJson("/api/snap-bi/connections/{$connection->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.connection_in_use');

    expect(SnapBiConnection::query()->whereKey($connection->id)->exists())->toBeTrue();
});

test('rejects invalid SNAP BI connection payloads, weak keys, and private URLs', function () {
    $keys = snapBiKeyPair();

    postJson('/api/snap-bi/connections', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors([
            'bank_account_id',
            'name',
            'base_url',
            'account_no',
            'partner_id',
            'client_id',
            'client_secret',
            'private_key_pem',
        ]);

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'private_key_pem' => snapBiWeakKeyPair()['private'],
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.invalid_private_key');

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'base_url' => 'https://127.0.0.1',
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'base_url' => 'https://private.snap-bi.example.test',
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'base_url' => 'http://snap-bi.example.test',
    ]))
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_scheme_not_allowed');

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'inbound_signature_mode' => 'invalid-mode',
        'allowed_webhook_cidrs' => 'not-an-array',
    ]))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['inbound_signature_mode', 'allowed_webhook_cidrs']);

    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);

    putJson("/api/snap-bi/connections/{$connection->ulid}", [
        'private_key_pem' => 'not-a-private-key',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.invalid_private_key');

    putJson("/api/snap-bi/connections/{$connection->ulid}", [
        'base_url' => 'https://127.0.0.1',
    ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'webhook.url_ip_not_allowed');

    expect($keys['private'])->not->toBe('');
});

test('enforces company, branch, and permission isolation on SNAP BI endpoints', function () {
    $own = snapBiCreateConnection($this->company, $this->branch, $this->account);
    $otherBranchConnection = snapBiCreateConnection($this->company, $this->branch, $this->account, ['branch_id' => $this->otherBranch->id]);

    $otherCompany = Company::factory()->create(['is_default' => false]);
    $otherCompanyBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherCompanyConnection = snapBiCreateConnection($otherCompany, $otherCompanyBranch, Account::factory()->create());

    getJson('/api/snap-bi/connections')
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.ulid', $own->ulid);

    getJson("/api/snap-bi/connections/{$otherBranchConnection->ulid}")->assertNotFound();
    putJson("/api/snap-bi/connections/{$otherBranchConnection->ulid}", ['name' => 'Blocked'])->assertNotFound();
    deleteJson("/api/snap-bi/connections/{$otherBranchConnection->ulid}")->assertNotFound();
    postJson("/api/snap-bi/connections/{$otherBranchConnection->ulid}/balance-inquiry")->assertNotFound();
    postJson("/api/snap-bi/connections/{$otherBranchConnection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertNotFound();

    getJson("/api/snap-bi/connections/{$otherCompanyConnection->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/snap-bi/connections/{$otherCompanyConnection->ulid}", ['name' => 'Blocked'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    deleteJson("/api/snap-bi/connections/{$otherCompanyConnection->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/snap-bi/connections/{$otherCompanyConnection->ulid}/balance-inquiry")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/snap-bi/connections/{$otherCompanyConnection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'branch_id' => $otherCompanyBranch->id,
    ]))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    $allBranchUser = CreatesBranchScopedUser::make(
        $this->branch->id,
        ['snap_bi', 'snap_bi.manage', 'snap_bi.sync'],
        ['view_all_branches'],
    );
    Sanctum::actingAs($allBranchUser, ['*']);

    $allBranchCreated = postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account, [
        'name' => 'Company Wide Connection',
    ]))->assertCreated();

    expect($allBranchCreated->json('data.branch_id'))->toBeNull();

    $allBranchUlid = $allBranchCreated->json('data.ulid');

    putJson("/api/snap-bi/connections/{$allBranchUlid}", [
        'branch_id' => $this->otherBranch->id,
    ])->assertOk()->assertJsonPath('data.branch_id', $this->otherBranch->id);

    getJson('/api/snap-bi/connections')->assertOk()->assertJsonPath('meta.total', 3);

    $noPermission = CreatesBranchScopedUser::make($this->branch->id, []);
    Sanctum::actingAs($noPermission, ['*']);

    getJson('/api/snap-bi/connections')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');

    $viewOnly = CreatesBranchScopedUser::make($this->branch->id, ['snap_bi']);
    Sanctum::actingAs($viewOnly, ['*']);

    postJson('/api/snap-bi/connections', snapBiConnectionPayload($this->account))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});

test('performs balance inquiry, rejects inactive connections, and validates pull statement payloads', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    snapBiFakeHttp();

    postJson("/api/snap-bi/connections/{$connection->ulid}/balance-inquiry")
        ->assertOk()
        ->assertJsonPath('data.responseCode', '2001100')
        ->assertJsonPath('data.balance.availableBalance', '1500000.00');

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['reconciliation_ulid', 'from_date', 'to_date']);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => $this->reconciliation->ulid,
        'from_date' => '2026-06-15',
        'to_date' => '2026-06-01',
    ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['to_date']);

    postJson("/api/snap-bi/connections/{$connection->ulid}/pull-statement", [
        'reconciliation_ulid' => (string) Str::ulid(),
        'from_date' => '2026-06-01',
        'to_date' => '2026-06-15',
    ])->assertNotFound();

    Http::fake();
    $connection->update(['is_active' => false]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/balance-inquiry")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'snap_bi.connection_inactive');

    Http::assertNothingSent();
});

test('fails closed on balance inquiry upstream errors and invalid responses', function () {
    $connection = snapBiCreateConnection($this->company, $this->branch, $this->account);
    Http::fake([
        'https://snap-bi.example.test/openapi/v1.0/access-token/b2b' => Http::response([
            'accessToken' => 'access-token-001',
            'expiresIn' => '900',
        ], 200),
        'https://snap-bi.example.test/openapi/v1.0/balance-inquiry' => Http::sequence()
            ->push('not-json', 200)
            ->push(['message' => 'Internal Server Error'], 500),
    ]);

    postJson("/api/snap-bi/connections/{$connection->ulid}/balance-inquiry")
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'snap_bi.invalid_response');

    postJson("/api/snap-bi/connections/{$connection->ulid}/balance-inquiry")
        ->assertStatus(502)
        ->assertJsonPath('error_code', 'snap_bi.upstream_error');
});
