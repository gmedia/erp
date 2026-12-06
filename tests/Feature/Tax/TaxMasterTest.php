<?php

use App\Models\Account;
use App\Models\CoaVersion;
use App\Models\Permission;
use App\Models\Setting;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Services\Tax\TaxRuleLookupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\assertDatabaseHas;

uses(RefreshDatabase::class)->group('tax-master');

/**
 * Pengguna dengan izin pajak tertentu. Setiap test membuat datanya sendiri (mandiri).
 *
 * @param  list<string>  $permissions
 */
function actingAsTaxUser(array $permissions): void
{
    Sanctum::actingAs(createTestUserWithPermissions($permissions), ['*']);
}

/**
 * Akun daun aktif di COA aktif, agar lolos postableAccountRule (bukan induk, bukan COA draft).
 */
function activeLeafAccountForTest(): Account
{
    $coaVersion = CoaVersion::factory()->create(['status' => 'active']);

    return Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'is_active' => true,
    ]);
}

/**
 * Payload aturan valid (tanggal & akun dibuat per test). Tarif hanya data uji.
 *
 * @return array<string, mixed>
 */
function validTaxRulePayload(TaxGroup $group, Account $account, array $overrides = []): array
{
    return array_merge([
        'tax_group_id' => $group->id,
        'code' => 'TR-' . strtoupper(fake()->unique()->bothify('????##')),
        'name' => 'Aturan Uji',
        'tax_type' => 'ppn_output',
        'tax_object_code' => null,
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => '1.00000000',
        'calculation_formula' => null,
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $account->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ], $overrides);
}

describe('TaxGroup CRUD via ULID', function () {
    it('membuat grup pajak dan mengembalikan 201 dengan id dan ulid terhidrasi', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);

        $response = $this->postJson('/api/tax-groups', [
            'code' => 'PPN-UJI-' . fake()->unique()->numerify('####'),
            'name' => 'Grup Uji',
            'tax_category' => 'vat',
            'description' => null,
            'is_active' => true,
        ]);

        $response->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'ulid', 'code', 'created_at', 'updated_at']]);

        // HasUlids menghasilkan ULID huruf kecil; validasi format tanpa membedakan kapitalisasi.
        expect($response->json('data.ulid'))->toMatch('/^[0-9a-z]{26}$/i');
        expect($response->json('data.id'))->toBeInt();
    });

    it('menampilkan dan mengubah grup via ulid, bukan id numerik', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create(['name' => 'Lama']);

        $this->getJson("/api/tax-groups/{$group->ulid}")->assertOk()
            ->assertJsonPath('data.ulid', $group->ulid);

        $this->putJson("/api/tax-groups/{$group->ulid}", ['name' => 'Baru'])
            ->assertOk()
            ->assertJsonPath('data.name', 'Baru');

        // ULID valid namun tidak ada di database harus 404 (bukan 200 atau 500).
        $this->getJson('/api/tax-groups/01hzzzzzzzzzzzzzzzzzzzzzzz')->assertNotFound();
    });

    it('menolak mutasi grup tanpa izin granular (403)', function () {
        actingAsTaxUser(['tax_master']);

        $this->postJson('/api/tax-groups', [
            'code' => 'PPN-X',
            'name' => 'X',
            'tax_category' => 'vat',
            'is_active' => true,
        ])->assertForbidden();
    });

    it('menghapus grup via ulid dan membersihkan entri', function () {
        actingAsTaxUser(['tax_master', 'tax_master.delete']);
        $group = TaxGroup::factory()->create();

        $this->deleteJson("/api/tax-groups/{$group->ulid}")->assertNoContent();

        expect(TaxGroup::query()->whereKey($group->id)->exists())->toBeFalse();
    });
});

