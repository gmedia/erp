<?php

use App\Actions\PaymentGateway\CreatePaymentIntentAction;
use App\Actions\PaymentGateway\ResolveEffectivePostingDateAction;
use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Exceptions\PaymentGateway\WebhookSignatureException;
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
use App\Models\PaymentWebhookEvent;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\SecurityLog;
use App\Models\User;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('payment-gateways');

const SETTLEMENT_WEBHOOK_SECRET = 'rahasia-webhook-456';

const SETTLEMENT_PERMISSIONS = [
    'payment_intent',
    'payment_intent.create',
    'payment_intent.cancel',
    'payment_intent.inquire',
    'payment_intent.replay',
];

/**
 * Driver tiruan: verifikasi token header, normalisasi payload JSON, dan inkuiri yang dapat diatur.
 */
function settlementFakeDriver(): PaymentGatewayDriver
{
    return new class implements PaymentGatewayDriver
    {
        public GatewayStatusInquiryResult $inquiry;

        /** @var list<string> */
        public array $cancelled = [];

        public function __construct()
        {
            $this->inquiry = new GatewayStatusInquiryResult(GatewayStatusInquiryResult::STATUS_PENDING);
        }

        public function driverKey(): string
        {
            return 'fake_va';
        }

        public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
        {
            return new GatewayIntentResult(
                providerIntentId: 'prov-' . $input->merchantReference,
                presentation: ['va_number' => '8808123456789012'],
            );
        }

        public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void
        {
            $this->cancelled[] = (string) $intent->provider_intent_id;
        }

        public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
        {
            return $this->inquiry;
        }

        public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
        {
            if (! hash_equals($config->webhook_secret_encrypted, (string) $request->header('x-callback-token'))) {
                throw WebhookSignatureException::invalid('bad token');
            }

            $data = $request->json()->all();

            return new VerifiedWebhookPayload(
                providerEventId: (string) $data['event_id'],
                merchantReference: $data['reference'] ?? null,
                providerIntentId: $data['provider_intent_id'] ?? null,
                status: (string) $data['status'],
                paidGrossAmount: (string) ($data['gross'] ?? '0.00'),
                gatewayFeeAmount: (string) ($data['fee'] ?? '0.00'),
                providerTransactionId: $data['tx'] ?? null,
                paidAt: isset($data['paid_at']) ? Carbon::parse($data['paid_at']) : null,
                rawPayload: $data,
            );
        }
    };
}

/**
 * Tahun fiskal terbuka + CoA aktif + akun kliring 11130, beban 52210, piutang 11200.
 *
 * @param  list<string>  $codes
 * @return array{fiscalYear: FiscalYear, coa: CoaVersion, accounts: array<string, Account>}
 */
function settlementFiscalYear(int $year, array $codes = ['11130', '52210', '11200']): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = [];
    foreach ($codes as $code) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'type' => $code === '52210' ? 'expense' : 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]);
    }

    return ['fiscalYear' => $fiscalYear, 'coa' => $coa, 'accounts' => $accounts];
}

/**
 * @param  array<string, mixed>  $configOverrides
 * @param  array<string, mixed>  $invoiceOverrides
 * @return array<string, mixed>
 */
