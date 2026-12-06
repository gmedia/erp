<?php

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Permission;
use App\Models\Setting;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('fx');

/**
 * Membuat satu kurs mandiri. Tiap tes memanggil helper ini sendiri (tanpa data tes lain).
 *
 * @param  array<string, mixed>  $overrides
 */
function makeExchangeRateForTest(array $overrides = []): ExchangeRate
{
    return ExchangeRate::factory()->create($overrides);
}

function resolveRateForTest(array $args = []): string
{
    return app(ResolveExchangeRateAction::class)->execute(...$args);
}

describe('Kurs sama (same-currency)', function () {
    it('mengembalikan 1.000000 tanpa lookup bila from sama dengan to', function () {
        expect(resolveRateForTest(['IDR', 'IDR']))->toBe('1.000000');
    });

    it('menormalkan huruf kecil dan spasi sebelum membandingkan', function () {
        expect(resolveRateForTest([' usd ', 'USD']))->toBe('1.000000');
    });
});

describe('Pemisahan ketat jenis kurs', function () {
    it('tidak pernah memakai kurs tax_kmk untuk permintaan commercial_psak10', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15500.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toThrow(ApiErrorException::class);
    });

    it('tidak pernah memakai kurs commercial_psak10 untuk permintaan tax_kmk', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '15600.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_TAX_KMK, '2026-06-01']))
            ->toThrow(ApiErrorException::class);
    });

    it('mengembalikan kurs sesuai jenisnya masing-masing bila keduanya ada', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '15600.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'rate' => '15500.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toBe('15600.000000')
            ->and(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_TAX_KMK, '2026-06-01']))
            ->toBe('15500.000000');
    });

    it('menolak jenis kurs yang tidak dikenal', function () {
        expect(fn () => resolveRateForTest(['USD', 'IDR', 'unknown_type', '2026-06-01']))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('Prioritas branch_id', function () {
    it('memakai kurs khusus cabang di atas kurs global pada tanggal yang sama', function () {
        $cabang = Branch::factory()->create();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => $cabang->id,
            'rate' => '15750.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', $cabang->id]))
            ->toBe('15750.000000');
    });

    it('jatuh ke kurs global bila cabang yang diminta tidak punya kurs sendiri', function () {
        $cabangLain = Branch::factory()->create();
        $cabangTanpaKurs = Branch::factory()->create();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => $cabangLain->id,
            'rate' => '15750.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', $cabangTanpaKurs->id]))
            ->toBe('15000.000000');
    });

    it('tanpa branch_id hanya memakai kurs global, bukan kurs cabang', function () {
        $cabang = Branch::factory()->create();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => $cabang->id,
            'rate' => '15750.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toThrow(ApiErrorException::class);
    });
});

describe('Batas effective_from dan effective_to', function () {
    it('berlaku inklusif pada effective_from dan effective_to', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15400.000000',
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-03-31',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-03-01']))->toBe('15400.000000')
            ->and(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-03-31']))->toBe('15400.000000');
    });

    it('tidak berlaku sehari sebelum effective_from dan sehari sesudah effective_to', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15400.000000',
            'effective_from' => '2026-03-01',
            'effective_to' => '2026-03-31',
        ]);

        expect(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-02-28']))
            ->toThrow(ApiErrorException::class)
            ->and(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-04-01']))
            ->toThrow(ApiErrorException::class);
    });

    it('memilih kurs dengan effective_from terbaru yang sudah berlaku', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-05-31',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15800.000000',
            'effective_from' => '2026-06-01',
            'effective_to' => null,
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-05-31']))->toBe('15000.000000')
            ->and(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))->toBe('15800.000000');
    });

    it('menerima objek Carbon sebagai tanggal', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15450.000000',
            'effective_from' => '2026-07-01',
            'effective_to' => null,
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, Carbon::parse('2026-07-15')]))
            ->toBe('15450.000000');
    });
});

describe('Kegagalan fx.rate_not_found', function () {
    it('melempar fx.rate_not_found dengan status 422 bila tabel kosong', function () {
        try {
            resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']);
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_not_found');
        }
    });

    it('melempar fx.rate_not_found bila kurs sudah kadaluwarsa', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15000.000000',
            'effective_from' => '2025-01-01',
            'effective_to' => '2025-12-31',
        ]);

        try {
            resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']);
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->errorCode)->toBe('fx.rate_not_found');
        }
    });
});

