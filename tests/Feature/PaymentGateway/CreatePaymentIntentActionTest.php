<?php

use App\Actions\PaymentGateway\CancelActivePaymentIntentsAction;
use App\Actions\PaymentGateway\CreatePaymentIntentAction;
use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\CustomerSubscription;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class)->group('payment-gateways');

/**
 * Driver tiruan: merekam panggilan dan memotret status baris DB saat createIntent berjalan.
 */
function fakeVirtualAccountDriver(): PaymentGatewayDriver
{
    return new class implements PaymentGatewayDriver
    {
        public int $createCalls = 0;

        public ?string $statusSeenDuringCreate = null;

        public ?CreatePaymentIntentInput $lastInput = null;

        public bool $failOnCreate = false;

        public bool $failOnCancel = false;

        /** Dipanggil di dalam createIntent (simulasi webhook super-cepat). */
        public ?Closure $onCreate = null;

        /** Dipanggil di dalam cancelIntent (simulasi webhook pelunasan bersamaan). */
        public ?Closure $onCancel = null;

        /** @var list<string> */
        public array $cancelled = [];

        public function driverKey(): string
        {
            return 'fake_va';
        }

        public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
        {
            $this->createCalls++;
            $this->lastInput = $input;
            $this->statusSeenDuringCreate = PaymentIntent::query()
                ->where('merchant_reference', $input->merchantReference)
                ->value('status');

            if ($this->onCreate !== null) {
                ($this->onCreate)($input);
            }

            if ($this->failOnCreate) {
                throw new RuntimeException('connection timeout');
            }

            return new GatewayIntentResult(
                providerIntentId: 'prov-' . $input->merchantReference,
                presentation: ['va_number' => '8808123456789012'],
            );
        }

        public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void
        {
            if ($this->onCancel !== null) {
                ($this->onCancel)($intent);
            }
            if ($this->failOnCancel) {
                throw new RuntimeException('provider already expired');
            }
            $this->cancelled[] = (string) $intent->provider_intent_id;
        }

        public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
        {
            return new GatewayStatusInquiryResult(GatewayStatusInquiryResult::STATUS_PENDING);
        }

        public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
        {
            throw new LogicException('not used');
        }
    };
}

/**
 * @param  array<string, mixed>  $configOverrides
 * @param  array<string, mixed>  $invoiceOverrides
 * @return array{company: Company, branch: Branch, config: PaymentGatewayConfig, invoice: CustomerInvoice, driver: PaymentGatewayDriver}
 */
function paymentIntentWorld(array $configOverrides = [], array $invoiceOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create();
    $version = CoaVersion::factory()->create();
    $account = fn (string $code) => Account::factory()->create(['coa_version_id' => $version->id, 'code' => $code]);

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => 'fake_va',
        'display_label' => 'Pembayaran Otomatis VA & QRIS',
        'is_active' => true,
        'credentials_encrypted' => ['api_key' => 'rahasia-kredensial-123'],
        'webhook_secret_encrypted' => 'rahasia-webhook-456',
        'supported_channels' => [
            'virtual_account' => ['BCA' => ['flat_fee' => '4000', 'percent_fee' => '0.50']],
            'payment_link' => ['LINK' => []],
        ],
        'clearing_account_id' => $account('CLR-1')->id,
        'settlement_bank_account_id' => $account('BNK-1')->id,
        'fee_expense_account_id' => $account('FEE-1')->id,
        ...$configOverrides,
    ]);

    $invoice = CustomerInvoice::factory()->sent()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'currency' => 'IDR',
        'grand_total' => '1000000.00',
        'amount_received' => '0.00',
        'amount_due' => '1000000.00',
        ...$invoiceOverrides,
    ]);

    $driver = fakeVirtualAccountDriver();
    app(PaymentGatewayManager::class)->extend('fake_va', fn () => $driver);

    return ['company' => $company, 'branch' => $branch, 'config' => $config, 'invoice' => $invoice, 'driver' => $driver];
}

function createPaymentIntentFor(array $world, string $category = 'virtual_account', string $code = 'BCA', ?string $key = null): PaymentIntent
{
    return app(CreatePaymentIntentAction::class)->execute(
        $world['invoice'],
        $world['config'],
        $category,
        $code,
        $key ?? (string) str()->ulid(),
    );
}

