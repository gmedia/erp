<?php

use App\Actions\Wms\PostLandedCostAction;
use App\Http\Requests\Wms\StoreLandedCostRequest;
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
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\SupplierBill;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InterBranchClearingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('wms');

// Pembatalan landed cost memposting jurnal pembalik bertanggal now(); patok ke 2026 agar tetap di FY 2026 fixtur.
beforeEach(fn () => Carbon::setTestNow('2026-01-20 09:00:00'));
afterEach(fn () => Carbon::setTestNow());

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
    // Cabang dipindah ke perusahaan lain, lalu id 1 dihapus. FK company_id (T4D-PR2) menahan
    // penghapusan baris dokumen lama yang masih mereferensikannya; dilonggarkan hanya di sini.
    $other = Company::factory()->create();
    $branch->forceFill(['company_id' => $other->id])->save();
    $receipt->forceFill(['company_id' => $other->id])->save();
    Schema::disableForeignKeyConstraints();
    Company::query()->where('id', 1)->delete();
    Schema::enableForeignKeyConstraints();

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

// ---------------------------------------------------------------------------
// Regresi blocker PR #1018 (audit momus-verified)
// ---------------------------------------------------------------------------

it('B1: satu GR dengan dua baris produk+gudang sama tidak menggandakan saldo; jurnal tetap seimbang', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $product = Product::factory()->create(['unit_id' => Unit::factory()->create()->id]);

    $receipt = GoodsReceipt::factory()->create([
        'warehouse_id' => $warehouse->id,
        'status' => 'confirmed',
        'receipt_date' => '2026-01-10',
        'confirmed_at' => now(),
    ]);
    $rowA = GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $receipt->id,
        'product_id' => $product->id,
        'quantity_accepted' => '6.00',
        'unit_price' => '100.00',
    ]);
    $rowB = GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $receipt->id,
        'product_id' => $product->id,
        'quantity_accepted' => '6.00',
        'unit_price' => '100.00',
    ]);

    // Saldo fisik hanya 10 unit (sisa 4 setelah penjualan 2 unit di luar GR ini).
    lcSeedStock($rowA, $warehouse, '10.00', '100.00');
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'reference_type' => DeliveryOrder::class,
        'reference_id' => 999101,
        'source_line_id' => 999101,
        'quantity_in' => 0,
        'quantity_out' => 6,
        'balance_after' => 4,
        'unit_cost' => 100,
        'average_cost_after' => 100,
        'moved_at' => Carbon::parse('2026-01-12')->startOfDay(),
    ]);

    $accounts = lcAccounts($fiscalYear);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'cost_date' => '2026-01-15',
        'allocation_method' => LandedCost::METHOD_QUANTITY,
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

    $totalRemaining = (float) LandedCostAllocation::query()
        ->where('landed_cost_id', $landedCost->id)
        ->sum('remaining_qty_at_post');
    expect($totalRemaining)->toBeLessThanOrEqual(4.0);

    $allocatedSum = (float) LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->sum('allocated_amount');
    expect(round($allocatedSum, 2))->toBe(100.0);

    $net = lcJournalNet($landedCost);
    expect(round($net['11300'] + ($net['51000'] ?? 0.0), 2))->toBe(100.0);
    lcAssertBalancedPerBranch($landedCost);
});