function settlementWorld(array $configOverrides = [], array $invoiceOverrides = []): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $year = settlementFiscalYear(2026);

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => 'fake_va',
        'display_label' => 'Pembayaran Otomatis VA & QRIS',
        'is_active' => true,
        'credentials_encrypted' => ['api_key' => 'rahasia-kredensial-123'],
        'webhook_secret_encrypted' => SETTLEMENT_WEBHOOK_SECRET,
        'supported_channels' => ['virtual_account' => ['BCA' => ['flat_fee' => '4000', 'percent_fee' => '0.50']]],
        'clearing_account_id' => $year['accounts']['11130']->id,
        'settlement_bank_account_id' => $year['accounts']['11130']->id,
        'fee_expense_account_id' => $year['accounts']['52210']->id,
        ...$configOverrides,
    ]);

    $invoice = CustomerInvoice::factory()->sent()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'customer_id' => Customer::factory()->create()->id,
        'fiscal_year_id' => $year['fiscalYear']->id,
        'currency' => 'IDR',
        'grand_total' => '1000000.00',
        'amount_received' => '0.00',
        'amount_due' => '1000000.00',
        ...$invoiceOverrides,
    ]);

    $driver = settlementFakeDriver();
    app(PaymentGatewayManager::class)->extend('fake_va', fn () => $driver);

    $intent = app(CreatePaymentIntentAction::class)->execute($invoice, $config, 'virtual_account', 'BCA', (string) str()->ulid());

    return [
        'company' => $company,
        'branch' => $branch,
        'year' => $year,
        'config' => $config,
        'invoice' => $invoice,
        'intent' => $intent,
        'driver' => $driver,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 */
function settlementPayload(array $world, array $overrides = []): array
{
    return [
        'event_id' => 'evt-' . str()->ulid(),
        'reference' => $world['intent']->merchant_reference,
        'status' => 'paid',
        'gross' => '1000000.00',
        'fee' => '7000.00',
        'tx' => 'tx-1',
        'paid_at' => '2026-03-15 10:00:00',
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $payload
 */
function postSettlementWebhook(array $world, array $payload, string $token = SETTLEMENT_WEBHOOK_SECRET, ?string $configUlid = null, string $driver = 'fake_va'): TestResponse
{
    return postJson(
        '/api/webhooks/payment-gateways/' . $driver . '/' . ($configUlid ?? $world['config']->ulid),
        $payload,
        ['x-callback-token' => $token, 'x-signature' => 'sig-abc'],
    );
}

/**
 * @return list<array{0: string, 1: string, 2: string}> [kode akun, debit, kredit] terurut kode
 */
function settlementJournalLines(JournalEntry $entry): array
{
    $rows = $entry->lines()->with('account')->get()
        ->map(fn ($line): array => [$line->account->code, bcadd((string) $line->debit, '0', 2), bcadd((string) $line->credit, '0', 2)])
        ->all();
    usort($rows, fn (array $a, array $b): int => strcmp($a[0], $b[0]));

    return $rows;
}

function settlementMoney(mixed $value): string
{
    return bcadd((string) $value, '0', 2);
}

/**
 * Saldo bersih (debit - kredit) seluruh jurnal posted pada akun berkode tertentu.
 */
function settlementBalance(string $code): string
{
    $balance = '0.00';
    foreach (JournalEntry::query()->where('status', 'posted')->with('lines.account')->get() as $entry) {
        foreach ($entry->lines as $line) {
            if ($line->account->code === $code) {
                $balance = bcadd($balance, bcsub((string) $line->debit, (string) $line->credit, 2), 2);
            }
        }
    }

    return $balance;
}

function settlementOperator(array $world, array $permissions = SETTLEMENT_PERMISSIONS): User
{
    $user = CreatesBranchScopedUser::make($world['branch']->id, $permissions);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

describe('exact settlement', function () {
    test('verified webhook books exactly one receipt, clearing journal and MDR journal, and marks the invoice paid', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world))->assertOk();

        $intent = $world['intent']->refresh();
        $receipt = ArReceipt::query()->sole();
        $invoice = $world['invoice']->refresh();

        expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($intent->ar_receipt_id)->toBe($receipt->id)
            ->and($intent->paid_gross_amount)->toBe('1000000.00')
            ->and($intent->gateway_fee_amount)->toBe('7000.00')
            ->and($intent->net_settled_amount)->toBe('993000.00')
            ->and($receipt->status)->toBe('confirmed')
            ->and($receipt->company_id)->toBe($world['company']->id)
            ->and($receipt->branch_id)->toBe($world['branch']->id)
            ->and($receipt->bank_account_id)->toBe($world['year']['accounts']['11130']->id)
            ->and($receipt->receipt_date->format('Y-m-d'))->toBe('2026-03-15')
            ->and($receipt->receipt_number)->toStartWith('RCV-')
            ->and(settlementMoney($receipt->total_amount))->toBe('1000000.00')
            ->and(settlementMoney($receipt->total_allocated))->toBe('1000000.00')
            ->and($invoice->status)->toBe('paid')
            ->and(bccomp(settlementMoney($invoice->amount_due), '0.00', 2))->toBe(0);

        expect(settlementJournalLines($receipt->journalEntry))->toBe([
            ['11130', '1000000.00', '0.00'],
            ['11200', '0.00', '1000000.00'],
        ]);

        $fee = JournalEntry::query()->where('source_type', PaymentIntent::class)->where('source_id', $intent->id)->sole();
        expect($intent->fee_journal_entry_id)->toBe($fee->id)
            ->and($fee->branch_id)->toBe($world['branch']->id)
            ->and(settlementJournalLines($fee))->toBe([
                ['11130', '0.00', '7000.00'],
                ['52210', '7000.00', '0.00'],
            ])
            ->and(settlementBalance('11130'))->toBe('993000.00');

        $event = PaymentWebhookEvent::query()->sole();
        expect($event->processing_status)->toBe(PaymentWebhookEvent::STATUS_PROCESSED)
            ->and($event->signature_verified)->toBeTrue()
            ->and($event->payment_intent_id)->toBe($intent->id)
            ->and($event->company_id)->toBe($world['company']->id);
    });

    test('masks secret headers in the stored webhook event', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world))->assertOk();

        $headers = PaymentWebhookEvent::query()->sole()->headers_redacted;
        expect($headers['x-callback-token'])->toBe('[REDACTED]')
            ->and($headers['x-signature'])->toBe('[REDACTED]')
            ->and(json_encode($headers))->not->toContain(SETTLEMENT_WEBHOOK_SECRET);
    });

    test('non-paid statuses never touch the ledger', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, ['status' => 'pending', 'gross' => '0.00', 'fee' => '0.00']))->assertOk();
        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);

        postSettlementWebhook($world, settlementPayload($world, ['status' => 'expired', 'gross' => '0.00', 'fee' => '0.00']))->assertOk();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_EXPIRED)
            ->and(ArReceipt::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0);
    });

    test('a late paid webhook settles an expired intent', function () {
        $world = settlementWorld();
        postSettlementWebhook($world, settlementPayload($world, ['status' => 'expired', 'gross' => '0.00', 'fee' => '0.00']))->assertOk();

        postSettlementWebhook($world, settlementPayload($world))->assertOk();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and(ArReceipt::query()->count())->toBe(1);
    });
});

