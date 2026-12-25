<?php

use App\Actions\CustomerDownPayments\CustomerDownPaymentWorkflowAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Customer;
use App\Models\CustomerDownPayment;
use App\Models\ExchangeRate;
use App\Models\JournalEntry;
use Database\Seeders\CoaSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\json;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

require_once __DIR__ . '/../../Support/CustomerDownPaymentFixtures.php';

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
    $this->seed(CoaSeeder::class);
    $this->branch = cdpBranch();
    $this->user = cdpUser($this->branch);
    Sanctum::actingAs($this->user);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('store creates a numbered draft without a journal', function () {
    $payload = cdpPayload($this->branch, ['reference' => 'TRF-20260610', 'notes' => 'Uang muka proyek gudang']);

    $data = postJson('/api/customer-down-payments', $payload)
        ->assertCreated()
        ->assertJsonPath('data.dp_number', 'DP-2026-000001')
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.dp_date', '2026-06-10')
        ->assertJsonPath('data.customer.id', $payload['customer_id'])
        ->assertJsonPath('data.branch.id', $this->branch->id)
        ->assertJsonPath('data.fiscal_year.name', '2026')
        ->assertJsonPath('data.bank_account.code', '11110')
        ->assertJsonPath('data.currency', 'IDR')
        ->assertJsonPath('data.exchange_rate', '1.000000')
        ->assertJsonPath('data.amount', '10000000.00')
        ->assertJsonPath('data.tax_group', null)
        ->assertJsonPath('data.dpp_amount', null)
        ->assertJsonPath('data.tax_amount', '0.00')
        ->assertJsonPath('data.tax_amount_idr', null)
        ->assertJsonPath('data.total_amount', '10000000.00')
        ->assertJsonPath('data.base_amount', '10000000.00')
        ->assertJsonPath('data.applied_amount', '0.00')
        ->assertJsonPath('data.remaining_amount', '10000000.00')
        ->assertJsonPath('data.reference', 'TRF-20260610')
        ->assertJsonPath('data.journal_entry', null)
        ->assertJsonPath('data.created_by.id', $this->user->id)
        ->json('data');

    expect($data['ulid'])->toHaveLength(26)
        ->and(cdpFind($data['ulid'])->company_id)->toBe($this->branch->company_id)
        ->and(JournalEntry::query()->where('source_type', CustomerDownPayment::class)->exists())->toBeFalse();

    postJson('/api/customer-down-payments', cdpPayload($this->branch))
        ->assertCreated()
        ->assertJsonPath('data.dp_number', 'DP-2026-000002');
});

test('fields the server owns are ignored on store and update', function () {
    $protected = [
        'status' => 'confirmed',
        'dp_number' => 'DP-MANUAL',
        'ulid' => strtolower((string) Str::ulid()),
        'fiscal_year_id' => 999999,
        'total_amount' => '1.00',
        'base_amount' => '1.00',
        'applied_amount' => '500.00',
        'tax_rule_id' => 999999,
        'rate_percent_snapshot' => '99.0000',
        'dpp_multiplier_snapshot' => '9.00000000',
        'dpp_amount' => '1.00',
        'tax_amount' => '1.00',
        'tax_exchange_rate' => '2.000000',
        'tax_amount_idr' => '1.00',
        'journal_entry_id' => 999999,
        'created_by' => 999999,
        'confirmed_by' => 999999,
        'confirmed_at' => '2026-01-01',
        'void_reason' => 'Salah input',
    ];

    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch, $protected))->assertCreated()->json('data.ulid');
    $created = cdpFind($ulid)->getAttributes();

    expect($ulid)->not->toBe($protected['ulid'])
        ->and($created['created_by'])->toBe($this->user->id)
        ->and(array_intersect_key($created, $protected))->toMatchArray([
            'status' => 'draft',
            'dp_number' => 'DP-2026-000001',
            'total_amount' => '10000000.00',
            'base_amount' => '10000000.00',
            'applied_amount' => '0.00',
            'tax_rule_id' => null,
            'rate_percent_snapshot' => null,
            'dpp_multiplier_snapshot' => null,
            'dpp_amount' => null,
            'tax_amount' => '0.00',
            'tax_exchange_rate' => null,
            'tax_amount_idr' => null,
            'journal_entry_id' => null,
            'confirmed_by' => null,
            'confirmed_at' => null,
            'void_reason' => null,
        ]);

    putJson("/api/customer-down-payments/{$ulid}", $protected)->assertOk();

    expect(cdpFind($ulid)->getAttributes())->toBe($created);
});

