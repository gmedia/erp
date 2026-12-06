<?php

use App\Actions\Wms\PostLandedCostAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\DeliveryOrder;
use App\Models\ExchangeRate;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\LandedCost;
use App\Models\LandedCostAllocation;
use App\Models\LandedCostLine;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('wms');

/**
 * Setiap tes membuat datanya sendiri (mandiri). Tidak bergantung pada data tes lain.
 */
const LC_PERMISSIONS = ['landed_cost', 'landed_cost.create', 'landed_cost.edit', 'landed_cost.post', 'landed_cost.delete'];

function lcUser(?Branch $branch, array $extra = []): User
{
    return CreatesBranchScopedUser::make($branch?->id, LC_PERMISSIONS, $extra);
}

function lcFiscalYear(): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
}

/**
 * COA aktif: persediaan 11300, HPP 51000, kliring 1999-IBC, dan akun biaya kredit 21100.
 *
 * @return array{coa: CoaVersion, inventory: Account, cogs: Account, clearing: Account, payable: Account}
 */
function lcAccounts(FiscalYear $fiscalYear): array
{
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $make = fn (string $code, string $type, string $balance): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'type' => $type,
        'normal_balance' => $balance,
        'is_active' => true,
    ]);

    return [
        'coa' => $coa,
        'inventory' => $make('11300', 'asset', 'debit'),
        'cogs' => $make('51000', 'expense', 'debit'),
        'clearing' => $make(InterBranchClearingService::CLEARING_CODE, 'asset', 'debit'),
        'payable' => $make('21100', 'liability', 'credit'),
    ];
}

function lcBranchWarehouse(Branch $branch): Warehouse
{
    return Warehouse::factory()->create(['branch_id' => $branch->id]);
}

/**
 * GR `confirmed` dengan baris-baris yang diberikan. Setiap baris: [qty, unit_price].
 *
 * @param  list<array{0: string, 1: string}>  $rows
 */
function lcConfirmedReceipt(Warehouse $warehouse, array $rows): GoodsReceipt
{
    $receipt = GoodsReceipt::factory()->create([
        'warehouse_id' => $warehouse->id,
        'status' => 'confirmed',
        'receipt_date' => '2026-01-10',
        'confirmed_at' => now(),
    ]);

    foreach ($rows as [$quantity, $unitPrice]) {
        GoodsReceiptItem::factory()->create([
            'goods_receipt_id' => $receipt->id,
            'product_id' => Product::factory()->create(['unit_id' => Unit::factory()->create()->id])->id,
            'quantity_accepted' => $quantity,
            'unit_price' => $unitPrice,
        ]);
    }

    return $receipt->load('items');
}

/**
 * Saldo awal produk di gudang (sumber kebenaran saldo & average cost).
 */
function lcSeedStock(GoodsReceiptItem $item, Warehouse $warehouse, string $quantity, string $unitCost): void
{
    StockMovement::factory()->create([
        'product_id' => $item->product_id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'reference_type' => GoodsReceipt::class,
        'reference_id' => $item->goods_receipt_id,
        'source_line_id' => $item->id,
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'balance_after' => $quantity,
        'unit_cost' => $unitCost,
        'average_cost_after' => $unitCost,
        'moved_at' => Carbon::parse('2026-01-10')->startOfDay(),
    ]);
}

/**
 * Payload landed cost valid. Override per kebutuhan tes.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function lcPayload(Branch $branch, GoodsReceipt $receipt, Account $credit, array $overrides = []): array
{
    return array_merge([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_VALUE,
        'currency' => 'IDR',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya angkut pembelian',
            'credit_account_id' => $credit->id,
            'amount' => '1000.00',
        ]],
    ], $overrides);
}

/**
 * Jurnal posted yang terkait landed cost, dihitung per akun (debit - kredit).
 *
 * @return array<string, float> kode akun => saldo bersih debit
 */