describe('idempotency and races', function () {
    test('replaying the same provider event id yields one receipt and one MDR journal', function () {
        $world = settlementWorld();
        $payload = settlementPayload($world);

        postSettlementWebhook($world, $payload)->assertOk();
        postSettlementWebhook($world, $payload)->assertOk();

        expect(ArReceipt::query()->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', PaymentIntent::class)->count())->toBe(1)
            ->and(PaymentWebhookEvent::query()->count())->toBe(1);
    });

    test('a different event id for an already settled intent is ignored as duplicate', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world))->assertOk();
        postSettlementWebhook($world, settlementPayload($world, ['event_id' => 'evt-second']))->assertOk();

        expect(ArReceipt::query()->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', PaymentIntent::class)->count())->toBe(1)
            ->and(PaymentWebhookEvent::query()->where('provider_event_id', 'evt-second')->value('processing_status'))
            ->toBe(PaymentWebhookEvent::STATUS_IGNORED_DUPLICATE);
    });

    test('inquire racing a webhook settles only once', function () {
        $world = settlementWorld();
        $world['driver']->inquiry = new GatewayStatusInquiryResult(
            GatewayStatusInquiryResult::STATUS_PAID,
            '1000000.00',
            '7000.00',
            'tx-1',
            Carbon::parse('2026-03-15 10:00:00'),
        );
        settlementOperator($world);

        postSettlementWebhook($world, settlementPayload($world))->assertOk();
        postJson('/api/payment-intents/' . $world['intent']->ulid . '/inquire')
            ->assertOk()
            ->assertJsonPath('data.status', PaymentIntent::STATUS_SUCCEEDED);

        expect(ArReceipt::query()->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', PaymentIntent::class)->count())->toBe(1);
    });

    test('inquire settles a pending intent when the provider reports paid', function () {
        $world = settlementWorld();
        $world['driver']->inquiry = new GatewayStatusInquiryResult(
            GatewayStatusInquiryResult::STATUS_PAID,
            '1000000.00',
            '0.00',
            'tx-9',
            Carbon::parse('2026-03-15 10:00:00'),
        );
        settlementOperator($world);

        postJson('/api/payment-intents/' . $world['intent']->ulid . '/inquire')->assertOk();

        expect($world['invoice']->refresh()->status)->toBe('paid')
            ->and(ArReceipt::query()->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', PaymentIntent::class)->count())->toBe(0);
    });
});

describe('webhook security', function () {
    test('an invalid signature returns a generic 401, records the rejection and security log, and posts nothing', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world), 'token-salah')
            ->assertUnauthorized()
            ->assertExactJson(['message' => 'Unauthorized.']);

        $event = PaymentWebhookEvent::query()->sole();
        expect($event->processing_status)->toBe(PaymentWebhookEvent::STATUS_REJECTED_SIGNATURE)
            ->and($event->signature_verified)->toBeFalse()
            ->and($event->headers_redacted['x-callback-token'])->toBe('[REDACTED]')
            ->and(json_encode($event->headers_redacted))->not->toContain('token-salah')
            ->and(SecurityLog::query()->where('event', SecurityLog::EVENT_PAYMENT_WEBHOOK_REJECTED)->count())->toBe(1)
            ->and(ArReceipt::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('unknown, inactive or driver-mismatched configurations return 404', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world), configUlid: strtolower((string) str()->ulid()))->assertNotFound();
        postSettlementWebhook($world, settlementPayload($world), driver: 'other_driver')->assertNotFound();

        $world['config']->update(['is_active' => false]);
        postSettlementWebhook($world, settlementPayload($world))->assertNotFound();

        expect(ArReceipt::query()->count())->toBe(0);
    });

    test('rejects requests outside the configured CIDR allowlist', function () {
        $world = settlementWorld(['credentials_encrypted' => ['api_key' => 'x', 'allowed_cidrs' => ['10.0.0.0/8']]]);

        postSettlementWebhook($world, settlementPayload($world))->assertForbidden();

        expect(ArReceipt::query()->count())->toBe(0)
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_REJECTED_SIGNATURE);
    });

    test('rejects a stale provider timestamp', function () {
        $world = settlementWorld();

        postJson(
            '/api/webhooks/payment-gateways/fake_va/' . $world['config']->ulid,
            settlementPayload($world),
            ['x-callback-token' => SETTLEMENT_WEBHOOK_SECRET, 'x-timestamp' => (string) (now()->getTimestamp() - 3600)],
        )->assertUnauthorized();

        expect(ArReceipt::query()->count())->toBe(0);
    });

    test('a malformed CIDR entry fails closed instead of being read as /0', function (mixed $allowed) {
        $world = settlementWorld(['credentials_encrypted' => ['api_key' => 'x', 'allowed_cidrs' => $allowed]]);

        postSettlementWebhook($world, settlementPayload($world))->assertForbidden();

        expect(ArReceipt::query()->count())->toBe(0);
    })->with([
        'non numeric prefix' => [['203.0.113.10/abc']],
        'prefix too long for ipv4' => [['10.0.0.0/33']],
        'zero prefix' => [['0.0.0.0/0']],
        'garbage entry' => [['not-an-ip']],
        'one bad entry among valid' => [['127.0.0.1', '203.0.113.10/abc']],
        'not an array' => ['127.0.0.1'],
    ]);

    test('a well formed CIDR allowlist containing the caller is accepted', function () {
        $world = settlementWorld(['credentials_encrypted' => ['api_key' => 'x', 'allowed_cidrs' => ['127.0.0.1/32', '10.0.0.0/8']]]);

        postSettlementWebhook($world, settlementPayload($world))->assertOk();

        expect(ArReceipt::query()->count())->toBe(1);
    });

    test('a non numeric provider timestamp header fails closed', function () {
        $world = settlementWorld();

        postJson(
            '/api/webhooks/payment-gateways/fake_va/' . $world['config']->ulid,
            settlementPayload($world),
            ['x-callback-token' => SETTLEMENT_WEBHOOK_SECRET, 'x-timestamp' => 'abc'],
        )->assertUnauthorized();

        expect(ArReceipt::query()->count())->toBe(0);
    });

    test('a conflicting provider intent id does not fall through to another intent', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, ['provider_intent_id' => 'prov-milik-intent-lain']))->assertOk();

        expect(ArReceipt::query()->count())->toBe(0)
            ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_FAILED_RETRYABLE);
    });

    test('the provider intent id is used only when the merchant reference is absent', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, [
            'reference' => null,
            'provider_intent_id' => $world['intent']->provider_intent_id,
        ]))->assertOk();

        expect(ArReceipt::query()->count())->toBe(1);
    });

    test('an event already being processed under the atomic lock is acknowledged without reprocessing', function () {
        $world = settlementWorld();
        $payload = settlementPayload($world);
        $lock = Cache::lock("pg_wh_lock:{$world['config']->id}:{$payload['event_id']}", 60);
        expect($lock->get())->toBeTrue();

        postSettlementWebhook($world, $payload)->assertOk();
        $lock->release();

        expect(ArReceipt::query()->count())->toBe(0)
            ->and(PaymentWebhookEvent::query()->count())->toBe(0)
            ->and($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('the permission migration is idempotent', function () {
        $migration = require database_path('migrations/2026_12_31_000300_add_payment_intent_permissions.php');

        $migration->up();
        $migration->up();

        expect(Permission::query()->where('name', 'like', 'payment_intent%')->count())->toBe(5)
            ->and(Permission::query()->where('name', 'payment_intent')->count())->toBe(1);
    });

    test('an unknown merchant reference is acknowledged without posting', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, ['reference' => 'PI-TIDAK-ADA']))->assertOk();

        expect(ArReceipt::query()->count())->toBe(0)
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_FAILED_RETRYABLE);
    });

    test('a webhook of another company configuration cannot settle this company intent', function () {
        $world = settlementWorld();
        $other = settlementWorld();

        postSettlementWebhook($other, settlementPayload($world))->assertOk();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
            ->and(ArReceipt::query()->count())->toBe(0);
    });
});

