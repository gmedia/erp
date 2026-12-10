<?php

use App\Http\Requests\AdminSettingRequest;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Permission;
use App\Models\PosAuthSession;
use App\Models\PosCashMovement;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\Setting;
use App\Models\User;
use App\Models\Warehouse;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('pos');

/**
 * @return array{company: Company, branch: Branch, warehouse: Warehouse, account: Account, user: User}
 */
function posWorld(): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);
    $version = CoaVersion::factory()->create();
    $account = Account::factory()->create(['coa_version_id' => $version->id]);

    return ['company' => $company, 'branch' => $branch, 'warehouse' => $warehouse, 'account' => $account, 'user' => User::factory()->create()];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makePosTerminal(array $world, array $overrides = []): PosTerminal
{
    return PosTerminal::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'code' => 'KSR-01',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $world['account']->id,
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makePosShift(array $world, PosTerminal $terminal, array $overrides = []): PosShift
{
    return PosShift::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-2026-' . str()->random(6),
        'cashier_user_id' => $world['user']->id,
        'opened_at' => now(),
        'client_idempotency_key' => (string) str()->ulid(),
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function makePosCashMovement(array $world, PosShift $shift, array $overrides = []): PosCashMovement
{
    return PosCashMovement::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'pos_shift_id' => $shift->id,
        'movement_type' => PosCashMovement::TYPE_CASH_IN,
        'amount' => '150000.00',
        'counter_account_id' => $world['account']->id,
        'created_by' => $world['user']->id,
        'client_idempotency_key' => (string) str()->ulid(),
        ...$overrides,
    ]);
}

function posAuthSession(string $expiresAt): PosAuthSession
{
    return PosAuthSession::query()->create([
        'auth_id' => (string) str()->uuid(),
        'code_challenge' => str()->random(43),
        'state' => str()->random(16),
        'redirect_uri' => 'posclient://auth/callback',
        'expires_at' => $expiresAt,
    ]);
}

describe('ULID publik & relasi', function () {
    test('terminal, shift, dan mutasi kas memakai ulid sebagai route key dengan cast desimal', function () {
        $world = posWorld();
        $terminal = makePosTerminal($world);
        $shift = makePosShift($world, $terminal, ['opening_cash_amount' => '500000']);
        $movement = makePosCashMovement($world, $shift);

        foreach ([$terminal, $shift, $movement] as $model) {
            expect($model->getRouteKeyName())->toBe('ulid')
                ->and(strlen((string) $model->ulid))->toBe(26)
                ->and($model->getRouteKey())->toBe($model->ulid)
                ->and(DB::table($model->getTable())->where('id', $model->id)->value('ulid'))->toBe($model->ulid);
        }

        $shift = $shift->fresh();
        $terminal = $terminal->fresh();

        expect($shift->opening_cash_amount)->toBe('500000.00')
            ->and($shift->expected_cash_amount)->toBe('0.00')
            ->and($shift->counted_cash_amount)->toBeNull()
            ->and($shift->cash_variance_amount)->toBe('0.00')
            ->and($shift->status)->toBe(PosShift::STATUS_OPEN)
            ->and($movement->fresh()->amount)->toBe('150000.00')
            ->and($terminal->is_active)->toBeTrue()
            ->and($terminal->require_payment_proof)->toBeFalse()
            ->and($terminal->rounding_step)->toBe(0)
            ->and($terminal->company->is($world['company']))->toBeTrue()
            ->and($terminal->branch->is($world['branch']))->toBeTrue()
            ->and($terminal->warehouse->is($world['warehouse']))->toBeTrue()
            ->and($terminal->cashDrawerAccount->is($world['account']))->toBeTrue()
            ->and($shift->posTerminal->is($terminal))->toBeTrue()
            ->and($shift->cashier->is($world['user']))->toBeTrue()
            ->and($shift->cashMovements)->toHaveCount(1)
            ->and($movement->fresh()->posShift->is($shift))->toBeTrue()
            ->and($movement->fresh()->counterAccount->is($world['account']))->toBeTrue()
            ->and($terminal->shifts)->toHaveCount(1);
    });

    test('sesi auth tidak memiliki ulid dan menyembunyikan code_hash', function () {
        $session = posAuthSession(now()->addMinutes(10)->toDateTimeString());
        $session->update(['code_hash' => hash('sha256', 'kode')]);

        expect(Schema::hasColumn('pos_auth_sessions', 'ulid'))->toBeFalse()
            ->and($session->fresh()->code_challenge_method)->toBe('S256')
            ->and($session->fresh()->toArray())->not->toHaveKey('code_hash');
    });
});

