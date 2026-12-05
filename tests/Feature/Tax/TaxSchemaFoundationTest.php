<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

use function Pest\Laravel\assertDatabaseCount;
use function Pest\Laravel\assertDatabaseHas;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('tax-master');

/**
 * Membuat satu aturan pajak mandiri (grup dan akun GL dibuat oleh factory, tanpa data test lain).
 */
function makeTaxRuleForTest(array $overrides = []): TaxRule
{
    return TaxRule::factory()->create($overrides);
}

describe('Kolom identitas pajak pada master', function () {
    it('menyimpan identitas pajak pelanggan secara mass assignment dan cast', function () {
        $customer = Customer::factory()->create([
            'npwp_16' => '0123456789012345',
            'nik' => '3271012345670001',
            'nitku_22' => '0123456789012345678901',
            'is_pkp' => true,
            'pkp_number' => 'PKP-0001',
            'pkp_registered_at' => '2024-03-15',
            'tax_address' => 'Jl. Sudirman No. 10',
        ])->fresh();

        expect($customer->npwp_16)->toBe('0123456789012345')
            ->and($customer->nik)->toBe('3271012345670001')
            ->and($customer->nitku_22)->toBe('0123456789012345678901')
            ->and($customer->is_pkp)->toBeTrue()
            ->and($customer->pkp_registered_at->toDateString())->toBe('2024-03-15');
    });

    it('menyimpan identitas pajak pemasok secara mass assignment dan cast', function () {
        $supplier = Supplier::factory()->create([
            'npwp_16' => '0987654321098765',
            'nitku_22' => '0987654321098765432109',
            'is_pkp' => true,
            'pkp_number' => 'PKP-0002',
            'pkp_registered_at' => '2023-07-01',
            'tax_address' => 'Jl. Gatot Subroto No. 25',
        ])->fresh();

        expect($supplier->npwp_16)->toBe('0987654321098765')
            ->and($supplier->is_pkp)->toBeTrue()
            ->and($supplier->pkp_registered_at->toDateString())->toBe('2023-07-01');
    });

    it('memberi default is_pkp false dan kolom identitas nullable untuk data lama', function () {
        $customer = Customer::factory()->create()->fresh();
        $supplier = Supplier::factory()->create()->fresh();

        expect($customer->is_pkp)->toBeFalse()
            ->and($customer->npwp_16)->toBeNull()
            ->and($customer->nik)->toBeNull()
            ->and($supplier->is_pkp)->toBeFalse()
            ->and($supplier->nitku_22)->toBeNull();
    });

    it('menyimpan identitas pajak cabang dengan kode kantor pajak', function () {
        $branch = Branch::factory()->create([
            'npwp_16' => '1122334455667788',
            'nitku_22' => '1122334455667788990011',
            'is_pkp' => true,
            'tax_office_code' => 'KPP-001',
            'tax_address' => 'Jl. Thamrin No. 3',
        ])->fresh();

        expect($branch->npwp_16)->toBe('1122334455667788')
            ->and($branch->nitku_22)->toBe('1122334455667788990011')
            ->and($branch->is_pkp)->toBeTrue()
            ->and($branch->tax_office_code)->toBe('KPP-001');
    });
});