test('update changes a draft and recalculates VAT, totals, and the fiscal year', function () {
    $group = cdpTaxGroup();
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch, ['tax_group_id' => $group->id]))
        ->assertCreated()
        ->assertJsonPath('data.total_amount', '11100000.00')
        ->json('data.ulid');

    putJson("/api/customer-down-payments/{$ulid}", ['amount' => 2000000.5])
        ->assertOk()
        ->assertJsonPath('data.amount', '2000000.50')
        ->assertJsonPath('data.tax_amount', '220000.06')
        ->assertJsonPath('data.total_amount', '2220000.56')
        ->assertJsonPath('data.dp_number', 'DP-2026-000001');

    putJson("/api/customer-down-payments/{$ulid}", [
        'tax_group_id' => null,
        'dp_date' => '2025-12-20',
        'bank_account_id' => cdpAccount('11100', 'COA 2025 Standard')->id,
    ])
        ->assertOk()
        ->assertJsonPath('data.tax_group', null)
        ->assertJsonPath('data.tax_rule_id', null)
        ->assertJsonPath('data.tax_amount', '0.00')
        ->assertJsonPath('data.total_amount', '2000000.50')
        ->assertJsonPath('data.fiscal_year.name', '2025');
});

test('update resolves the rate again when the currency changes without a rate', function () {
    ExchangeRate::factory()->create([
        'company_id' => null, 'branch_id' => null, 'from_currency' => 'USD', 'to_currency' => 'IDR', 'rate' => '15500',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10, 'effective_from' => '2026-06-01', 'effective_to' => null,
    ]);
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch, ['amount' => '100.00']))->assertCreated()->json('data.ulid');

    putJson("/api/customer-down-payments/{$ulid}", ['currency' => 'USD'])
        ->assertOk()
        ->assertJsonPath('data.exchange_rate', '15500.000000')
        ->assertJsonPath('data.base_amount', '1550000.00');

    putJson("/api/customer-down-payments/{$ulid}", ['exchange_rate' => '15000'])->assertOk()->assertJsonPath('data.base_amount', '1500000.00');
    putJson("/api/customer-down-payments/{$ulid}", ['notes' => 'Kurs sesuai kontrak'])->assertOk()->assertJsonPath('data.exchange_rate', '15000.000000');

    putJson("/api/customer-down-payments/{$ulid}", ['currency' => 'IDR'])
        ->assertOk()
        ->assertJsonPath('data.exchange_rate', '1.000000')
        ->assertJsonPath('data.base_amount', '100.00');
});

test('store rejects invalid input', function (array $overrides, string $field) {
    postJson('/api/customer-down-payments', cdpPayload($this->branch, $overrides))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);

    expect(CustomerDownPayment::query()->exists())->toBeFalse();
})->with([
    'unknown customer' => [['customer_id' => 999999], 'customer_id'],
    'boolean customer' => [['customer_id' => true], 'customer_id'],
    'missing branch' => [['branch_id' => null], 'branch_id'],
    'unknown bank account' => [['bank_account_id' => 999999], 'bank_account_id'],
    'unknown tax group' => [['tax_group_id' => 999999], 'tax_group_id'],
    'unknown payment method' => [['payment_method' => 'barter'], 'payment_method'],
    'unknown currency' => [['currency' => 'XXX'], 'currency'],
    'IDR with a rate' => [['exchange_rate' => '15000'], 'exchange_rate'],
    'zero amount' => [['amount' => '0'], 'amount'],
    'negative amount' => [['amount' => '-1'], 'amount'],
    'three decimals' => [['amount' => '1.005'], 'amount'],
    'amount beyond the column' => [['amount' => '10000000000000.00'], 'amount'],
    'date without a fiscal year' => [['dp_date' => '2020-01-01'], 'dp_date'],
    'relative date' => [['dp_date' => 'yesterday'], 'dp_date'],
]);