describe('Constraint unik komposit', function () {
    test('kode terminal unik per perusahaan namun boleh sama antar perusahaan', function () {
        $world = posWorld();
        makePosTerminal($world, ['device_identity_hash' => 'dev-1']);

        expect(fn () => makePosTerminal($world, ['name' => 'Kasir Lain', 'device_identity_hash' => 'dev-2']))
            ->toThrow(QueryException::class);

        $other = posWorld();

        expect(makePosTerminal($other, ['device_identity_hash' => 'dev-1'])->exists)->toBeTrue();
    });

    test('device_identity_hash unik per perusahaan', function () {
        $world = posWorld();
        makePosTerminal($world, ['device_identity_hash' => 'dev-1']);

        expect(fn () => makePosTerminal($world, ['code' => 'KSR-02', 'device_identity_hash' => 'dev-1']))
            ->toThrow(QueryException::class);
    });

    test('client_idempotency_key shift dan mutasi kas unik per perusahaan namun boleh sama antar perusahaan', function () {
        $world = posWorld();
        $terminal = makePosTerminal($world);
        $shift = makePosShift($world, $terminal, ['client_idempotency_key' => 'idem-shift-1']);
        makePosCashMovement($world, $shift, ['client_idempotency_key' => 'idem-mv-1']);

        expect(fn () => makePosShift($world, $terminal, ['client_idempotency_key' => 'idem-shift-1']))
            ->toThrow(QueryException::class)
            ->and(fn () => makePosShift($world, $terminal, ['shift_number' => $shift->shift_number]))
            ->toThrow(QueryException::class)
            ->and(fn () => makePosCashMovement($world, $shift, ['client_idempotency_key' => 'idem-mv-1']))
            ->toThrow(QueryException::class);

        $other = posWorld();
        $otherTerminal = makePosTerminal($other);
        $otherShift = makePosShift($other, $otherTerminal, ['client_idempotency_key' => 'idem-shift-1', 'shift_number' => $shift->shift_number]);

        expect($otherShift->exists)->toBeTrue()
            ->and(makePosCashMovement($other, $otherShift, ['client_idempotency_key' => 'idem-mv-1'])->exists)->toBeTrue();
    });

    test('menghapus terminal yang dirujuk shift ditolak FK RESTRICT', function () {
        $world = posWorld();
        $terminal = makePosTerminal($world);
        makePosShift($world, $terminal);

        expect(fn () => $terminal->delete())->toThrow(QueryException::class)
            ->and(PosTerminal::query()->whereKey($terminal->id)->exists())->toBeTrue();
    });
});

describe('Pemangkasan sesi auth', function () {
    test('model:prune menghapus sesi kedaluwarsa lebih dari 24 jam dan mempertahankan sisanya', function () {
        $old = posAuthSession(now()->subHours(25)->toDateTimeString());
        $recentlyExpired = posAuthSession(now()->subHours(2)->toDateTimeString());
        $active = posAuthSession(now()->addMinutes(10)->toDateTimeString());

        expect((new PosAuthSession)->prunable()->pluck('id')->all())->toBe([$old->id]);

        Artisan::call('model:prune', ['--model' => [PosAuthSession::class]]);

        expect(PosAuthSession::query()->whereKey($old->id)->exists())->toBeFalse()
            ->and(PosAuthSession::query()->whereKey($recentlyExpired->id)->exists())->toBeTrue()
            ->and(PosAuthSession::query()->whereKey($active->id)->exists())->toBeTrue();
    });
});

