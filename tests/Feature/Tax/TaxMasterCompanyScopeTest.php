<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

/*
 * Tarif pajak boleh dibaca semua perusahaan karena dokumen lama bisa merujuk pajak perusahaan lain, tetapi hanya
 * perusahaan pemiliknya yang boleh mengubah, menghapus, atau menyetujuinya.
 */
uses(RefreshDatabase::class)->group('tax-master');

const TMCS_PERMISSIONS = ['tax_master', 'tax_master.create', 'tax_master.edit', 'tax_master.delete', 'tax_master.approve_u6'];

/**
 * @return array<string, mixed>
 */
function tmcsRulePayload(TaxGroup $group, string $code): array
{
    return [
        'tax_group_id' => $group->id,
        'code' => $code,
        'name' => 'PPN Keluaran',
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => '1.00000000',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => Account::factory()->create([
            'coa_version_id' => CoaVersion::factory()->create(['status' => 'active'])->id,
            'is_active' => true,
        ])->id,
        'effective_from' => '2026-01-01',
        'is_active' => true,
    ];
}

beforeEach(function () {
    $this->companyA = Company::query()->orderByDesc('is_default')->orderBy('id')->firstOrFail();
    $this->companyB = Company::factory()->create();
    $this->ruleA = TaxRule::factory()->create(['company_id' => $this->companyA->id, 'code' => 'PPN-KELUARAN']);
    $this->ruleB = TaxRule::factory()->consultantApproved()->create(['company_id' => $this->companyB->id]);
    $this->groupA = $this->ruleA->taxGroup;
    $this->groupB = $this->ruleB->taxGroup;
});

test('pajak perusahaan lain bisa dibaca tetapi tidak bisa diubah, dihapus, atau disetujui', function () {
    $before = [$this->groupB->fresh()->getAttributes(), $this->ruleB->fresh()->getAttributes()];
    $groupPath = "/api/tax-groups/{$this->groupB->ulid}";
    $rulePath = "/api/tax-rules/{$this->ruleB->ulid}";
    Sanctum::actingAs(createCompanyUser($this->companyA, TMCS_PERMISSIONS));

    expect(collect(getJson('/api/tax-groups')->assertOk()->json('data'))->pluck('id'))->toContain($this->groupA->id, $this->groupB->id)
        ->and(collect(getJson('/api/tax-rules')->assertOk()->json('data'))->pluck('id'))->toContain($this->ruleA->id, $this->ruleB->id);
    getJson($groupPath)->assertOk();
    getJson($rulePath)->assertOk();

    foreach ([
        putJson($groupPath, ['name' => 'Diubah']),
        putJson($rulePath, ['rate_percent' => '1.0000']),
        postJson("{$rulePath}/approve-u6", ['consultant_approved_by_name' => 'Budi Santoso', 'consultant_license_ref' => 'KP-0001']),
        deleteJson($rulePath),
        deleteJson($groupPath),
    ] as $response) {
        $response->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    expect([$this->groupB->fresh()?->getAttributes(), $this->ruleB->fresh()?->getAttributes()])->toBe($before);

    putJson("/api/tax-groups/{$this->groupA->ulid}", ['name' => 'PPN'])->assertOk();
    putJson("/api/tax-rules/{$this->ruleA->ulid}", ['name' => 'PPN Keluaran'])->assertOk();
});

test('grup dan aturan pajak baru disimpan di perusahaan aktif', function () {
    $create = function (string $code, array $headers = []): array {
        $group = postJson('/api/tax-groups', ['code' => $code, 'name' => 'PPN', 'tax_category' => 'vat', 'is_active' => true], $headers)
            ->assertCreated()->json('data');
        $rule = postJson('/api/tax-rules', tmcsRulePayload(TaxGroup::query()->findOrFail($group['id']), $code), $headers)
            ->assertCreated()->json('data');

        return [$group['company_id'], $rule['company_id']];
    };

    Sanctum::actingAs(createCompanyUser($this->companyB, TMCS_PERMISSIONS));
    expect($create('PPN-2026'))->toBe([$this->companyB->id, $this->companyB->id]);

    Sanctum::actingAs(createCompanyUser($this->companyA, [...TMCS_PERMISSIONS, 'view_all_companies']));
    expect($create('PPN-2027', ['X-Company-Id' => (string) $this->companyB->id]))->toBe([$this->companyB->id, $this->companyB->id]);
});

test('kode aturan pajak hanya perlu unik di dalam satu perusahaan', function () {
    Sanctum::actingAs(createCompanyUser($this->companyB, TMCS_PERMISSIONS));

    putJson("/api/tax-rules/{$this->ruleB->ulid}", ['code' => $this->ruleA->code])->assertOk();
    postJson('/api/tax-rules', tmcsRulePayload(TaxGroup::factory()->create(['company_id' => $this->companyB->id]), $this->ruleA->code))
        ->assertUnprocessable()->assertJsonValidationErrors('code');
});

test('pilihan pajak pada formulir hanya memuat milik perusahaan aktif', function () {
    $ids = fn (string $url): array => collect(getJson($url)->assertOk()->json('data'))->pluck('id')->all();

    foreach ([[$this->companyA, $this->groupA, $this->ruleA], [$this->companyB, $this->groupB, $this->ruleB]] as [$company, $group, $rule]) {
        Sanctum::actingAs(createCompanyUser($company, TMCS_PERMISSIONS));

        expect($ids('/api/tax-groups?owned=1'))->toBe([$group->id])
            ->and($ids('/api/tax-rules?owned=1'))->toBe([$rule->id]);
    }

    $this->groupB->update(['is_active' => false]);
    expect($ids('/api/tax-groups?owned=1&is_active=1'))->toBe([]);
});