describe('underpayment, overpayment, surcharge and void invoice', function () {
    test('underpayment books the cash, partially pays the invoice and keeps the remaining balance', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, ['gross' => '400000.00', 'fee' => '0.00']))->assertOk();

        $invoice = $world['invoice']->refresh();
        $receipt = ArReceipt::query()->sole();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_PARTIALLY_PAID)
            ->and($invoice->status)->toBe('partially_paid')
            ->and(settlementMoney($invoice->amount_due))->toBe('600000.00')
            ->and(settlementMoney($receipt->total_amount))->toBe('400000.00')
            ->and(settlementMoney($receipt->total_allocated))->toBe('400000.00')
            ->and(settlementJournalLines($receipt->journalEntry))->toBe([
                ['11130', '400000.00', '0.00'],
                ['11200', '0.00', '400000.00'],
            ]);
    });

    test('overpayment allocates the invoice and leaves the rest unallocated', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world, ['gross' => '1250000.00', 'fee' => '0.00']))->assertOk();

        $receipt = ArReceipt::query()->sole();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_OVERPAID_SETTLED)
            ->and($world['invoice']->refresh()->status)->toBe('paid')
            ->and(settlementMoney($receipt->total_amount))->toBe('1250000.00')
            ->and(settlementMoney($receipt->total_allocated))->toBe('1000000.00')
            ->and(settlementMoney($receipt->total_unallocated))->toBe('250000.00')
            ->and(settlementJournalLines($receipt->journalEntry))->toBe([
                ['11130', '1250000.00', '0.00'],
                ['11200', '0.00', '1250000.00'],
            ]);
    });

    test('customer fee mode separates the surcharge from the receivable principal', function () {
        $world = settlementWorld(['fee_bearing_mode' => 'customer']);
        expect($world['intent']->customer_surcharge_amount)->toBe('9000.00');

        postSettlementWebhook($world, settlementPayload($world, ['gross' => '1009000.00', 'fee' => '7000.00']))->assertOk();

        $intent = $world['intent']->refresh();
        $receipt = ArReceipt::query()->sole();

        // Pokok piutang tepat Rp 1.000.000: bukan overpaid palsu dan tanpa kredit piutang tambahan.
        expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and(settlementMoney($receipt->total_amount))->toBe('1000000.00')
            ->and(settlementMoney($receipt->total_unallocated))->toBe('0.00')
            ->and($world['invoice']->refresh()->status)->toBe('paid')
            ->and(settlementBalance('11200'))->toBe('-1000000.00')
            ->and(settlementBalance('11130'))->toBe('1002000.00')
            ->and(settlementBalance('11130'))->toBe($intent->net_settled_amount)
            ->and(settlementBalance('52210'))->toBe('-2000.00');

        // Satu jurnal berimbang 4 baris (pemulihan surcharge + MDR) yang tertaut ke fee_journal_entry_id.
        $journals = JournalEntry::query()->where('source_type', PaymentIntent::class)->where('source_id', $intent->id)->get();
        expect($journals)->toHaveCount(1)
            ->and($intent->fee_journal_entry_id)->toBe($journals->first()->id)
            ->and($journals->first()->lines()->count())->toBe(4);
    });

    test('the surcharge snapshot on the intent wins over a later change of the fee bearing mode', function () {
        $world = settlementWorld(['fee_bearing_mode' => 'customer']);
        $world['config']->update(['fee_bearing_mode' => 'merchant']);

        postSettlementWebhook($world, settlementPayload($world, ['gross' => '1009000.00', 'fee' => '7000.00']))->assertOk();

        $intent = $world['intent']->refresh();

        expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and(settlementMoney(ArReceipt::query()->sole()->total_amount))->toBe('1000000.00');
    });

    test('a paid amount below the customer surcharge books only the recovery and no receipt', function () {
        $world = settlementWorld(['fee_bearing_mode' => 'customer']);

        postSettlementWebhook($world, settlementPayload($world, ['gross' => '5000.00', 'fee' => '0.00']))->assertOk();

        $intent = $world['intent']->refresh();

        expect($intent->status)->toBe(PaymentIntent::STATUS_PARTIALLY_PAID)
            ->and(ArReceipt::query()->count())->toBe(0)
            ->and($intent->fee_journal_entry_id)->not->toBeNull()
            ->and(settlementJournalLines(JournalEntry::query()->findOrFail($intent->fee_journal_entry_id)))->toBe([
                ['11130', '5000.00', '0.00'],
                ['52210', '0.00', '5000.00'],
            ]);
    });

    test('a payment arriving after the invoice was voided is booked unallocated and the invoice stays void', function () {
        $world = settlementWorld();
        $world['invoice']->update(['status' => 'void']);

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED);

        postSettlementWebhook($world, settlementPayload($world, ['fee' => '0.00']))->assertOk();

        $receipt = ArReceipt::query()->sole();
        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_OVERPAID_SETTLED)
            ->and($world['invoice']->refresh()->status)->toBe('void')
            ->and(settlementMoney($receipt->total_allocated))->toBe('0.00')
            ->and(settlementMoney($receipt->total_unallocated))->toBe('1000000.00')
            ->and($receipt->allocations()->count())->toBe(0)
            ->and(settlementJournalLines($receipt->journalEntry))->toBe([
                ['11130', '1000000.00', '0.00'],
                ['11200', '0.00', '1000000.00'],
            ]);
    });

    test('a manually paid invoice cancels the remaining active payment instruction', function () {
        $world = settlementWorld();

        $world['invoice']->update(['status' => 'paid']);

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED)
            ->and($world['driver']->cancelled)->toBe([$world['intent']->provider_intent_id]);
    });

    test('a manually paid invoice leaves an already settled intent untouched', function () {
        $world = settlementWorld();

        postSettlementWebhook($world, settlementPayload($world))->assertOk();
        $world['invoice']->refresh()->update(['status' => 'paid', 'notes' => 'dicek ulang']);

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($world['driver']->cancelled)->toBe([]);
    });

    test('cancelling an invoice cancels its active payment instructions at the provider', function () {
        $world = settlementWorld();

        $world['invoice']->update(['status' => 'cancelled']);

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_CANCELLED)
            ->and($world['driver']->cancelled)->toBe([$world['intent']->provider_intent_id]);
    });
});

