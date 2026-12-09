<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\ExchangeRate;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('fx');

/**
 * User dengan izin FX. $branchId null = tanpa cabang (admin lintas cabang).
 *
 * @param  array<int, string>  $permissions
 */
function fxUser(?int $branchId, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    if ($branchId !== null) {
        Employment::factory()->create([
            'employee_id' => $employee->id,
            'branch_id' => $branchId,
            'department_id' => null,
            'position_id' => null,
        ]);
    }

    $ids = [];
    foreach ($permissions as $name) {
        $ids[] = Permission::firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-'], ' ', $name))],
        )->id;
    }
    $employee->permissions()->sync($ids);

    return $user;
}

/** Izin penuh untuk kurs. */
function fxRatePermissions(): array
{
    return ['exchange_rate', 'exchange_rate.create', 'exchange_rate.edit', 'exchange_rate.delete'];
}

/** Izin lintas-cabang (admin). */
function fxAdmin(): User
{
    return fxUser(null, [...fxRatePermissions(), 'view_all_branches', 'currency', 'currency.edit']);
}

/** Payload kurs valid minimal; field dapat ditimpa. */
function fxRatePayload(array $overrides = []): array
{
    return array_merge([
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '16000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'source' => 'Bank Indonesia',
        'notes' => null,
    ], $overrides);
}

/**
 * Kurs mandiri untuk satu tes. company_id mengikuti aturan produksi (FK-safe):
 * dari cabang bila ada, lalu perusahaan pertama.
 */
function fxMakeRate(array $overrides = []): ExchangeRate
{
    $branchId = $overrides['branch_id'] ?? null;
    $companyId = $branchId !== null
        ? Branch::query()->whereKey($branchId)->value('company_id')
        : Company::query()->orderBy('id')->value('id');

    return ExchangeRate::factory()->create(array_merge([
        'company_id' => $companyId,
        'from_currency' => 'USD',
        'to_currency' => 'IDR',
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '16000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
    ], $overrides));
}

/**
 * Mata uang yang dirujuk kurs harus ada di tabel currencies (aturan exists).
 * Idempoten per tes: tiap tes menyiapkan datanya sendiri.
 */
function fxEnsureCurrencies(): void
{
    Currency::query()->firstOrCreate(['code' => 'IDR'], [
        'name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true,
    ]);
    Currency::query()->firstOrCreate(['code' => 'USD'], [
        'name' => 'Dolar Amerika', 'symbol' => '$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true,
    ]);
    Currency::query()->firstOrCreate(['code' => 'SGD'], [
        'name' => 'Dolar Singapura', 'symbol' => 'S$', 'decimal_places' => 2, 'is_base' => false, 'is_active' => true,
    ]);
}

beforeEach(function () {
    fxEnsureCurrencies();
    Sanctum::actingAs(fxAdmin());
});

// ---------------------------------------------------------------------------
// Currency
// ---------------------------------------------------------------------------

