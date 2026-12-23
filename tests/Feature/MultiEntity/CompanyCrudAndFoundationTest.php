<?php

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\Uploads\PromoteChunkedUploadAction;
use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\Budget;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\Permission;
use App\Models\ReportConfiguration;
use App\Models\ReportSection;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\CoaSeeder;
use Database\Seeders\ReportConfigurationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('multi-entity');

/**
 * Pengguna dengan izin perusahaan penuh (atau subset).
 *
 * @param  array<int, string>|null  $permissions
 */
function companyUser(?array $permissions = null): User
{
    return createTestUserWithPermissions($permissions ?? ['company', 'company.create', 'company.edit', 'company.delete', 'view_all_companies']);
}

/** Jalankan ulang migrasi anonim (up) berdasarkan nama berkas. */
function runMigrationFile(string $file): void
{
    $migration = require database_path('migrations/' . $file);
    $migration->up();
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function companyPayload(array $overrides = []): array
{
    return array_merge([
        'code' => 'ENT-' . strtoupper(substr(uniqid('', true), -6)),
        'name' => 'PT Entitas Contoh',
        'legal_name' => 'PT Entitas Contoh Sejahtera',
        'tax_id' => '0123456789012345',
        'is_pkp' => true,
        'ownership_percentage' => '80.50',
        'consolidation_method' => 'full',
        'acquisition_date' => '2026-01-15',
        'acquisition_exchange_rate' => '15750.250000',
    ], $overrides);
}

describe('CRUD via ULID', function () {
    it('membuat, menampilkan, mengubah sebagian, dan menghapus perusahaan via ULID', function () {
        Sanctum::actingAs(companyUser());
        $parent = Company::factory()->create();
        $currency = Currency::factory()->create();

        $created = postJson('/api/companies', companyPayload([
            'parent_company_id' => $parent->id,
            'base_currency_id' => $currency->id,
        ]))->assertCreated()
            ->assertJsonPath('data.consolidation_method', 'full')
            ->assertJsonPath('data.ownership_percentage', '80.50')
            ->assertJsonPath('data.parent_company.ulid', $parent->ulid)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.is_default', false)
            ->assertJsonStructure(['data' => ['id', 'ulid', 'code', 'name']]);

        $ulid = $created->json('data.ulid');
        expect($ulid)->toHaveLength(26)
            ->and($created->json('data.id'))->toBeInt();

        getJson("/api/companies/{$ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $ulid)
            ->assertJsonPath('data.is_pkp', true)
            ->assertJsonPath('data.acquisition_date', '2026-01-15');

        // PUT parsial: hanya nama berubah, atribut lain tetap.
        putJson("/api/companies/{$ulid}", ['name' => 'PT Entitas Baru'])
            ->assertOk()
            ->assertJsonPath('data.name', 'PT Entitas Baru')
            ->assertJsonPath('data.ownership_percentage', '80.50')
            ->assertJsonPath('data.parent_company_id', $parent->id);

        deleteJson("/api/companies/{$ulid}")->assertNoContent();
        expect(Company::query()->where('ulid', $ulid)->exists())->toBeFalse();
    });

    it('menampilkan daftar dengan paginasi, pencarian, dan filter', function () {
        Sanctum::actingAs(companyUser());
        $parent = Company::factory()->create(['code' => 'HOLD-01', 'name' => 'Holding Contoh']);
        Company::factory()->create([
            'code' => 'SUB-01', 'name' => 'Anak Aktif', 'parent_company_id' => $parent->id,
            'consolidation_method' => 'equity', 'is_active' => true,
        ]);
        Company::factory()->create([
            'code' => 'SUB-02', 'name' => 'Anak Nonaktif', 'parent_company_id' => $parent->id,
            'consolidation_method' => 'full', 'is_active' => false,
        ]);

        getJson('/api/companies?search=Anak&per_page=1')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 1)
            ->assertJsonPath('meta.total', 2);

        getJson('/api/companies?search=SUB-01')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.parent_company.code', 'HOLD-01');

        getJson('/api/companies?is_active=0&search=Anak')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'SUB-02');

        getJson('/api/companies?consolidation_method=equity&search=SUB')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'SUB-01');

        getJson('/api/companies?search=HOLD-01')
            ->assertOk()
            ->assertJsonPath('data.0.subsidiaries_count', 2);

        // Array/bool pada query tidak pernah 500.
        getJson('/api/companies?search[]=x')->assertOk();
        getJson('/api/companies?consolidation_method=bogus')->assertUnprocessable();
    });

    it('memberi 403 tanpa izin yang sesuai', function () {
        $company = Company::factory()->create();

        Sanctum::actingAs(companyUser([]));
        getJson('/api/companies')->assertForbidden();
        getJson("/api/companies/{$company->ulid}")->assertForbidden();

        Sanctum::actingAs(companyUser(['company']));
        getJson('/api/companies')->assertOk();
        postJson('/api/companies', companyPayload())->assertForbidden();
        putJson("/api/companies/{$company->ulid}", ['name' => 'X'])->assertForbidden();
        deleteJson("/api/companies/{$company->ulid}")->assertForbidden();
    });

    it('mempromosikan perusahaan default tunggal saat is_default dikirim', function () {
        Sanctum::actingAs(companyUser());
        $old = Company::factory()->create(['is_default' => true]);

        $ulid = postJson('/api/companies', companyPayload(['is_default' => true]))
            ->assertCreated()->json('data.ulid');

        expect(Company::query()->where('ulid', $ulid)->value('is_default'))->toBeTrue()
            ->and($old->fresh()->is_default)->toBeFalse()
            ->and(Company::query()->where('is_default', true)->count())->toBe(1);
    });
});

