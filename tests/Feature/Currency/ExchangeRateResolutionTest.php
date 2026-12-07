<?php

use App\Actions\Currency\ResolveExchangeRateAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\ExchangeRate;
use App\Models\Permission;
use App\Models\Setting;
use Database\Seeders\CurrencySeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;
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

/**
 * @param  array<int, mixed>  $args
 */
function resolveRateForTest(array $args = []): string
{
    return app(ResolveExchangeRateAction::class)->execute(...$args);
}

/**
 * Membuat perusahaan kedua yang id-nya berbeda dari perusahaan default (id 1).
 */
function makeSecondCompanyForTest(): Company
{
    return Company::factory()->create();
}

describe('Kurs sama (same-currency)', function () {
    it('mengembalikan 1.000000 tanpa lookup bila from sama dengan to', function () {
        expect(resolveRateForTest(['IDR', 'IDR']))->toBe('1.000000');
    });

    it('menormalkan huruf kecil dan spasi sebelum membandingkan', function () {
        expect(resolveRateForTest([' usd ', 'USD']))->toBe('1.000000');
    });

    it('menolak jenis kurs tidak dikenal sebelum short-circuit mata uang sama', function () {
        expect(fn () => resolveRateForTest(['IDR', 'IDR', 'bogus']))
            ->toThrow(InvalidArgumentException::class);
    });

    it('menolak mata uang kosong sebelum short-circuit', function () {
        expect(fn () => resolveRateForTest(['', '']))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('Kurs nol atau negatif (fail-closed)', function () {
    it('menolak kurs 0.000000 dengan fx.rate_invalid tanpa jatuh ke kurs lama', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '0.000000',
            'effective_from' => '2026-06-01',
        ]);

        try {
            resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-15']);
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_invalid');
        }
    });

    it('menolak kurs negatif -15000.000000 dengan fx.rate_invalid', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '-15000.000000',
            'effective_from' => '2026-01-01',
        ]);

        try {
            resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']);
            $this->fail('Diharapkan ApiErrorException.');
        } catch (ApiErrorException $e) {
            expect($e->getStatusCode())->toBe(422)
                ->and($e->errorCode)->toBe('fx.rate_invalid');
        }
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

describe('Isolasi perusahaan dan prioritas company_id', function () {
    it('tidak membocorkan kurs perusahaan lain', function () {
        $perusahaanA = Company::factory()->create();
        $perusahaanB = makeSecondCompanyForTest();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaanB->id,
            'rate' => '16000.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(fn () => resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', null, $perusahaanA->id]))
            ->toThrow(ApiErrorException::class);
    });

    it('memakai kurs company_id spesifik di atas kurs company_id IS NULL', function () {
        $perusahaan = Company::factory()->create();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
            'rate' => '15900.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', null, $perusahaan->id]))
            ->toBe('15900.000000');
    });

    it('jatuh ke kurs company_id IS NULL bila perusahaan tidak punya kurs sendiri', function () {
        $perusahaan = Company::factory()->create();

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', null, $perusahaan->id]))
            ->toBe('15000.000000');
    });

    it('menurunkan company_id dari branch_id bila companyId tidak diberikan', function () {
        $perusahaan = Company::factory()->create();
        $cabang = Branch::factory()->create(['company_id' => $perusahaan->id]);

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
            'rate' => '15950.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', $cabang->id]))
            ->toBe('15950.000000');
    });

    it('memakai DEFAULT_COMPANY_ID (1) bila companyId dan branchId sama-sama null', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => ExchangeRate::DEFAULT_COMPANY_ID,
            'rate' => '15100.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(ExchangeRate::DEFAULT_COMPANY_ID)->toBe(1)
            ->and(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toBe('15100.000000');
    });
});

describe('Prioritas branch_id', function () {
    it('memakai kurs khusus cabang di atas kurs global pada tanggal yang sama', function () {
        $perusahaan = Company::factory()->create();
        $cabang = Branch::factory()->create(['company_id' => $perusahaan->id]);

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
            'branch_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
            'branch_id' => $cabang->id,
            'rate' => '15750.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['USD', 'IDR', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01', $cabang->id]))
            ->toBe('15750.000000');
    });

    it('jatuh ke kurs global bila cabang yang diminta tidak punya kurs sendiri', function () {
        $perusahaan = Company::factory()->create();
        $cabangLain = Branch::factory()->create(['company_id' => $perusahaan->id]);
        $cabangTanpaKurs = Branch::factory()->create(['company_id' => $perusahaan->id]);

        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
            'branch_id' => null,
            'rate' => '15000.000000',
            'effective_from' => '2026-01-01',
        ]);
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'company_id' => $perusahaan->id,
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