function expectPaymentGatewayError(callable $callback, int $status, string $errorCode): void
{
    try {
        $callback();
    } catch (ApiErrorException $e) {
        expect($e->getStatusCode())->toBe($status)->and($e->errorCode)->toBe($errorCode);

        return;
    }

    throw new RuntimeException("Expected ApiErrorException {$errorCode} was not thrown.");
}

describe('PaymentGatewayManager', function () {
    test('resolves extended and config-registered drivers and rejects unknown drivers', function () {
        $manager = new PaymentGatewayManager(app());
        $manager->extend('fake_va', fn () => fakeVirtualAccountDriver());

        expect($manager->driver('fake_va'))->toBeInstanceOf(PaymentGatewayDriver::class)
            ->and($manager->has('fake_va'))->toBeTrue()
            ->and($manager->has('missing'))->toBeFalse();

        app()->instance('testing.payment-gateway.driver', fakeVirtualAccountDriver());
        config(['payment-gateways.drivers' => ['from_config' => 'testing.payment-gateway.driver']]);
        expect($manager->driver('from_config'))->toBeInstanceOf(PaymentGatewayDriver::class);

        expectPaymentGatewayError(fn () => $manager->driver('missing'), 422, 'payment_gateway.driver_not_registered');
    });
});

describe('CreatePaymentIntentAction', function () {
    test('persists the row as created before the driver call, then moves to awaiting_payment', function () {
        $world = paymentIntentWorld();

        $intent = createPaymentIntentFor($world);

        expect($world['driver']->statusSeenDuringCreate)->toBe(PaymentIntent::STATUS_CREATED)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
            ->and($intent->provider_intent_id)->toBe('prov-' . $intent->merchant_reference)
            ->and($intent->presentation_payload)->toBe(['va_number' => '8808123456789012'])
            ->and($intent->merchant_reference)->toStartWith('PI-')
            ->and($intent->merchant_reference)->toBe('PI-' . strtoupper($intent->ulid))
            ->and($intent->company_id)->toBe($world['company']->id)
            ->and($intent->customer_invoice_id)->toBe($world['invoice']->id)
            ->and($world['driver']->lastInput->amount)->toBe('1000000.00');
    });

    test('marks the row failed and rethrows a controlled error when the driver fails', function () {
        $world = paymentIntentWorld();
        $world['driver']->failOnCreate = true;

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, key: 'key-fail-1'), 502, 'payment_gateway.provider_request_failed');

        $row = PaymentIntent::query()->where('idempotency_key', 'key-fail-1')->firstOrFail();
        expect($row->status)->toBe(PaymentIntent::STATUS_FAILED);
    });

    test('rejects domestic channels for non-IDR invoices', function (string $category) {
        $world = paymentIntentWorld(invoiceOverrides: ['currency' => 'USD']);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, $category), 422, 'payment_gateway.currency_not_supported_by_channel');

        expect(PaymentIntent::query()->count())->toBe(0)
            ->and($world['driver']->createCalls)->toBe(0);
    })->with(['virtual_account', 'qris', 'ewallet']);

    test('allows non-domestic categories for non-IDR invoices', function () {
        $world = paymentIntentWorld(invoiceOverrides: ['currency' => 'USD']);

        $intent = createPaymentIntentFor($world, 'payment_link', 'LINK');

        expect($intent->currency)->toBe('USD')->and($intent->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('copies the invoice exchange rate onto foreign currency payment link intents', function () {
        $world = paymentIntentWorld(invoiceOverrides: ['currency' => 'USD', 'exchange_rate' => '15850.500000']);

        $intent = createPaymentIntentFor($world, 'payment_link', 'LINK');

        expect($intent->fresh()->exchange_rate)->toBe('15850.500000');
    });

    test('defaults the intent exchange rate to 1.000000 for IDR invoices', function () {
        $world = paymentIntentWorld();

        expect(createPaymentIntentFor($world)->fresh()->exchange_rate)->toBe('1.000000');
    });

    test('merchant mode keeps surcharge at zero', function () {
        $world = paymentIntentWorld(['fee_bearing_mode' => 'merchant']);

        $intent = createPaymentIntentFor($world);

        expect($intent->customer_surcharge_amount)->toBe('0.00')
            ->and($intent->requested_amount)->toBe('1000000.00');
    });

    test('customer mode adds flat plus percent fee with BCMath', function () {
        $world = paymentIntentWorld(['fee_bearing_mode' => 'customer']);

        $intent = createPaymentIntentFor($world);

        // 4000 + 1.000.000 x 0,50% = 9000.00
        expect($intent->customer_surcharge_amount)->toBe('9000.00')
            ->and($intent->requested_amount)->toBe('1009000.00')
            ->and($world['driver']->lastInput->amount)->toBe('1009000.00');
    });

    test('customer mode rounds fractional surcharge half away from zero', function () {
        $world = paymentIntentWorld(
            ['fee_bearing_mode' => 'customer', 'supported_channels' => ['qris' => ['QRIS' => ['percent_fee' => '0.7']]]],
            ['amount_due' => '333.33', 'grand_total' => '333.33'],
        );

        $intent = createPaymentIntentFor($world, 'qris', 'QRIS');

        // 333.33 x 0,7% = 2.33331 -> 2.33
        expect($intent->customer_surcharge_amount)->toBe('2.33')
            ->and($intent->requested_amount)->toBe('335.66');
    });

    test('customer mode without configured channel fee yields zero surcharge', function () {
        $world = paymentIntentWorld(['fee_bearing_mode' => 'customer', 'supported_channels' => ['virtual_account' => ['BCA' => []]]]);

        expect(createPaymentIntentFor($world)->customer_surcharge_amount)->toBe('0.00');
    });

    test('is idempotent per company and key without a second driver call', function () {
        $world = paymentIntentWorld();

        $first = createPaymentIntentFor($world, key: 'idem-1');
        $second = createPaymentIntentFor($world, key: 'idem-1');

        expect($second->id)->toBe($first->id)
            ->and($world['driver']->createCalls)->toBe(1)
            ->and(PaymentIntent::query()->count())->toBe(1);
    });

    test('rejects an idempotency key reused for a different invoice', function () {
        $world = paymentIntentWorld();
        createPaymentIntentFor($world, key: 'idem-2');

        $other = CustomerInvoice::factory()->sent()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'currency' => 'IDR',
            'amount_due' => '500000.00',
            'grand_total' => '500000.00',
            'amount_received' => '0.00',
        ]);
        $world['invoice'] = $other;

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, key: 'idem-2'), 422, 'payment_gateway.idempotency_key_conflict');
    });

    test('rejects an idempotency key replayed with a different channel, config or subscription', function () {
        $world = paymentIntentWorld(['supported_channels' => [
            'virtual_account' => ['BCA' => [], 'BNI' => []],
            'payment_link' => ['LINK' => []],
        ]]);
        createPaymentIntentFor($world, key: 'idem-identity');

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, code: 'BNI', key: 'idem-identity'), 422, 'payment_gateway.idempotency_key_conflict');
        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, 'payment_link', 'LINK', 'idem-identity'), 422, 'payment_gateway.idempotency_key_conflict');

        $subscription = CustomerSubscription::factory()->create([
            'company_id' => $world['company']->id,
            'customer_id' => $world['invoice']->customer_id,
        ]);
        expectPaymentGatewayError(
            fn () => app(CreatePaymentIntentAction::class)->execute($world['invoice'], $world['config'], 'virtual_account', 'BCA', 'idem-identity', null, $subscription->id),
            422,
            'payment_gateway.idempotency_key_conflict',
        );

        expect(PaymentIntent::query()->count())->toBe(1)->and($world['driver']->createCalls)->toBe(1);
    });

    test('rejects replaying an idempotency key of a dead intent and keeps the old row intact', function (string $status) {
        $world = paymentIntentWorld();
        $first = createPaymentIntentFor($world, key: 'idem-dead');
        $first->update(['status' => $status]);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, key: 'idem-dead'), 422, 'payment_gateway.idempotency_key_conflict');

        expect($first->fresh()->status)->toBe($status)
            ->and(PaymentIntent::query()->count())->toBe(1)
            ->and($world['driver']->createCalls)->toBe(1);

        $retry = createPaymentIntentFor($world, key: 'idem-dead-retry');
        expect($retry->id)->not->toBe($first->id)->and($retry->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    })->with([
        PaymentIntent::STATUS_FAILED,
        PaymentIntent::STATUS_EXPIRED,
        PaymentIntent::STATUS_CANCELLED,
    ]);

    test('rejects replaying an awaiting_payment intent that has passed its expiry', function () {
        $world = paymentIntentWorld();
        $first = createPaymentIntentFor($world, key: 'idem-stale');
        $first->update(['expires_at' => now()->subMinute()]);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, key: 'idem-stale'), 422, 'payment_gateway.idempotency_key_conflict');

        expect($first->fresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('rejects a subscription of another company or another customer', function (string $mismatch) {
        $world = paymentIntentWorld();
        $subscription = CustomerSubscription::factory()->create([
            'company_id' => $mismatch === 'company' ? Company::factory()->create()->id : $world['company']->id,
            'customer_id' => $mismatch === 'customer' ? Customer::factory()->create()->id : $world['invoice']->customer_id,
        ]);

        expectPaymentGatewayError(
            fn () => app(CreatePaymentIntentAction::class)->execute($world['invoice'], $world['config'], 'virtual_account', 'BCA', 'sub-key', null, $subscription->id),
            422,
            'payment_gateway.subscription_mismatch',
        );

        expect(PaymentIntent::query()->count())->toBe(0)->and($world['driver']->createCalls)->toBe(0);
    })->with(['company', 'customer']);

    test('accepts a subscription of the same company and customer', function () {
        $world = paymentIntentWorld();
        $subscription = CustomerSubscription::factory()->create([
            'company_id' => $world['company']->id,
            'customer_id' => $world['invoice']->customer_id,
        ]);

        $intent = app(CreatePaymentIntentAction::class)->execute($world['invoice'], $world['config'], 'virtual_account', 'BCA', 'sub-ok', null, $subscription->id);

        expect($intent->customer_subscription_id)->toBe($subscription->id);
    });

    test('rejects channels outside the canonical categories or supported_channels', function (string $category, string $code, array $currencyOverride) {
        $world = paymentIntentWorld(
            ['supported_channels' => [
                'virtual_account' => ['BCA' => [], 'OFF' => ['is_active' => false]],
                'ewallet' => ['listed'],
                'VIRTUAL_ACCOUNT' => ['BCA' => []],
            ]],
            $currencyOverride,
        );

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, $category, $code), 422, 'payment_gateway.channel_not_supported');

        expect(PaymentIntent::query()->count())->toBe(0)->and($world['driver']->createCalls)->toBe(0);
    })->with([
        'unlisted code' => ['virtual_account', 'MANDIRI', []],
        'inactive channel' => ['virtual_account', 'OFF', []],
        'unlisted category' => ['qris', 'QRIS', []],
        'unlisted list code' => ['ewallet', 'other', []],
        'uppercase category bypassing IDR lock' => ['VIRTUAL_ACCOUNT', 'BCA', ['currency' => 'USD']],
    ]);

    test('accepts channels declared as a plain code list', function () {
        $world = paymentIntentWorld(['supported_channels' => ['ewallet' => ['OVO', 'DANA']]]);

        $intent = createPaymentIntentFor($world, 'ewallet', 'DANA');

        expect($intent->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('does not overwrite a status advanced by a fast webhook during createIntent', function () {
        $world = paymentIntentWorld();
        $world['driver']->onCreate = fn (CreatePaymentIntentInput $input) => PaymentIntent::query()
            ->where('merchant_reference', $input->merchantReference)
            ->update(['status' => PaymentIntent::STATUS_SUCCEEDED]);

        $intent = createPaymentIntentFor($world, key: 'fast-webhook');

        expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($intent->provider_intent_id)->toBe('prov-' . $intent->merchant_reference)
            ->and($intent->presentation_payload)->toBe(['va_number' => '8808123456789012']);
    });

    test('does not mark an intent failed when a webhook advanced it before the driver error', function () {
        $world = paymentIntentWorld();
        $world['driver']->failOnCreate = true;
        $world['driver']->onCreate = fn (CreatePaymentIntentInput $input) => PaymentIntent::query()
            ->where('merchant_reference', $input->merchantReference)
            ->update(['status' => PaymentIntent::STATUS_PARTIALLY_PAID]);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world, key: 'fast-webhook-fail'), 502, 'payment_gateway.provider_request_failed');

        expect(PaymentIntent::query()->where('idempotency_key', 'fast-webhook-fail')->value('status'))->toBe(PaymentIntent::STATUS_PARTIALLY_PAID);
    });

    test('rejects a configuration that belongs to another company', function () {
        $world = paymentIntentWorld();
        $foreignCompany = Company::factory()->create();
        $world['config']->update(['company_id' => $foreignCompany->id]);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world), 404, 'payment_gateway.config_not_found');

        expect(PaymentIntent::query()->count())->toBe(0);
    });

    test('rejects an inactive configuration', function () {
        $world = paymentIntentWorld(['is_active' => false]);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world), 422, 'payment_gateway.config_inactive');
    });

    test('rejects invoices that are not payable', function (array $overrides) {
        $world = paymentIntentWorld(invoiceOverrides: $overrides);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world), 422, 'payment_gateway.invoice_not_payable');
    })->with([
        'paid' => [['status' => 'paid', 'amount_due' => '0.00']],
        'cancelled' => [['status' => 'cancelled']],
        'void' => [['status' => 'void']],
        'zero balance' => [['amount_due' => '0.00']],
    ]);

    test('rejects unregistered drivers with a controlled error', function () {
        $world = paymentIntentWorld(['driver' => 'unknown_driver']);

        expectPaymentGatewayError(fn () => createPaymentIntentFor($world), 422, 'payment_gateway.driver_not_registered');
    });
});