describe('Currency API', function () {
    it('mendaftar mata uang dengan filter is_active dan pencarian kode', function () {
        Currency::factory()->create(['code' => 'EUR', 'name' => 'Euro', 'symbol' => '€', 'is_active' => true]);
        Currency::factory()->create(['code' => 'JPY', 'name' => 'Yen', 'symbol' => '¥', 'is_active' => false]);

        getJson('/api/currencies?search=eur&is_active=1')
            ->assertOk()
            ->assertJsonPath('data.0.code', 'EUR')
            ->assertJsonCount(1, 'data');
    });

    it('menolak sort di luar whitelist dengan 422', function () {
        getJson('/api/currencies?sort=symbol')->assertUnprocessable();
    });

    it('tidak menghasilkan 500 saat search berupa array', function () {
        getJson('/api/currencies?search[]=x')->assertOk();
    });

    it('menampilkan detail memakai ulid sebagai route key', function () {
        $currency = Currency::query()->where('code', 'SGD')->firstOrFail();

        getJson("/api/currencies/{$currency->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $currency->ulid)
            ->assertJsonPath('data.id', $currency->id)
            ->assertJsonPath('data.code', 'SGD');
    });

    it('mengembalikan 404 untuk ulid acak yang tidak dikenal', function () {
        getJson('/api/currencies/' . strtoupper(str()->ulid()->toBase32()))->assertNotFound();
    });

    it('mengubah nama, simbol, desimal, dan status aktif mata uang asing', function () {
        $currency = Currency::factory()->create(['code' => 'AUD', 'is_active' => true]);

        putJson("/api/currencies/{$currency->ulid}", [
            'name' => 'Dolar Australia',
            'symbol' => 'A$',
            'decimal_places' => 3,
            'is_active' => false,
        ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Dolar Australia')
            ->assertJsonPath('data.is_active', false);

        expect($currency->fresh()->decimal_places)->toBe(3);
    });

    it('menolak mutasi code dengan 422', function () {
        $currency = Currency::factory()->create(['code' => 'CHF']);

        putJson("/api/currencies/{$currency->ulid}", ['code' => 'CHX'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['code']);

        expect($currency->fresh()->code)->toBe('CHF');
    });

    it('menolak mutasi is_base dengan 422', function () {
        $currency = Currency::factory()->create(['code' => 'NZD', 'is_base' => false]);

        putJson("/api/currencies/{$currency->ulid}", ['is_base' => true])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['is_base']);
    });

    it('menolak menonaktifkan IDR basis dengan fx.base_currency_cannot_deactivate', function () {
        $idr = Currency::query()->where('code', 'IDR')->firstOrFail();

        putJson("/api/currencies/{$idr->ulid}", ['is_active' => false])
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'fx.base_currency_cannot_deactivate');

        expect($idr->fresh()->is_active)->toBeTrue();
    });

    it('menolak null pada kolom NOT NULL dengan 422', function () {
        $currency = Currency::factory()->create();

        putJson("/api/currencies/{$currency->ulid}", ['name' => null, 'decimal_places' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'decimal_places']);
    });

    it('menolak decimal_places di luar 0..6 dengan 422', function () {
        $currency = Currency::factory()->create();

        putJson("/api/currencies/{$currency->ulid}", ['decimal_places' => 9])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['decimal_places']);
    });

    it('menolak user tanpa izin currency.edit dengan 403', function () {
        Sanctum::actingAs(fxUser(null, ['currency']));
        $currency = Currency::factory()->create();

        putJson("/api/currencies/{$currency->ulid}", ['name' => 'Baru'])->assertForbidden();
    });

    it('menolak user tanpa izin currency dengan 403 pada index', function () {
        Sanctum::actingAs(fxUser(null, []));

        getJson('/api/currencies')->assertForbidden();
    });
});

// ---------------------------------------------------------------------------
// Exchange rate CRUD & ULID routing
// ---------------------------------------------------------------------------

describe('Exchange rate CRUD', function () {
    it('membuat kurs dengan company_id dari perusahaan pertama dan created_by pengguna', function () {
        $response = postJson('/api/exchange-rates', fxRatePayload())
            ->assertCreated()
            ->assertJsonPath('data.from_currency', 'USD')
            ->assertJsonPath('data.to_currency', 'IDR')
            ->assertJsonPath('data.creator.id', auth()->id());

        $companyId = Company::query()->orderBy('id')->value('id');
        expect($response->json('data.company_id'))->toBe($companyId);
    });

    it('memakai company_id tanpa bergantung pada companies.id = 1', function () {
        Company::query()->delete();
        $company = Company::factory()->create();

        postJson('/api/exchange-rates', fxRatePayload([
            'effective_from' => '2027-01-01',
        ]))->assertCreated();

        expect(ExchangeRate::query()->latest('id')->value('company_id'))->toBe($company->id);
    });

    it('menormalkan kode mata uang ke huruf besar', function () {
        postJson('/api/exchange-rates', fxRatePayload([
            'from_currency' => ' usd ',
            'to_currency' => 'idr',
        ]))
            ->assertCreated()
            ->assertJsonPath('data.from_currency', 'USD')
            ->assertJsonPath('data.to_currency', 'IDR');
    });

    it('mengisi to_currency IDR bila tidak dikirim saat membuat kurs', function () {
        $payload = fxRatePayload();
        unset($payload['to_currency']);

        postJson('/api/exchange-rates', $payload)
            ->assertCreated()
            ->assertJsonPath('data.to_currency', 'IDR');
    });

    it('menampilkan kurs memakai ulid dan id, dengan branch dan creator dimuat', function () {
        $rate = fxMakeRate();

        getJson("/api/exchange-rates/{$rate->ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $rate->ulid)
            ->assertJsonPath('data.id', $rate->id)
            ->assertJsonStructure(['data' => ['branch', 'creator', 'rate', 'effective_from']]);
    });

    it('mengembalikan 404 untuk ulid kurs yang tidak dikenal', function () {
        getJson('/api/exchange-rates/' . strtoupper(str()->ulid()->toBase32()))->assertNotFound();
    });

    it('memperbarui kurs memakai ulid', function () {
        $rate = fxMakeRate(['rate' => '16000.000000']);

        putJson("/api/exchange-rates/{$rate->ulid}", ['rate' => '16250.500000'])
            ->assertOk()
            ->assertJsonPath('data.rate', '16250.500000');
    });

    it('menghapus kurs memakai ulid', function () {
        $rate = fxMakeRate();

        deleteJson("/api/exchange-rates/{$rate->ulid}")->assertNoContent();

        expect(ExchangeRate::query()->whereKey($rate->id)->exists())->toBeFalse();
    });

    it('mengembalikan 403 pada create tanpa izin exchange_rate.create', function () {
        Sanctum::actingAs(fxUser(null, ['exchange_rate']));

        postJson('/api/exchange-rates', fxRatePayload())->assertForbidden();
    });

    it('mengembalikan 403 pada delete tanpa izin exchange_rate.delete', function () {
        Sanctum::actingAs(fxUser(null, ['exchange_rate']));
        $rate = fxMakeRate();

        deleteJson("/api/exchange-rates/{$rate->ulid}")->assertForbidden();
    });
});

// ---------------------------------------------------------------------------
// Index: filter, sort, dan keamanan array
// ---------------------------------------------------------------------------

describe('Exchange rate index', function () {
    it('memfilter berdasarkan rate_type dan kode mata uang', function () {
        fxMakeRate(['from_currency' => 'USD', 'rate_type' => ExchangeRate::TYPE_TAX_KMK, 'effective_from' => '2026-02-01']);
        fxMakeRate(['from_currency' => 'SGD', 'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10, 'effective_from' => '2026-03-01']);

        getJson('/api/exchange-rates?rate_type=tax_kmk&from_currency=usd')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.from_currency', 'USD');
    });

    it('memfilter kurs aktif pada tanggal tertentu dengan effective_on', function () {
        fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-01-31']);
        fxMakeRate(['effective_from' => '2026-02-01', 'effective_to' => null, 'rate' => '16500.000000']);

        getJson('/api/exchange-rates?effective_on=2026-01-15')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.effective_to', '2026-01-31');
    });

    it('memfilter kurs global dengan scope=global', function () {
        $branch = Branch::factory()->create();
        fxMakeRate(['branch_id' => $branch->id, 'effective_from' => '2026-05-01']);
        fxMakeRate(['branch_id' => null, 'effective_from' => '2026-06-01']);

        getJson('/api/exchange-rates?scope=global')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.branch_id', null);
    });

    it('mengurutkan dengan whitelist sort dan direction', function () {
        fxMakeRate(['from_currency' => 'USD', 'effective_from' => '2026-01-01']);
        fxMakeRate(['from_currency' => 'EUR', 'effective_from' => '2026-02-01']);

        getJson('/api/exchange-rates?sort=effective_from&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.from_currency', 'EUR');
    });

    it('mengembalikan 200 untuk search dan query lain berupa array', function () {
        getJson('/api/exchange-rates?search[]=x&from_currency[]=usd&rate_type[]=tax_kmk&effective_on[]=2026-01-01')
            ->assertOk();
    });

    it('mencari di from_currency, source, dan notes', function () {
        fxMakeRate(['source' => 'Kurs Tengah Khusus', 'effective_from' => '2026-07-01']);

        getJson('/api/exchange-rates?search=khusus')
            ->assertOk()
            ->assertJsonCount(1, 'data');
    });

    it('tidak memuat kurs cabang lain untuk user ber-cabang', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        fxMakeRate(['branch_id' => $other->id, 'effective_from' => '2026-08-01']);
        fxMakeRate(['branch_id' => $own->id, 'effective_from' => '2026-09-01']);
        fxMakeRate(['branch_id' => null, 'effective_from' => '2026-10-01']);

        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson('/api/exchange-rates')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonMissing(['branch_id' => $other->id]);
    });

    it('menolak branch_id cabang lain dari query untuk user ber-cabang dengan 404 seragam', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        fxMakeRate(['branch_id' => $other->id, 'effective_from' => '2026-11-01']);

        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson("/api/exchange-rates?branch_id={$other->id}")->assertNotFound();
    });
});

// ---------------------------------------------------------------------------
// Resolve endpoint
// ---------------------------------------------------------------------------

describe('Exchange rate resolve', function () {
    it('mengembalikan 1.000000 untuk IDR ke IDR tanpa exchange_rate_ulid', function () {
        getJson('/api/exchange-rates/resolve?from_currency=IDR&to_currency=IDR&rate_type=commercial_psak10&date=2026-06-01')
            ->assertOk()
            ->assertJsonPath('data.rate', '1.000000')
            ->assertJsonPath('data.exchange_rate_ulid', null)
            ->assertJsonPath('data.from_currency', 'IDR')
            ->assertJsonPath('data.to_currency', 'IDR');
    });

    it('memakai IDR sebagai to_currency default bila tidak dikirim', function () {
        fxMakeRate(['from_currency' => 'USD', 'effective_from' => '2026-01-01']);

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01')
            ->assertOk()
            ->assertJsonPath('data.to_currency', 'IDR')
            ->assertJsonPath('data.rate', '16000.000000');
    });

    it('mengembalikan kurs beserta metadata baris pemenang', function () {
        $rate = fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'source' => 'BI']);

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01')
            ->assertOk()
            ->assertJsonPath('data.exchange_rate_ulid', $rate->ulid)
            ->assertJsonPath('data.effective_from', '2026-01-01')
            ->assertJsonPath('data.effective_to', '2026-12-31')
            ->assertJsonPath('data.source', 'BI');
    });

    it('menjaga isolasi tax_kmk dan commercial_psak10 tanpa fallback antar jenis', function () {
        fxMakeRate(['rate_type' => ExchangeRate::TYPE_TAX_KMK, 'rate' => '15500.000000']);

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01')
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'fx.rate_not_found');
    });

    it('membedakan kurs tax_kmk dari commercial_psak10 pada permintaan tax_kmk', function () {
        fxMakeRate(['rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10, 'rate' => '16000.000000']);
        fxMakeRate(['rate_type' => ExchangeRate::TYPE_TAX_KMK, 'rate' => '15500.000000']);

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=tax_kmk&date=2026-06-01')
            ->assertOk()
            ->assertJsonPath('data.rate', '15500.000000');
    });

    it('mengutamakan kurs khusus cabang di atas kurs global pada tanggal yang sama', function () {
        $branch = Branch::factory()->create();
        fxMakeRate(['branch_id' => null, 'rate' => '16000.000000']);
        $branchRate = fxMakeRate(['branch_id' => $branch->id, 'rate' => '16100.000000']);

        getJson("/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01&branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonPath('data.rate', '16100.000000')
            ->assertJsonPath('data.exchange_rate_ulid', $branchRate->ulid);
    });

    it('menolak branch_id cabang lain untuk user ber-cabang dengan 404', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson("/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01&branch_id={$other->id}")
            ->assertNotFound();
    });

    it('memakai cabang user bila branch_id tidak dikirim untuk user ber-cabang', function () {
        $own = Branch::factory()->create();
        $ownRate = fxMakeRate(['branch_id' => $own->id, 'rate' => '16200.000000']);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01')
            ->assertOk()
            ->assertJsonPath('data.branch_id', $own->id)
            ->assertJsonPath('data.exchange_rate_ulid', $ownRate->ulid);
    });

    it('mengembalikan 422 fx.rate_not_found bila kurs tidak ada', function () {
        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2026-06-01')
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'fx.rate_not_found');
    });

    it('menolak tanggal dengan format selain Y-m-d dengan 422', function () {
        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=01-06-2026')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date']);
    });
});