describe('effective posting date and period quarantine', function () {
    test('a closed month shifts the receipt and journals to the first day of the next open month', function () {
        $world = settlementWorld();
        PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'period_month' => 3,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        postSettlementWebhook($world, settlementPayload($world, ['paid_at' => '2026-03-31 23:59:00']))->assertOk();

        $intent = $world['intent']->refresh();
        $receipt = ArReceipt::query()->sole();
        $fee = JournalEntry::query()->where('source_type', PaymentIntent::class)->sole();

        expect($intent->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($intent->paid_at->format('Y-m-d H:i'))->toBe('2026-03-31 23:59')
            ->and($receipt->receipt_date->format('Y-m-d'))->toBe('2026-04-01')
            ->and($receipt->journalEntry->entry_date->format('Y-m-d'))->toBe('2026-04-01')
            ->and($fee->entry_date->format('Y-m-d'))->toBe('2026-04-01')
            ->and($receipt->notes)->toContain('2026-03-31 23:59:00');
    });

    test('a closed December rolls into the next fiscal year using the leaf counterpart accounts of that year', function () {
        $world = settlementWorld();
        $next = settlementFiscalYear(2027);
        PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'period_month' => 12,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        postSettlementWebhook($world, settlementPayload($world, ['paid_at' => '2026-12-31 22:00:00']))->assertOk();

        $receipt = ArReceipt::query()->sole();
        $fee = JournalEntry::query()->where('source_type', PaymentIntent::class)->sole();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_SUCCEEDED)
            ->and($receipt->receipt_date->format('Y-m-d'))->toBe('2027-01-01')
            ->and($receipt->fiscal_year_id)->toBe($next['fiscalYear']->id)
            ->and($receipt->bank_account_id)->toBe($next['accounts']['11130']->id)
            ->and($receipt->journalEntry->fiscal_year_id)->toBe($next['fiscalYear']->id)
            ->and($fee->fiscal_year_id)->toBe($next['fiscalYear']->id)
            ->and($fee->lines()->pluck('account_id')->sort()->values()->all())
            ->toBe(collect([$next['accounts']['11130']->id, $next['accounts']['52210']->id])->sort()->values()->all());
    });

    test('with every fiscal year locked the payment is quarantined with 200 and replayed after the year is reopened', function () {
        $world = settlementWorld();
        $closing = PeriodClosing::factory()->annual()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        postSettlementWebhook($world, settlementPayload($world, ['paid_at' => '2026-12-31 22:00:00']))->assertOk();

        $intent = $world['intent']->refresh();
        expect($intent->status)->toBe(PaymentIntent::STATUS_LATE_PERIOD_REVIEW)
            ->and($intent->paid_gross_amount)->toBe('1000000.00')
            ->and($intent->gateway_fee_amount)->toBe('7000.00')
            ->and($intent->net_settled_amount)->toBe('993000.00')
            ->and($intent->ar_receipt_id)->toBeNull()
            ->and(ArReceipt::query()->count())->toBe(0)
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED);

        settlementOperator($world);
        postJson('/api/payment-intents/' . $intent->ulid . '/replay')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.period_still_closed');
        expect(ArReceipt::query()->count())->toBe(0);

        $closing->update(['status' => 'reopened']);

        postJson('/api/payment-intents/' . $intent->ulid . '/replay')
            ->assertOk()
            ->assertJsonPath('data.status', PaymentIntent::STATUS_SUCCEEDED);

        $receipt = ArReceipt::query()->sole();
        expect($receipt->receipt_date->format('Y-m-d'))->toBe('2026-12-31')
            ->and($world['invoice']->refresh()->status)->toBe('paid')
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_PROCESSED);

        postJson('/api/payment-intents/' . $intent->ulid . '/replay')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.intent_not_in_review');
        expect(ArReceipt::query()->count())->toBe(1);
    });

    test('a next fiscal year without the mapped fee account quarantines instead of failing', function () {
        $world = settlementWorld();
        settlementFiscalYear(2027, ['11130', '11200']);
        PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'period_month' => 12,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        postSettlementWebhook($world, settlementPayload($world, ['paid_at' => '2026-12-31 22:00:00']))->assertOk();

        expect($world['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_LATE_PERIOD_REVIEW)
            ->and(ArReceipt::query()->count())->toBe(0)
            ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe(PaymentWebhookEvent::STATUS_QUARANTINED_PERIOD_CLOSED);
    });
});