describe('Validasi ketat', function () {
    it('menolak notasi ilmiah dan nilai di luar rentang', function () {
        Sanctum::actingAs(companyUser());

        postJson('/api/companies', companyPayload(['ownership_percentage' => '1e2']))
            ->assertUnprocessable()->assertJsonValidationErrors('ownership_percentage');
        postJson('/api/companies', companyPayload(['ownership_percentage' => '100.01']))
            ->assertUnprocessable()->assertJsonValidationErrors('ownership_percentage');
        postJson('/api/companies', companyPayload(['ownership_percentage' => '-1']))
            ->assertUnprocessable()->assertJsonValidationErrors('ownership_percentage');
        postJson('/api/companies', companyPayload(['ownership_percentage' => '50.123']))
            ->assertUnprocessable()->assertJsonValidationErrors('ownership_percentage');
        postJson('/api/companies', companyPayload(['acquisition_exchange_rate' => '1e5']))
            ->assertUnprocessable()->assertJsonValidationErrors('acquisition_exchange_rate');
        postJson('/api/companies', companyPayload(['acquisition_exchange_rate' => '0']))
            ->assertUnprocessable()->assertJsonValidationErrors('acquisition_exchange_rate');
    });

    it('menolak tanggal akuisisi tidak valid dan NPWP bukan 16 digit', function () {
        Sanctum::actingAs(companyUser());

        postJson('/api/companies', companyPayload(['acquisition_date' => '15-01-2026']))
            ->assertUnprocessable()->assertJsonValidationErrors('acquisition_date');
        postJson('/api/companies', companyPayload(['acquisition_date' => '2026-02-30']))
            ->assertUnprocessable()->assertJsonValidationErrors('acquisition_date');
        postJson('/api/companies', companyPayload(['tax_id' => '12345']))
            ->assertUnprocessable()->assertJsonValidationErrors('tax_id');
    });

    it('tidak pernah 500 untuk array atau bool pada kolom FK dan unik', function () {
        Sanctum::actingAs(companyUser());

        foreach (['parent_company_id', 'base_currency_id'] as $field) {
            foreach ([[1, 2], ['a' => ['b']], true, 'abc'] as $value) {
                postJson('/api/companies', companyPayload([$field => $value]))
                    ->assertUnprocessable()->assertJsonValidationErrors($field);
            }
        }

        postJson('/api/companies', companyPayload(['code' => ['x']]))
            ->assertUnprocessable()->assertJsonValidationErrors('code');
        postJson('/api/companies', companyPayload(['consolidation_method' => ['full']]))
            ->assertUnprocessable()->assertJsonValidationErrors('consolidation_method');
        postJson('/api/companies', companyPayload(['parent_company_id' => 999999]))
            ->assertUnprocessable()->assertJsonValidationErrors('parent_company_id');
    });

    it('menolak kode duplikat dan null eksplisit pada kolom NOT NULL ber-default', function () {
        Sanctum::actingAs(companyUser());
        $existing = Company::factory()->create(['code' => 'DUP-01']);

        postJson('/api/companies', companyPayload(['code' => 'DUP-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('code');

        putJson("/api/companies/{$existing->ulid}", ['is_active' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        putJson("/api/companies/{$existing->ulid}", ['ownership_percentage' => null])
            ->assertUnprocessable()->assertJsonValidationErrors('ownership_percentage');
        putJson("/api/companies/{$existing->ulid}", ['code' => 'DUP-01'])->assertOk();
    });
});

describe('Hierarki dan proteksi', function () {
    it('menolak induk diri sendiri dan siklus tidak langsung A -> B -> C -> A', function () {
        Sanctum::actingAs(companyUser());
        $a = Company::factory()->create();
        $b = Company::factory()->create(['parent_company_id' => $a->id]);
        $c = Company::factory()->create(['parent_company_id' => $b->id]);

        putJson("/api/companies/{$a->ulid}", ['parent_company_id' => $a->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_company_id');

        putJson("/api/companies/{$a->ulid}", ['parent_company_id' => $c->id])
            ->assertUnprocessable()->assertJsonValidationErrors('parent_company_id');

        putJson("/api/companies/{$a->ulid}", ['parent_company_id' => $b->id])
            ->assertUnprocessable();

        // Memindahkan C langsung di bawah A bukan siklus.
        putJson("/api/companies/{$c->ulid}", ['parent_company_id' => $a->id])->assertOk();
        expect($a->fresh()->parent_company_id)->toBeNull();
    });

    it('menolak hapus perusahaan default, ber-cabang, atau ber-anak dengan 422', function () {
        Sanctum::actingAs(companyUser());

        $default = Company::factory()->create(['is_default' => true]);
        deleteJson("/api/companies/{$default->ulid}")
            ->assertUnprocessable()->assertJsonPath('error_code', 'company.cannot_delete_default');

        $withBranch = Company::factory()->create();
        Branch::factory()->create(['company_id' => $withBranch->id]);
        deleteJson("/api/companies/{$withBranch->ulid}")
            ->assertUnprocessable()->assertJsonPath('error_code', 'company.has_branches');

        $parent = Company::factory()->create();
        Company::factory()->create(['parent_company_id' => $parent->id]);
        deleteJson("/api/companies/{$parent->ulid}")
            ->assertUnprocessable()->assertJsonPath('error_code', 'company.has_subsidiaries');

        expect(Company::query()->whereKey([$default->id, $withBranch->id, $parent->id])->count())->toBe(3);
    });

    it('menolak menonaktifkan atau mencabut status default', function () {
        Sanctum::actingAs(companyUser());
        $default = Company::factory()->create(['is_default' => true]);

        putJson("/api/companies/{$default->ulid}", ['is_active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        putJson("/api/companies/{$default->ulid}", ['is_default' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_default');
        postJson('/api/companies', companyPayload(['is_default' => true, 'is_active' => false]))
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        putJson("/api/companies/{$default->ulid}", ['name' => 'Nama Baru'])->assertOk();
    });

    it('menjaga hierarki saat PUT parsial tanpa parent_company_id', function () {
        Sanctum::actingAs(companyUser());
        $parent = Company::factory()->create();
        $child = Company::factory()->create(['parent_company_id' => $parent->id]);

        putJson("/api/companies/{$child->ulid}", ['is_pkp' => true])->assertOk();

        expect($child->fresh()->parent_company_id)->toBe($parent->id);
    });
});

describe('Unggah logo (company_entity_logo)', function () {
    it('mempromosikan token chunk upload di dalam transaksi dan menyimpan logo_path', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.png', 'image/png', 'png-bytes');

        $response = postJson('/api/companies', companyPayload(['logo_upload_id' => $upload->id]))
            ->assertCreated();

        $path = Company::query()->where('ulid', $response->json('data.ulid'))->value('logo_path');
        expect($path)->toStartWith('companies/logos/')
            ->and($path)->toEndWith('.png')
            ->and($upload->fresh()->used_at)->not->toBeNull();

        // Token yang sama tidak dapat dipakai ulang.
        postJson('/api/companies', companyPayload(['logo_upload_id' => $upload->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('logo_upload_id');
    });

    it('menolak token dengan purpose lain atau milik pengguna lain', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);

        $wrongPurpose = completedChunkedUpload($user, 'company_logo', 'logo.svg', 'image/svg+xml', '<svg/>');
        postJson('/api/companies', companyPayload(['logo_upload_id' => $wrongPurpose->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('logo_upload_id');

        $foreign = completedChunkedUpload(User::factory()->create(), 'company_entity_logo', 'logo.png', 'image/png');
        postJson('/api/companies', companyPayload(['logo_upload_id' => $foreign->id]))
            ->assertUnprocessable()->assertJsonValidationErrors('logo_upload_id');

        postJson('/api/companies', companyPayload(['logo_upload_id' => ['x']]))
            ->assertUnprocessable()->assertJsonValidationErrors('logo_upload_id');
    });

    it('mendaftarkan purpose entity logo tanpa mengubah company_logo SVG-only dan tanpa kunci ganda', function () {
        $purposes = config('uploads.purposes');

        expect($purposes['company_logo']['extensions'])->toBe(['svg'])
            ->and($purposes['company_entity_logo']['folder'])->toBe('companies/logos')
            ->and($purposes['company_entity_logo']['extensions'])->toBe(['png', 'jpg', 'jpeg', 'webp', 'svg'])
            ->and($purposes['company_entity_logo']['max_kb'])->toBe(2048)
            ->and(substr_count((string) file_get_contents(config_path('uploads.php')), "'leave_attachment' =>"))->toBe(1);
    });

    it('mengganti logo dan menghapus berkas lama pada PUT', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);

        $first = completedChunkedUpload($user, 'company_entity_logo', 'a.png', 'image/png');
        $ulid = postJson('/api/companies', companyPayload(['logo_upload_id' => $first->id]))
            ->assertCreated()->json('data.ulid');
        $oldPath = Company::query()->where('ulid', $ulid)->value('logo_path');

        $second = completedChunkedUpload($user, 'company_entity_logo', 'b.webp', 'image/webp');
        putJson("/api/companies/{$ulid}", ['logo_upload_id' => $second->id])->assertOk();

        $newPath = Company::query()->where('ulid', $ulid)->value('logo_path');
        expect($newPath)->not->toBe($oldPath)->and($newPath)->toEndWith('.webp');
    });
});

describe('ResolveControlAccountAction::resolveSettingAccount', function () {
    beforeEach(function () {
        $this->coa = createAccountingControlFixture();
        $this->account = fn (string $code, bool $active = true): Account => Account::factory()->create([
            'coa_version_id' => $this->coa->id,
            'code' => $code,
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => $active,
        ]);
    });

    it('meresolusi akun dari setting', function () {
        $account = ($this->account)('11900');
        Setting::query()->updateOrCreate(
            ['key' => 'intercompany_receivable_account_id'],
            ['group' => 'accounting', 'value' => (string) $account->id, 'type' => 'string'],
        );

        $resolved = app(ResolveControlAccountAction::class)
            ->resolveSettingAccount('intercompany_receivable_account_id');

        expect($resolved->id)->toBe($account->id);
    });

    it('memakai kode fallback bila setting kosong dan menerima coaVersionId eksplisit', function () {
        $account = ($this->account)('21900');
        Setting::query()->updateOrCreate(
            ['key' => 'intercompany_payable_account_id'],
            ['group' => 'accounting', 'value' => null, 'type' => 'string'],
        );

        $resolved = app(ResolveControlAccountAction::class)
            ->resolveSettingAccount('intercompany_payable_account_id', '21900', $this->coa->id);

        expect($resolved->id)->toBe($account->id);
    });

    it('fail-closed dengan error_code terstruktur bila tidak ditemukan atau tidak aktif', function () {
        $inactive = ($this->account)('34000', false);
        Setting::query()->updateOrCreate(
            ['key' => 'non_controlling_interest_account_id'],
            ['group' => 'accounting', 'value' => (string) $inactive->id, 'type' => 'string'],
        );

        $action = app(ResolveControlAccountAction::class);
        $assertFails = function (callable $callback): void {
            try {
                $callback();
                $this->fail('Expected ApiErrorException');
            } catch (ApiErrorException $exception) {
                expect($exception->getStatusCode())->toBe(422)
                    ->and($exception->errorCode)->toBe('accounting.gl_setting_not_configured');
            }
        };

        $assertFails(fn () => $action->resolveSettingAccount('non_controlling_interest_account_id'));
        $assertFails(fn () => $action->resolveSettingAccount('setting_tidak_ada', '99999'));
        $assertFails(fn () => $action->resolveSettingAccount('setting_tidak_ada'));
        $assertFails(fn () => $action->resolveSettingAccount('setting_tidak_ada', null, 999999));
    });
});

describe('Fondasi: izin, setting, COA, dan report config', function () {
    it('migrasi izin mendaftarkan seluruh izin multi-entitas secara idempoten', function () {
        $names = [
            'company', 'company.create', 'company.edit', 'company.delete', 'view_all_companies',
            'intercompany_transaction', 'intercompany_transaction.create', 'intercompany_transaction.edit',
            'intercompany_transaction.delete', 'intercompany_transaction.approve',
            'intercompany_transaction.post', 'intercompany_transaction.reverse',
            'consolidation_report', 'consolidation_report.run',
        ];

        runMigrationFile('2026_12_30_000001_add_multi_entity_permissions_and_settings.php');
        runMigrationFile('2026_12_30_000001_add_multi_entity_permissions_and_settings.php');

        foreach ($names as $name) {
            expect(Permission::query()->where('name', $name)->count())->toBe(1, $name);
        }

        expect(Permission::query()->where('name', 'company.edit')->first()->parent->name)->toBe('company');

        foreach (['intercompany_receivable_account_id', 'intercompany_payable_account_id',
            'intercompany_revenue_account_id', 'intercompany_expense_account_id',
            'translation_reserve_account_id', 'non_controlling_interest_account_id'] as $key) {
            expect(Setting::query()->where('key', $key)->where('group', 'accounting')->count())->toBe(1, $key);
        }
    });

    it('seeder COA membuat 6 akun konsolidasi di bawah akun grup dan mengisi setting hanya bila kosong', function () {
        $this->seed(CoaSeeder::class);

        $version = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
        $expect = [
            '11900' => ['11000', 3, 'asset', 'current_asset', 'debit'],
            '21900' => ['21000', 3, 'liability', 'current_liability', 'credit'],
            '33000' => ['30000', 2, 'equity', null, 'credit'],
            '34000' => ['30000', 2, 'equity', null, 'credit'],
            '41950' => ['40000', 2, 'revenue', null, 'credit'],
            '51950' => ['50000', 2, 'expense', null, 'debit'],
        ];

        foreach ($expect as $code => [$parentCode, $level, $type, $subType, $normal]) {
            $account = Account::query()->where('coa_version_id', $version->id)->where('code', $code)->firstOrFail();
            expect($account->parent->code)->toBe($parentCode)
                ->and($account->level)->toBe($level)
                ->and($account->type)->toBe($type)
                ->and($account->sub_type)->toBe($subType)
                ->and($account->normal_balance)->toBe($normal);
        }

        $reserve = Account::query()->where('coa_version_id', $version->id)->where('code', '33000')->value('id');
        expect(Setting::get('translation_reserve_account_id'))->toBe((string) $reserve);

        // Mapping admin tidak ditimpa pada seed ulang.
        $other = Account::query()->where('coa_version_id', $version->id)->where('code', '32000')->value('id');
        Setting::set('translation_reserve_account_id', (string) $other);
        $this->seed(CoaSeeder::class);
        expect(Setting::get('translation_reserve_account_id'))->toBe((string) $other);
    });

    it('menggabungkan kode akun dan menyisipkan section tanpa mengubah sort_order yang ada', function () {
        $this->seed(ReportConfigurationSeeder::class);

        // Simulasikan DB lama: tanpa kode/section baru, plus kustomisasi pengguna pada operating_expense.
        $incomeId = ReportConfiguration::query()->where('code', 'income_statement')->value('id');
        $balanceId = ReportConfiguration::query()->where('code', 'balance_sheet')->value('id');
        ReportSection::query()->where('report_configuration_id', $balanceId)
            ->whereIn('code', ['translation_reserve', 'non_controlling_interest'])->delete();
        ReportSection::query()->where('report_configuration_id', $incomeId)
            ->where('code', 'operating_revenue')->update(['account_codes' => ['41000', '41900', '41777']]);
        ReportSection::query()->where('report_configuration_id', $incomeId)
            ->where('code', 'cost_of_goods_sold')->update(['account_codes' => ['51000', '51900']]);

        $before = ReportSection::query()
            ->whereIn('report_configuration_id', [$incomeId, $balanceId])
            ->pluck('sort_order', 'code')->all();
        $beforeBalance = ReportSection::query()->where('report_configuration_id', $balanceId)
            ->pluck('sort_order', 'code')->all();

        runMigrationFile('2026_12_30_000002_add_consolidation_coa_and_report_sections.php');
        runMigrationFile('2026_12_30_000002_add_consolidation_coa_and_report_sections.php');

        $revenue = ReportSection::query()->where('report_configuration_id', $incomeId)->where('code', 'operating_revenue')->first();
        $cogs = ReportSection::query()->where('report_configuration_id', $incomeId)->where('code', 'cost_of_goods_sold')->first();
        expect($revenue->account_codes)->toContain('41000', '41900', '41777', '41950')
            ->and($cogs->account_codes)->toContain('51000', '51900', '51950');

        $sections = ReportSection::query()->where('report_configuration_id', $balanceId)->get()->keyBy('code');
        expect($sections['translation_reserve']->sort_order)->toBe(132)
            ->and($sections['translation_reserve']->account_codes)->toBe(['33000'])
            ->and($sections['non_controlling_interest']->sort_order)->toBe(134)
            ->and($sections['non_controlling_interest']->account_codes)->toBe(['34000'])
            ->and(ReportSection::query()->where('report_configuration_id', $balanceId)
                ->whereIn('code', ['translation_reserve', 'non_controlling_interest'])->count())->toBe(2);

        foreach ($beforeBalance as $code => $sort) {
            expect($sections[$code]->sort_order)->toBe($sort, $code);
        }
        foreach (ReportSection::query()->where('report_configuration_id', $incomeId)->pluck('sort_order', 'code') as $code => $sort) {
            expect($sort)->toBe($before[$code], $code);
        }
    });

    it('seeder laporan menyertakan section ekuitas konsolidasi tanpa menggeser section lain', function () {
        $this->seed(ReportConfigurationSeeder::class);

        $balanceId = ReportConfiguration::query()->where('code', 'balance_sheet')->value('id');
        $orders = ReportSection::query()->where('report_configuration_id', $balanceId)->pluck('sort_order', 'code');

        expect($orders['translation_reserve'])->toBe(132)
            ->and($orders['non_controlling_interest'])->toBe(134)
            ->and($orders['current_year_earnings'])->toBe(130)
            ->and($orders['total_equity'])->toBe(140)
            ->and($orders['total_liab_equity'])->toBe(150);

        $incomeId = ReportConfiguration::query()->where('code', 'income_statement')->value('id');
        $codes = ReportSection::query()->where('report_configuration_id', $incomeId)
            ->whereIn('code', ['operating_revenue', 'cost_of_goods_sold'])->pluck('account_codes', 'code');
        expect($codes['operating_revenue'])->toContain('41950')
            ->and($codes['cost_of_goods_sold'])->toContain('51950');
    });

    it('backfill perusahaan idempoten, tanpa brand hardcode, dan memakai setting company_name', function () {
        // Instalasi lama: tabel kosong, setting kosong -> fallback netral.
        DB::table('companies')->delete();
        Setting::query()->where('key', 'company_name')->delete();

        runMigrationFile('2026_12_30_000003_activate_companies_schema_for_multi_entity.php');
        runMigrationFile('2026_12_30_000003_activate_companies_schema_for_multi_entity.php');

        expect(Company::query()->count())->toBe(1);
        $company = Company::query()->firstOrFail();
        expect($company->name)->toBe('Default Company')
            ->and($company->code)->toBe('COMP-' . str_pad((string) $company->id, 3, '0', STR_PAD_LEFT))
            ->and($company->is_default)->toBeTrue()
            ->and($company->ulid)->toHaveLength(26)
            ->and($company->consolidation_method)->toBe('full')
            ->and($company->ownership_percentage)->toBe('100.00')
            ->and($company->is_active)->toBeTrue();

        // Dengan setting company_name tersedia, nama awal memakainya.
        DB::table('companies')->delete();
        Setting::query()->create(['group' => 'general', 'key' => 'company_name', 'value' => 'Perusahaan Contoh', 'type' => 'string']);
        runMigrationFile('2026_12_30_000003_activate_companies_schema_for_multi_entity.php');

        expect(Company::query()->count())->toBe(1)
            ->and(Company::query()->first()->name)->toBe('Perusahaan Contoh');
    });

    it('backfill mengisi ulid, kode, dan mata uang IDR pada baris lama tanpa menimpa data', function () {
        $idr = Currency::factory()->base()->create(['company_id' => null]);
        DB::table('companies')->delete();
        $id = DB::table('companies')->insertGetId(['name' => 'Entitas Lama', 'created_at' => now(), 'updated_at' => now()]);

        runMigrationFile('2026_12_30_000003_activate_companies_schema_for_multi_entity.php');

        $company = Company::query()->findOrFail($id);
        expect($company->ulid)->toHaveLength(26)
            ->and($company->code)->not->toBeNull()
            ->and($company->base_currency_id)->toBe($idr->id)
            ->and($company->name)->toBe('Entitas Lama')
            ->and($company->is_default)->toBeTrue();
    });
});

describe('Pengaturan admin GL konsolidasi', function () {
    it('menyimpan dan mengembalikan kunci GL konsolidasi, menolak akun non-postable', function () {
        Sanctum::actingAs(createTestUserWithPermissions(['admin_setting', 'admin_setting.edit']));

        $version = CoaVersion::factory()->create(['status' => 'active']);
        $leaf = Account::factory()->create([
            'coa_version_id' => $version->id, 'code' => '41950', 'name' => 'Intercompany Revenue',
            'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true,
        ]);
        Setting::query()->firstOrCreate(
            ['key' => 'intercompany_revenue_account_id'],
            ['group' => 'accounting', 'value' => null, 'type' => 'string'],
        );

        putJson('/api/admin-settings', ['intercompany_revenue_account_id' => ['x']])->assertUnprocessable();
        putJson('/api/admin-settings', ['intercompany_revenue_account_id' => 999999])->assertUnprocessable();

        putJson('/api/admin-settings', ['intercompany_revenue_account_id' => $leaf->id])->assertOk();

        getJson('/api/admin-settings')->assertOk()
            ->assertJsonPath('settings.accounting.intercompany_revenue_account_id', (string) $leaf->id)
            ->assertJsonPath('settings.accounting.intercompany_revenue_account_label', 'Intercompany Revenue');
    });
});

describe('Respons 201 dan akses via ULID', function () {
    it('mengembalikan nilai default kolom DB yang tepat (bukan null) pada POST minimal', function () {
        Sanctum::actingAs(companyUser());

        postJson('/api/companies', ['code' => 'MIN-001', 'name' => 'PT Minimal'])
            ->assertCreated()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.is_default', false)
            ->assertJsonPath('data.is_pkp', false)
            ->assertJsonPath('data.ownership_percentage', '100.00')
            ->assertJsonPath('data.consolidation_method', 'full');
    });

    it('memberi 404 untuk ULID tidak dikenal dan id numerik saat fallback numerik dimatikan', function () {
        Sanctum::actingAs(companyUser());
        $company = Company::factory()->create();

        getJson('/api/companies/01JZZZZZZZZZZZZZZZZZZZZZZZ')->assertNotFound();

        config(['ulid.numeric_route_fallback' => false]);
        getJson("/api/companies/{$company->id}")->assertNotFound();
        putJson("/api/companies/{$company->id}", ['name' => 'X'])->assertNotFound();
        deleteJson("/api/companies/{$company->id}")->assertNotFound();
        getJson("/api/companies/{$company->ulid}")->assertOk();
    });

    it('mempromosikan is_default pada PUT dan mencabut default perusahaan lama', function () {
        Sanctum::actingAs(companyUser());
        $old = Company::factory()->create(['is_default' => true]);
        $new = Company::factory()->create(['is_default' => false]);

        putJson("/api/companies/{$new->ulid}", ['is_default' => true])
            ->assertOk()->assertJsonPath('data.is_default', true);

        expect($new->fresh()->is_default)->toBeTrue()
            ->and($old->fresh()->is_default)->toBeFalse()
            ->and(Company::query()->where('is_default', true)->count())->toBe(1);
    });
});

describe('Hapus perusahaan: employments dan logo', function () {
    it('menolak hapus perusahaan ber-employments (tanpa cabang) dan data employments tetap utuh', function () {
        Sanctum::actingAs(companyUser());
        Company::factory()->create(['is_default' => true]);
        $company = Company::factory()->create();
        $employment = Employment::factory()->create([
            'company_id' => $company->id,
            'employee_id' => Employee::factory()->create()->id,
        ]);

        deleteJson("/api/companies/{$company->ulid}")
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'company.has_employments');

        expect(Company::query()->whereKey($company->id)->exists())->toBeTrue()
            ->and(Employment::query()->whereKey($employment->id)->exists())->toBeTrue();
    });

    it('menolak hapus perusahaan yang masih memiliki anggaran dan anggarannya tetap utuh', function () {
        Sanctum::actingAs(companyUser());
        Company::factory()->create(['is_default' => true]);
        $company = Company::factory()->create();
        $budget = Budget::factory()->create(['company_id' => $company->id]);

        $messages = [
            'en' => 'This company still has budgets and cannot be deleted.',
            'id' => 'Perusahaan ini masih memiliki anggaran dan tidak dapat dihapus.',
        ];

        foreach ($messages as $locale => $message) {
            deleteJson("/api/companies/{$company->ulid}", [], ['X-Locale' => $locale])
                ->assertUnprocessable()
                ->assertJsonPath('error_code', 'company.has_budgets')
                ->assertJsonPath('message', $message);
        }

        expect(Company::query()->whereKey($company->id)->exists())->toBeTrue()
            ->and($budget->fresh()?->company_id)->toBe($company->id);
    });

    it('menghapus berkas logo dari storage saat perusahaan dihapus', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.png', 'image/png', 'png-bytes');

        $ulid = postJson('/api/companies', companyPayload(['logo_upload_id' => $upload->id]))
            ->assertCreated()->json('data.ulid');
        $path = Company::query()->where('ulid', $ulid)->value('logo_path');
        Storage::disk('local')->assertExists($path);

        deleteJson("/api/companies/{$ulid}")->assertNoContent();

        Storage::disk('local')->assertMissing($path);
    });

    it('menandai Content-Type SVG pada logo .svg hasil promosi', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.svg', 'image/svg+xml', '<svg xmlns="http://www.w3.org/2000/svg"/>');

        $ulid = postJson('/api/companies', companyPayload(['logo_upload_id' => $upload->id]))
            ->assertCreated()->json('data.ulid');
        $path = Company::query()->where('ulid', $ulid)->value('logo_path');

        expect($path)->toEndWith('.svg');
        Storage::disk('local')->assertExists($path);
        expect(Storage::disk('local')->get($path))->toContain('<svg');
    });

    it('memetakan RuntimeException promosi token (mis. reuse bersamaan) ke 422, bukan 500', function () {
        Storage::fake('local');
        $user = companyUser();
        Sanctum::actingAs($user);
        $upload = completedChunkedUpload($user, 'company_entity_logo', 'logo.png', 'image/png', 'png-bytes');

        $before = Company::query()->count();

        $this->mock(PromoteChunkedUploadAction::class)
            ->shouldReceive('execute')->andThrow(new RuntimeException('Upload token has already been used or is not ready.'));

        postJson('/api/companies', companyPayload(['logo_upload_id' => $upload->id]))
            ->assertUnprocessable()
            ->assertJsonPath('error_code', 'company.logo_upload_failed');

        expect(Company::query()->count())->toBe($before);
    });

    it('menolak PUT yang membentuk siklus induk dari transaksi terkunci', function () {
        Sanctum::actingAs(companyUser());
        $a = Company::factory()->create();
        $b = Company::factory()->create(['parent_company_id' => $a->id]);

        expect(Company::parentChainReaches($b->id, $a->id))->toBeTrue()
            ->and(Company::parentChainReaches($a->id, $b->id))->toBeFalse();

        putJson("/api/companies/{$a->ulid}", ['parent_company_id' => $b->id])->assertUnprocessable();
        expect($a->fresh()->parent_company_id)->toBeNull();
    });
});

describe('resolveSettingAccount: fail-closed, leaf, dan lintas COA', function () {
    beforeEach(function () {
        $this->coa = createAccountingControlFixture();
        $this->makeAccount = fn (string $code, ?int $coaId = null, ?int $parentId = null): Account => Account::factory()->create([
            'coa_version_id' => $coaId ?? $this->coa->id,
            'parent_id' => $parentId,
            'code' => $code,
            'type' => 'asset',
            'normal_balance' => 'debit',
            'is_active' => true,
        ]);
        $this->setSetting = fn (string $key, ?string $value) => Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => 'accounting', 'value' => $value, 'type' => 'string'],
        );
        $this->assertNotConfigured = function (callable $callback): void {
            try {
                $callback();
                $this->fail('Expected ApiErrorException');
            } catch (ApiErrorException $exception) {
                expect($exception->getStatusCode())->toBe(422)
                    ->and($exception->errorCode)->toBe('accounting.gl_setting_not_configured');
            }
        };
    });

    it('tidak fallback ke kode saat setting non-kosong tetapi dangling atau malformed', function () {
        ($this->makeAccount)('11900');
        $action = app(ResolveControlAccountAction::class);

        foreach (['99999', 'abc', '-1', '1.5'] as $bad) {
            ($this->setSetting)('intercompany_receivable_account_id', $bad);

            ($this->assertNotConfigured)(
                fn () => $action->resolveSettingAccount('intercompany_receivable_account_id', '11900'),
            );
        }

        // Setting benar-benar kosong (null atau spasi) tetap boleh memakai fallback.
        foreach ([null, '   ', ''] as $empty) {
            ($this->setSetting)('intercompany_receivable_account_id', $empty);

            expect($action->resolveSettingAccount('intercompany_receivable_account_id', '11900')->code)->toBe('11900');
        }
    });

    it('menolak akun grup (punya anak), baik dari setting maupun dari kode fallback', function () {
        $parent = ($this->makeAccount)('11000');
        ($this->makeAccount)('11900', null, $parent->id);
        $action = app(ResolveControlAccountAction::class);

        ($this->setSetting)('intercompany_receivable_account_id', (string) $parent->id);
        ($this->assertNotConfigured)(fn () => $action->resolveSettingAccount('intercompany_receivable_account_id'));

        ($this->setSetting)('intercompany_receivable_account_id', null);
        ($this->assertNotConfigured)(fn () => $action->resolveSettingAccount('intercompany_receivable_account_id', '11000'));

        // Akun leaf di bawah grup yang sama tetap diterima.
        expect($action->resolveSettingAccount('intercompany_receivable_account_id', '11900')->code)->toBe('11900');
    });

    it('meresolusi lintas COA lewat kode sama dan menolak kandidat grup', function () {
        $old = CoaVersion::factory()->create(['status' => 'archived']);
        $oldAccount = ($this->makeAccount)('11900', $old->id);
        $current = ($this->makeAccount)('11900');
        ($this->setSetting)('intercompany_receivable_account_id', (string) $oldAccount->id);
        $action = app(ResolveControlAccountAction::class);

        expect($action->resolveSettingAccount('intercompany_receivable_account_id', null, $this->coa->id)->id)->toBe($current->id);

        // Padanan kode sama di COA berlaku ternyata akun grup -> fail-closed.
        ($this->makeAccount)('11901', null, $current->id);
        ($this->assertNotConfigured)(
            fn () => $action->resolveSettingAccount('intercompany_receivable_account_id', null, $this->coa->id),
        );
    });

    it('meresolusi lintas COA lewat AccountMapping dan menolak target grup', function () {
        $old = CoaVersion::factory()->create(['status' => 'archived']);
        $oldAccount = ($this->makeAccount)('11900', $old->id);
        $target = ($this->makeAccount)('11910');
        AccountMapping::query()->create([
            'source_account_id' => $oldAccount->id,
            'target_account_id' => $target->id,
            'type' => 'rename',
        ]);
        ($this->setSetting)('intercompany_receivable_account_id', (string) $oldAccount->id);
        $action = app(ResolveControlAccountAction::class);

        expect($action->resolveSettingAccount('intercompany_receivable_account_id', null, $this->coa->id)->id)->toBe($target->id);

        ($this->makeAccount)('11911', null, $target->id);
        ($this->assertNotConfigured)(
            fn () => $action->resolveSettingAccount('intercompany_receivable_account_id', null, $this->coa->id),
        );
    });
});

describe('Migrasi 000002 pada instalasi upgrade', function () {
    it('membuat 6 akun konsolidasi dan menautkan setting tanpa CoaSeeder, idempoten, tanpa menimpa setting admin', function () {
        $version = CoaVersion::factory()->create(['name' => 'COA 2026 Enhanced', 'status' => 'active']);
        $parents = ['11000' => ['asset', 'debit'], '21000' => ['liability', 'credit'], '30000' => ['equity', 'credit'],
            '40000' => ['revenue', 'credit'], '50000' => ['expense', 'debit']];
        foreach ($parents as $code => [$type, $normal]) {
            Account::factory()->create(['coa_version_id' => $version->id, 'code' => $code, 'type' => $type, 'normal_balance' => $normal]);
        }
        $custom = Account::factory()->create(['coa_version_id' => $version->id, 'code' => '32000', 'type' => 'equity', 'normal_balance' => 'credit']);

        foreach (['intercompany_receivable_account_id', 'intercompany_payable_account_id', 'translation_reserve_account_id',
            'non_controlling_interest_account_id', 'intercompany_revenue_account_id', 'intercompany_expense_account_id'] as $key) {
            Setting::query()->updateOrCreate(['key' => $key], ['group' => 'accounting', 'value' => null, 'type' => 'string']);
        }
        // Mapping kustom admin tidak boleh ditimpa.
        Setting::query()->where('key', 'translation_reserve_account_id')->update(['value' => (string) $custom->id]);

        runMigrationFile('2026_12_30_000002_add_consolidation_coa_and_report_sections.php');
        runMigrationFile('2026_12_30_000002_add_consolidation_coa_and_report_sections.php');

        $expect = [
            '11900' => ['11000', 3, 'asset', 'current_asset', 'debit', 'intercompany_receivable_account_id'],
            '21900' => ['21000', 3, 'liability', 'current_liability', 'credit', 'intercompany_payable_account_id'],
            '33000' => ['30000', 2, 'equity', null, 'credit', 'translation_reserve_account_id'],
            '34000' => ['30000', 2, 'equity', null, 'credit', 'non_controlling_interest_account_id'],
            '41950' => ['40000', 2, 'revenue', null, 'credit', 'intercompany_revenue_account_id'],
            '51950' => ['50000', 2, 'expense', null, 'debit', 'intercompany_expense_account_id'],
        ];

        foreach ($expect as $code => [$parentCode, $level, $type, $subType, $normal, $settingKey]) {
            expect(Account::query()->where('coa_version_id', $version->id)->where('code', $code)->count())->toBe(1, $code);
            $account = Account::query()->where('coa_version_id', $version->id)->where('code', $code)->firstOrFail();

            expect($account->parent->code)->toBe($parentCode)
                ->and($account->level)->toBe($level)
                ->and($account->type)->toBe($type)
                ->and($account->sub_type)->toBe($subType)
                ->and($account->normal_balance)->toBe($normal)
                ->and($account->is_active)->toBeTrue();

            if ($settingKey !== 'translation_reserve_account_id') {
                expect(Setting::get($settingKey))->toBe((string) $account->id, $settingKey);
            }
        }

        expect(Setting::get('translation_reserve_account_id'))->toBe((string) $custom->id);
    });

    it('melewati akun yang parent-nya tidak ada pada COA kustom tanpa error', function () {
        $version = CoaVersion::factory()->create(['name' => 'COA 2026 Enhanced', 'status' => 'active']);
        Account::factory()->create(['coa_version_id' => $version->id, 'code' => '11000', 'type' => 'asset', 'normal_balance' => 'debit']);

        runMigrationFile('2026_12_30_000002_add_consolidation_coa_and_report_sections.php');

        expect(Account::query()->where('coa_version_id', $version->id)->where('code', '11900')->exists())->toBeTrue()
            ->and(Account::query()->where('coa_version_id', $version->id)->where('code', '21900')->exists())->toBeFalse()
            ->and(Account::query()->where('coa_version_id', $version->id)->where('code', '51950')->exists())->toBeFalse();
    });
});