describe('Relasi TaxGroup dan TaxRule', function () {
    it('menautkan aturan ke grupnya dan grup memuat aturan', function () {
        $group = TaxGroup::factory()->create();
        $rule = makeTaxRuleForTest(['tax_group_id' => $group->id]);

        expect($rule->taxGroup->is($group))->toBeTrue()
            ->and($group->taxRules)->toHaveCount(1)
            ->and($group->taxRules->first()->is($rule))->toBeTrue();
    });

    it('menautkan aturan ke perusahaan dan akun GL', function () {
        $account = Account::factory()->create();
        $company = Company::factory()->create();
        $rule = makeTaxRuleForTest([
            'company_id' => $company->id,
            'account_id' => $account->id,
        ]);

        expect($rule->company->is($company))->toBeTrue()
            ->and($rule->account->is($account))->toBeTrue();
    });

    it('menghapus aturan saat grup dihapus (cascade)', function () {
        $group = TaxGroup::factory()->create();
        makeTaxRuleForTest(['tax_group_id' => $group->id]);

        $group->delete();

        assertDatabaseCount('tax_rules', 0);
    });

    it('menyimpan rate_percent dan dpp_multiplier sebagai presisi desimal', function () {
        $rule = makeTaxRuleForTest([
            'rate_percent' => '11.0000',
            'dpp_multiplier' => '0.82000000',
        ])->fresh();

        expect($rule->rate_percent)->toBe('11.0000')
            ->and($rule->dpp_multiplier)->toBe('0.82000000');
    });

    it('menyimpan calculation_formula sebagai array JSON', function () {
        $rule = makeTaxRuleForTest([
            'calculation_formula' => ['rounding' => 'half_up', 'scale' => 0],
        ])->fresh();

        expect($rule->calculation_formula)->toBe(['rounding' => 'half_up', 'scale' => 0]);
    });
});

describe('Scope effectiveOn dan active', function () {
    it('hanya mengembalikan aturan yang berlaku pada tanggal tax point (rentang inklusif)', function () {
        $group = TaxGroup::factory()->create();

        $berlaku = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'code' => 'EFF-OPEN',
            'effective_from' => '2025-01-01',
            'effective_to' => null,
        ]);
        $sudahBerakhir = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'code' => 'EFF-ENDED',
            'effective_from' => '2024-01-01',
            'effective_to' => '2024-12-31',
        ]);
        $belumMulai = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'code' => 'EFF-FUTURE',
            'effective_from' => '2027-01-01',
            'effective_to' => null,
        ]);

        $hasil = TaxRule::query()
            ->where('tax_group_id', $group->id)
            ->effectiveOn('2025-06-15')
            ->pluck('id')
            ->all();

        expect($hasil)->toContain($berlaku->id)
            ->and($hasil)->not->toContain($sudahBerakhir->id)
            ->and($hasil)->not->toContain($belumMulai->id);
    });

    it('mencakup tanggal awal dan akhir secara inklusif', function () {
        $group = TaxGroup::factory()->create();
        $rule = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'effective_from' => '2025-03-01',
            'effective_to' => '2025-03-31',
        ]);

        $awal = TaxRule::query()->effectiveOn('2025-03-01')->pluck('id')->all();
        $akhir = TaxRule::query()->effectiveOn('2025-03-31')->pluck('id')->all();
        $setelah = TaxRule::query()->effectiveOn('2025-04-01')->pluck('id')->all();

        expect($awal)->toContain($rule->id)
            ->and($akhir)->toContain($rule->id)
            ->and($setelah)->not->toContain($rule->id);
    });

    it('scopeActive hanya memilih aturan dan grup yang aktif', function () {
        $aktif = makeTaxRuleForTest(['is_active' => true]);
        $nonaktif = makeTaxRuleForTest(['is_active' => false]);

        $grupAktif = TaxGroup::factory()->create(['is_active' => true]);
        $grupNonaktif = TaxGroup::factory()->inactive()->create();

        expect(TaxRule::query()->active()->pluck('id')->all())
            ->toContain($aktif->id)
            ->not->toContain($nonaktif->id)
            ->and(TaxGroup::query()->active()->pluck('id')->all())
            ->toContain($grupAktif->id)
            ->not->toContain($grupNonaktif->id);
    });

    it('isConsultantApproved mengembalikan false sampai gerbang U6 terisi', function () {
        $belumDisetujui = makeTaxRuleForTest(['consultant_approved_at' => null]);
        $sudahDisetujui = makeTaxRuleForTest([
            'consultant_approved_at' => now(),
            'consultant_approved_by_name' => 'Budi Santoso',
            'consultant_license_ref' => 'LIC-000001',
        ]);

        expect($belumDisetujui->isConsultantApproved())->toBeFalse()
            ->and($sudahDisetujui->isConsultantApproved())->toBeTrue();
    });
});

