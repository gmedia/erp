<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Permission;
use App\Models\Setting;
use App\Services\Operations\CompanyBootstrapService;
use Database\Seeders\CoaSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class)->group('customer-down-payments');

beforeEach(function (): void {
    Carbon::setTestNow('2026-06-15 10:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function cdpMigration(string $name = 'ensure_customer_down_payment_account'): Migration
{
    return require glob(database_path("migrations/*_{$name}.php"))[0];
}

/**
 * COA dengan grup 21000, seperti instalasi yang sudah berjalan sebelum #2096.
 */
function cdpCoa(string $year, string $status = 'active', bool $withGroup = true): CoaVersion
{
    $fiscalYear = FiscalYear::query()->firstWhere('name', $year) ?? FiscalYear::factory()->create([
        'name' => $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
    ]);
    $coa = CoaVersion::factory()->create([
        'name' => "Bagan Akun Perusahaan {$year}",
        'fiscal_year_id' => $fiscalYear->id,
        'status' => $status,
    ]);

    if ($withGroup) {
        cdpCoaAccount($coa, '21000', ['name' => 'Kewajiban Lancar', 'level' => 2]);
    }

    return $coa;
}

/**
 * @param  array<string, mixed>  $attributes
 */
function cdpCoaAccount(CoaVersion $coa, string $code, array $attributes = []): Account
{
    return Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => 'liability',
        'sub_type' => 'current_liability',
        'normal_balance' => 'credit',
        ...$attributes,
    ]);
}

function cdpLiabilityAccount(CoaVersion $coa): ?Account
{
    return Account::query()->where('coa_version_id', $coa->id)->where('code', '21320')->first();
}

function cdpPostLine(Account $account, string $status = 'posted'): void
{
    JournalEntryLine::factory()->create([
        'account_id' => $account->id,
        'journal_entry_id' => JournalEntry::factory()->create(['status' => $status])->id,
    ]);
}

test('up creates 21320 and links the setting in a COA whose name is not the seeded one', function () {
    $coa = cdpCoa('2026');

    cdpMigration()->up();

    $account = cdpLiabilityAccount($coa);

    expect($account)->not->toBeNull()
        ->and($account->name)->toBe('Customer Down Payments')
        ->and($account->type)->toBe('liability')
        ->and($account->sub_type)->toBe('current_liability')
        ->and($account->normal_balance)->toBe('credit')
        ->and($account->level)->toBe(3)
        ->and($account->is_active)->toBeTrue()
        ->and($account->is_cash_flow)->toBeFalse()
        ->and($account->parent?->code)->toBe('21000')
        ->and($account->ulid)->toHaveLength(26)
        ->and(Setting::get('customer_down_payment_account_id'))->toBe((string) $account->id);
});

test('up covers every COA version with 21000 and links the version of the current fiscal year', function () {
    $archived = cdpCoa('2025', 'archived');
    $current = cdpCoa('2026');
    $next = cdpCoa('2027');
    $withoutGroup = cdpCoa('2028', 'draft', withGroup: false);
    $otherMeaning = cdpCoa('2029', 'draft', withGroup: false);
    cdpCoaAccount($otherMeaning, '21000', ['type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit']);

    cdpMigration()->up();

    expect(cdpLiabilityAccount($archived))->not->toBeNull()
        ->and(cdpLiabilityAccount($next))->not->toBeNull()
        ->and(cdpLiabilityAccount($withoutGroup))->toBeNull()
        ->and(cdpLiabilityAccount($otherMeaning))->toBeNull()
        ->and(Setting::get('customer_down_payment_account_id'))->toBe((string) cdpLiabilityAccount($current)->id);
});

test('up never changes an existing 21320 and leaves the setting blank when it cannot be used', function (array $attributes, bool $hasChild) {
    $current = cdpCoa('2026');
    $archived = cdpCoa('2025', 'archived');
    $taken = cdpCoaAccount($current, '21320', ['name' => 'Akun Milik Perusahaan', ...$attributes]);

    if ($hasChild) {
        cdpCoaAccount($current, '21321', ['parent_id' => $taken->id]);
    }

    $before = $taken->fresh()->getAttributes();

    cdpMigration()->up();

    expect($taken->fresh()->getAttributes())->toBe($before)
        ->and(Setting::get('customer_down_payment_account_id'))->toBeNull()
        ->and(cdpLiabilityAccount($archived))->not->toBeNull();

    cdpMigration()->down();

    expect($taken->fresh()->getAttributes())->toBe($before);
})->with([
    'another account type' => [['type' => 'expense', 'sub_type' => null, 'normal_balance' => 'debit'], false],
    'inactive' => [['is_active' => false], false],
    'a group account' => [[], true],
]);

test('up links an existing 21320 that already is an active liability leaf', function () {
    $own = cdpCoaAccount(cdpCoa('2026'), '21320', ['name' => 'Uang Muka Pelanggan']);
    $before = $own->fresh()->getAttributes();

    cdpMigration()->up();

    expect(Setting::get('customer_down_payment_account_id'))->toBe((string) $own->id);

    cdpMigration()->down();

    expect($own->fresh()->getAttributes())->toBe($before)
        ->and(Setting::get('customer_down_payment_account_id'))->toBeNull();
});

test('up skips a COA whose 21000 already has posted lines', function () {
    $coa = cdpCoa('2026');
    cdpPostLine(Account::query()->where('coa_version_id', $coa->id)->where('code', '21000')->sole());

    cdpMigration()->up();

    expect(cdpLiabilityAccount($coa))->toBeNull()
        ->and(Setting::get('customer_down_payment_account_id'))->toBeNull();
});

test('up keeps a setting the admin has filled', function () {
    $coa = cdpCoa('2026');
    $chosen = cdpCoaAccount($coa, '21900');
    Setting::query()->create(['group' => 'accounting', 'key' => 'customer_down_payment_account_id', 'value' => (string) $chosen->id, 'type' => 'string']);

    cdpMigration()->up();
    cdpMigration()->down();

    expect(Setting::get('customer_down_payment_account_id'))->toBe((string) $chosen->id);
});

test('up and down can each run twice, and down keeps accounts that are in use', function () {
    $current = cdpCoa('2026');
    $archived = cdpCoa('2025', 'archived');

    cdpMigration()->up();
    $account = cdpLiabilityAccount($current);
    cdpMigration()->up();

    expect(Account::query()->where('code', '21320')->count())->toBe(2)
        ->and(cdpLiabilityAccount($current)->id)->toBe($account->id)
        ->and(Setting::query()->where('key', 'customer_down_payment_account_id')->count())->toBe(1);

    cdpPostLine($account);
    cdpMigration()->down();
    cdpMigration()->down();

    expect(cdpLiabilityAccount($current)?->id)->toBe($account->id)
        ->and(cdpLiabilityAccount($archived))->toBeNull()
        ->and(Setting::get('customer_down_payment_account_id'))->toBeNull();

    cdpMigration()->up();

    expect(cdpLiabilityAccount($archived))->not->toBeNull()
        ->and(Setting::get('customer_down_payment_account_id'))->toBe((string) $account->id);
});

test('down keeps an account that another account setting points to', function () {
    $coa = cdpCoa('2026');
    cdpMigration()->up();
    $account = cdpLiabilityAccount($coa);
    Setting::query()->updateOrCreate(
        ['key' => 'subscription_deferred_revenue_account_id'],
        ['group' => 'accounting', 'value' => (string) $account->id, 'type' => 'string'],
    );

    cdpMigration()->down();

    expect($account->fresh())->not->toBeNull();
});

test('new installations get 21320 and its setting', function (Closure $install) {
    $install();

    $account = Account::query()->findOrFail((int) Setting::get('customer_down_payment_account_id'));

    expect($account->code)->toBe('21320')
        ->and($account->name)->toBe('Customer Down Payments')
        ->and($account->type)->toBe('liability')
        ->and($account->sub_type)->toBe('current_liability')
        ->and($account->normal_balance)->toBe('credit')
        ->and($account->level)->toBe(3)
        ->and($account->is_cash_flow)->toBeFalse()
        ->and($account->parent?->code)->toBe('21000')
        ->and($account->coaVersion->status)->toBe('active');
})->with([
    'CoaSeeder' => [fn () => app(CoaSeeder::class)->run()],
    'company bootstrap' => [fn () => app(CompanyBootstrapService::class)->bootstrap([
        'name' => 'PT Bumi Sentosa Mandiri',
        'tax_id' => '01.234.567.8-901.000',
        'currency' => 'IDR',
        'branch_name' => 'Kantor Pusat',
        'warehouse_name' => 'Gudang Utama',
        'warehouse_code' => 'WH-MAIN',
        'industry' => 'general',
        'fiscal_year' => 2026,
        'admin_email' => 'owner@example.com',
        'admin_name' => 'Administrator',
        'password' => 'BootstrapPass1234!',
        'skip_tax_rules' => false,
    ])],
]);

test('the permissions exist after migrating, belong to nobody, and can be migrated twice', function () {
    $names = ['customer_down_payment', 'customer_down_payment.create', 'customer_down_payment.edit', 'customer_down_payment.delete'];
    $migration = cdpMigration('add_customer_down_payment_permissions');

    $migration->up();

    $permissions = Permission::query()->whereIn('name', $names)->get();

    expect($permissions->pluck('name')->all())->toEqualCanonicalizing($names)
        ->and(Permission::query()->whereIn('name', $names)->has('employees')->exists())->toBeFalse();

    $migration->down();
    $migration->down();

    expect(Permission::query()->whereIn('name', $names)->exists())->toBeFalse();
});