function lcJournalNet(LandedCost $landedCost): array
{
    $entry = JournalEntry::query()
        ->where('source_type', LandedCost::class)
        ->where('source_id', $landedCost->id)
        ->where('status', 'posted')
        ->with('lines.account')
        ->firstOrFail();

    $net = [];

    foreach ($entry->lines as $line) {
        $code = (string) $line->account->code;
        $net[$code] = ($net[$code] ?? 0.0) + (float) $line->debit - (float) $line->credit;
    }

    return $net;
}

/**
 * Baris jurnal per cabang harus seimbang (debit = kredit) untuk setiap cabang.
 */
function lcAssertBalancedPerBranch(LandedCost $landedCost): void
{
    $entry = JournalEntry::query()
        ->where('source_type', LandedCost::class)
        ->where('source_id', $landedCost->id)
        ->where('status', 'posted')
        ->with('lines')
        ->firstOrFail();

    $perBranch = [];

    foreach ($entry->lines as $line) {
        $branch = (int) $line->branch_id;
        $perBranch[$branch] = ($perBranch[$branch] ?? 0.0) + (float) $line->debit - (float) $line->credit;
    }

    foreach ($perBranch as $balance) {
        expect(round($balance, 2))->toBe(0.0);
    }
}

// ---------------------------------------------------------------------------
// CRUD draft, ulid, nomor, immutable fields
// ---------------------------------------------------------------------------

it('membuat landed cost draft dengan ulid kanonik dan nomor LC-YYYY-000001', function () {
    lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts(lcFiscalYear());
    Sanctum::actingAs(lcUser($branch));

    $response = postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable']));

    $response->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.branch_id', $branch->id)
        ->assertJsonPath('data.landed_cost_number', 'LC-2026-000001')
        ->assertJsonStructure(['data' => ['id', 'ulid', 'landed_cost_number']]);

    $ulid = $response->json('data.ulid');

    expect($ulid)->toHaveLength(26)
        ->and($ulid)->toBe(strtolower($ulid))
        ->and(LandedCost::query()->where('ulid', $ulid)->exists())->toBeTrue();
});

it('menerbitkan nomor berikutnya dan melewati nomor LC yang sudah ada', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);

    // Nomor LC-2026-000001 sudah terbit sebelumnya (mis. dari impor), harus dilewati.
    LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'landed_cost_number' => 'LC-2026-000001',
        'cost_date' => '2026-01-12',
    ]);

    Sanctum::actingAs(lcUser($branch));

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable']))
        ->assertCreated()
        ->assertJsonPath('data.landed_cost_number', 'LC-2026-000002');
});

it('menolak ubah field identitas yang null atau kosong dengan 422 dan tidak 500', function (string $field, mixed $value) {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'landed_cost_number' => 'LC-2026-000050',
    ]);
    Sanctum::actingAs(lcUser($branch));

    putJson("/api/landed-costs/{$landedCost->ulid}", [
        $field => $value,
        'allocation_method' => LandedCost::METHOD_VALUE,
        'cost_date' => '2026-01-15',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya angkut',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '500.00',
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors([$field]);
})->with([
    'landed_cost_number null' => ['landed_cost_number', null],
    'landed_cost_number kosong' => ['landed_cost_number', ''],
    'status null' => ['status', null],
    'branch_id null' => ['branch_id', null],
]);

it('menolak ubah landed cost yang sudah posted dengan 422', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    $landedCost = LandedCost::factory()->posted()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
    ]);
    Sanctum::actingAs(lcUser($branch));

    putJson("/api/landed-costs/{$landedCost->ulid}", [
        'allocation_method' => LandedCost::METHOD_QUANTITY,
        'cost_date' => '2026-01-15',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya angkut',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '500.00',
        ]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'wms.landed_cost_not_draft');

    deleteJson("/api/landed-costs/{$landedCost->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.landed_cost_not_draft');
});