describe('Setting default akun pajak', function () {
    it('menyediakan empat kunci accounting default dengan nilai kosong', function () {
        $keys = [
            'tax_ppn_output_default_account_id',
            'tax_ppn_input_default_account_id',
            'tax_pph_prepaid_default_account_id',
            'tax_pph_payable_default_account_id',
        ];

        foreach ($keys as $key) {
            assertDatabaseHas('settings', [
                'group' => 'accounting',
                'key' => $key,
                'value' => null,
                'type' => 'string',
            ]);
        }

        expect(Setting::query()->whereIn('key', $keys)->count())->toBe(4);
    });
});

describe('TaxRuleSeeder', function () {
    /**
     * Menyiapkan empat akun COA yang dipakai TaxRuleSeeder (kode sesuai ACCOUNT_CODES).
     */
    $siapkanAkunCoa = function (): void {
        foreach (['21300', '11400', '21400', '11500'] as $code) {
            Account::factory()->inActiveCoa()->create(['code' => $code, 'is_active' => true]);
        }
    };

    it('bersifat idempoten: menjalankan ulang tidak menggandakan grup atau aturan', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();

        seed(TaxRuleSeeder::class);
        $groupsPertama = TaxGroup::query()->count();
        $rulesPertama = TaxRule::query()->count();

        seed(TaxRuleSeeder::class);

        expect($groupsPertama)->toBeGreaterThan(0)
            ->and($rulesPertama)->toBeGreaterThan(0)
            ->and(TaxGroup::query()->count())->toBe($groupsPertama)
            ->and(TaxRule::query()->count())->toBe($rulesPertama);
    });

    it('menunda persetujuan konsultan (U6) pada seluruh aturan awal', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();

        seed(TaxRuleSeeder::class);

        expect(TaxRule::query()->count())->toBeGreaterThan(0)
            ->and(TaxRule::query()->whereNotNull('consultant_approved_at')->count())->toBe(0);
    });

    it('melewati aturan dengan aman bila akun COA belum tersedia', function () {
        seed(TaxRuleSeeder::class);

        expect(TaxRule::query()->count())->toBe(0);
    });

    it('seeder tidak menulis mapping akun pajak ke account_mappings', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();

        seed(TaxRuleSeeder::class);

        assertDatabaseCount('account_mappings', 0);
    });

    it('melewati akun dari COA draft atau archived dan tidak mengaitkan aturan ke sana', function () {
        foreach (['draft', 'archived'] as $status) {
            $coa = CoaVersion::factory()->state(['status' => $status])->create();
            Account::factory()->create([
                'coa_version_id' => $coa->id,
                'code' => '21300',
                'is_active' => true,
            ]);
        }

        seed(TaxRuleSeeder::class);

        expect(TaxRule::query()->count())->toBe(0);
    });

    it('memilih akun dari COA active walaupun COA draft lebih baru ada', function () {
        $coaActive = CoaVersion::factory()->state(['status' => 'active'])->create();
        $akunAktif = Account::factory()->create([
            'coa_version_id' => $coaActive->id,
            'code' => '21300',
            'is_active' => true,
        ]);

        $coaDraft = CoaVersion::factory()->state(['status' => 'draft'])->create();
        Account::factory()->create([
            'coa_version_id' => $coaDraft->id,
            'code' => '21300',
            'is_active' => true,
        ]);

        seed(TaxRuleSeeder::class);

        $rule = TaxRule::query()->where('code', 'PPN-STD-OUT')->firstOrFail();

        expect($rule->account_id)->toBe($akunAktif->id);
    });

    it('tidak menghasilkan dua aturan aktif dengan (tax_group_id, tax_type) yang sama', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();

        seed(TaxRuleSeeder::class);

        $duplikat = TaxRule::query()
            ->select('tax_group_id', 'tax_type')
            ->where('is_active', true)
            ->groupBy('tax_group_id', 'tax_type')
            ->havingRaw('COUNT(*) > 1')
            ->count();

        expect($duplikat)->toBe(0)
            ->and(TaxGroup::query()->where('code', 'JASA-PPH23-PAYABLE')->exists())->toBeTrue()
            ->and(TaxGroup::query()->where('code', 'JASA-PPH23-PREPAID')->exists())->toBeTrue();
    });

    it('re-seed mempertahankan persetujuan U6 dan tarif yang sudah diubah', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();

        seed(TaxRuleSeeder::class);

        TaxRule::query()->where('code', 'PPH23-JASA-PAYABLE')->update([
            'consultant_approved_at' => '2026-06-01 09:00:00',
            'consultant_approved_by_name' => 'Budi Santoso',
            'consultant_license_ref' => 'LIC-000777',
            'rate_percent' => '2.5000',
        ]);

        seed(TaxRuleSeeder::class);

        $rule = TaxRule::query()->where('code', 'PPH23-JASA-PAYABLE')->firstOrFail();

        expect($rule->consultant_approved_at)->not->toBeNull()
            ->and($rule->consultant_approved_at->toDateTimeString())->toBe('2026-06-01 09:00:00')
            ->and($rule->consultant_license_ref)->toBe('LIC-000777')
            ->and($rule->rate_percent)->toBe('2.5000');
    });

    it('mengisi company_id dari perusahaan pertama (id terkecil) bila tersedia', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();
        Company::query()->delete();
        $perusahaanPertama = Company::factory()->create();
        Company::factory()->create();

        seed(TaxRuleSeeder::class);

        expect(TaxGroup::query()->where('code', 'PPN-STD')->value('company_id'))->toBe($perusahaanPertama->id);
    });

    it('membiarkan company_id null bila tabel companies kosong', function () use ($siapkanAkunCoa) {
        $siapkanAkunCoa();
        Company::query()->delete();

        seed(TaxRuleSeeder::class);

        expect(TaxGroup::query()->where('code', 'PPN-STD')->value('company_id'))->toBeNull();
    });
});

