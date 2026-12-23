<?php

use App\Models\Company;
use App\Models\Employment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('multi-entity');

const COMPANY_MANAGE_PERMISSIONS = ['company', 'company.create', 'company.edit', 'company.delete'];

/**
 * Pengguna yang ditempatkan (employment aktif) di $company.
 *
 * @param  array<int, string>  $permissions
 */
function companyScopeUser(Company $company, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create(['employee_id' => $user->employee->id, 'company_id' => $company->id]);

    return $user;
}

// Perusahaan sendiri sengaja bukan perusahaan default, agar cakupan tidak lolos karena fallback default.
beforeEach(function () {
    $this->holding = Company::factory()->create();
    $this->own = Company::factory()->create(['parent_company_id' => $this->holding->id]);
    $this->other = Company::factory()->create();
});

describe('Master perusahaan tanpa view_all_companies (#1944)', function () {
    beforeEach(function () {
        Sanctum::actingAs(companyScopeUser($this->own, COMPANY_MANAGE_PERMISSIONS));
    });

    it('daftar hanya memuat perusahaan sendiri, juga saat mencari perusahaan lain', function () {
        getJson('/api/companies')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $this->own->id);

        getJson("/api/companies?search={$this->other->code}")->assertOk()->assertJsonPath('meta.total', 0);
    });

    it('detail perusahaan sendiri boleh, perusahaan lain 403', function () {
        getJson("/api/companies/{$this->own->ulid}")->assertOk()->assertJsonPath('data.id', $this->own->id);

        getJson("/api/companies/{$this->other->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });

    it('tambah ditolak 403 sebelum validasi dan tanpa menyimpan data', function () {
        $before = Company::query()->count();

        postJson('/api/companies', ['code' => 'NLM-01', 'name' => 'PT Nusantara Logistik Mandiri'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        // Kode milik perusahaan lain: 403 seragam, bukan 422 `unique` yang membocorkan keberadaannya.
        postJson('/api/companies', ['code' => $this->other->code])->assertForbidden();

        expect(Company::query()->count())->toBe($before);
    });

    it('hapus ditolak 403, termasuk perusahaan sendiri', function () {
        foreach ([$this->own, $this->other] as $company) {
            deleteJson("/api/companies/{$company->ulid}")
                ->assertForbidden()
                ->assertJsonPath('error_code', 'company.scope_forbidden');

            expect(Company::query()->whereKey($company->id)->exists())->toBeTrue();
        }
    });

    it('ubah perusahaan sendiri boleh, perusahaan lain 403 sebelum validasi', function () {
        putJson("/api/companies/{$this->own->ulid}", ['name' => 'PT Nusantara Logistik Mandiri', 'is_pkp' => true])
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Nusantara Logistik Mandiri')
            ->assertJsonPath('data.is_pkp', true);

        putJson("/api/companies/{$this->other->ulid}", ['name' => 'Diubah Lintas Perusahaan', 'code' => $this->own->code])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        expect($this->other->fresh()->name)->toBe($this->other->name);
    });

    it('menolak mengganti perusahaan default atau induknya tanpa menyimpan perubahan lain', function () {
        $before = $this->own->fresh()->only(['name', 'is_default', 'parent_company_id']);

        foreach ([
            ['is_default' => true],
            ['parent_company_id' => null],
            ['parent_company_id' => $this->other->id],
            // Id yang tidak ada juga 403, bukan 422 `exists` yang membocorkan keberadaan perusahaan.
            ['parent_company_id' => 999999],
        ] as $change) {
            putJson("/api/companies/{$this->own->ulid}", ['name' => 'Nama Baru', ...$change])
                ->assertForbidden()
                ->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        expect($this->own->fresh()->only(['name', 'is_default', 'parent_company_id']))->toBe($before);
    });

    it('menerima status default dan induk yang dikirim ulang tanpa perubahan', function () {
        foreach ([$this->holding->id, (string) $this->holding->id] as $parentId) {
            putJson("/api/companies/{$this->own->ulid}", ['is_default' => false, 'parent_company_id' => $parentId])
                ->assertOk()
                ->assertJsonPath('data.parent_company_id', $this->holding->id)
                ->assertJsonPath('data.is_default', false);
        }
    });

    it('menjaga penanda default pada pengguna perusahaan default', function () {
        $default = Company::query()->where('is_default', true)->firstOrFail();
        Sanctum::actingAs(companyScopeUser($default, COMPANY_MANAGE_PERMISSIONS));

        putJson("/api/companies/{$default->ulid}", ['is_default' => false])->assertForbidden();
        putJson("/api/companies/{$default->ulid}", ['is_default' => true, 'name' => 'PT Nusantara Distribusi Sejahtera'])
            ->assertOk()
            ->assertJsonPath('data.is_default', true);
    });

    it('tidak menimpa induk yang diubah admin bersamaan dengan penyimpanan', function () {
        // Admin mengganti induk tepat sebelum baris dikunci, setelah pemeriksaan nilai lama lolos.
        $changedByAdmin = false;
        DB::beforeExecuting(function (string $query) use (&$changedByAdmin): void {
            if (! $changedByAdmin && str_contains($query, 'for update')) {
                $changedByAdmin = true;
                DB::table('companies')->where('id', $this->own->id)->update(['parent_company_id' => $this->other->id]);
            }
        });

        putJson("/api/companies/{$this->own->ulid}", ['name' => 'PT Nusantara Logistik Mandiri', 'parent_company_id' => $this->holding->id])
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Nusantara Logistik Mandiri')
            ->assertJsonPath('data.parent_company_id', $this->other->id);

        expect($changedByAdmin)->toBeTrue();
    });
});

describe('Master perusahaan dengan view_all_companies (#1944)', function () {
    beforeEach(function () {
        Sanctum::actingAs(companyScopeUser($this->own, [...COMPANY_MANAGE_PERMISSIONS, 'view_all_companies']));
    });

    it('daftar dan detail memuat semua perusahaan', function () {
        $ids = collect(getJson('/api/companies?per_page=100')->assertOk()->json('data'))->pluck('id')->all();
        expect($ids)->toContain($this->holding->id, $this->own->id, $this->other->id);

        getJson("/api/companies/{$this->other->ulid}")->assertOk()->assertJsonPath('data.id', $this->other->id);
    });

    it('boleh menambah, mengubah default dan induk, serta menghapus perusahaan lain', function () {
        $ulid = postJson('/api/companies', ['code' => 'NLM-01', 'name' => 'PT Nusantara Logistik Mandiri'])
            ->assertCreated()
            ->json('data.ulid');

        putJson("/api/companies/{$this->other->ulid}", ['is_default' => true, 'parent_company_id' => $this->holding->id])
            ->assertOk()
            ->assertJsonPath('data.is_default', true)
            ->assertJsonPath('data.parent_company_id', $this->holding->id);

        deleteJson("/api/companies/{$ulid}")->assertNoContent();
        expect(Company::query()->where('ulid', $ulid)->exists())->toBeFalse();
    });
});

describe('Pilihan perusahaan GET /api/companies/options (#1944)', function () {
    it('memuat semua perusahaan tetapi hanya id, kode, dan nama', function () {
        Sanctum::actingAs(companyScopeUser($this->own, ['intercompany_transaction']));

        $rows = collect(getJson('/api/companies/options')->assertOk()->json('data'));

        expect($rows->pluck('id')->all())->toContain($this->own->id, $this->other->id)
            ->and($rows->firstWhere('id', $this->other->id))->toBe([
                'id' => $this->other->id,
                'code' => $this->other->code,
                'name' => $this->other->name,
            ])
            ->and($rows->map(fn (array $row): array => array_keys($row))->unique()->values()->all())->toBe([['id', 'code', 'name']]);
    });

    it('mencari pada kode dan nama saja serta dapat dibatasi ke perusahaan aktif', function () {
        Sanctum::actingAs(companyScopeUser($this->own, ['intercompany_transaction']));
        $inactive = Company::factory()->create([
            'code' => 'NLM-01', 'name' => 'Logistik Mandiri', 'legal_name' => 'PT Badan Hukum Lama', 'is_active' => false,
        ]);
        $idsFor = fn (string $query): array => collect(getJson("/api/companies/options?{$query}")->assertOk()->json('data'))->pluck('id')->all();

        expect($idsFor('search=NLM-01'))->toBe([$inactive->id])
            ->and($idsFor('search=Logistik%20Mandiri'))->toBe([$inactive->id])
            // Nama hukum tidak ditampilkan, jadi tidak boleh bisa ditebak lewat pencarian.
            ->and($idsFor('search=Badan%20Hukum%20Lama'))->toBe([])
            ->and($idsFor('is_active=1'))->toContain($this->other->id)->not->toContain($inactive->id)
            ->and($idsFor('search[]=x'))->toContain($this->other->id);
    });

    it('hanya untuk pemegang intercompany_transaction atau view_all_companies', function () {
        getJson('/api/companies/options')->assertUnauthorized();

        foreach ([[], COMPANY_MANAGE_PERMISSIONS] as $permissions) {
            Sanctum::actingAs(companyScopeUser($this->own, $permissions));
            getJson('/api/companies/options')->assertForbidden()->assertJsonPath('error_code', 'permission.denied');
        }

        foreach (['intercompany_transaction', 'view_all_companies'] as $permission) {
            Sanctum::actingAs(companyScopeUser($this->own, [$permission]));
            getJson('/api/companies/options')->assertOk();
        }
    });
});