describe('Unique exchange_rates_period_unique', function () {
    it('gagal untuk perusahaan sama dengan branch null yang periodenya sama', function () {
        $perusahaan = Company::factory()->create();

        makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaan->id, 'branch_id' => null, 'effective_from' => '2026-01-01']);

        expect(fn () => makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaan->id, 'branch_id' => null, 'effective_from' => '2026-01-01']))
            ->toThrow(QueryException::class);
    });

    it('gagal untuk perusahaan dan cabang sama yang periodenya sama', function () {
        $perusahaan = Company::factory()->create();
        $cabang = Branch::factory()->create(['company_id' => $perusahaan->id]);

        makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaan->id, 'branch_id' => $cabang->id, 'effective_from' => '2026-01-01']);

        expect(fn () => makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaan->id, 'branch_id' => $cabang->id, 'effective_from' => '2026-01-01']))
            ->toThrow(QueryException::class);
    });

    it('berhasil untuk perusahaan berbeda dengan branch null dan periode sama', function () {
        $perusahaanA = Company::factory()->create();
        $perusahaanB = makeSecondCompanyForTest();

        makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaanA->id, 'branch_id' => null, 'effective_from' => '2026-01-01']);
        makeExchangeRateForTest(['from_currency' => 'USD', 'company_id' => $perusahaanB->id, 'branch_id' => null, 'effective_from' => '2026-01-01']);

        assertDatabaseCount('exchange_rates', 2);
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

    it('berhasil saat tabel companies kosong (company_id null, tanpa error FK)', function () {
        Company::query()->delete();

        seed(CurrencySeeder::class);

        assertDatabaseHas('currencies', ['code' => 'IDR', 'company_id' => null]);
    });

    it('memakai perusahaan pertama yang ada bila id 1 tidak tersedia', function () {
        Company::query()->delete();
        $perusahaan = Company::factory()->create();

        seed(CurrencySeeder::class);

        assertDatabaseHas('currencies', ['code' => 'IDR', 'company_id' => $perusahaan->id]);
    });
});

describe('Factory mata uang dan kurs', function () {
    it('Currency::factory()->count(5) sukses tanpa OverflowException', function () {
        Currency::factory()->count(5)->create();

        expect(Currency::query()->count())->toBe(5);
    });

    it('ExchangeRate::factory()->count(2) sukses tanpa bentrok unique key', function () {
        ExchangeRate::factory()->count(2)->create();

        expect(ExchangeRate::query()->count())->toBe(2);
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

    it('rollback down() menghapus tabel dan setting FX tanpa error', function () {
        $migration = require database_path('migrations/2026_12_20_000001_create_currencies_and_exchange_rates_tables.php');
        $settings = require database_path('migrations/2026_12_20_000002_add_fx_gl_account_settings.php');
        $permissions = require database_path('migrations/2026_12_20_000003_add_fx_permissions.php');

        try {
            // Tabel `currencies` kini direferensikan FK dari `companies.base_currency_id`.
            Schema::disableForeignKeyConstraints();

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

            Schema::enableForeignKeyConstraints();

            // DDL MariaDB melakukan implicit commit sehingga transaksi RefreshDatabase tidak lagi
            // melindungi state; paksa migrasi ulang agar tes berikutnya mulai dari DB bersih.
            RefreshDatabaseState::$migrated = false;
        }
    });

    it('rollback permission hanya menghapus izin currency dan fx_revaluation, parent tetap bila masih punya anak', function () {
        $permissions = require database_path('migrations/2026_12_20_000003_add_fx_permissions.php');

        $parent = Permission::query()->where('name', 'fx_revaluation')->firstOrFail();
        $extraChild = Permission::query()->create([
            'name' => 'fx_revaluation.custom_extra',
            'display_name' => 'Ekstra',
            'parent_id' => $parent->id,
        ]);

        $permissions->down();

        expect(Permission::query()->whereIn('name', ['currency.edit', 'fx_revaluation.create'])->count())->toBe(0)
            ->and(Permission::query()->where('name', 'currency')->exists())->toBeFalse()
            ->and(Permission::query()->where('name', 'fx_revaluation')->exists())->toBeTrue()
            ->and(Permission::query()->whereKey($extraChild->id)->exists())->toBeTrue();

        $permissions->up();
    });
});

describe('Identitas publik dan lookup', function () {
    it('memakai ulid sebagai route key untuk mata uang dan kurs', function () {
        $currency = Currency::factory()->create();
        $rate = makeExchangeRateForTest();

        expect($currency->getRouteKeyName())->toBe('ulid')
            ->and($currency->getRouteKey())->toBe($currency->ulid)
            ->and($rate->getRouteKeyName())->toBe('ulid')
            ->and($rate->getRouteKey())->toBe($rate->ulid);
    });

    it('mencari kurs dengan kode mata uang lowercase dan berspasi', function () {
        makeExchangeRateForTest([
            'from_currency' => 'USD',
            'rate' => '15300.000000',
            'effective_from' => '2026-01-01',
        ]);

        expect(resolveRateForTest(['  usd ', ' idr ', ExchangeRate::TYPE_COMMERCIAL_PSAK10, '2026-06-01']))
            ->toBe('15300.000000');
    });
});