describe('TaxRule CRUD via ULID', function () {
    it('memfilter daftar aturan ke withholding saat is_withholding=1', function () {
        actingAsTaxUser(['tax_master']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        $withholding = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
            'is_withholding' => true,
        ]);
        $nonWithholding = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
            'is_withholding' => false,
        ]);

        $this->getJson('/api/tax-rules?is_withholding=1')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $withholding->ulid);

        $this->getJson('/api/tax-rules?is_withholding=0')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $nonWithholding->ulid);
    });

    it('membuat aturan dan mengembalikan 201 dengan default DB terhidrasi', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'effective_from' => '2027-01-01',
        ]))->assertCreated()
            ->assertJsonStructure(['data' => ['id', 'ulid', 'consultant_approved_at']])
            ->assertJsonPath('data.consultant_approved_at', null)
            ->assertJsonPath('data.is_active', true);
    });

    it('menolak null eksplisit pada kolom NOT NULL saat store', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'rate_percent' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['rate_percent']);
    });

    it('menolak mutasi aturan tanpa izin granular (403)', function () {
        actingAsTaxUser(['tax_master']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account))
            ->assertForbidden();
    });
});

describe('Validasi tanggal efektif & anti-overlap', function () {
    it('menolak effective_to lebih awal dari effective_from saat store', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'effective_from' => '2026-06-01',
            'effective_to' => '2026-05-31',
        ]))->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
    });

    it('menolak overlap pada (tax_group_id, tax_type) saat store', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
            'is_active' => true,
        ]);

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'tax_type' => 'ppn_output',
            'effective_from' => '2026-06-01',
            'effective_to' => null,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
    });

    it('mengizinkan rentang berurutan yang tidak overlap pada grup dan jenis pajak sama', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2025-01-01',
            'effective_to' => '2025-12-31',
            'is_active' => true,
        ]);

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'tax_type' => 'ppn_output',
            'effective_from' => '2026-01-01',
        ]))->assertCreated();
    });

    it('menolak partial PUT yang membuat overlap dan mengabaikan diri sendiri', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        $existing = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-06-30',
            'is_active' => true,
        ]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-07-01',
            'effective_to' => null,
            'is_active' => true,
        ]);

        // Hanya effective_to dikirim; effective_from diambil dari model. Overlap dengan baris kedua.
        $this->putJson("/api/tax-rules/{$existing->ulid}", ['effective_to' => '2026-08-31'])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        // Mengirim ulang nilai yang sama pada diri sendiri tidak dianggap overlap.
        $this->putJson("/api/tax-rules/{$existing->ulid}", ['effective_to' => '2026-06-30'])
            ->assertOk();
    });

    it('menolak partial PUT yang membuat effective_to lebih awal dari effective_from model', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
            'effective_from' => '2026-06-01',
            'effective_to' => null,
        ]);

        $this->putJson("/api/tax-rules/{$rule->ulid}", ['effective_to' => '2026-05-01'])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_to']);
    });
});