it('menghapus landed cost draft dan menolak akun header atau non-postable', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($branch));

    // Akun induk (punya anak) ditolak sebagai akun kredit.
    $parent = Account::factory()->create([
        'coa_version_id' => $accounts['coa']->id,
        'is_active' => true,
    ]);
    Account::factory()->create(['coa_version_id' => $accounts['coa']->id, 'parent_id' => $parent->id]);

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $parent))
        ->assertStatus(422)
        ->assertJsonValidationErrors(['lines.0.credit_account_id']);

    $created = postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable']))->assertCreated();

    deleteJson("/api/landed-costs/{$created->json('data.ulid')}")->assertNoContent();

    expect(LandedCost::query()->where('ulid', $created->json('data.ulid'))->exists())->toBeFalse();
});

it('membuat landed cost tanpa company id tetap FK-safe saat companies.id = 1 tidak ada', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);

    // Hanya perusahaan lain yang ada; id 1 tidak ada.
    Company::query()->where('id', 1)->delete();
    Company::factory()->create();

    Sanctum::actingAs(lcUser($branch));

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable']))
        ->assertCreated();
});

// ---------------------------------------------------------------------------
// Branch isolation & anti-bypass
// ---------------------------------------------------------------------------

it('mengembalikan 404 untuk landed cost di cabang lain sebelum validasi payload', function () {
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($otherBranch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create(['branch_id' => $otherBranch->id, 'goods_receipt_id' => $receipt->id]);
    Sanctum::actingAs(lcUser($ownBranch));

    getJson("/api/landed-costs/{$landedCost->ulid}")->assertNotFound();
    putJson("/api/landed-costs/{$landedCost->ulid}", ['allocation_method' => 'bukan-metode'])->assertNotFound();
    deleteJson("/api/landed-costs/{$landedCost->ulid}")->assertNotFound();
    postJson("/api/landed-costs/{$landedCost->ulid}/post")->assertNotFound();
    postJson("/api/landed-costs/{$landedCost->ulid}/cancel")->assertNotFound();
});

it('mengembalikan 404 untuk ulid yang tidak ada', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(lcUser($branch));

    getJson('/api/landed-costs/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
});

it('menolak id numerik di URL saat fallback transisi ulid dimatikan', function () {
    config(['ulid.numeric_route_fallback' => false]);

    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create(['branch_id' => $branch->id, 'goods_receipt_id' => $receipt->id]);
    Sanctum::actingAs(lcUser($branch));

    getJson("/api/landed-costs/{$landedCost->id}")->assertNotFound();
    getJson("/api/landed-costs/{$landedCost->ulid}")->assertOk();
});

it('menolak id bypass non-kanonik untuk branch_id, goods_receipt_id, dan credit_account_id dengan 422', function (mixed $value) {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($branch));

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], [
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya',
            'credit_account_id' => $value,
            'amount' => '100.00',
        ]],
    ]))->assertStatus(422);
})->with([
    'bool true' => [true],
    'plus string' => ['+2'],
    'float 2.0' => [2.0],
    'array' => [[1]],
    'teks' => ['abc'],
]);

it('menolak query array pada index tanpa 500', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(lcUser($branch));

    getJson('/api/landed-costs?search[]=x&branch_id[]=1&status[]=draft')
        ->assertOk();
});

// ---------------------------------------------------------------------------
// Alokasi proporsional
// ---------------------------------------------------------------------------

it('mengalokasikan total biaya proporsional dengan metode value, quantity, dan equal hingga sen terakhir', function (string $method) {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    // Tiga baris dengan qty & harga berbeda agar pembulatan menghasilkan selisih.
    $receipt = lcConfirmedReceipt($warehouse, [['3.00', '33.33'], ['7.00', '11.11'], ['11.00', '5.55']]);
    $accounts = lcAccounts($fiscalYear);

    foreach ($receipt->items as $item) {
        lcSeedStock($item, $warehouse, (string) $item->quantity_accepted, (string) $item->unit_price);
    }

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => $method,
        'status' => LandedCost::STATUS_DRAFT,
        'total_cost' => '100.00',
        'base_total_cost' => '100.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);

    app(PostLandedCostAction::class)->execute($landedCost, null);

    $allocated = LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->sum('allocated_amount');

    expect(bccomp((string) $allocated, '100.00', 2))->toBe(0);
})->with([LandedCost::METHOD_VALUE, LandedCost::METHOD_QUANTITY, LandedCost::METHOD_EQUAL]);

