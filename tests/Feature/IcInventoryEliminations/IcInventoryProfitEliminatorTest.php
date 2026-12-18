<?php

use App\Models\Company;
use App\Models\ConsolidationRun;
use App\Models\Currency;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\IntercompanyInventoryLotLedger;
use App\Models\Product;
use App\Models\User;
use App\Services\IcInventoryEliminations\IcInventoryProfitEliminator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('ic-inventory-eliminations');

/**
 * @param  array<string, mixed>  $attributes
 */
function icieCompany(array $attributes = []): Company
{
    return Company::factory()->create([
        'is_active' => true,
        'consolidation_method' => Company::CONSOLIDATION_FULL,
        'ownership_percentage' => '100.00',
        ...$attributes,
    ]);
}

function icieFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => 'FY-2026-icie',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function icieLot(Company $parent, Company $seller, Company $buyer, Product $product, array $overrides = []): IntercompanyInventoryLotLedger
{
    static $sequence = 0;
    $sequence++;

    return IntercompanyInventoryLotLedger::query()->create([
        'parent_company_id' => $parent->id,
        'seller_company_id' => $seller->id,
        'buyer_company_id' => $buyer->id,
        'product_id' => $product->id,
        'lot_code' => sprintf('LOT-ICIE-%04d', $sequence),
        'transfer_reference' => sprintf('TR-ICIE-%04d', $sequence),
        'transfer_date' => '2026-03-15',
        'quantity_transferred' => '100.0000',
        'quantity_on_hand' => '100.0000',
        'seller_unit_cost_functional' => '100.0000',
        'buyer_unit_cost_functional' => '150.0000',
        ...$overrides,
    ]);
}

/**
 * @param  array<int, string>  $permissions
 */
function icieUser(Company $company, array $permissions): User
{
    $user = createTestUserWithPermissions($permissions);

    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $company->id,
        'branch_id' => null,
        'department_id' => null,
        'position_id' => null,
        'is_current' => true,
    ]);

    return $user;
}