// ---------------------------------------------------------------------------
// Branch & global authorization (SEBELUM validasi)
// ---------------------------------------------------------------------------

describe('Otorisasi cabang dan global', function () {
    it('menampilkan kurs global kepada user ber-cabang mana pun', function () {
        $own = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => null]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson("/api/exchange-rates/{$rate->ulid}")->assertOk();
    });

    it('menyembunyikan kurs cabang lain dengan 404 pada show', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => $other->id]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        getJson("/api/exchange-rates/{$rate->ulid}")->assertNotFound();
    });

    it('mengembalikan 404 untuk PUT {} pada kurs cabang lain, bukan 422', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => $other->id]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        putJson("/api/exchange-rates/{$rate->ulid}", [])->assertNotFound();
    });

    it('mengembalikan 404 untuk DELETE pada kurs cabang lain', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => $other->id]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        deleteJson("/api/exchange-rates/{$rate->ulid}")->assertNotFound();
        expect(ExchangeRate::query()->whereKey($rate->id)->exists())->toBeTrue();
    });

    it('menolak PUT kurs global oleh user ber-cabang dengan 403', function () {
        $own = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => null]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        putJson("/api/exchange-rates/{$rate->ulid}", ['rate' => '17000.000000'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'fx.global_rate_forbidden');
    });

    it('menolak DELETE kurs global oleh user ber-cabang dengan 403', function () {
        $own = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => null]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        deleteJson("/api/exchange-rates/{$rate->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'fx.global_rate_forbidden');
    });

    it('menolak POST kurs global oleh user ber-cabang dengan 403', function () {
        $own = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        postJson('/api/exchange-rates', fxRatePayload(['branch_id' => null]))
            ->assertForbidden()
            ->assertJsonPath('error_code', 'fx.global_rate_forbidden');
    });

    it('menolak POST kurs untuk cabang lain dengan 404 sebelum validasi', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        postJson('/api/exchange-rates', fxRatePayload(['branch_id' => $other->id]))->assertNotFound();
    });

    it('membuat kurs untuk cabang sendiri dengan company_id cabang tersebut', function () {
        $own = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        postJson('/api/exchange-rates', fxRatePayload(['branch_id' => $own->id]))
            ->assertCreated()
            ->assertJsonPath('data.branch_id', $own->id)
            ->assertJsonPath('data.company_id', $own->company_id);
    });

    it('menolak PUT yang memindahkan kurs cabang sendiri ke cabang lain dengan 404', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => $own->id]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        putJson("/api/exchange-rates/{$rate->ulid}", ['branch_id' => $other->id])->assertNotFound();
    });

    it('membiarkan admin view_all_branches membuat, mengubah, dan menghapus kurs global dan cabang', function () {
        $branch = Branch::factory()->create();

        $global = postJson('/api/exchange-rates', fxRatePayload(['branch_id' => null]))->assertCreated();
        $branchRate = postJson('/api/exchange-rates', fxRatePayload([
            'branch_id' => $branch->id,
            'effective_from' => '2027-01-01',
        ]))->assertCreated();

        putJson('/api/exchange-rates/' . $global->json('data.ulid'), ['rate' => '16500.000000'])->assertOk();
        deleteJson('/api/exchange-rates/' . $branchRate->json('data.ulid'))->assertNoContent();
    });

    it('menolak POST dengan 403 bila hanya memiliki exchange_rate.edit tanpa exchange_rate.create', function () {
        Sanctum::actingAs(fxUser(null, ['exchange_rate', 'exchange_rate.edit']));

        postJson('/api/exchange-rates', fxRatePayload())->assertForbidden();
    });
});