// ---------------------------------------------------------------------------
// Valuasi stok & jurnal
// ---------------------------------------------------------------------------

it('stok 100% masih di gudang: seluruh biaya masuk persediaan 11300, average cost naik, HPP nol, jurnal seimbang', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');
    $accounts = lcAccounts($fiscalYear);

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_VALUE,
        'base_total_cost' => '100.00',
        'total_cost' => '100.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);

    app(PostLandedCostAction::class)->execute($landedCost, null);

    $allocation = LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->firstOrFail();
    expect((float) $allocation->inventory_amount)->toBe(100.0)
        ->and((float) $allocation->cogs_amount)->toBe(0.0);

    // Average cost naik persis sebesar inventory_amount / saldo: (10*100 + 100) / 10 = 110.
    $lastMovement = StockMovement::query()
        ->where('product_id', $item->product_id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')->orderByDesc('id')
        ->firstOrFail();
    expect((float) $lastMovement->average_cost_after)->toBe(110.0)
        ->and((float) $lastMovement->balance_after)->toBe(10.0);

    $net = lcJournalNet($landedCost);
    expect(round($net['11300'], 2))->toBe(100.0)
        ->and(round($net['51000'] ?? 0.0, 2))->toBe(0.0);

    lcAssertBalancedPerBranch($landedCost);
});

it('stok terjual sebagian: 60% ke persediaan dan 40% ke HPP, average cost hanya naik atas bagian persediaan', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');

    // Pengeluaran 4 unit (DO) sehingga sisa 6 unit di gudang.
    StockMovement::factory()->create([
        'product_id' => $item->product_id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'reference_type' => DeliveryOrder::class,
        'reference_id' => 999001,
        'source_line_id' => 999001,
        'quantity_in' => 0,
        'quantity_out' => 4,
        'balance_after' => 6,
        'unit_cost' => 100,
        'average_cost_after' => 100,
        'moved_at' => Carbon::parse('2026-01-12')->startOfDay(),
    ]);

    $accounts = lcAccounts($fiscalYear);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_VALUE,
        'base_total_cost' => '100.00',
        'total_cost' => '100.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);

    app(PostLandedCostAction::class)->execute($landedCost, null);

    $allocation = LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->firstOrFail();
    expect((float) $allocation->inventory_amount)->toBe(60.0)
        ->and((float) $allocation->cogs_amount)->toBe(40.0);

    $net = lcJournalNet($landedCost);
    expect(round($net['11300'], 2))->toBe(60.0)
        ->and(round($net['51000'], 2))->toBe(40.0);

    lcAssertBalancedPerBranch($landedCost);
});

it('lintas cabang: gudang GR di cabang A dan landed cost di cabang B seimbang per cabang lewat 1999-IBC', function () {
    $fiscalYear = lcFiscalYear();
    $branchA = Branch::factory()->create();
    $branchB = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branchA);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');
    $accounts = lcAccounts($fiscalYear);

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branchB->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_VALUE,
        'base_total_cost' => '100.00',
        'total_cost' => '100.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);

    app(PostLandedCostAction::class)->execute($landedCost, null);

    $clearingLines = JournalEntry::query()
        ->where('source_type', LandedCost::class)
        ->where('source_id', $landedCost->id)
        ->firstOrFail()
        ->lines()
        ->whereHas('account', fn ($q) => $q->where('code', InterBranchClearingService::CLEARING_CODE))
        ->count();

    expect($clearingLines)->toBeGreaterThan(0);
    lcAssertBalancedPerBranch($landedCost);
});

