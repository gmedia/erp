<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\PosTerminal;
use App\Models\SalesQuotation;
use App\Models\SubscriptionPlan;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/*
 * Migrasi 2027_05_24_000100 (#1946): grup pajak lama kembali ke perusahaan pembuatnya bila log audit membuktikannya, lalu
 * perusahaan yang belum punya grup bawaan dilengkapi.
 */
uses(RefreshDatabase::class)->group('multi-entity');

const TGM_CODES = ['JASA-PPH23-PAYABLE', 'JASA-PPH23-PREPAID', 'PPN-STD'];

function tgmMigration(): Migration
{
    return require database_path('migrations/2027_05_24_000100_backfill_tax_groups_per_company.php');
}

/**
 * Isi kedua tabel tanpa kolom pembantu, untuk membuktikan tidak ada yang berubah.
 *
 * @return array<string, list<array<string, mixed>>>
 */
function tgmSnapshot(): array
{
    return collect(['tax_groups', 'tax_rules'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all()])
        ->all();
}

/**
 * @return list<string>
 */
function tgmCodes(Company $company, bool $onlyActive = false): array
{
    return TaxGroup::query()->where('company_id', $company->id)->when($onlyActive, fn ($query) => $query->active())->orderBy('code')->pluck('code')->all();
}

/**
 * Grup dan aturan yang dibuat lewat layar sebelum #1932: `company_id` tidak dikirim, jadi tersimpan dan tercatat di
 * perusahaan 1 siapa pun pembuatnya.
 */
function tgmLegacyRule(User $creator, string $code, string $category = 'withholding'): TaxRule
{
    Sanctum::actingAs($creator);
    $group = TaxGroup::query()->create(['code' => $code, 'name' => 'Sewa Kendaraan', 'tax_category' => $category, 'is_active' => true]);

    return tgmLegacyRuleIn($group, $code);
}

function tgmLegacyRuleIn(TaxGroup $group, string $code): TaxRule
{
    $attributes = TaxRule::factory()->raw(['company_id' => null, 'tax_group_id' => $group->id, 'code' => $code]);
    unset($attributes['company_id']);

    return TaxRule::query()->create($attributes)->refresh();
}

function tgmTerminal(Company $company): PosTerminal
{
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
        'cash_drawer_account_id' => Account::query()->where('code', '11400')->value('id'),
        'code' => 'KASIR-01',
        'name' => 'Kasir Depan',
    ]);
}

/**
 * @return array{int, int} perusahaan pemilik grup dan aturannya
 */
function tgmOwners(TaxRule $rule): array
{
    return [$rule->taxGroup()->value('company_id'), $rule->fresh()->company_id];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $coa = CoaVersion::factory()->create([
        'status' => 'active',
        'fiscal_year_id' => FiscalYear::factory()->create(['start_date' => '2025-01-01', 'end_date' => '2025-12-31'])->id,
    ]);
    foreach (['11400', '11500', '21300', '21400'] as $code) {
        Account::factory()->create(['coa_version_id' => $coa->id, 'code' => $code]);
    }
    $this->ownGroup = TaxGroup::factory()->create(['code' => 'PPN-STD', 'tax_category' => 'vat', 'company_id' => $this->companyA->id]);
});

test('instalasi satu perusahaan tidak berubah', function () {
    $before = tgmSnapshot();

    tgmMigration()->up();

    expect(tgmSnapshot())->toBe($before);
});