describe('Skala desimal', function () {
    it('selalu mengembalikan string dengan skala 6', function () {
        makeExchangeRateForTest([
            'from_currency' => 'EUR',
            'rate' => '16000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['EUR', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toBe('16000.000000');
    });
});

describe('CurrencySeeder', function () {
    it('bersifat idempoten: menjalankan ulang tidak menggandakan mata uang', function () {
        seed(CurrencySeeder::class);
        $pertama = Currency::query()->count();

        seed(CurrencySeeder::class);

        expect($pertama)->toBeGreaterThan(0)
            ->and(Currency::query()->count())->toBe($pertama);
    });

    it('menandai IDR sebagai basis aktif dan mata uang asing nonaktif', function () {
        seed(CurrencySeeder::class);

        assertDatabaseHas('currencies', ['code' => 'IDR', 'is_base' => true, 'is_active' => true]);
        assertDatabaseHas('currencies', ['code' => 'USD', 'is_base' => false, 'is_active' => false]);
        expect(Currency::query()->where('is_base', true)->count())->toBe(1);
    });

    it('tidak menimpa status aktif yang sudah diubah admin pada mata uang asing', function () {
        seed(CurrencySeeder::class);
        Currency::query()->where('code', 'USD')->update(['is_active' => true]);

        seed(CurrencySeeder::class);

        assertDatabaseHas('currencies', ['code' => 'USD', 'is_active' => true]);
    });
});

describe('Migrasi FX', function () {
    it('membuat empat setting akuntansi FX dengan nilai kosong', function () {
        foreach ([
            'fx_realized_gain_account_id',
            'fx_realized_loss_account_id',
            'fx_unrealized_gain_account_id',
            'fx_unrealized_loss_account_id',
        ] as $key) {
            assertDatabaseHas('settings', ['group' => 'accounting', 'key' => $key, 'value' => null, 'type' => 'string']);
        }

        expect(Setting::query()->where('key', 'like', 'fx_%')->count())->toBe(4);
    });

    it('menyediakan izin currency, exchange_rate, dan fx_revaluation dengan parent tersambung', function () {
        assertDatabaseHas('permissions', ['name' => 'currency.edit']);
        assertDatabaseHas('permissions', ['name' => 'exchange_rate.create']);
        assertDatabaseHas('permissions', ['name' => 'exchange_rate.edit']);
        assertDatabaseHas('permissions', ['name' => 'exchange_rate.delete']);
        assertDatabaseHas('permissions', ['name' => 'fx_revaluation.create']);
        assertDatabaseHas('permissions', ['name' => 'fx_revaluation.post']);
        assertDatabaseHas('permissions', ['name' => 'fx_revaluation.reverse']);

        $parent = Permission::query()->where('name', 'exchange_rate')->firstOrFail();
        expect(Permission::query()->where('parent_id', $parent->id)->count())->toBe(3);
    });

    it('mencegah dua kurs dengan periode dan cabang identik (unique)', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => null,
            'effective_from' => '2026-01-01',
        ]);

        expect(fn () => makeExchangeRateForTest([
            'from_currency' => 'USD',
            'branch_id' => null,
            'effective_from' => '2026-01-01',
        ]))->toThrow(QueryException::class);

        assertDatabaseCount('exchange_rates', 1);
    });

    it('rollback down() menghapus tabel dan setting FX tanpa error', function () {
        $migration = require database_path('migrations/2026_12_20_000001_create_currencies_and_exchange_rates_tables.php');
        $settings = require database_path('migrations/2026_12_20_000002_add_fx_gl_account_settings.php');
        $permissions = require database_path('migrations/2026_12_20_000003_add_fx_permissions.php');

        try {
            $settings->down();
            $permissions->down();
            $migration->down();

            expect(Schema::hasTable('currencies'))->toBeFalse()
                ->and(Schema::hasTable('exchange_rates'))->toBeFalse()
                ->and(Setting::query()->where('key', 'like', 'fx_%')->count())->toBe(0)
                ->and(Permission::query()->where('name', 'like', 'exchange_rate%')->count())->toBe(0);
        } finally {
            // Pulihkan skema agar tes berikutnya tetap berjalan, meski assert di atas gagal.
            $migration->up();
            $settings->up();
            $permissions->up();
        }
    });
});