test('store answers 422, not a database error, when VAT pushes the total past the column', function () {
    postJson('/api/customer-down-payments', cdpPayload($this->branch, [
        'amount' => '9999999999999.99',
        'tax_group_id' => cdpTaxGroup()->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('amount');
});

test('the bank account must be an active cash leaf in the COA of the down payment date', function (Closure $account) {
    postJson('/api/customer-down-payments', cdpPayload($this->branch, ['bank_account_id' => $account()->id]))
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.bank_account_invalid');
})->with([
    'not cash' => [fn () => cdpAccount('11200')],
    'a liability' => [fn () => tap(cdpAccount('21100'))->update(['is_cash_flow' => true])],
    'a group' => [fn () => tap(cdpAccount('11000'))->update(['is_cash_flow' => true])],
    'inactive' => [fn () => tap(cdpAccount('11120'))->update(['is_active' => false])],
    'the COA of another year' => [fn () => cdpAccount('11100', 'COA 2025 Standard')],
]);

test('confirm checks the bank account again', function () {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->assertCreated()->json('data.ulid');
    cdpAccount('11110')->update(['is_active' => false]);

    postJson("/api/customer-down-payments/{$ulid}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.bank_account_invalid');

    expect(cdpFind($ulid)->status)->toBe('draft');
});

test('confirm posts one journal, and a second confirm is refused', function () {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->assertCreated()->json('data.ulid');
    $stale = cdpFind($ulid);

    $data = postJson("/api/customer-down-payments/{$ulid}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.confirmed_by.id', $this->user->id)
        ->assertJsonPath('data.remaining_amount', '10000000.00')
        ->json('data');

    $journal = JournalEntry::query()->where('source_type', CustomerDownPayment::class)->where('source_id', $data['id'])->sole();

    expect($data['journal_entry'])->toBe(['id' => $journal->id, 'ulid' => $journal->ulid, 'entry_number' => $journal->entry_number])
        ->and($data['confirmed_at'])->not->toBeNull();

    postJson("/api/customer-down-payments/{$ulid}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.not_draft');

    // Permintaan kedua yang membaca dokumen sebelum permintaan pertama selesai.
    expect(fn () => app(CustomerDownPaymentWorkflowAction::class)->confirm($stale, $this->user->id))
        ->toThrow(ApiErrorException::class)
        ->and(JournalEntry::query()->where('source_type', CustomerDownPayment::class)->count())->toBe(1);
});

test('void reverses the journal once and keeps the reason', function () {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch, ['tax_group_id' => cdpTaxGroup()->id]))->json('data.ulid');

    postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => 'Pesanan batal'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.not_confirmed');

    postJson("/api/customer-down-payments/{$ulid}/confirm")->assertOk();
    $stale = cdpFind($ulid);

    postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => '  '])->assertUnprocessable()->assertJsonValidationErrors('void_reason');
    postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => 'Pesanan batal'])
        ->assertOk()
        ->assertJsonPath('data.status', 'void')
        ->assertJsonPath('data.void_reason', 'Pesanan batal')
        ->assertJsonPath('data.voided_by.id', $this->user->id)
        ->assertJsonPath('data.journal_entry.id', $stale->journal_entry_id);

    postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => 'Pesanan batal'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.not_confirmed');
    expect(fn () => app(CustomerDownPaymentWorkflowAction::class)->void($stale, 'Pesanan batal', null))->toThrow(ApiErrorException::class);

    $journals = JournalEntry::query()->where('source_type', CustomerDownPayment::class)->orderBy('id')->get();

    expect($journals)->toHaveCount(2)
        ->and(cdpJournalLines($journals[0]))->toBe([
            '11110' => ['11100000.00', '0.00'],
            '21320' => ['0.00', '10000000.00'],
            '21300' => ['0.00', '1100000.00'],
        ])
        ->and(cdpJournalLines($journals[1]))->toBe([
            '11110' => ['0.00', '11100000.00'],
            '21320' => ['10000000.00', '0.00'],
            '21300' => ['1100000.00', '0.00'],
        ]);
});

test('confirm and void read the document under a row lock', function () {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->json('data.ulid');
    $locksRow = function (Closure $request): bool {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $request()->assertOk();

        return collect(DB::getQueryLog())->contains(
            fn (array $entry): bool => str_contains($entry['query'], 'from `customer_down_payments`') && str_ends_with($entry['query'], 'for update'),
        );
    };

    expect($locksRow(fn () => postJson("/api/customer-down-payments/{$ulid}/confirm")))->toBeTrue()
        ->and($locksRow(fn () => postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => 'Pesanan batal'])))->toBeTrue();
});

test('void is refused once the down payment has been applied', function (string $status) {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->json('data.ulid');
    postJson("/api/customer-down-payments/{$ulid}/confirm")->assertOk();
    cdpFind($ulid)->update(['applied_amount' => '2500000.00', 'status' => $status]);

    getJson("/api/customer-down-payments/{$ulid}")->assertOk()->assertJsonPath('data.remaining_amount', '7500000.00');
    postJson("/api/customer-down-payments/{$ulid}/void", ['void_reason' => 'Pesanan batal'])
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'customer_down_payment.already_applied');

    expect(cdpFind($ulid)->status)->toBe($status)
        ->and(JournalEntry::query()->where('source_type', CustomerDownPayment::class)->count())->toBe(1);
})->with(['confirmed', 'partially_applied', 'fully_applied']);

test('only drafts can be changed, confirmed, or deleted', function (string $status) {
    $downPayment = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id, 'status' => $status]);
    $url = "/api/customer-down-payments/{$downPayment->ulid}";
    $before = $downPayment->fresh()->getAttributes();

    foreach ([['PUT', $url], ['POST', "{$url}/confirm"], ['DELETE', $url]] as [$method, $target]) {
        json($method, $target, ['notes' => 'Diubah'])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'customer_down_payment.not_draft');
    }

    expect($downPayment->fresh()->getAttributes())->toBe($before);
})->with(['confirmed', 'partially_applied', 'fully_applied', 'void']);