test('perusahaan tanpa pajak bawaan dilengkapi sekali saja', function () {
    $companyB = Company::factory()->create();
    $suffixed = Company::factory()->create();
    TaxGroup::factory()->create(['code' => "PPN-STD-C{$suffixed->id}", 'company_id' => $suffixed->id]);
    $ownVat = Company::factory()->create();
    TaxGroup::factory()->create(['code' => 'PPN-DTP', 'tax_category' => 'vat', 'company_id' => $ownVat->id]);

    tgmMigration()->up();

    expect(tgmCodes($companyB, onlyActive: true))->toBe(TGM_CODES)
        ->and(tgmCodes($suffixed))->toBe(["PPN-STD-C{$suffixed->id}"])
        ->and(tgmCodes($ownVat))->toBe(['JASA-PPH23-PAYABLE', 'JASA-PPH23-PREPAID', 'PPN-DTP'])
        ->and(tgmCodes($this->companyA))->toBe(['PPN-STD']);

    $rules = TaxRule::query()->where('company_id', $companyB->id)->with(['account', 'taxGroup'])->orderBy('code')->get();
    expect($rules->map(fn (TaxRule $rule): array => [$rule->code, $rule->taxGroup->code, $rule->taxGroup->company_id, $rule->rate_percent, $rule->account->code])->all())->toBe([
        ['PPH23-JASA-PAYABLE', 'JASA-PPH23-PAYABLE', $companyB->id, '2.0000', '21400'],
        ['PPH23-JASA-PREPAID', 'JASA-PPH23-PREPAID', $companyB->id, '2.0000', '11500'],
        ['PPN-STD-IN', 'PPN-STD', $companyB->id, '11.0000', '11400'],
        ['PPN-STD-OUT', 'PPN-STD', $companyB->id, '11.0000', '21300'],
    ])
        ->and($rules->every(fn (TaxRule $rule): bool => $rule->effective_from->toDateString() === '2025-01-01' && ! $rule->isConsultantApproved()))->toBeTrue()
        ->and(strlen($rules->first()->ulid))->toBe(26);

    // Grup yang sengaja dihapus tidak muncul lagi saat migrasi diulang.
    TaxGroup::query()->where('company_id', $companyB->id)->where('code', 'JASA-PPH23-PREPAID')->sole()->delete();
    $before = tgmSnapshot();
    tgmMigration()->up();
    expect(tgmSnapshot())->toBe($before);
});

test('perusahaan dengan terminal kasir mendapat grup PPN nonaktif supaya harga di kasir tidak berubah', function () {
    $companyB = Company::factory()->create();
    tgmTerminal($companyB);

    tgmMigration()->up();

    expect(tgmCodes($companyB))->toBe(TGM_CODES)
        ->and(tgmCodes($companyB, onlyActive: true))->toBe(['JASA-PPH23-PAYABLE', 'JASA-PPH23-PREPAID']);
});

test('rollback hanya menghapus pajak bawaan yang belum diubah atau dipakai', function () {
    [$untouched, $edited, $used] = Company::factory()->count(3)->create()->all();
    $group = fn (Company $company): TaxGroup => TaxGroup::query()->where('company_id', $company->id)->where('code', 'PPN-STD')->sole();
    $before = tgmSnapshot();

    tgmMigration()->up();
    tgmMigration()->down();
    tgmMigration()->down();

    // Baris pertama tiap kode dianggap milik perusahaan pertama, jadi PPh 23 perusahaan ini ikut dipertahankan.
    expect(tgmCodes($untouched))->toBe(['JASA-PPH23-PAYABLE', 'JASA-PPH23-PREPAID'])
        ->and(tgmCodes($edited))->toBe([])
        ->and(TaxGroup::query()->groupBy('code')->havingRaw('COUNT(*) > 1')->pluck('code')->all())->toBe([])
        ->and($this->ownGroup->fresh()->company_id)->toBe($this->companyA->id)
        ->and(array_slice(tgmSnapshot()['tax_groups'], 0, 1))->toBe($before['tax_groups']);

    tgmMigration()->up();
    expect(tgmCodes($edited))->toBe(TGM_CODES);
    $this->travel(1)->minutes();
    $group($edited)->taxRules()->first()->update(['rate_percent' => '12.0000']);
    SubscriptionPlan::factory()->create(['company_id' => $used->id, 'tax_group_id' => $group($used)->id]);

    tgmMigration()->down();

    expect(tgmCodes($edited))->toBe(['PPN-STD'])
        ->and(tgmCodes($used))->toBe(['PPN-STD']);
});