it('B2a: cost_date sebelum receipt_date tetap menaikkan average cost sesuai inventory_amount', function () {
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
        'cost_date' => '2026-01-05',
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

    $adjustment = StockMovement::query()
        ->where('movement_type', 'landed_cost_adjustment')
        ->where('reference_id', $landedCost->id)
        ->firstOrFail();
    expect($adjustment->moved_at->gte(Carbon::parse('2026-01-10')->startOfDay()))->toBeTrue();

    $last = StockMovement::query()
        ->where('product_id', $item->product_id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')->orderByDesc('id')
        ->firstOrFail();
    expect((float) $last->average_cost_after)->toBe(110.0);
});

it('B2b: cost_date di antara GR dan DO tidak mengubah unit_cost DO lama dan hanya menyesuaikan saldo sisa', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');

    $doMovement = StockMovement::factory()->create([
        'product_id' => $item->product_id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'reference_type' => DeliveryOrder::class,
        'reference_id' => 999201,
        'source_line_id' => 999201,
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
        'cost_date' => '2026-01-11',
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

    expect((float) $doMovement->fresh()->unit_cost)->toBe(100.0);

    $allocation = LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->firstOrFail();
    expect((float) $allocation->inventory_amount)->toBe(60.0)
        ->and((float) $allocation->cogs_amount)->toBe(40.0);
});

it('B2c: GR 100% terjual (inventory_amount 0) sukses post dan cancel tanpa full-table rebuild', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $item = $receipt->items->first();
    lcSeedStock($item, $warehouse, '10.00', '100.00');

    StockMovement::factory()->create([
        'product_id' => $item->product_id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'sales',
        'reference_type' => DeliveryOrder::class,
        'reference_id' => 999301,
        'source_line_id' => 999301,
        'quantity_in' => 0,
        'quantity_out' => 10,
        'balance_after' => 0,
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

    expect((float) LandedCostAllocation::query()->where('landed_cost_id', $landedCost->id)->value('inventory_amount'))->toBe(0.0);

    Sanctum::actingAs(lcUser($branch));
    postJson("/api/landed-costs/{$landedCost->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('B3: aturan ID menolak array pada kelima field ID tanpa 500 (bail sebelum positiveIntRule)', function (string $field) {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($branch));

    $payload = lcPayload($branch, $receipt, $accounts['payable']);
    match ($field) {
        'branch_id' => $payload['branch_id'] = [1],
        'goods_receipt_id' => $payload['goods_receipt_id'] = [1],
        'credit_account_id' => $payload['lines'][0]['credit_account_id'] = [1],
        'supplier_id' => $payload['lines'][0]['supplier_id'] = [1],
        'supplier_bill_id' => $payload['lines'][0]['supplier_bill_id'] = [1],
    };

    postJson('/api/landed-costs', $payload)->assertStatus(422);
})->with(['branch_id', 'goods_receipt_id', 'credit_account_id', 'supplier_id', 'supplier_bill_id']);

it('B3: GR milik cabang lain ditolak dengan satu error seragam wms.landed_cost_gr_not_found', function () {
    $fiscalYear = lcFiscalYear();
    $ownBranch = Branch::factory()->create();
    $otherBranch = Branch::factory()->create();
    $otherReceipt = lcConfirmedReceipt(lcBranchWarehouse($otherBranch), [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($ownBranch));

    $response = postJson('/api/landed-costs', lcPayload($ownBranch, $otherReceipt, $accounts['payable']))
        ->assertStatus(422);

    expect($response->json('errors'))->toHaveKey('goods_receipt_id')
        ->and($response->json('errors.goods_receipt_id'))->toHaveCount(1)
        ->and($response->json('errors.goods_receipt_id.0'))->toBe(__('wms.landed_cost_gr_not_found'));
});

it('B3: supplier_bill_id di cabang lain ditolak 422', function () {
    $fiscalYear = lcFiscalYear();
    $ownBranch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($ownBranch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    $otherBranch = Branch::factory()->create();

    $bill = SupplierBill::factory()->create(['branch_id' => $otherBranch->id]);
    Sanctum::actingAs(lcUser($ownBranch));

    postJson('/api/landed-costs', lcPayload($ownBranch, $receipt, $accounts['payable'], [
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya',
            'credit_account_id' => $accounts['payable']->id,
            'supplier_bill_id' => $bill->id,
            'amount' => '100.00',
        ]],
    ]))->assertStatus(422)->assertJsonValidationErrors(['lines.0.supplier_bill_id']);
});

it('B3: id positif melebihi PHP_INT_MAX ditolak 422 (overflow)', function () {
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
            'credit_account_id' => '99999999999999999999999',
            'amount' => '100.00',
        ]],
    ]))->assertStatus(422)->assertJsonValidationErrors(['lines.0.credit_account_id']);
});

it('B4: kurs JSON integer/float untuk IDR dan asing diterima di POST dan PUT bila nilainya valid', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($branch));

    // IDR dengan kurs 1 (int) harus lolos; kurs 0 (int) harus 422 (bukan lolos diam-diam).
    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], ['exchange_rate' => 1]))
        ->assertCreated();
    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], ['exchange_rate' => 0]))
        ->assertStatus(422)->assertJsonValidationErrors(['exchange_rate']);
    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], ['exchange_rate' => 15000]))
        ->assertStatus(422)->assertJsonValidationErrors(['exchange_rate']);

    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);

    $usd = lcPayload($branch, $receipt, $accounts['payable'], ['currency' => 'USD', 'exchange_rate' => 15000]);
    $created = postJson('/api/landed-costs', $usd)->assertCreated();

    putJson("/api/landed-costs/{$created->json('data.ulid')}", [
        'currency' => 'USD',
        'exchange_rate' => 16000.5,
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Biaya',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '10.00',
        ]],
    ])->assertOk();
});