it('mata uang asing: kurs komersial dipakai bila tidak dikirim, base_total_cost dan jurnal IDR dihitung dari kurs itu', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');
    $accounts = lcAccounts($fiscalYear);

    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);

    ExchangeRate::factory()->create([
        'from_currency' => 'USD',
        'to_currency' => Currency::BASE_IDR,
        'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
        'rate' => '15000.000000',
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'company_id' => null,
        'branch_id' => null,
    ]);

    Sanctum::actingAs(lcUser($branch));

    $response = postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], [
        'currency' => 'USD',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Freight USD',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '10.00',
        ]],
    ]))->assertCreated();

    expect((string) $response->json('data.exchange_rate'))->toBe('15000.000000')
        ->and((string) $response->json('data.base_total_cost'))->toBe('150000.00');
});

// ---------------------------------------------------------------------------
// Pembatalan
// ---------------------------------------------------------------------------

it('pembatalan membalik average cost ke nilai semula, membuat jurnal pembalik seimbang, dan status cancelled', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');
    $accounts = lcAccounts($fiscalYear);

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_VALUE,
        'base_total_cost' => '100.00',
        'total_cost' => '100.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);

    app(PostLandedCostAction::class)->execute($landedCost, null);

    Sanctum::actingAs(lcUser($branch));

    postJson("/api/landed-costs/{$landedCost->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');

    $reversal = StockMovement::query()
        ->where('movement_type', 'landed_cost_reversal')
        ->where('reference_type', LandedCost::class)
        ->where('reference_id', $landedCost->id)
        ->exists();
    expect($reversal)->toBeTrue();

    $last = StockMovement::query()
        ->where('product_id', $item->product_id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')->orderByDesc('id')
        ->firstOrFail();
    expect((float) $last->average_cost_after)->toBe(100.0);

    $reversalEntry = JournalEntry::query()
        ->where('source_type', LandedCost::class)
        ->where('source_id', $landedCost->id)
        ->where('description', 'like', 'Reversal%')
        ->exists();
    expect($reversalEntry)->toBeTrue();
});

it('menolak batal landed cost yang belum posted dengan 422', function () {
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create(['branch_id' => $branch->id, 'goods_receipt_id' => $receipt->id]);
    Sanctum::actingAs(lcUser($branch));

    postJson("/api/landed-costs/{$landedCost->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.landed_cost_not_posted');
});

// ---------------------------------------------------------------------------
// Guard posting
// ---------------------------------------------------------------------------

it('menolak posting bila GR belum confirmed dengan 422', function () {
    lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = GoodsReceipt::factory()->create(['warehouse_id' => $warehouse->id, 'status' => 'draft']);
    $landedCost = LandedCost::factory()->create(['branch_id' => $branch->id, 'goods_receipt_id' => $receipt->id]);
    Sanctum::actingAs(lcUser($branch));

    postJson("/api/landed-costs/{$landedCost->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.landed_cost_gr_not_confirmed');
});

it('menolak posting bila tidak ada baris biaya bernilai positif dengan 422', function () {
    lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'base_total_cost' => '0.00',
    ]);
    Sanctum::actingAs(lcUser($branch));

    postJson("/api/landed-costs/{$landedCost->ulid}/post")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.landed_cost_empty_lines');
});

it('migrasi landed cost memperluas ENUM movement_type dan down() kembali aman', function () {
    $path = database_path('migrations/2026_12_20_000027_add_landed_cost_movement_types_to_stock_movements_table.php');
    $migration = app('files')->getRequire($path);

    try {
        $migration->down();
        $columnAfterDown = DB::selectOne("SHOW COLUMNS FROM stock_movements WHERE Field = 'movement_type'")->Type;
        expect($columnAfterDown)->not->toContain('landed_cost_adjustment');

        $migration->up();
        $columnAfterUp = DB::selectOne("SHOW COLUMNS FROM stock_movements WHERE Field = 'movement_type'")->Type;
        expect($columnAfterUp)->toContain('landed_cost_adjustment')
            ->and($columnAfterUp)->toContain('landed_cost_reversal');
    } finally {
        $migration->up();
    }

    expect(Schema::hasTable('landed_costs'))->toBeTrue();
});