describe('ResolveEffectivePostingDateAction', function () {
    test('keeps an open date, skips consecutive closed months and returns null without any open future period', function () {
        $world = settlementWorld();
        $action = app(ResolveEffectivePostingDateAction::class);
        $closeMonth = fn (int $month) => PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'period_month' => $month,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        expect($action->execute('2026-03-15', $world['company']->id))->toBe('2026-03-15')
            ->and($action->execute(Carbon::parse('2026-03-15 08:00:00'), $world['company']->id))->toBe('2026-03-15');

        $closeMonth(3);
        $closeMonth(4);
        expect($action->execute('2026-03-31', $world['company']->id))->toBe('2026-05-01');

        // Penutupan perusahaan lain tidak mengunci perusahaan ini.
        $otherCompany = Company::factory()->create();
        expect($action->execute('2026-03-31', $otherCompany->id))->toBe('2026-03-31');

        PeriodClosing::factory()->annual()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);
        expect($action->execute('2026-06-10', $world['company']->id))->toBeNull();
    });

    test('ignores future fiscal years without an active chart of accounts', function () {
        $world = settlementWorld();
        $action = app(ResolveEffectivePostingDateAction::class);
        PeriodClosing::factory()->annual()->closed()->create([
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => 2026,
            'retained_earnings_account_id' => $world['year']['accounts']['11130']->id,
        ]);

        $draft = FiscalYear::factory()->create(['name' => '2027', 'start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'status' => 'open']);
        CoaVersion::factory()->create(['fiscal_year_id' => $draft->id, 'status' => 'draft']);
        expect($action->execute('2026-06-10', $world['company']->id))->toBeNull();

        $draft->coaVersions()->update(['status' => 'active']);
        expect($action->execute('2026-06-10', $world['company']->id))->toBe('2027-01-01');
    });
});

describe('PaymentIntentController scoping and permissions', function () {
    test('lists only intents of the operator company and branch', function () {
        $world = settlementWorld();
        $foreign = settlementWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        PaymentIntent::query()->whereKey($world['intent']->id)->update([]);
        $sameCompanyOtherBranch = $world['intent']->replicate();
        $sameCompanyOtherBranch->forceFill([
            'branch_id' => $otherBranch->id,
            'merchant_reference' => 'PI-LAIN-0001',
            'idempotency_key' => 'idem-lain-0001',
        ])->save();
        settlementOperator($world);

        $response = getJson('/api/payment-intents')->assertOk();

        expect(collect($response->json('data'))->pluck('ulid')->all())->toBe([$world['intent']->ulid])
            ->and(json_encode($response->json()))->not->toContain($foreign['intent']->ulid);
    });

    test('foreign company and foreign branch records return a uniform 404 for every action', function () {
        $world = settlementWorld();
        $foreign = settlementWorld();
        $otherBranch = Branch::factory()->create(['company_id' => $world['company']->id]);
        $sameCompanyOtherBranch = $world['intent']->replicate();
        $sameCompanyOtherBranch->forceFill([
            'branch_id' => $otherBranch->id,
            'merchant_reference' => 'PI-LAIN-0002',
            'idempotency_key' => 'idem-lain-0002',
        ])->save();
        settlementOperator($world);

        foreach ([$foreign['intent'], $sameCompanyOtherBranch] as $target) {
            getJson('/api/payment-intents/' . $target->ulid)->assertNotFound();
            postJson('/api/payment-intents/' . $target->ulid . '/cancel')->assertNotFound();
            postJson('/api/payment-intents/' . $target->ulid . '/inquire')->assertNotFound();
            postJson('/api/payment-intents/' . $target->ulid . '/replay')->assertNotFound();
        }

        expect($foreign['intent']->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
            ->and($sameCompanyOtherBranch->refresh()->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
    });

    test('store returns 404 before validating foreign invoices or configurations', function () {
        $world = settlementWorld();
        $foreign = settlementWorld();
        settlementOperator($world);

        $payload = fn (CustomerInvoice $invoice, PaymentGatewayConfig $config): array => [
            'customer_invoice_id' => $invoice->id,
            'payment_gateway_config_id' => $config->id,
            'channel_category' => 'virtual_account',
            'channel_code' => 'BCA',
            'idempotency_key' => 'idem-store-' . str()->ulid(),
        ];

        postJson('/api/payment-intents', $payload($foreign['invoice'], $world['config']))->assertNotFound();
        postJson('/api/payment-intents', $payload($world['invoice'], $foreign['config']))->assertNotFound();

        expect(PaymentIntent::query()->count())->toBe(2);
    });

    test('store creates an intent for an in-scope invoice and replays idempotently', function () {
        $world = settlementWorld();
        $second = CustomerInvoice::factory()->sent()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'fiscal_year_id' => $world['year']['fiscalYear']->id,
            'currency' => 'IDR',
            'grand_total' => '500000.00',
            'amount_received' => '0.00',
            'amount_due' => '500000.00',
        ]);
        settlementOperator($world);

        $payload = [
            'customer_invoice_id' => $second->id,
            'payment_gateway_config_id' => $world['config']->id,
            'channel_category' => 'virtual_account',
            'channel_code' => 'BCA',
            'idempotency_key' => 'idem-store-0001',
        ];

        $first = postJson('/api/payment-intents', $payload)->assertCreated();
        $again = postJson('/api/payment-intents', $payload)->assertOk();

        expect($again->json('data.ulid'))->toBe($first->json('data.ulid'))
            ->and($first->json('data.requested_amount'))->toBe('500000.00')
            ->and($first->json('data.status'))->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
            ->and($first->json())->not->toHaveKey('data.credentials_encrypted');
    });

    test('cancel cancels an active intent and rejects a second cancel', function () {
        $world = settlementWorld();
        settlementOperator($world);

        postJson('/api/payment-intents/' . $world['intent']->ulid . '/cancel')
            ->assertOk()
            ->assertJsonPath('data.status', PaymentIntent::STATUS_CANCELLED);
        postJson('/api/payment-intents/' . $world['intent']->ulid . '/cancel')
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'payment_gateway.intent_not_cancellable');

        expect($world['driver']->cancelled)->toBe([$world['intent']->provider_intent_id]);
    });

    test('actions require their own permission', function () {
        $world = settlementWorld();
        settlementOperator($world, ['payment_intent']);

        getJson('/api/payment-intents')->assertOk();
        postJson('/api/payment-intents', [])->assertForbidden();
        postJson('/api/payment-intents/' . $world['intent']->ulid . '/cancel')->assertForbidden();
        postJson('/api/payment-intents/' . $world['intent']->ulid . '/inquire')->assertForbidden();
        postJson('/api/payment-intents/' . $world['intent']->ulid . '/replay')->assertForbidden();
    });
});