describe('Gerbang persetujuan U6', function () {
    it('menolak approve-u6 tanpa tax_master.approve_u6 (403)', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $rule = TaxRule::factory()->create();

        $this->postJson("/api/tax-rules/{$rule->ulid}/approve-u6", [
            'consultant_approved_by_name' => 'Konsultan Uji',
            'consultant_license_ref' => 'LIC-001',
        ])->assertForbidden();

        expect($rule->fresh()->consultant_approved_at)->toBeNull();
    });

    it('mengizinkan approve-u6 dan mengisi jejak persetujuan', function () {
        actingAsTaxUser(['tax_master', 'tax_master.approve_u6']);
        $rule = TaxRule::factory()->create();

        $this->postJson("/api/tax-rules/{$rule->ulid}/approve-u6", [
            'consultant_approved_by_name' => 'Konsultan Uji',
            'consultant_license_ref' => 'LIC-001',
            'u6_verification_notes' => 'Diverifikasi.',
        ])->assertOk()
            ->assertJsonPath('data.consultant_approved_by_name', 'Konsultan Uji')
            ->assertJsonPath('data.consultant_license_ref', 'LIC-001')
            ->assertJsonPath('data.u6_verification_notes', 'Diverifikasi.');

        expect($rule->fresh()->consultant_approved_at)->not->toBeNull();
    });

    it('tidak bisa membypass U6 lewat store maupun update', function () {
        actingAsTaxUser(['tax_master', 'tax_master.create', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $created = $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'consultant_approved_at' => now()->toIso8601String(),
            'consultant_approved_by_name' => 'Penyusup',
            'consultant_license_ref' => 'LIC-X',
        ]));

        $created->assertCreated()
            ->assertJsonPath('data.consultant_approved_at', null)
            ->assertJsonPath('data.consultant_approved_by_name', null);

        $rule = TaxRule::query()->findOrFail($created->json('data.id'));

        $this->putJson("/api/tax-rules/{$rule->ulid}", [
            'name' => 'Ganti Nama',
            'consultant_approved_at' => now()->toIso8601String(),
            'consultant_license_ref' => 'LIC-Y',
        ])->assertOk()->assertJsonPath('data.consultant_approved_at', null);

        expect($rule->fresh()->consultant_license_ref)->toBeNull();
    });

    it('mereset consultant_approved_at saat rate_percent, dpp_multiplier, atau account_id berubah', function (string $field, mixed $newValue) {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $rule = TaxRule::factory()->consultantApproved()->create([
            'rate_percent' => '11.0000',
            'dpp_multiplier' => '1.00000000',
        ]);
        expect($rule->fresh()->consultant_approved_at)->not->toBeNull();

        if ($field === 'account_id') {
            $newValue = Account::factory()->create()->id;
        }

        $this->putJson("/api/tax-rules/{$rule->ulid}", [$field => $newValue])->assertOk();

        expect($rule->fresh()->consultant_approved_at)->toBeNull();
    })->with([
        'rate_percent' => ['rate_percent', '12.0000'],
        'dpp_multiplier' => ['dpp_multiplier', '0.80000000'],
        'account_id' => ['account_id', null],
    ]);

    it('tidak mereset U6 bila nilai kalkulasi dikirim ulang tanpa perubahan', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $rule = TaxRule::factory()->consultantApproved()->create(['rate_percent' => '11.0000']);

        $this->putJson("/api/tax-rules/{$rule->ulid}", ['rate_percent' => '11.0000', 'name' => 'Nama Saja'])
            ->assertOk();

        expect($rule->fresh()->consultant_approved_at)->not->toBeNull();
    });
});

describe('TaxRuleLookupService cache & invalidasi', function () {
    it('mengembalikan aturan aktif pada tanggal dari cache dan menginvalidasi atomik setelah update', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'is_active' => true,
            'rate_percent' => '11.0000',
        ]);

        $lookup = app(TaxRuleLookupService::class);
        $date = Carbon::parse('2026-03-15');

        $first = $lookup->activeRulesFor($group->id, $date, 'ppn_output');
        expect($first)->toHaveCount(1)
            ->and((string) $first->first()->rate_percent)->toBe('11.0000');

        $versionBefore = Cache::get(TaxRuleLookupService::VERSION_KEY);

        // Hit cache: tarif diubah langsung di DB tanpa observer -> masih tarif lama (bukti cache aktif).
        TaxRule::query()->whereKey($rule->id)->update(['rate_percent' => '12.0000']);
        expect((string) $lookup->activeRulesFor($group->id, $date, 'ppn_output')->first()->rate_percent)->toBe('11.0000');

        // Update lewat Eloquent memicu observer -> versi naik -> cache lama tidak terpakai lagi.
        $rule->fresh()->update(['rate_percent' => '12.0000']);

        expect(Cache::get(TaxRuleLookupService::VERSION_KEY))->toBe($versionBefore + 1);
        expect((string) $lookup->activeRulesFor($group->id, $date, 'ppn_output')->first()->rate_percent)->toBe('12.0000');
    });

    it('menaikkan versi cache setelah mutasi grup pajak lewat controller', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        Cache::forget(TaxRuleLookupService::VERSION_KEY);

        $this->putJson("/api/tax-groups/{$group->ulid}", ['name' => 'Grup Berubah'])->assertOk();

        // Cold cache (kunci belum ada) menjadi 1 setelah satu mutasi; tiap mutasi berikutnya +1.
        expect((int) Cache::get(TaxRuleLookupService::VERSION_KEY))->toBe(1);

        $this->putJson("/api/tax-groups/{$group->ulid}", ['name' => 'Grup Berubah Lagi'])->assertOk();

        expect((int) Cache::get(TaxRuleLookupService::VERSION_KEY))->toBe(2);
    });

    it('menyaring aturan nonaktif dan di luar rentang efektif', function () {
        $group = TaxGroup::factory()->create();
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'pph_23',
            'effective_from' => '2020-01-01',
            'effective_to' => '2020-12-31',
            'is_active' => true,
        ]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'pph_23',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'is_active' => false,
        ]);

        $rules = app(TaxRuleLookupService::class)->activeRulesFor($group->id, '2026-03-15', 'pph_23');

        expect($rules)->toHaveCount(0);
    });
});