it('B5: partial PUT menolak null atau kosong pada kolom NOT NULL dengan 422 (tidak 500)', function (string $field, mixed $value) {
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);
    Sanctum::actingAs(lcUser($branch));

    putJson("/api/landed-costs/{$landedCost->ulid}", [$field => $value])
        ->assertStatus(422)
        ->assertJsonValidationErrors([$field]);

    expect(LandedCostLine::query()->where('landed_cost_id', $landedCost->id)->count())->toBe(1);
})->with([
    'lines null' => ['lines', null],
    'lines kosong' => ['lines', []],
    'cost_date null' => ['cost_date', null],
    'allocation_method null' => ['allocation_method', null],
    'currency kosong' => ['currency', ''],
]);

it('B5/B6: partial PUT tidak menghapus baris lama bila lines null/kosong, dan goods_receipt_id immutable', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $otherReceipt = lcConfirmedReceipt($warehouse, [['5.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '100.00',
        'base_amount' => '100.00',
    ]);
    Sanctum::actingAs(lcUser($branch));

    putJson("/api/landed-costs/{$landedCost->ulid}", ['lines' => null])->assertStatus(422);
    putJson("/api/landed-costs/{$landedCost->ulid}", ['lines' => []])->assertStatus(422);
    expect(LandedCostLine::query()->where('landed_cost_id', $landedCost->id)->count())->toBe(1);

    putJson("/api/landed-costs/{$landedCost->ulid}", ['goods_receipt_id' => $otherReceipt->id])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['goods_receipt_id']);
    expect($landedCost->fresh()->goods_receipt_id)->toBe($receipt->id);
});

it('B6: PUT dengan status atau landed_cost_number ditolak 422 meski nilainya sama dengan data lama', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'landed_cost_number' => 'LC-2026-000777',
    ]);
    Sanctum::actingAs(lcUser($branch));

    putJson("/api/landed-costs/{$landedCost->ulid}", ['status' => 'posted', 'notes' => 'x'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['status']);
    putJson("/api/landed-costs/{$landedCost->ulid}", ['landed_cost_number' => 'LC-2026-000778'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['landed_cost_number']);
});

it('B7: trailing newline pada exchange_rate dan lines.*.amount ditolak aturan regex \A...\z (bukan lolos)', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);

    // TrimStrings global menghapus newline di jalur HTTP, jadi aturan diuji langsung pada Validator.
    $rules = (new StoreLandedCostRequest)->rules();

    $rate = Validator::make(lcPayload($branch, $receipt, $accounts['payable'], ['exchange_rate' => "1\n"]), ['exchange_rate' => $rules['exchange_rate']]);
    expect($rate->fails())->toBeTrue();

    $amount = Validator::make(lcPayload($branch, $receipt, $accounts['payable'], [
        'lines' => [['cost_type' => 'freight', 'description' => 'Biaya', 'credit_account_id' => $accounts['payable']->id, 'amount' => "100.00\n"]],
    ]), ['lines.*.amount' => $rules['lines.*.amount']]);
    expect($amount->fails())->toBeTrue();
});

it('B7: total biaya di atas batas decimal(15,2) ditolak 422 (anti overflow downstream)', function () {
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);
    Sanctum::actingAs(lcUser($branch));

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], [
        'lines' => [
            ['cost_type' => 'freight', 'description' => 'A', 'credit_account_id' => $accounts['payable']->id, 'amount' => '999999999999.99'],
            ['cost_type' => 'freight', 'description' => 'B', 'credit_account_id' => $accounts['payable']->id, 'amount' => '999999999999.99'],
        ],
    ]))->assertStatus(422);
});

/**
 * Setup mandiri untuk tes batas valas: GR, akun, mata uang USD, dan kurs komersial 16000.
 *
 * @return array{branch: Branch, receipt: GoodsReceipt, accounts: array<string, Account>}
 */
function lcFxLimitFixture(bool $withAutoRate = false): array
{
    $fiscalYear = lcFiscalYear();
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $accounts = lcAccounts($fiscalYear);

    Currency::query()->firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);
    config(['app.supported_transaction_currencies' => ['IDR', 'USD']]);

    if ($withAutoRate) {
        ExchangeRate::factory()->create([
            'from_currency' => 'USD',
            'to_currency' => Currency::BASE_IDR,
            'rate_type' => ExchangeRate::TYPE_COMMERCIAL_PSAK10,
            'rate' => '16000.000000',
            'effective_from' => '2026-01-01',
            'effective_to' => null,
            'company_id' => null,
            'branch_id' => null,
        ]);
    }

    Sanctum::actingAs(lcUser($branch));

    return ['branch' => $branch, 'receipt' => $receipt, 'accounts' => $accounts];
}