test('a draft can be deleted', function () {
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->json('data.ulid');

    deleteJson("/api/customer-down-payments/{$ulid}")->assertNoContent();

    expect(CustomerDownPayment::query()->exists())->toBeFalse();
});

test('index searches, filters, sorts, and paginates', function () {
    $customer = Customer::factory()->create(['branch_id' => $this->branch->id, 'name' => 'Toko Sumber Rejeki']);
    $make = fn (array $attributes) => CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id, ...$attributes])->id;
    $first = $make(['dp_number' => 'DP-2026-000101', 'dp_date' => '2026-05-01', 'customer_id' => $customer->id, 'total_amount' => '300.00']);
    $second = $make(['dp_number' => 'DP-2026-000102', 'dp_date' => '2026-05-15', 'reference' => 'TRF-778899', 'total_amount' => '100.00']);
    $third = $make(['dp_number' => 'DP-2026-000103', 'dp_date' => '2026-06-01', 'status' => 'confirmed', 'total_amount' => '200.00']);

    $ids = fn (string $query): array => array_column(getJson("/api/customer-down-payments?{$query}")->assertOk()->json('data'), 'id');

    expect($ids('search=000102'))->toBe([$second])
        ->and($ids('search=778899'))->toBe([$second])
        ->and($ids('search=Sumber'))->toBe([$first])
        ->and($ids("customer_id={$customer->id}"))->toBe([$first])
        ->and($ids('status=confirmed'))->toBe([$third])
        ->and($ids('dp_date_from=2026-05-10&dp_date_to=2026-05-31'))->toBe([$second])
        ->and($ids('sort_by=total_amount&sort_direction=asc'))->toBe([$second, $third, $first])
        ->and($ids('sort_by=dp_date&sort_direction=desc&per_page=2&page=2'))->toBe([$first]);

    getJson('/api/customer-down-payments?status=paid')->assertUnprocessable()->assertJsonValidationErrors('status');
    getJson('/api/customer-down-payments?sort_by=void_reason')->assertUnprocessable()->assertJsonValidationErrors('sort_by');
});

test('routes accept the ulid only', function () {
    $downPayment = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);

    getJson("/api/customer-down-payments/{$downPayment->ulid}")->assertOk()->assertJsonPath('data.id', $downPayment->id);

    foreach ([$downPayment->id, strtolower((string) Str::ulid())] as $key) {
        getJson("/api/customer-down-payments/{$key}")->assertNotFound();
        putJson("/api/customer-down-payments/{$key}", ['notes' => 'Diubah'])->assertNotFound();
        postJson("/api/customer-down-payments/{$key}/confirm")->assertNotFound();
        postJson("/api/customer-down-payments/{$key}/void", ['void_reason' => 'Batal'])->assertNotFound();
        deleteJson("/api/customer-down-payments/{$key}")->assertNotFound();
    }
});

test('each action needs its own permission', function (string $method, string $path, string $missing) {
    $downPayment = CustomerDownPayment::factory()->create(['branch_id' => $this->branch->id]);
    Sanctum::actingAs(cdpUser($this->branch, array_values(array_diff(CDP_PERMISSIONS, [$missing]))));

    json($method, '/api/customer-down-payments' . str_replace('{ulid}', $downPayment->ulid, $path), ['void_reason' => 'Batal'])
        ->assertForbidden()
        ->assertJsonPath('error_code', 'permission.denied');
})->with([
    'index' => ['GET', '', 'customer_down_payment'],
    'show' => ['GET', '/{ulid}', 'customer_down_payment'],
    'store' => ['POST', '', 'customer_down_payment.create'],
    'update' => ['PUT', '/{ulid}', 'customer_down_payment.edit'],
    'confirm' => ['POST', '/{ulid}/confirm', 'customer_down_payment.edit'],
    'void' => ['POST', '/{ulid}/void', 'customer_down_payment.edit'],
    'delete' => ['DELETE', '/{ulid}', 'customer_down_payment.delete'],
]);

test('confirm refuses a 21320 account that is not a liability', function () {
    cdpAccount('21320')->update(['type' => 'expense']);
    $ulid = postJson('/api/customer-down-payments', cdpPayload($this->branch))->json('data.ulid');

    postJson("/api/customer-down-payments/{$ulid}/confirm")
        ->assertUnprocessable()
        ->assertJsonPath('error_code', 'accounting.gl_setting_not_configured');

    expect(cdpFind($ulid)->status)->toBe('draft')
        ->and(Account::query()->where('code', '21320')->sole()->journalLines()->exists())->toBeFalse();
});