// ---------------------------------------------------------------------------
// Validasi payload
// ---------------------------------------------------------------------------

describe('Validasi payload kurs', function () {
    it('menolak from_currency sama dengan to_currency dengan fx.same_currency', function () {
        postJson('/api/exchange-rates', fxRatePayload(['from_currency' => 'IDR', 'to_currency' => 'IDR']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to_currency']);
    });

    it('menolak rate nol atau negatif', function (string $rate) {
        postJson('/api/exchange-rates', fxRatePayload(['rate' => $rate]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate']);
    })->with(['0', '-1500.000000']);

    it('menolak rate berupa notasi ilmiah atau teks', function (string $rate) {
        postJson('/api/exchange-rates', fxRatePayload(['rate' => $rate]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate']);
    })->with(['1e4', 'abc']);

    it('menolak effective_to lebih awal dari effective_from', function () {
        postJson('/api/exchange-rates', fxRatePayload([
            'effective_from' => '2026-06-10',
            'effective_to' => '2026-06-01',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_to']);
    });

    it('menolak PUT parsial yang membuat effective_to lebih awal dari effective_from tersimpan', function () {
        $rate = fxMakeRate(['effective_from' => '2026-06-10', 'effective_to' => '2026-12-31']);

        putJson("/api/exchange-rates/{$rate->ulid}", ['effective_to' => '2026-06-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_to']);
    });

    it('menolak rentang yang tumpang-tindih dengan kurs eksisting dalam scope yang sama', function () {
        fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);

        postJson('/api/exchange-rates', fxRatePayload([
            'effective_from' => '2026-06-01',
            'effective_to' => '2026-12-31',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
    });

    it('menolak rentang terbuka yang menimpa kurs yang sudah berjalan', function () {
        fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => null]);

        postJson('/api/exchange-rates', fxRatePayload(['effective_from' => '2027-01-01']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
    });

    it('menolak kurs duplikat persis tanpa SQL 1062 dan tanpa 500', function () {
        fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31']);

        postJson('/api/exchange-rates', fxRatePayload([
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);
    });

    it('mengizinkan rentang berdampingan yang tidak overlap', function () {
        fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);

        postJson('/api/exchange-rates', fxRatePayload([
            'effective_from' => '2026-07-01',
            'effective_to' => '2026-12-31',
        ]))->assertCreated();
    });

    it('tidak menganggap jenis kurs berbeda sebagai overlap', function () {
        fxMakeRate(['rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10, 'effective_from' => '2026-01-01', 'effective_to' => null]);

        postJson('/api/exchange-rates', fxRatePayload([
            'rate_type' => ExchangeRate::TYPE_TAX_KMK,
            'effective_from' => '2026-01-01',
        ]))->assertCreated();
    });

    it('mengabaikan baris dirinya sendiri saat PUT tanpa mengubah periode', function () {
        $rate = fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-12-31']);

        putJson("/api/exchange-rates/{$rate->ulid}", ['rate' => '16300.000000'])
            ->assertOk()
            ->assertJsonPath('data.rate', '16300.000000');
    });

    it('menolak kode mata uang yang tidak terdaftar di tabel currencies', function () {
        postJson('/api/exchange-rates', fxRatePayload(['from_currency' => 'ZZZ']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['from_currency']);
    });
});

// ---------------------------------------------------------------------------
// Admin FX GL Account Settings
// ---------------------------------------------------------------------------

describe('Admin FX GL account settings', function () {
    beforeEach(function () {
        Sanctum::actingAs(fxUser(null, ['admin_setting', 'admin_setting.edit']));
    });

    it('menyimpan dan membaca ke-4 akun GL FX beserta labelnya', function () {
        $account = Account::factory()->inActiveCoa()->create(['name' => 'Laba Selisih Kurs']);

        putJson('/api/admin-settings', [
            'fx_realized_gain_account_id' => $account->id,
            'fx_realized_loss_account_id' => $account->id,
            'fx_unrealized_gain_account_id' => $account->id,
            'fx_unrealized_loss_account_id' => $account->id,
        ])->assertOk();

        getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.accounting.fx_realized_gain_account_id', (string) $account->id)
            ->assertJsonPath('settings.accounting.fx_unrealized_loss_account_id', (string) $account->id)
            ->assertJsonPath('settings.accounting.fx_realized_gain_account_label', 'Laba Selisih Kurs');
    });

    it('menolak akun induk (bukan daun) untuk akun GL FX dengan 422', function () {
        $parent = Account::factory()->inActiveCoa()->create();
        Account::factory()->create([
            'coa_version_id' => $parent->coa_version_id,
            'parent_id' => $parent->id,
        ]);

        putJson('/api/admin-settings', ['fx_realized_loss_account_id' => $parent->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fx_realized_loss_account_id']);
    });

    it('menolak akun tidak aktif untuk akun GL FX dengan 422', function () {
        $inactive = Account::factory()->inActiveCoa()->create(['is_active' => false]);

        putJson('/api/admin-settings', ['fx_unrealized_gain_account_id' => $inactive->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fx_unrealized_gain_account_id']);
    });
});

// ---------------------------------------------------------------------------
// Regresi audit PR #1005 (blocker 1-8)
// ---------------------------------------------------------------------------

describe('Regresi audit FX (blocker 1-8)', function () {
    it('PUT currency dengan code/is_base null atau kosong menghasilkan 422, bukan 500', function (array $payload) {
        $currency = Currency::factory()->create(['code' => 'MYR', 'is_base' => false]);

        putJson("/api/currencies/{$currency->ulid}", $payload)
            ->assertUnprocessable();

        expect($currency->fresh()->code)->toBe('MYR');
    })->with([
        'code null' => [['code' => null]],
        'code kosong' => [['code' => '']],
        'is_base null' => [['is_base' => null]],
        'is_base kosong' => [['is_base' => '']],
    ]);

    it('GET currencies dengan is_active berupa array tidak menghasilkan 500', function () {
        getJson('/api/currencies?is_active[]=1')->assertStatus(422);
    });

    it('POST dengan branch_id cabang lain dan payload invalid menghasilkan 404 sebelum validasi', function () {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        postJson('/api/exchange-rates', fxRatePayload(['branch_id' => $other->id, 'rate' => '-1']))
            ->assertNotFound();
    });

    it('PUT kurs global oleh user ber-cabang dengan payload invalid menghasilkan 403', function () {
        $own = Branch::factory()->create();
        $rate = fxMakeRate(['branch_id' => null]);
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        putJson("/api/exchange-rates/{$rate->ulid}", ['rate' => '-1', 'effective_from' => 'bukan-tanggal'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'fx.global_rate_forbidden');
    });

    it('menolak branch_id non-kanonik dari user ber-cabang dengan 422 tanpa bypass', function (mixed $value) {
        $own = Branch::factory()->create();
        $other = Branch::factory()->create();
        Sanctum::actingAs(fxUser($own->id, fxRatePermissions()));

        $branchId = match ($value) {
            'plus' => '+' . $other->id,
            'dot' => $other->id . '.0',
            default => $value,
        };

        postJson('/api/exchange-rates', fxRatePayload(['branch_id' => $branchId]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['branch_id']);

        expect(ExchangeRate::query()->where('branch_id', $other->id)->exists())->toBeFalse();
    })->with([
        'true' => [true],
        'plus' => ['plus'],
        'dot' => ['dot'],
        'nol' => [0],
        'negatif' => [-1],
        'array' => [[1]],
        'teks' => ['abc'],
        'string nol' => ['0'],
    ]);

    it('menolak to_currency eksplisit null atau kosong dengan 422', function (mixed $value) {
        postJson('/api/exchange-rates', fxRatePayload(['to_currency' => $value]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to_currency']);
    })->with([
        'null' => [null],
        'kosong' => [''],
    ]);

    it('menolak PUT parsial yang memindahkan effective_from melewati effective_to tersimpan', function () {
        $rate = fxMakeRate(['effective_from' => '2026-01-01', 'effective_to' => '2026-06-30']);

        putJson("/api/exchange-rates/{$rate->ulid}", ['effective_from' => '2026-07-01'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_to']);
    });

    it('PUT parsial pada kurs company_id sekunder atau null menghasilkan 422, bukan 500 SQL 1062', function () {
        $primary = Company::query()->orderBy('id')->value('id');
        $secondary = Company::factory()->create();

        fxMakeRate(['company_id' => $secondary->id, 'effective_from' => '2026-01-01', 'effective_to' => null]);
        $target = fxMakeRate(['company_id' => $secondary->id, 'effective_from' => '2025-01-01', 'effective_to' => '2025-12-31']);

        // Kurs perusahaan sekunder hanya dapat diubah dari konteks perusahaan itu (#1181): view_all_companies + X-Company-Id.
        Sanctum::actingAs(fxUser(null, [...fxRatePermissions(), 'view_all_branches', 'view_all_companies']));
        putJson("/api/exchange-rates/{$target->ulid}", ['effective_to' => null], ['X-Company-Id' => (string) $secondary->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);

        $nullRate = fxMakeRate(['company_id' => null, 'effective_from' => '2026-01-01', 'effective_to' => null]);
        $nullOverlap = fxMakeRate(['company_id' => null, 'effective_from' => '2024-01-01', 'effective_to' => '2024-12-31']);

        putJson("/api/exchange-rates/{$nullOverlap->ulid}", ['effective_to' => null])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['effective_from']);

        expect($primary)->not->toBeNull();
        expect($nullRate->company_id)->toBeNull();
    });

    it('resolve berhasil saat companies.id = 1 tidak ada, menemukan kurs global yang dibuat via POST', function () {
        Company::query()->delete();
        Company::factory()->create();

        postJson('/api/exchange-rates', fxRatePayload(['effective_from' => '2028-01-01']))
            ->assertCreated();

        getJson('/api/exchange-rates/resolve?from_currency=USD&rate_type=commercial_psak10&date=2028-06-01')
            ->assertOk()
            ->assertJsonPath('data.rate', '16000.000000');
    });

    it('admin GET exchange-rates?branch_id=X hanya mengembalikan kurs cabang X tanpa kurs global', function () {
        $branch = Branch::factory()->create();
        $branchRate = fxMakeRate(['branch_id' => $branch->id, 'effective_from' => '2029-01-01']);
        fxMakeRate(['branch_id' => null, 'effective_from' => '2029-06-01']);

        getJson("/api/exchange-rates?branch_id={$branch->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $branchRate->ulid);
    });

    it('index dengan branch_id[] dan per_page[] tidak menghasilkan 500', function () {
        getJson('/api/exchange-rates?branch_id[]=1&per_page[]=15')->assertSuccessful();
    });

    it('menolak source 101 karakter dengan 422', function () {
        postJson('/api/exchange-rates', fxRatePayload(['source' => str_repeat('s', 101)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['source']);
    });

    it('menolak rate 13 digit bulat dengan 422 (overflow DECIMAL(18,6))', function () {
        postJson('/api/exchange-rates', fxRatePayload(['rate' => '1234567890123']))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rate']);
    });

    it('regex rate menolak trailing newline (\\z, bukan $)', function () {
        $pattern = '/^\d{1,12}(\.\d{1,6})?\z/';

        expect(preg_match($pattern, "16000.000000\n"))->toBe(0)
            ->and(preg_match($pattern, '16000.000000'))->toBe(1);
    });

    it('admin FX GL settings: clear ke null diterima dan COA version tidak aktif ditolak 422', function () {
        Sanctum::actingAs(fxUser(null, ['admin_setting', 'admin_setting.edit']));
        $account = Account::factory()->inActiveCoa()->create();

        putJson('/api/admin-settings', ['fx_realized_gain_account_id' => $account->id])->assertOk();
        putJson('/api/admin-settings', ['fx_realized_gain_account_id' => null])->assertOk();

        getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.accounting.fx_realized_gain_account_id', null);

        $inactiveVersion = Account::factory()->create([
            'coa_version_id' => CoaVersion::factory()->state(['status' => 'draft']),
        ]);

        putJson('/api/admin-settings', ['fx_realized_gain_account_id' => $inactiveVersion->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['fx_realized_gain_account_id']);
    });
});