describe('Identifier publik ULID', function () {
    it('membuat ulid 26 karakter otomatis dan memakainya sebagai route key', function () {
        $group = TaxGroup::factory()->create();
        $rule = makeTaxRuleForTest(['tax_group_id' => $group->id]);

        expect($group->ulid)->toHaveLength(26)
            ->and($group->getRouteKeyName())->toBe('ulid')
            ->and($rule->ulid)->toHaveLength(26)
            ->and($rule->getRouteKeyName())->toBe('ulid')
            ->and($rule->getRouteKey())->toBe($rule->ulid);
    });
});

describe('effectiveOn pada batas tanggal', function () {
    it('tidak berlaku sehari sebelum effective_from dan berlaku pada effective_from', function () {
        $group = TaxGroup::factory()->create();
        $rule = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'effective_from' => '2025-03-01',
            'effective_to' => null,
        ]);

        $sebelum = TaxRule::query()->effectiveOn('2025-02-28')->pluck('id')->all();
        $mulai = TaxRule::query()->effectiveOn('2025-03-01')->pluck('id')->all();

        expect($sebelum)->not->toContain($rule->id)
            ->and($mulai)->toContain($rule->id);
    });

    it('menerima objek Carbon sebagai tanggal tax point', function () {
        $group = TaxGroup::factory()->create();
        $rule = makeTaxRuleForTest([
            'tax_group_id' => $group->id,
            'effective_from' => '2025-07-01',
            'effective_to' => '2025-07-31',
        ]);

        $hasil = TaxRule::query()
            ->effectiveOn(Carbon::parse('2025-07-15'))
            ->pluck('id')
            ->all();

        expect($hasil)->toContain($rule->id);
    });
});
