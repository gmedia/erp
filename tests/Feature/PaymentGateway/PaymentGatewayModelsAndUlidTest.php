<?php

use App\Models\Account;
use App\Models\BankReconciliationItem;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\PaymentWebhookEvent;
use App\Models\Permission;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\Setting;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('payment-gateways');

/**
 * @return array{company: Company, branch: Branch, customer: Customer, config: PaymentGatewayConfig}
 */
function paymentGatewayWorld(string $driver = 'gateway_a'): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $customer = Customer::factory()->create();
    $version = CoaVersion::factory()->create();
    $account = fn (string $code) => Account::factory()->create(['coa_version_id' => $version->id, 'code' => $code]);

    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $company->id,
        'driver' => $driver,
        'display_label' => 'Pembayaran Otomatis VA & QRIS',
        'credentials_encrypted' => ['api_key' => 'rahasia-kredensial-123'],
        'webhook_secret_encrypted' => 'rahasia-webhook-456',
        'supported_channels' => ['virtual_account' => ['BCA']],
        'clearing_account_id' => $account('CLR-1')->id,
        'settlement_bank_account_id' => $account('BNK-1')->id,
        'fee_expense_account_id' => $account('FEE-1')->id,
    ]);

    return ['company' => $company, 'branch' => $branch, 'customer' => $customer, 'config' => $config];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makePaymentIntent(array $world, array $overrides = []): PaymentIntent
{
    return PaymentIntent::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'payment_gateway_config_id' => $world['config']->id,
        'customer_id' => $world['customer']->id,
        'merchant_reference' => 'PI-' . strtoupper((string) str()->ulid()),
        'idempotency_key' => (string) str()->ulid(),
        'channel_category' => 'virtual_account',
        'channel_code' => 'BCA',
        'requested_amount' => '1500000.00',
        'status' => PaymentIntent::STATUS_CREATED,
        'expires_at' => now()->addDay(),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makeWebhookEvent(array $world, array $overrides = []): PaymentWebhookEvent
{
    return PaymentWebhookEvent::query()->create([
        'company_id' => $world['company']->id,
        'payment_gateway_config_id' => $world['config']->id,
        'driver' => $world['config']->driver,
        'provider_event_id' => 'evt-' . str()->random(12),
        'payload_sha256' => hash('sha256', 'payload'),
        'processing_status' => PaymentWebhookEvent::STATUS_RECEIVED,
        'headers_redacted' => ['x-callback-token' => '[REDACTED]'],
        'raw_payload' => ['status' => 'PAID'],
        'received_at' => now(),
        ...$overrides,
    ]);
}

describe('ULID publik', function () {
    test('ketiga model mengisi ulid otomatis dan memakainya sebagai route key', function () {
        $world = paymentGatewayWorld();
        $intent = makePaymentIntent($world);
        $event = makeWebhookEvent($world);

        foreach ([$world['config'], $intent, $event] as $model) {
            expect($model->getRouteKeyName())->toBe('ulid')
                ->and(strlen((string) $model->ulid))->toBe(26)
                ->and($model->getRouteKey())->toBe($model->ulid)
                ->and(DB::table($model->getTable())->where('id', $model->id)->value('ulid'))->toBe($model->ulid);
        }

        expect(PaymentIntent::query()->where('ulid', $intent->ulid)->value('id'))->toBe($intent->id);
    });
});

describe('Kredensial terenkripsi', function () {
    test('tersimpan terenkripsi, terdekripsi via model, dan tidak muncul pada serialisasi', function () {
        $world = paymentGatewayWorld();
        $config = $world['config'];

        $row = DB::table('payment_gateway_configs')->where('id', $config->id)->first();

        expect($row->credentials_encrypted)->not->toContain('rahasia-kredensial-123')
            ->and($row->webhook_secret_encrypted)->not->toBe('rahasia-webhook-456');

        $fresh = PaymentGatewayConfig::query()->findOrFail($config->id);

        expect($fresh->credentials_encrypted)->toBe(['api_key' => 'rahasia-kredensial-123'])
            ->and($fresh->webhook_secret_encrypted)->toBe('rahasia-webhook-456')
            ->and($fresh->toArray())->not->toHaveKeys(['credentials_encrypted', 'webhook_secret_encrypted'])
            ->and(json_encode($fresh))->not->toContain('rahasia-kredensial-123')
            ->and(json_encode($fresh))->not->toContain('rahasia-webhook-456')
            ->and($fresh->is_active)->toBeFalse()
            ->and($fresh->is_sandbox)->toBeTrue()
            ->and($fresh->fee_bearing_mode)->toBe('merchant');
    });
});

describe('Constraint unik', function () {
    test('company_id + driver unik pada konfigurasi', function () {
        $world = paymentGatewayWorld('gateway_a');

        expect(fn () => PaymentGatewayConfig::query()->create([
            ...$world['config']->only([
                'company_id', 'driver', 'display_label', 'clearing_account_id',
                'settlement_bank_account_id', 'fee_expense_account_id',
            ]),
            'credentials_encrypted' => ['k' => 'v'],
            'webhook_secret_encrypted' => 'x',
            'supported_channels' => [],
        ]))->toThrow(QueryException::class);
    });

    test('company_id + idempotency_key unik pada intent', function () {
        $world = paymentGatewayWorld();
        makePaymentIntent($world, ['idempotency_key' => 'kunci-idem-1']);

        expect(fn () => makePaymentIntent($world, ['idempotency_key' => 'kunci-idem-1']))
            ->toThrow(QueryException::class);
    });

    test('payment_gateway_config_id + provider_event_id unik pada event webhook', function () {
        $world = paymentGatewayWorld();
        makeWebhookEvent($world, ['provider_event_id' => 'evt-dup']);

        expect(fn () => makeWebhookEvent($world, ['provider_event_id' => 'evt-dup']))
            ->toThrow(QueryException::class);
    });
});

describe('Intent', function () {
    test('menyimpan nominal sebagai string desimal dengan default aman dan relasi lengkap', function () {
        $world = paymentGatewayWorld();
        $intent = makePaymentIntent($world)->fresh();

        expect($intent->requested_amount)->toBe('1500000.00')
            ->and($intent->customer_surcharge_amount)->toBe('0.00')
            ->and($intent->paid_gross_amount)->toBe('0.00')
            ->and($intent->gateway_fee_amount)->toBe('0.00')
            ->and($intent->net_settled_amount)->toBe('0.00')
            ->and($intent->exchange_rate)->toBe('1.000000')
            ->and($intent->currency)->toBe('IDR')
            ->and($intent->paymentGatewayConfig->is($world['config']))->toBeTrue()
            ->and($intent->customer->is($world['customer']))->toBeTrue()
            ->and($world['config']->paymentIntents)->toHaveCount(1)
            ->and($world['config']->clearingAccount->code)->toBe('CLR-1');
    });
});

describe('Perilaku FK saat hapus', function () {
    test('menghapus item rekonsiliasi bank mengosongkan settled_bank_reconciliation_item_id tanpa error', function () {
        $world = paymentGatewayWorld();
        $item = BankReconciliationItem::factory()->create();
        $intent = makePaymentIntent($world, ['settled_bank_reconciliation_item_id' => $item->id]);

        expect($intent->fresh()->settled_bank_reconciliation_item_id)->toBe($item->id);

        $item->delete();

        expect($intent->fresh()->settled_bank_reconciliation_item_id)->toBeNull();
    });

    test('menghapus konfigurasi yang dirujuk intent ditolak FK RESTRICT', function () {
        $world = paymentGatewayWorld();
        makePaymentIntent($world);

        expect(fn () => $world['config']->delete())->toThrow(QueryException::class)
            ->and(PaymentGatewayConfig::query()->whereKey($world['config']->id)->exists())->toBeTrue();
    });
});

describe('Pemangkasan event webhook', function () {
    test('hanya event operasional lama yang dapat dipangkas', function () {
        $world = paymentGatewayWorld();
        $old = now()->subDays(PaymentWebhookEvent::PRUNE_AFTER_DAYS + 1);

        $dup = makeWebhookEvent($world, ['processing_status' => 'ignored_duplicate', 'received_at' => $old]);
        $rejected = makeWebhookEvent($world, ['processing_status' => 'rejected_signature', 'received_at' => $old]);
        $processed = makeWebhookEvent($world, ['processing_status' => 'processed', 'received_at' => $old]);
        $recentDup = makeWebhookEvent($world, ['processing_status' => 'ignored_duplicate', 'received_at' => now()->subDays(10)]);

        $ids = (new PaymentWebhookEvent)->prunable()->pluck('id')->all();

        expect($ids)->toContain($dup->id, $rejected->id)
            ->and($ids)->not->toContain($processed->id, $recentDup->id);
    });
});

describe('COA, izin, dan setting GL', function () {
    test('CoaSeeder membuat 11130 dan 52210 dengan parent grup tanpa menjadikan leaf sebagai parent', function () {
        seed(CoaSeeder::class);
        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $find = fn (string $code) => Account::query()->where('coa_version_id', $version->id)->where('code', $code)->firstOrFail();

        $clearing = $find('11130');
        $fee = $find('52210');

        expect($clearing->parent->code)->toBe('11000')
            ->and($clearing->type)->toBe('asset')
            ->and($clearing->sub_type)->toBe('current_asset')
            ->and($clearing->level)->toBe(3)
            ->and($clearing->normal_balance)->toBe('debit')
            ->and($fee->parent->code)->toBe('50000')
            ->and($fee->type)->toBe('expense')
            ->and($fee->level)->toBe(2)
            ->and($fee->normal_balance)->toBe('debit')
            ->and((bool) $clearing->is_cash_flow)->toBeTrue()
            ->and((bool) $fee->is_cash_flow)->toBeFalse()
            ->and(Account::query()->where('parent_id', $find('52000')->id)->whereIn('code', ['11130', '52210'])->exists())->toBeFalse()
            ->and((string) Setting::query()->where('key', 'payment_gateway_clearing_account_id')->value('value'))->toBe((string) $clearing->id)
            ->and((string) Setting::query()->where('key', 'payment_gateway_fee_expense_account_id')->value('value'))->toBe((string) $fee->id);
    });

    test('CoaSeeder tidak menyisipkan 11130 maupun 52210 pada COA 2025 Standard', function () {
        seed(CoaSeeder::class);
        $standard = CoaVersion::query()->where('name', 'COA 2025 Standard')->firstOrFail();

        expect(Account::query()->where('coa_version_id', $standard->id)->whereIn('code', ['11130', '52210'])->exists())->toBeFalse();
    });

    test('CoaSeeder tidak menimpa setting GL yang sudah diisi admin', function () {
        seed(CoaSeeder::class);
        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $custom = Account::factory()->create(['coa_version_id' => $version->id, 'code' => '11199']);

        Setting::query()->where('key', 'payment_gateway_clearing_account_id')->update(['value' => (string) $custom->id]);

        seed(CoaSeeder::class);

        expect((string) Setting::query()->where('key', 'payment_gateway_clearing_account_id')->value('value'))->toBe((string) $custom->id);
    });

    test('section operating_expense memuat 52210 setelah seed laporan', function () {
        seed(ReportConfigurationSeeder::class);

        $config = ReportConfiguration::query()->where('code', 'income_statement')->firstOrFail();
        $section = ReportSection::query()
            ->where('report_configuration_id', $config->id)
            ->where('code', 'operating_expense')
            ->firstOrFail();

        expect($section->account_codes)->toContain('52210');
    });

    test('migrasi upgrade idempoten: izin, akun, setting kosong, dan section laporan', function () {
        seed(CoaSeeder::class);
        seed(ReportConfigurationSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        Account::query()->where('coa_version_id', $version->id)->whereIn('code', ['11130', '52210'])->delete();
        Setting::query()->whereIn('key', ['payment_gateway_clearing_account_id', 'payment_gateway_fee_expense_account_id'])->update(['value' => null]);

        $migration = require database_path('migrations/2026_12_31_000101_add_payment_gateway_coa_permissions_and_settings.php');
        $migration->up();
        $migration->up();

        $fee = Account::query()->where('coa_version_id', $version->id)->where('code', '52210')->firstOrFail();

        expect(Account::query()->where('coa_version_id', $version->id)->where('code', '11130')->count())->toBe(1)
            ->and($fee->parent->code)->toBe('50000')
            ->and((string) Setting::query()->where('key', 'payment_gateway_fee_expense_account_id')->value('value'))->toBe((string) $fee->id)
            ->and(Permission::query()->whereIn('name', ['payment_gateway_config', 'payment_gateway_config.create', 'payment_gateway_config.edit', 'payment_gateway_config.delete'])->count())->toBe(4);
    });
});