describe('Input tanggal tidak valid & partial PUT', function () {
    it('mengembalikan 422 (bukan 500) untuk effective_from non-tanggal atau array', function (mixed $badValue) {
        actingAsTaxUser(['tax_master', 'tax_master.create', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        $this->postJson('/api/tax-rules', validTaxRulePayload($group, $account, [
            'effective_from' => $badValue,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);

        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
        ]);

        $this->putJson("/api/tax-rules/{$rule->ulid}", ['effective_from' => $badValue])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
    })->with([
        'string tidak valid' => ['not-a-date'],
        'array' => [['2026-01-01']],
    ]);

    it('menghapus effective_to: null lewat partial PUT yang memicu overlap menghasilkan 422', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        $bounded = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-06-30',
            'is_active' => true,
        ]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-07-01',
            'effective_to' => '2026-12-31',
            'is_active' => true,
        ]);

        $this->putJson("/api/tax-rules/{$bounded->ulid}", ['effective_to' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
    });

    it('menolak reaktivasi is_active: true yang memicu overlap (422)', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();
        $inactive = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'is_active' => false,
        ]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'ppn_output',
            'account_id' => $account->id,
            'effective_from' => '2026-03-01',
            'effective_to' => null,
            'is_active' => true,
        ]);

        $this->putJson("/api/tax-rules/{$inactive->ulid}", ['is_active' => true])
            ->assertUnprocessable()->assertJsonValidationErrors(['effective_from']);
    });
});

describe('Pembersihan U6 & invalidasi parent', function () {
    it('mereset keempat kolom U6 saat tax_object_code berubah', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $rule = TaxRule::factory()->consultantApproved()->create([
            'tax_object_code' => 'OBJ-LAMA',
            'u6_verification_notes' => 'Catatan lama.',
        ]);

        $this->putJson("/api/tax-rules/{$rule->ulid}", ['tax_object_code' => 'OBJ-BARU'])->assertOk();

        $fresh = $rule->fresh();
        expect($fresh->consultant_approved_at)->toBeNull()
            ->and($fresh->consultant_approved_by_name)->toBeNull()
            ->and($fresh->consultant_license_ref)->toBeNull()
            ->and($fresh->u6_verification_notes)->toBeNull();
    });

    it('menonaktifkan TaxGroup menginvalidasi cache dan menghentikan aturan anaknya', function () {
        actingAsTaxUser(['tax_master', 'tax_master.edit']);
        $group = TaxGroup::factory()->create(['is_active' => true]);
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'tax_type' => 'pph_22',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'is_active' => true,
        ]);

        $lookup = app(TaxRuleLookupService::class);
        $date = Carbon::parse('2026-03-15');

        // Isi cache: aturan aktif terlihat.
        expect($lookup->activeRulesFor($group->id, $date, 'pph_22'))->toHaveCount(1);

        $this->putJson("/api/tax-groups/{$group->ulid}", ['is_active' => false])->assertOk();

        expect($lookup->activeRulesFor($group->id, $date, 'pph_22'))->toHaveCount(0);
    });
});