test('grup lama dipindah ke perusahaan pembuatnya bersama aturannya', function () {
    $companyB = Company::factory()->create();
    $rule = tgmLegacyRule(createCompanyUser($companyB), 'PPH23-SEWA');
    expect(tgmOwners($rule))->toBe([$this->companyA->id, $this->companyA->id]);

    // Dokumen perusahaan pembuatnya sendiri tidak menghalangi pemindahan.
    SalesQuotation::factory()->create(['company_id' => $companyB->id])->items()->create([
        'description' => 'Sewa truk', 'quantity' => '1', 'unit_price' => '1000000',
        'tax_group_id' => $rule->tax_group_id, 'tax_rule_id' => $rule->id,
    ]);

    tgmMigration()->up();

    expect(tgmOwners($rule))->toBe([$companyB->id, $companyB->id])
        ->and(tgmCodes($companyB))->toBe([...array_slice(TGM_CODES, 0, 2), 'PPH23-SEWA', 'PPN-STD']);

    $before = tgmSnapshot();
    tgmMigration()->up();
    expect(tgmSnapshot())->toBe($before);
});

test('grup lama dibiarkan bila pemiliknya tidak pasti atau pemindahan mengubah dokumen lain', function (Closure $arrange) {
    $companyB = Company::factory()->create();
    $creator = createCompanyUser($companyB);
    $rule = $arrange($creator, $companyB, $this->companyA);
    $owners = tgmOwners($rule);
    expect($owners)->not->toContain($companyB->id);

    tgmMigration()->up();

    expect(tgmOwners($rule))->toBe($owners);
})->with([
    'log audit sudah dihapus' => fn (User $creator) => tap(
        tgmLegacyRule($creator, 'PPH23-SEWA'),
        fn () => DB::table('activity_log')->delete(),
    ),
    'log aturannya sudah dihapus' => fn (User $creator) => tap(
        tgmLegacyRule($creator, 'PPH23-SEWA'),
        fn () => DB::table('activity_log')->where('subject_type', TaxRule::class)->delete(),
    ),
    'pembuat bisa berpindah perusahaan' => fn (User $creator, Company $companyB) => tgmLegacyRule(
        createCompanyUser($companyB, ['view_all_companies']),
        'PPH23-SEWA',
    ),
    'pembuat pernah bekerja di dua perusahaan' => function (User $creator, Company $companyB, Company $companyA) {
        Employment::factory()->create(['employee_id' => $creator->employee->id, 'company_id' => $companyA->id, 'is_current' => false]);

        return tgmLegacyRule($creator, 'PPH23-SEWA');
    },
    'perusahaannya dipilih saat dibuat' => function (User $creator) {
        Sanctum::actingAs($creator);

        return TaxRule::factory()->create(['company_id' => Company::factory()->create()->id]);
    },
    'dipakai dokumen perusahaan lain' => fn (User $creator, Company $companyB, Company $companyA) => tap(
        tgmLegacyRule($creator, 'PPH23-SEWA'),
        fn (TaxRule $rule) => SalesQuotation::factory()->create(['company_id' => $companyA->id])->items()->create([
            'description' => 'Sewa truk', 'quantity' => '1', 'unit_price' => '1000000', 'tax_rule_id' => $rule->id,
        ]),
    ),
    'berisi aturan perusahaan lain' => function (User $creator, Company $companyB, Company $companyA) {
        $rule = tgmLegacyRule($creator, 'PPH23-SEWA');
        Sanctum::actingAs(createCompanyUser($companyA));
        tgmLegacyRuleIn($rule->taxGroup, 'PPH23-SEWA-2');

        return $rule;
    },
    'kode sudah dipakai di perusahaan pembuat' => function (User $creator, Company $companyB) {
        $rule = tgmLegacyRule($creator, 'PPH23-SEWA');
        TaxGroup::factory()->create(['code' => 'PPH23-SEWA', 'company_id' => $companyB->id]);

        return $rule;
    },
    'PPN untuk perusahaan yang punya terminal kasir' => function (User $creator, Company $companyB) {
        tgmTerminal($companyB);

        return tgmLegacyRule($creator, 'PPN-KASIR', 'vat');
    },
]);