describe('COA, izin, dan setting GL', function () {
    /**
     * @return array<string, array{parent: string, type: string, sub_type: ?string, level: int, normal: string, setting: string}>
     */
    function posAccountExpectations(): array
    {
        return [
            '11140' => ['parent' => '11000', 'type' => 'asset', 'sub_type' => 'current_asset', 'level' => 3, 'normal' => 'debit', 'setting' => 'pos_cash_register_default_account_id'],
            '21160' => ['parent' => '21000', 'type' => 'liability', 'sub_type' => 'current_liability', 'level' => 3, 'normal' => 'credit', 'setting' => 'pos_inventory_shortage_clearing_account_id'],
            '41850' => ['parent' => '40000', 'type' => 'revenue', 'sub_type' => null, 'level' => 2, 'normal' => 'credit', 'setting' => 'pos_cash_overage_account_id'],
            '52220' => ['parent' => '50000', 'type' => 'expense', 'sub_type' => null, 'level' => 2, 'normal' => 'debit', 'setting' => 'pos_cash_shortage_account_id'],
        ];
    }

    test('CoaSeeder membuat keempat akun di bawah induk grup (bukan leaf 41000/52000) dan mengisi setting', function () {
        seed(CoaSeeder::class);
        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

        foreach (posAccountExpectations() as $code => $expected) {
            $account = Account::query()->where('coa_version_id', $version->id)->where('code', $code)->firstOrFail();

            expect($account->parent->code)->toBe($expected['parent'])
                ->and($account->type)->toBe($expected['type'])
                ->and($account->sub_type)->toBe($expected['sub_type'])
                ->and($account->level)->toBe($expected['level'])
                ->and($account->normal_balance)->toBe($expected['normal'])
                ->and((string) Setting::query()->where('key', $expected['setting'])->value('value'))->toBe((string) $account->id);
        }

        $leafIds = Account::query()->where('coa_version_id', $version->id)->whereIn('code', ['41000', '52000'])->pluck('id');

        expect((bool) Account::query()->where('coa_version_id', $version->id)->where('code', '11140')->value('is_cash_flow'))->toBeTrue()
            ->and(Account::query()->whereIn('parent_id', $leafIds)->whereIn('code', array_keys(posAccountExpectations()))->exists())->toBeFalse()
            ->and(Setting::get('pos_shift_variance_approval_threshold'))->toBe('50000.00');
    });

    test('CoaSeeder tidak menyisipkan akun POS pada COA 2025 Standard', function () {
        seed(CoaSeeder::class);
        $standard = CoaVersion::query()->where('name', 'COA 2025 Standard')->firstOrFail();

        expect(Account::query()->where('coa_version_id', $standard->id)->whereIn('code', array_keys(posAccountExpectations()))->exists())->toBeFalse();
    });

    test('CoaSeeder tidak menimpa setting GL maupun ambang yang sudah diisi admin', function () {
        seed(CoaSeeder::class);
        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $custom = Account::factory()->create(['coa_version_id' => $version->id, 'code' => '11199']);

        Setting::query()->where('key', 'pos_cash_register_default_account_id')->update(['value' => (string) $custom->id]);
        Setting::query()->where('key', 'pos_shift_variance_approval_threshold')->update(['value' => '125000.00']);

        seed(CoaSeeder::class);

        expect((string) Setting::query()->where('key', 'pos_cash_register_default_account_id')->value('value'))->toBe((string) $custom->id)
            ->and(Setting::get('pos_shift_variance_approval_threshold'))->toBe('125000.00');
    });

    test('ReportConfigurationSeeder memetakan 41850 dan 52220 ke section laba rugi', function () {
        seed(ReportConfigurationSeeder::class);

        $config = ReportConfiguration::query()->where('code', 'income_statement')->firstOrFail();
        $codes = fn (string $section) => ReportSection::query()
            ->where('report_configuration_id', $config->id)
            ->where('code', $section)
            ->firstOrFail()
            ->account_codes;

        expect($codes('non_operating_revenue'))->toContain('41850')
            ->and($codes('non_operating_expense'))->toContain('52220');
    });

    test('migrasi 000401 idempoten: izin, akun, setting, ambang, dan section laporan', function () {
        seed(CoaSeeder::class);
        seed(ReportConfigurationSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $codes = array_keys(posAccountExpectations());
        $settingKeys = array_column(posAccountExpectations(), 'setting');

        Account::query()->where('coa_version_id', $version->id)->whereIn('code', $codes)->delete();
        Setting::query()->whereIn('key', $settingKeys)->update(['value' => null]);
        Setting::query()->where('key', 'pos_shift_variance_approval_threshold')->update(['value' => '75000.00']);

        $migration = require database_path('migrations/2026_12_31_000401_add_pos_coa_permissions_and_settings.php');
        $migration->up();
        $migration->up();

        foreach (posAccountExpectations() as $code => $expected) {
            $account = Account::query()->where('coa_version_id', $version->id)->where('code', $code)->firstOrFail();

            expect(Account::query()->where('coa_version_id', $version->id)->where('code', $code)->count())->toBe(1)
                ->and($account->parent->code)->toBe($expected['parent'])
                ->and(Schema::hasColumn('accounts', 'ulid') ? strlen((string) $account->ulid) : 26)->toBe(26)
                ->and((string) Setting::query()->where('key', $expected['setting'])->value('value'))->toBe((string) $account->id);
        }

        $config = ReportConfiguration::query()->where('code', 'income_statement')->firstOrFail();
        $sectionCodes = fn (string $section) => ReportSection::query()
            ->where('report_configuration_id', $config->id)->where('code', $section)->firstOrFail()->account_codes;

        expect(Setting::get('pos_shift_variance_approval_threshold'))->toBe('75000.00')
            ->and(array_count_values($sectionCodes('non_operating_revenue'))['41850'])->toBe(1)
            ->and(array_count_values($sectionCodes('non_operating_expense'))['52220'])->toBe(1)
            ->and(Permission::query()->where(fn ($q) => $q->where('name', 'pos')->orWhere('name', 'like', 'pos.%'))->count())->toBe(10)
            ->and(Permission::query()->where('name', 'pos')->value('parent_id'))->toBeNull()
            ->and(Permission::query()->where('name', 'pos.operate')->first()->parent->name)->toBe('pos');
    });

    test('siklus down lalu up migrasi 000401 dan 000400 bersih dan idempoten', function () {
        seed(CoaSeeder::class);
        seed(ReportConfigurationSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $codes = array_keys(posAccountExpectations());

        $coa = require database_path('migrations/2026_12_31_000401_add_pos_coa_permissions_and_settings.php');
        $coa->down();

        expect(Account::query()->where('coa_version_id', $version->id)->whereIn('code', $codes)->exists())->toBeFalse()
            ->and(Permission::query()->where(fn ($q) => $q->where('name', 'pos')->orWhere('name', 'like', 'pos.%'))->exists())->toBeFalse()
            ->and(Setting::query()->whereIn('key', [...array_column(posAccountExpectations(), 'setting'), 'pos_shift_variance_approval_threshold'])->exists())->toBeFalse();

        $coa->up();
        $coa->down();
        $coa->up();

        expect(Account::query()->where('coa_version_id', $version->id)->whereIn('code', $codes)->count())->toBe(4)
            ->and(Permission::query()->where(fn ($q) => $q->where('name', 'pos')->orWhere('name', 'like', 'pos.%'))->count())->toBe(10);

        // Tabel refund (000403) dan pesanan (000402) merujuk pos_shifts/pos_terminals, jadi dibongkar lebih dulu.
        $refunds = require database_path('migrations/2026_12_31_000403_create_pos_refunds_tables.php');
        Schema::withoutForeignKeyConstraints(fn () => $refunds->down());

        // Tabel pesanan (000402) merujuk pos_shifts/pos_terminals, jadi harus dibongkar lebih dulu.
        // withoutForeignKeyConstraints menjaga siklus tetap hijau saat 000403 (pos_refunds) sudah ada.
        $orders = require database_path('migrations/2026_12_31_000402_create_pos_orders_and_variances_tables.php');
        Schema::withoutForeignKeyConstraints(fn () => $orders->down());

        $tables = require database_path('migrations/2026_12_31_000400_create_pos_foundation_tables.php');
        $tables->down();

        expect(Schema::hasTable('pos_terminals'))->toBeFalse()
            ->and(Schema::hasTable('pos_auth_sessions'))->toBeFalse()
            ->and(Schema::hasTable('pos_shifts'))->toBeFalse()
            ->and(Schema::hasTable('pos_cash_movements'))->toBeFalse();

        $tables->up();
        $orders->up();
        $refunds->up();

        expect(Schema::hasTable('pos_terminals'))->toBeTrue()
            ->and(Schema::hasTable('pos_auth_sessions'))->toBeTrue()
            ->and(Schema::hasTable('pos_shifts'))->toBeTrue()
            ->and(Schema::hasTable('pos_cash_movements'))->toBeTrue();
    });
});

describe('Pengaturan GL POS (admin)', function () {
    function posGlSettingKeys(): array
    {
        return [
            'pos_cash_register_default_account_id',
            'pos_inventory_shortage_clearing_account_id',
            'pos_cash_overage_account_id',
            'pos_cash_shortage_account_id',
        ];
    }

    function posCoaAccountId(string $code): int
    {
        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();

        return (int) Account::query()->where('coa_version_id', $version->id)->where('code', $code)->value('id');
    }

    test('GET admin-settings mengekspos keempat akun GL POS beserta label dan ambang selisih', function () {
        seed(CoaSeeder::class);
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting']));

        $response = getJson('/api/admin-settings')->assertOk();

        foreach (posAccountExpectations() as $code => $expected) {
            $key = $expected['setting'];
            $labelKey = str_replace('_account_id', '_account_label', $key);
            $account = Account::query()->findOrFail(posCoaAccountId($code));

            expect($response->json("settings.accounting.{$key}"))->toBe((string) $account->id)
                ->and($response->json("settings.accounting.{$labelKey}"))->toBe($account->name);
        }

        expect($response->json('settings.accounting.pos_shift_variance_approval_threshold'))->toBe('50000.00');
    });

    test('PUT admin-settings menerima akun daun valid dan ambang desimal valid', function () {
        seed(CoaSeeder::class);
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

        $payload = [
            'pos_cash_register_default_account_id' => posCoaAccountId('11140'),
            'pos_inventory_shortage_clearing_account_id' => posCoaAccountId('21160'),
            'pos_cash_overage_account_id' => posCoaAccountId('41850'),
            'pos_cash_shortage_account_id' => posCoaAccountId('52220'),
            'pos_shift_variance_approval_threshold' => '125000.50',
        ];

        putJson('/api/admin-settings', $payload)->assertOk();

        foreach (posGlSettingKeys() as $key) {
            expect((string) Setting::query()->where('key', $key)->value('value'))->toBe((string) $payload[$key]);
        }

        expect(Setting::get('pos_shift_variance_approval_threshold'))->toBe('125000.50');
    });

    test('PUT admin-settings menolak akun grup non-postable pada setiap kunci akun POS', function () {
        seed(CoaSeeder::class);
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

        foreach (['40000', '50000'] as $groupCode) {
            foreach (posGlSettingKeys() as $key) {
                putJson('/api/admin-settings', [$key => posCoaAccountId($groupCode)])
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors([$key]);
            }
        }
    });

    test('PUT admin-settings menolak ambang selisih yang tidak valid', function () {
        seed(CoaSeeder::class);
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

        foreach (['-100', '50000.999', '1e5'] as $invalid) {
            putJson('/api/admin-settings', ['pos_shift_variance_approval_threshold' => $invalid])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['pos_shift_variance_approval_threshold']);
        }

        expect(Setting::get('pos_shift_variance_approval_threshold'))->toBe('50000.00');
    });

    test('aturan ambang selisih memakai anchor ketat sehingga newline di akhir ditolak', function () {
        $rules = ['pos_shift_variance_approval_threshold' => (new AdminSettingRequest)->rules()['pos_shift_variance_approval_threshold']];

        foreach (['50000', '50000.5', '0.00'] as $valid) {
            expect(Validator::make(['pos_shift_variance_approval_threshold' => $valid], $rules)->passes())->toBeTrue();
        }

        foreach (["50000\n", '-100', '50000.999', '1e5'] as $invalid) {
            expect(Validator::make(['pos_shift_variance_approval_threshold' => $invalid], $rules)->fails())->toBeTrue();
        }
    });
});
