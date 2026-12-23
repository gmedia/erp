<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\WithholdingTaxSlip;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Setiap perusahaan memakai grup dan aturan pajaknya sendiri (#1946): perusahaan baru langsung mendapat pajak bawaan, dan
 * dokumen lama yang masih merujuk pajak perusahaan lain tetap bisa disimpan ulang. Penolakan pajak perusahaan lain pada
 * dokumen baru diuji di PayloadReferenceCompanyScopeTest.
 */
uses(RefreshDatabase::class)->group('multi-entity');

const CTR_GROUPS = [
    'JASA-PPH23-PAYABLE' => ['PPH23-JASA-PAYABLE' => '21400'],
    'JASA-PPH23-PREPAID' => ['PPH23-JASA-PREPAID' => '11500'],
    'PPN-STD' => ['PPN-STD-IN' => '11400', 'PPN-STD-OUT' => '21300'],
];

/**
 * @return array<string, Account>
 */
function ctrTaxAccounts(): array
{
    $coa = CoaVersion::factory()->create([
        'status' => 'active',
        'fiscal_year_id' => FiscalYear::factory()->create([
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
        ])->id,
    ]);

    return collect(['11400', '11500', '21300', '21400'])
        ->mapWithKeys(fn (string $code): array => [$code => Account::factory()->create(['coa_version_id' => $coa->id, 'code' => $code])])
        ->all();
}

function ctrCreateCompany(string $code = 'NLM-01'): Company
{
    $ulid = postJson('/api/companies', ['code' => $code, 'name' => 'PT Nusantara Logistik Mandiri'])->assertCreated()->json('data.ulid');

    return Company::query()->where('ulid', $ulid)->sole();
}

/**
 * @return array<string, array<string, int>> kode grup => kode aturan => id akun
 */
function ctrOwnedTaxes(Company $company): array
{
    return TaxGroup::query()->where('company_id', $company->id)->with('taxRules')->orderBy('code')->get()
        ->mapWithKeys(fn (TaxGroup $group): array => [
            $group->code => $group->taxRules->where('company_id', $company->id)->sortBy('code')->pluck('account_id', 'code')->all(),
        ])
        ->all();
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->admin = createCompanyUser($this->companyA, ['company', 'company.create', 'company.delete', 'view_all_companies', 'tax_master']);
    Sanctum::actingAs($this->admin);
});

describe('perusahaan baru', function () {
    test('langsung punya grup dan aturan pajak bawaan sendiri', function () {
        $accounts = ctrTaxAccounts();
        $shared = TaxGroup::factory()->create(['code' => 'PPN-STD', 'company_id' => $this->companyA->id]);
        // Grup lama tanpa perusahaan adalah milik perusahaan default, bukan milik perusahaan yang baru dibuat.
        $legacy = TaxGroup::factory()->create(['code' => 'JASA-PPH23-PAYABLE']);
        TaxGroup::query()->whereKey($legacy->id)->update(['company_id' => null]);

        $company = ctrCreateCompany();

        expect(ctrOwnedTaxes($company))->toBe(array_map(
            fn (array $rules): array => array_map(fn (string $code): int => $accounts[$code]->id, $rules),
            CTR_GROUPS,
        ))
            ->and($shared->fresh()->company_id)->toBe($this->companyA->id)
            ->and($legacy->fresh()->company_id)->toBeNull();

        $options = getJson('/api/tax-groups?owned=1&is_active=1', ['X-Company-Id' => (string) $company->id])->assertOk()->json('data');
        expect(collect($options)->pluck('code')->all())->toBe(array_keys(CTR_GROUPS));

        // Aturan berlaku untuk dokumen hari ini.
        expect(TaxRule::query()->where('company_id', $company->id)->active()->effectiveOn(now())->count())->toBe(4);
    });

    test('memakai akun default pajak dari Pengaturan bila diisi', function () {
        $accounts = ctrTaxAccounts();
        $configured = Account::factory()->create(['coa_version_id' => $accounts['21300']->coa_version_id, 'code' => '2-1301']);
        Setting::set('tax_ppn_output_default_account_id', (string) $configured->id);

        expect(ctrOwnedTaxes(ctrCreateCompany())['PPN-STD'])->toBe([
            'PPN-STD-IN' => $accounts['11400']->id,
            'PPN-STD-OUT' => $configured->id,
        ]);
    });

    test('tetap bisa dibuat selama akun pajak belum ada, tanpa grup kosong', function () {
        expect(ctrOwnedTaxes(ctrCreateCompany()))->toBe([]);
    });

    test('yang masih kosong tetap bisa dihapus beserta pajak bawaannya', function () {
        ctrTaxAccounts();
        $company = ctrCreateCompany();

        deleteJson("/api/companies/{$company->ulid}")->assertNoContent();

        expect(TaxGroup::query()->whereIn('code', array_keys(CTR_GROUPS))->exists())->toBeFalse()
            ->and(TaxRule::query()->exists())->toBeFalse();
    });

    test('tidak bisa dihapus bila pajaknya sudah disesuaikan, ditambah, atau dipakai', function (Closure $use) {
        ctrTaxAccounts();
        $company = ctrCreateCompany();
        $use(TaxRule::query()->where('company_id', $company->id)->where('code', 'PPN-STD-OUT')->sole());

        deleteJson("/api/companies/{$company->ulid}")
            ->assertUnprocessable()->assertJsonPath('error_code', 'company.has_master_data');

        expect(array_keys(ctrOwnedTaxes($company)))->toBe(array_keys(CTR_GROUPS));
    })->with([
        'tarif diubah' => fn (TaxRule $rule) => $rule->forceFill(['rate_percent' => '12.0000', 'updated_at' => now()->addMinute()])->save(),
        'aturan ditambah' => fn (TaxRule $rule) => TaxRule::factory()->create(['company_id' => $rule->company_id, 'tax_group_id' => $rule->tax_group_id]),
        'grup dirujuk paket' => fn (TaxRule $rule) => SubscriptionPlan::factory()->create(['tax_group_id' => $rule->tax_group_id]),
        'aturan dirujuk bukti potong' => fn (TaxRule $rule) => WithholdingTaxSlip::factory()->create(['tax_rule_id' => $rule->id, 'account_id' => $rule->account_id]),
    ]);
});