describe('IcInventoryProfitEliminator', function () {
    it('menghitung eliminasi downstream tahun berjalan Dr 51950 / Cr 11300 tanpa NCI', function () {
        $parent = icieCompany();
        $sub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '80.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $product = Product::factory()->create();
        $fiscalYear = icieFiscalYear();
        $lot = icieLot($parent, $parent, $sub, $product, [
            'transfer_date' => '2026-03-15',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        $result = app(IcInventoryProfitEliminator::class)->evaluate($parent->id, $fiscalYear, '2026-06-30');

        expect($result['total_unrealized_profit'])->toBe('5000.00')
            ->and($result['total_nci_net_income_deduction'])->toBe('0.00')
            ->and($result['total_nci_equity_deduction'])->toBe('0.00')
            ->and($result['lots'])->toHaveCount(1)
            ->and($result['lots'][0]['id'])->toBe($lot->id)
            ->and($result['lots'][0]['direction'])->toBe('downstream')
            ->and($result['lots'][0]['nci_share'])->toBe('0.00')
            ->and($result['lots'][0]['controlling_share'])->toBe('5000.00')
            ->and($result['lots'][0]['is_current_year'])->toBeTrue()
            ->and($result['eliminations'])->toHaveCount(1)
            ->and($result['eliminations'][0])->toMatchArray([
                'elimination_type' => IcInventoryProfitEliminator::ELIMINATION_TYPE,
                'source_company_id' => $parent->id,
                'target_company_id' => $sub->id,
                'debit_account_code' => '51950',
                'credit_account_code' => '11300',
                'amount' => '5000.00',
                'is_automatic' => true,
            ]);
    });

    it('menghitung upstream dan lateral multivaluta dengan kurs snapshot dan NCI', function () {
        $parent = icieCompany();
        $subA = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '80.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $subB = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '75.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $product = Product::factory()->create();
        $fiscalYear = icieFiscalYear();

        // Upstream: subA (USD, 80%) -> induk (IDR). 10 x 100 USD x 16.000 = 16.000.000 vs 10 x 1.800.000 = 18.000.000.
        $upstream = icieLot($parent, $subA, $parent, $product, [
            'lot_code' => 'LOT-UP-0001',
            'transfer_date' => '2026-04-10',
            'quantity_transferred' => '10.0000',
            'quantity_on_hand' => '10.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '1800000.0000',
        ]);

        // Lateral: subA (USD, 80%) -> subB (EUR). 2 x 100 USD x 16.000 = 3.200.000 vs 2 x 1.000 EUR x 17.500 = 35.000.000.
        $lateral = icieLot($parent, $subA, $subB, $product, [
            'lot_code' => 'LOT-LAT-0001',
            'transfer_date' => '2026-05-20',
            'quantity_transferred' => '2.0000',
            'quantity_on_hand' => '2.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '1000.0000',
        ]);

        $snapshotsList = [
            ['company_id' => $parent->id, 'closing_rate' => '1.000000'],
            ['company_id' => $subA->id, 'closing_rate' => '16000.000000'],
            ['company_id' => $subB->id, 'closing_rate' => '17500.000000'],
        ];
        $snapshotsKeyed = [
            $parent->id => ['closing_rate' => '1.000000'],
            $subA->id => ['closing_rate' => '16000.000000'],
            $subB->id => ['closing_rate' => '17500.000000'],
        ];

        $result = app(IcInventoryProfitEliminator::class)->evaluate($parent->id, $fiscalYear, '2026-06-30', $snapshotsList);

        expect($result['lots'])->toHaveCount(2)
            ->and($result['lots'][0]['id'])->toBe($upstream->id)
            ->and($result['lots'][0]['direction'])->toBe('upstream')
            ->and($result['lots'][0]['seller_cost_rep'])->toBe('16000000.00')
            ->and($result['lots'][0]['buyer_cost_rep'])->toBe('18000000.00')
            ->and($result['lots'][0]['unrealized_profit'])->toBe('2000000.00')
            ->and($result['lots'][0]['nci_share'])->toBe('400000.00')
            ->and($result['lots'][0]['controlling_share'])->toBe('1600000.00')
            ->and($result['lots'][1]['id'])->toBe($lateral->id)
            ->and($result['lots'][1]['direction'])->toBe('lateral')
            ->and($result['lots'][1]['seller_cost_rep'])->toBe('3200000.00')
            ->and($result['lots'][1]['buyer_cost_rep'])->toBe('35000000.00')
            ->and($result['lots'][1]['unrealized_profit'])->toBe('31800000.00')
            ->and($result['lots'][1]['nci_share'])->toBe('6360000.00')
            ->and($result['lots'][1]['controlling_share'])->toBe('25440000.00')
            ->and($result['total_unrealized_profit'])->toBe('33800000.00')
            ->and($result['total_nci_net_income_deduction'])->toBe('6760000.00')
            ->and($result['total_nci_equity_deduction'])->toBe('6760000.00')
            ->and($result['eliminations'])->toHaveCount(2)
            ->and($result['eliminations'][0])->toMatchArray([
                'source_company_id' => $subA->id,
                'target_company_id' => $parent->id,
                'debit_account_code' => '51950',
                'credit_account_code' => '11300',
                'amount' => '2000000.00',
            ])
            ->and($result['eliminations'][1])->toMatchArray([
                'source_company_id' => $subA->id,
                'target_company_id' => $subB->id,
                'debit_account_code' => '51950',
                'credit_account_code' => '11300',
                'amount' => '31800000.00',
            ]);

        $keyed = app(IcInventoryProfitEliminator::class)->evaluate($parent->id, $fiscalYear, '2026-06-30', $snapshotsKeyed);
        expect($keyed)->toBe($result);
    });

    it('menghasilkan eliminasi carryover tahun sebelumnya Dr 32000 + Dr 34000 / Cr 11300 tanpa NCI laba berjalan', function () {
        $parent = icieCompany();
        $sub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '80.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $product = Product::factory()->create();
        $fiscalYear = icieFiscalYear();

        $lot = icieLot($parent, $sub, $parent, $product, [
            'transfer_date' => '2025-12-15',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        $result = app(IcInventoryProfitEliminator::class)->evaluate($parent->id, $fiscalYear, '2026-06-30');

        expect($result['total_unrealized_profit'])->toBe('5000.00')
            ->and($result['total_nci_net_income_deduction'])->toBe('0.00')
            ->and($result['total_nci_equity_deduction'])->toBe('0.00')
            ->and($result['lots'])->toHaveCount(1)
            ->and($result['lots'][0]['id'])->toBe($lot->id)
            ->and($result['lots'][0]['is_prior_year'])->toBeTrue()
            ->and($result['lots'][0]['is_current_year'])->toBeFalse()
            ->and($result['lots'][0]['controlling_share'])->toBe('4000.00')
            ->and($result['lots'][0]['nci_share'])->toBe('1000.00')
            ->and($result['eliminations'])->toHaveCount(2)
            ->and($result['eliminations'][0])->toMatchArray([
                'elimination_type' => IcInventoryProfitEliminator::ELIMINATION_TYPE,
                'source_company_id' => $sub->id,
                'target_company_id' => $parent->id,
                'debit_account_code' => '32000',
                'credit_account_code' => '11300',
                'amount' => '4000.00',
                'is_automatic' => true,
            ])
            ->and($result['eliminations'][1])->toMatchArray([
                'elimination_type' => IcInventoryProfitEliminator::ELIMINATION_TYPE,
                'source_company_id' => $sub->id,
                'target_company_id' => $parent->id,
                'debit_account_code' => '34000',
                'credit_account_code' => '11300',
                'amount' => '1000.00',
                'is_automatic' => true,
            ]);
    });

    it('mengecualikan entitas non-full, menghitung sisa quantity_on_hand, dan markdown 0,00', function () {
        $parent = icieCompany();
        $fullSub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '80.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $equitySub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '30.00',
            'consolidation_method' => Company::CONSOLIDATION_EQUITY,
        ]);
        $noneSub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '20.00',
            'consolidation_method' => Company::CONSOLIDATION_NONE,
        ]);
        $product = Product::factory()->create();
        $fiscalYear = icieFiscalYear();

        // Seller di luar perimeter penuh -> dilewati.
        icieLot($parent, $equitySub, $fullSub, $product, ['lot_code' => 'LOT-SKIP-SELLER']);
        // Buyer di luar perimeter penuh -> dilewati.
        icieLot($parent, $fullSub, $noneSub, $product, ['lot_code' => 'LOT-SKIP-BUYER']);

        // Sebagian sudah terjual ke pihak eksternal: sisa 40 unit -> laba 40 x 50 = 2.000.
        $partial = icieLot($parent, $parent, $fullSub, $product, [
            'lot_code' => 'LOT-PARTIAL',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '40.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        // Markdown: biaya pembeli <= biaya penjual -> 0,00 tanpa eliminasi.
        $markdown = icieLot($parent, $parent, $fullSub, $product, [
            'lot_code' => 'LOT-MARKDOWN',
            'quantity_transferred' => '10.0000',
            'quantity_on_hand' => '10.0000',
            'seller_unit_cost_functional' => '200.0000',
            'buyer_unit_cost_functional' => '150.0000',
        ]);

        // Habis di tangan -> tidak ikut query.
        icieLot($parent, $parent, $fullSub, $product, [
            'lot_code' => 'LOT-EMPTY',
            'quantity_on_hand' => '0.0000',
        ]);

        $result = app(IcInventoryProfitEliminator::class)->evaluate($parent->id, $fiscalYear, '2026-06-30');

        expect($result['lots'])->toHaveCount(2)
            ->and(collect($result['lots'])->pluck('id')->all())->toBe([$partial->id, $markdown->id])
            ->and($result['lots'][0]['unrealized_profit'])->toBe('2000.00')
            ->and($result['lots'][1]['unrealized_profit'])->toBe('0.00')
            ->and($result['total_unrealized_profit'])->toBe('2000.00')
            ->and($result['eliminations'])->toHaveCount(1)
            ->and($result['eliminations'][0]['amount'])->toBe('2000.00');
    });
});

describe('API /api/ic-inventory-eliminations', function () {
    it('melakukan CRUD, filter, pratinjau, ULID routing, validasi domain, kunci konsolidasi, isolasi perusahaan, dan izin', function () {
        $parent = icieCompany();
        $sub = icieCompany([
            'parent_company_id' => $parent->id,
            'ownership_percentage' => '80.00',
            'consolidation_method' => Company::CONSOLIDATION_FULL,
        ]);
        $other = icieCompany();
        $product = Product::factory()->create();
        $fiscalYear = icieFiscalYear();

        $permissions = [
            'ic_inventory_elimination',
            'ic_inventory_elimination.create',
            'ic_inventory_elimination.edit',
            'ic_inventory_elimination.delete',
        ];
        $user = icieUser($parent, $permissions);
        Sanctum::actingAs($user);

        $payload = [
            'seller_company_id' => $parent->id,
            'buyer_company_id' => $sub->id,
            'product_id' => $product->id,
            'lot_code' => 'LOT-API-0001',
            'transfer_reference' => 'TR-API-0001',
            'transfer_date' => '2026-03-15',
            'quantity_transferred' => '100.0000',
            'quantity_on_hand' => '100.0000',
            'seller_unit_cost_functional' => '100.0000',
            'buyer_unit_cost_functional' => '150.0000',
            'notes' => 'Lot uji API',
        ];

        $created = postJson('/api/ic-inventory-eliminations', $payload)
            ->assertCreated()
            ->assertJsonPath('data.parent_company_id', $parent->id)
            ->assertJsonPath('data.seller_company_id', $parent->id)
            ->assertJsonPath('data.buyer_company_id', $sub->id)
            ->assertJsonPath('data.lot_code', 'LOT-API-0001')
            ->assertJsonPath('data.transfer_date', '2026-03-15')
            ->assertJsonPath('data.quantity_transferred', '100.0000')
            ->assertJsonPath('data.quantity_on_hand', '100.0000')
            ->assertJsonPath('data.seller_unit_cost_functional', '100.0000')
            ->assertJsonPath('data.buyer_unit_cost_functional', '150.0000');

        $ulid = (string) $created->json('data.ulid');
        expect($ulid)->toHaveLength(26);

        getJson("/api/ic-inventory-eliminations/{$ulid}")
            ->assertOk()
            ->assertJsonPath('data.ulid', $ulid)
            ->assertJsonPath('data.lot_code', 'LOT-API-0001');

        // Numeric fallback dinonaktifkan untuk entitas baru: id numerik bukan route key.
        getJson('/api/ic-inventory-eliminations/' . $created->json('data.id'))->assertNotFound();

        getJson("/api/ic-inventory-eliminations?seller_company_id={$parent->id}&buyer_company_id={$sub->id}&product_id={$product->id}&only_open=1")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ulid)
            ->assertJsonPath('meta.total', 1);

        putJson("/api/ic-inventory-eliminations/{$ulid}", ['quantity_on_hand' => '60.0000'])
            ->assertOk()
            ->assertJsonPath('data.quantity_on_hand', '60.0000');

        // Penjual = pembeli ditolak 422 berkode.
        postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-API-SAME', 'buyer_company_id' => $parent->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.same_company_forbidden');

        putJson("/api/ic-inventory-eliminations/{$ulid}", ['buyer_company_id' => $parent->id])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.same_company_forbidden');

        // Pratinjau eliminasi memakai perusahaan aktif.
        getJson("/api/ic-inventory-eliminations/preview?fiscal_year_id={$fiscalYear->id}&as_of_date=2026-06-30")
            ->assertOk()
            ->assertJsonPath('data.total_unrealized_profit', '3000.00')
            ->assertJsonCount(1, 'data.eliminations')
            ->assertJsonPath('data.eliminations.0.amount', '3000.00')
            ->assertJsonPath('data.eliminations.0.debit_account_code', '51950')
            ->assertJsonPath('data.eliminations.0.credit_account_code', '11300');

        // Record perusahaan lain -> 403 company.scope_forbidden, tidak bocor di daftar.
        $foreign = icieLot($other, $other, $sub, $product, ['lot_code' => 'LOT-API-FOREIGN']);
        getJson("/api/ic-inventory-eliminations/{$foreign->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        putJson("/api/ic-inventory-eliminations/{$foreign->ulid}", ['notes' => 'Ubah lintas perusahaan'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        deleteJson("/api/ic-inventory-eliminations/{$foreign->ulid}")
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        getJson('/api/ic-inventory-eliminations?per_page=100')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.ulid', $ulid);

        // Kunci run konsolidasi menolak update & delete dengan 422 berkode.
        $idr = Currency::query()->firstOrCreate(
            ['code' => 'IDR'],
            ['name' => 'Rupiah Indonesia', 'symbol' => 'Rp', 'decimal_places' => 2, 'is_base' => true, 'is_active' => true],
        );
        $run = ConsolidationRun::query()->create([
            'run_number' => 'CNS-2026-ICIE-001',
            'parent_company_id' => $parent->id,
            'fiscal_year_id' => $fiscalYear->id,
            'as_of_date' => '2026-06-30',
            'reporting_currency_id' => $idr->id,
            'status' => ConsolidationRun::STATUS_LOCKED,
            'rate_snapshots' => [],
        ]);
        IntercompanyInventoryLotLedger::query()->whereKey($created->json('data.id'))->update([
            'locked_consolidation_run_id' => $run->id,
        ]);

        putJson("/api/ic-inventory-eliminations/{$ulid}", ['notes' => 'Terkunci'])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.locked_by_consolidation');
        deleteJson("/api/ic-inventory-eliminations/{$ulid}")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'ic_inventory.locked_by_consolidation');

        // Hapus lot terbuka lain via ULID.
        $deletable = postJson('/api/ic-inventory-eliminations', [
            ...$payload,
            'lot_code' => 'LOT-API-DELETE',
            'transfer_reference' => 'TR-API-DELETE',
        ])->assertCreated();
        $deleteUlid = (string) $deletable->json('data.ulid');
        deleteJson("/api/ic-inventory-eliminations/{$deleteUlid}")->assertNoContent();
        expect(IntercompanyInventoryLotLedger::query()->where('ulid', $deleteUlid)->exists())->toBeFalse();

        // Pengguna tanpa izin ditolak 403 permission.denied.
        Sanctum::actingAs(icieUser($parent, []));
        getJson('/api/ic-inventory-eliminations')
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');

        // Punya izin baca tetapi tanpa izin create -> POST 403.
        Sanctum::actingAs(icieUser($parent, ['ic_inventory_elimination']));
        getJson('/api/ic-inventory-eliminations')->assertOk();
        postJson('/api/ic-inventory-eliminations', [...$payload, 'lot_code' => 'LOT-API-FORBIDDEN'])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'permission.denied');
    });
});