describe('CancelActivePaymentIntentsAction', function () {
    test('cancels active intents remotely and locally, leaving terminal intents untouched', function () {
        $world = paymentIntentWorld();
        $active = createPaymentIntentFor($world, key: 'cancel-1');
        $done = createPaymentIntentFor($world, key: 'cancel-2');
        $done->update(['status' => PaymentIntent::STATUS_SUCCEEDED]);

        $count = app(CancelActivePaymentIntentsAction::class)->execute($world['invoice']);

        expect($count)->toBe(1)
            ->and($active->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED)
            ->and($active->fresh()->cancelled_at)->not->toBeNull()
            ->and($world['driver']->cancelled)->toBe([(string) $active->provider_intent_id])
            ->and($done->fresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($done->fresh()->cancelled_at)->toBeNull();
    });

    test('does not overwrite a payment settled by a webhook while cancelling', function () {
        $world = paymentIntentWorld();
        $intent = createPaymentIntentFor($world, key: 'cancel-race');
        $world['driver']->onCancel = fn (PaymentIntent $row) => PaymentIntent::query()
            ->whereKey($row->id)
            ->update(['status' => PaymentIntent::STATUS_SUCCEEDED]);

        $count = app(CancelActivePaymentIntentsAction::class)->execute($world['invoice']);

        expect($count)->toBe(0)
            ->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($intent->fresh()->cancelled_at)->toBeNull();
    });

    test('still cancels locally when the provider call fails', function () {
        $world = paymentIntentWorld();
        $intent = createPaymentIntentFor($world);
        $world['driver']->failOnCancel = true;

        $count = app(CancelActivePaymentIntentsAction::class)->execute($world['invoice']);

        expect($count)->toBe(1)->and($intent->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED);
    });

    test('cancels created intents without a provider id without calling the driver', function () {
        $world = paymentIntentWorld();
        $world['driver']->failOnCreate = true;
        try {
            createPaymentIntentFor($world, key: 'cancel-3');
        } catch (ApiErrorException) {
            // Baris berstatus failed bukan target pembatalan.
        }
        $stuck = PaymentIntent::query()->where('idempotency_key', 'cancel-3')->firstOrFail();
        $stuck->update(['status' => PaymentIntent::STATUS_CREATED]);

        $count = app(CancelActivePaymentIntentsAction::class)->execute($world['invoice']);

        expect($count)->toBe(1)
            ->and($stuck->fresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED)
            ->and($world['driver']->cancelled)->toBe([]);
    });
});