describe('dokumen lama dengan pajak perusahaan lain', function () {
    beforeEach(function () {
        ctrTaxAccounts();
        $this->companyB = Company::factory()->create();
        $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id]);
        $rate = ['company_id' => $this->companyA->id, 'rate_percent' => '11.0000', 'tax_type' => 'ppn_output'];
        $this->stored = TaxRule::factory()->create($rate);
        $this->other = TaxRule::factory()->create($rate);
    });

    test('penawaran dan pesanan bisa disimpan ulang, tetapi tidak bisa pindah ke pajak perusahaan lain yang baru', function (string $path, string $model, string $permission) {
        $document = $model::factory()->create([
            'company_id' => $this->companyB->id,
            'branch_id' => $this->branchB->id,
            'customer_id' => Customer::factory()->create(['branch_id' => $this->branchB->id])->id,
        ]);
        $line = fn (TaxRule $rule): array => [
            'item_type' => 'service',
            'description' => 'Jasa pemeliharaan',
            'quantity' => '1',
            'unit_price' => '1000000',
            'tax_group_id' => $rule->tax_group_id,
            'tax_rule_id' => $rule->id,
        ];
        $document->items()->create($line($this->stored));
        $url = "/api/{$path}/{$document->ulid}";
        $taxes = fn (): array => $document->items()->get()->map->only(['tax_group_id', 'tax_rule_id', 'tax_amount'])->all();
        Sanctum::actingAs(createCompanyUser($this->companyB, [$permission, "{$permission}.edit"]));

        // Dua kali: penyimpanan pertama menghapus lalu membuat ulang semua baris.
        foreach (['Revisi 1', 'Revisi 2'] as $notes) {
            putJson($url, ['notes' => $notes, 'items' => [$line($this->stored)]])->assertOk()->assertJsonPath('data.notes', $notes);
            expect($taxes())->toBe([[
                'tax_group_id' => $this->stored->tax_group_id,
                'tax_rule_id' => $this->stored->id,
                'tax_amount' => '110000.00',
            ]]);
        }

        $before = $taxes();

        foreach ([
            $line($this->other),
            [...$line($this->stored), 'tax_group_id' => $this->other->tax_group_id],
            [...$line($this->stored), 'tax_rule_id' => $this->other->id],
        ] as $foreign) {
            putJson($url, ['items' => [$line($this->stored), $foreign]])
                ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        expect($taxes())->toBe($before);
    })->with([
        'penawaran' => ['sales-quotations', SalesQuotation::class, 'sales_quotation'],
        'pesanan' => ['sales-orders', SalesOrder::class, 'sales_order'],
    ]);

    test('paket langganan bisa disimpan ulang, tetapi tidak bisa pindah ke grup perusahaan lain yang baru', function () {
        $plan = SubscriptionPlan::factory()->create([
            'company_id' => $this->companyB->id,
            'product_id' => Product::factory()->create(['branch_id' => $this->branchB->id])->id,
            'tax_group_id' => $this->stored->tax_group_id,
        ]);
        Sanctum::actingAs(createCompanyUser($this->companyB, ['subscription_plan', 'subscription_plan.edit']));

        putJson("/api/subscription-plans/{$plan->ulid}", ['name' => 'Paket Bulanan', 'tax_group_id' => $this->stored->tax_group_id])
            ->assertOk()->assertJsonPath('data.name', 'Paket Bulanan');
        putJson("/api/subscription-plans/{$plan->ulid}", ['tax_group_id' => $this->other->tax_group_id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($plan->fresh()->tax_group_id)->toBe($this->stored->tax_group_id);
    });

    test('bukti potong bisa disimpan ulang, tetapi tidak bisa pindah ke aturan perusahaan lain yang baru', function () {
        [$stored, $other] = TaxRule::factory()->withholding()->count(2)->create(['company_id' => $this->companyA->id, 'rate_percent' => '2.0000']);
        $slip = WithholdingTaxSlip::factory()->create([
            'company_id' => $this->companyB->id,
            'branch_id' => $this->branchB->id,
            'tax_rule_id' => $stored->id,
            'account_id' => $stored->account_id,
            'rate_percent_snapshot' => $stored->rate_percent,
            'slip_date' => now()->toDateString(),
            'tax_period_month' => now()->month,
            'tax_period_year' => now()->year,
        ]);
        Sanctum::actingAs(createCompanyUser($this->companyB, ['tax_report', 'tax_report.edit']));

        putJson("/api/withholding-tax-slips/{$slip->ulid}", ['counterparty_name' => 'PT Sinar Mandiri Abadi', 'tax_rule_id' => $stored->id])
            ->assertOk()->assertJsonPath('data.counterparty_name', 'PT Sinar Mandiri Abadi');
        putJson("/api/withholding-tax-slips/{$slip->ulid}", ['tax_rule_id' => $other->id])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');

        expect($slip->fresh()->tax_rule_id)->toBe($stored->id);
    });
});