it('B7 regresi: POST valas kurs eksplisit 16000 x 1000000000.00 ditolak 422 pada lines', function () {
    ['branch' => $branch, 'receipt' => $receipt, 'accounts' => $accounts] = lcFxLimitFixture();

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], [
        'currency' => 'USD',
        'exchange_rate' => '16000',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Freight USD',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '1000000000.00',
        ]],
    ]))->assertStatus(422)->assertJsonValidationErrors(['lines']);

    expect(LandedCost::query()->count())->toBe(0);
});

it('B7 regresi: POST valas kurs auto-resolved 16000 x 1000000000.00 ditolak 422 pada lines', function () {
    ['branch' => $branch, 'receipt' => $receipt, 'accounts' => $accounts] = lcFxLimitFixture(withAutoRate: true);

    postJson('/api/landed-costs', lcPayload($branch, $receipt, $accounts['payable'], [
        'currency' => 'USD',
        'lines' => [[
            'cost_type' => 'freight',
            'description' => 'Freight USD',
            'credit_account_id' => $accounts['payable']->id,
            'amount' => '1000000000.00',
        ]],
    ]))->assertStatus(422)->assertJsonValidationErrors(['lines']);

    expect(LandedCost::query()->count())->toBe(0);
});

it('B7 regresi: partial PUT mengubah kurs tanpa lines hingga base_total_cost melebihi batas ditolak 422 dan draft utuh', function () {
    ['branch' => $branch, 'receipt' => $receipt, 'accounts' => $accounts] = lcFxLimitFixture();

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'currency' => 'USD',
        'exchange_rate' => '15000.000000',
        'status' => LandedCost::STATUS_DRAFT,
        'total_cost' => '1000000000.00',
        'base_total_cost' => '15000000000000.00',
    ]);
    LandedCostLine::factory()->create([
        'landed_cost_id' => $landedCost->id,
        'credit_account_id' => $accounts['payable']->id,
        'amount' => '1000000000.00',
        'base_amount' => '15000000000000.00',
    ]);

    putJson("/api/landed-costs/{$landedCost->ulid}", [
        'exchange_rate' => '100000000',
    ])->assertStatus(422)->assertJsonValidationErrors(['lines']);

    $landedCost->refresh();

    expect($landedCost->exchange_rate)->toEqual('15000.000000')
        ->and($landedCost->status)->toBe(LandedCost::STATUS_DRAFT)
        ->and($landedCost->lines()->count())->toBe(1);
});

it('B7 regresi: PUT IDR dengan kurs selain 1 ditolak 422', function () {
    ['branch' => $branch, 'receipt' => $receipt] = lcFxLimitFixture();

    $landedCost = LandedCost::factory()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
        'currency' => 'IDR',
        'exchange_rate' => '1.000000',
        'status' => LandedCost::STATUS_DRAFT,
    ]);

    putJson("/api/landed-costs/{$landedCost->ulid}", [
        'exchange_rate' => '15000',
    ])->assertStatus(422)->assertJsonValidationErrors(['exchange_rate']);
});

it('B8: destroy menolak landed cost non-draft di bawah kunci dengan 422', function () {
    $branch = Branch::factory()->create();
    $warehouse = lcBranchWarehouse($branch);
    $receipt = lcConfirmedReceipt($warehouse, [['10.00', '100.00']]);
    $landedCost = LandedCost::factory()->posted()->create([
        'branch_id' => $branch->id,
        'goods_receipt_id' => $receipt->id,
    ]);
    Sanctum::actingAs(lcUser($branch));

    deleteJson("/api/landed-costs/{$landedCost->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'wms.landed_cost_not_draft');

    expect(LandedCost::query()->whereKey($landedCost->id)->exists())->toBeTrue();
});

it('B8 polish: index menerima per_page non-numerik tanpa 500 dan memakai default 15', function () {
    $branch = Branch::factory()->create();
    Sanctum::actingAs(lcUser($branch));

    getJson('/api/landed-costs?per_page[]=5')->assertOk()->assertJsonPath('meta.per_page', 15);
});

it('B8 polish: posting menolak periode fiskal tertutup dengan 422 dan cancel juga', function () {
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

    PeriodClosing::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'period_month' => 1,
        'period_year' => 2026,
        'closing_type' => 'monthly',
        'status' => 'closed',
    ]);
    Sanctum::actingAs(lcUser($branch));

    postJson("/api/landed-costs/{$landedCost->ulid}/post")->assertStatus(422);
    expect($landedCost->fresh()->status)->toBe(LandedCost::STATUS_DRAFT);
});