describe('Setting akun GL default pajak', function () {
    it('mengekspos dan menyimpan keempat kunci default akun GL pajak', function () {
        actingAsTaxUser(['admin_setting', 'admin_setting.edit']);
        $output = activeLeafAccountForTest();
        $input = activeLeafAccountForTest();
        $prepaid = activeLeafAccountForTest();
        $payable = activeLeafAccountForTest();

        $this->putJson('/api/admin-settings', [
            'tax_ppn_output_default_account_id' => $output->id,
            'tax_ppn_input_default_account_id' => $input->id,
            'tax_pph_prepaid_default_account_id' => $prepaid->id,
            'tax_pph_payable_default_account_id' => $payable->id,
        ])->assertOk();

        expect(Setting::get('tax_ppn_output_default_account_id'))->toBe((string) $output->id)
            ->and(Setting::get('tax_pph_payable_default_account_id'))->toBe((string) $payable->id);

        $this->getJson('/api/admin-settings')
            ->assertOk()
            ->assertJsonPath('settings.accounting.tax_ppn_output_default_account_id', (string) $output->id)
            ->assertJsonPath('settings.accounting.tax_ppn_input_default_account_id', (string) $input->id)
            ->assertJsonPath('settings.accounting.tax_pph_prepaid_default_account_id', (string) $prepaid->id)
            ->assertJsonPath('settings.accounting.tax_pph_payable_default_account_id', (string) $payable->id);
    });

    it('menolak akun induk (bukan daun) untuk default akun GL pajak', function () {
        actingAsTaxUser(['admin_setting', 'admin_setting.edit']);
        $parent = activeLeafAccountForTest();
        Account::factory()->create([
            'coa_version_id' => $parent->coa_version_id,
            'parent_id' => $parent->id,
            'is_active' => true,
        ]);

        $this->putJson('/api/admin-settings', [
            'tax_ppn_output_default_account_id' => $parent->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['tax_ppn_output_default_account_id']);
    });
});

describe('Migrasi izin pajak', function () {
    it('down() menghapus izin anak lalu parent tanpa sisa, dan up() ulang tanpa error', function () {
        $migration = require base_path('database/migrations/2026_12_10_000004_add_tax_permissions.php');

        $migration->down();

        expect(Permission::query()->whereIn('name', [
            'tax_master', 'tax_master.create', 'tax_master.approve_u6',
            'tax_report', 'coretax_export', 'coretax_export.create',
        ])->exists())->toBeFalse();

        $migration->up();
        $migration->up(); // idempoten: menjalankan up() dua kali tidak menggandakan izin.

        assertDatabaseHas('permissions', ['name' => 'tax_master', 'parent_id' => null]);
        assertDatabaseHas('permissions', ['name' => 'tax_master.approve_u6']);
        assertDatabaseHas('permissions', ['name' => 'coretax_export.create']);
        expect(Permission::query()->where('name', 'tax_master.approve_u6')->count())->toBe(1);
    });

    it('down() tidak menghapus parent yang masih memiliki anak di luar daftar migrasi', function () {
        $migration = require base_path('database/migrations/2026_12_10_000004_add_tax_permissions.php');

        $parent = Permission::query()->where('name', 'tax_report')->firstOrFail();
        Permission::query()->create(['name' => 'tax_report.custom_extra', 'display_name' => 'Tambahan', 'parent_id' => $parent->id]);

        $migration->down();

        assertDatabaseHas('permissions', ['name' => 'tax_report', 'parent_id' => null]);
    });
});

describe('Tax Master listing (search, per_page, is_active, relasi)', function () {
    it('mencari grup pajak berdasarkan code dan name tanpa membedakan kapitalisasi', function () {
        actingAsTaxUser(['tax_master']);
        TaxGroup::factory()->create(['code' => 'SRCH-ALPHA-01', 'name' => 'Grup Alfa']);
        TaxGroup::factory()->create(['code' => 'OTHER-02', 'name' => 'Grup Beta Pencarian']);
        TaxGroup::factory()->create(['code' => 'NOMATCH-03', 'name' => 'Grup Gamma']);

        $byCode = $this->getJson('/api/tax-groups?search=srch-alpha');
        $byCode->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'SRCH-ALPHA-01');

        $byName = $this->getJson('/api/tax-groups?search=pencarian');
        $byName->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'OTHER-02');
    });

    it('membatasi per_page grup pajak dan memaksa rentang 1..100', function () {
        actingAsTaxUser(['tax_master']);
        TaxGroup::factory()->count(20)->create();

        $this->getJson('/api/tax-groups?per_page=5')->assertOk()
            ->assertJsonCount(5, 'data')
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonPath('meta.total', 20);

        $this->getJson('/api/tax-groups?per_page=500')->assertOk()
            ->assertJsonPath('meta.per_page', 100);

        $this->getJson('/api/tax-groups?per_page=0')->assertOk()
            ->assertJsonPath('meta.per_page', 1);
    });

    it('mengabaikan search array, is_active kosong, dan per_page non-numerik tanpa error', function () {
        actingAsTaxUser(['tax_master']);
        TaxGroup::factory()->create(['code' => 'GUARD-AKTIF', 'is_active' => true]);
        TaxGroup::factory()->create(['code' => 'GUARD-NONAKTIF', 'is_active' => false]);

        $this->getJson('/api/tax-groups?search[]=foo')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tax-groups?is_active=')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/tax-groups?per_page=abc')->assertOk()->assertJsonPath('meta.per_page', 15);
    });

    it('menyaring grup pajak is_active memakai nilai 1 dan 0', function () {
        actingAsTaxUser(['tax_master']);
        TaxGroup::factory()->create(['code' => 'AKTIF-A1', 'is_active' => true]);
        TaxGroup::factory()->create(['code' => 'NONAKTIF-B1', 'is_active' => false]);

        $this->getJson('/api/tax-groups?is_active=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'AKTIF-A1');

        $this->getJson('/api/tax-groups?is_active=0')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'NONAKTIF-B1');
    });

    it('mencari aturan pajak dan membatasi per_page di atas 15 record', function () {
        actingAsTaxUser(['tax_master']);
        $group = TaxGroup::factory()->create();
        $account = Account::factory()->create();

        for ($i = 1; $i <= 18; $i++) {
            TaxRule::factory()->create([
                'tax_group_id' => $group->id,
                'account_id' => $account->id,
                'code' => sprintf('PAGE-%02d', $i),
            ]);
        }
        TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
            'code' => 'FINDME-ZZ',
            'name' => 'Aturan Khusus Cari',
        ]);

        $this->getJson('/api/tax-rules?per_page=50')->assertOk()
            ->assertJsonPath('meta.total', 19)
            ->assertJsonCount(19, 'data');

        $this->getJson('/api/tax-rules?per_page=10&search=findme')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.code', 'FINDME-ZZ');
    });

    it('menyertakan objek nested tax_group dan account di respons aturan pajak', function () {
        actingAsTaxUser(['tax_master']);
        $group = TaxGroup::factory()->create(['code' => 'NEST-GRP', 'name' => 'Grup Nested']);
        $account = activeLeafAccountForTest();
        $rule = TaxRule::factory()->create([
            'tax_group_id' => $group->id,
            'account_id' => $account->id,
        ]);

        $this->getJson("/api/tax-rules/{$rule->ulid}")->assertOk()
            ->assertJsonPath('data.tax_group.id', $group->id)
            ->assertJsonPath('data.tax_group.ulid', $group->ulid)
            ->assertJsonPath('data.tax_group.code', 'NEST-GRP')
            ->assertJsonPath('data.tax_group.name', 'Grup Nested')
            ->assertJsonPath('data.account.id', $account->id)
            ->assertJsonPath('data.account.code', $account->code)
            ->assertJsonPath('data.account.name', $account->name);

        $this->getJson('/api/tax-rules')->assertOk()
            ->assertJsonPath('data.0.tax_group.ulid', $group->ulid)
            ->assertJsonPath('data.0.account.id', $account->id);
    });
});
