<?php

use App\Models\Account;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\Department;
use App\Models\DocumentLotAllocation;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderItem;
use App\Models\ProductLot;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('manufacturing');

const POSTING_PERMISSIONS = [
    'production_order', 'production_order.consume', 'production_order.complete', 'production_order.reverse',
];

/**
 * Dunia uji mandiri: COA aktif + akun manufaktur + setting GL, cabang, gudang sumber/tujuan, aktor ber-izin.
 *
 * @return array{branch: Branch, user: User, source: Warehouse, target: Warehouse, accounts: array<string, Account>, department: Department}
 */
function postingWorld(array $permissions = POSTING_PERMISSIONS): array
{
    $coa = createAccountingControlFixture();
    $accounts = ['11300' => Account::query()->where('coa_version_id', $coa->id)->where('code', '11300')->firstOrFail()];

    $definitions = [
        '11320' => ['Work in Process Inventory', 'asset', 'debit', 'manufacturing_wip_account_id'],
        '51100' => ['Manufacturing Overhead Applied', 'expense', 'debit', 'manufacturing_overhead_applied_account_id'],
        '51200' => ['Production Cost Variance', 'expense', 'debit', 'manufacturing_variance_account_id'],
    ];

    foreach ($definitions as $code => [$name, $type, $normal, $setting]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id, 'code' => $code, 'name' => $name, 'type' => $type, 'normal_balance' => $normal, 'is_active' => true,
        ]);
        Setting::set($setting, (string) $accounts[$code]->id);
    }

    $branch = Branch::factory()->create();
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $branch->company_id,
        'branch_id' => $branch->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return [
        'branch' => $branch,
        'user' => $user,
        'source' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'target' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'accounts' => $accounts,
        'department' => Department::factory()->create(),
    ];
}

/**
 * Saldo awal stok (movement masuk bertanggal kemarin) lalu rebuild saldo + rata-rata biaya.
 */
function postingStock(Product $product, Warehouse $warehouse, string $quantity, string $unitCost): void
{
    StockMovement::factory()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'adjustment_in',
        'quantity_in' => $quantity,
        'quantity_out' => 0,
        'unit_cost' => $unitCost,
        'moved_at' => now()->subDay()->startOfDay(),
        'reference_type' => null,
        'reference_id' => null,
        'source_line_id' => null,
    ]);

    app(StockPostingService::class)->rebuildBalances([[$product->id, $warehouse->id]]);
}

function postingBalance(Product $product, Warehouse $warehouse): string
{
    return bcadd((string) StockMovement::query()
        ->where('product_id', $product->id)
        ->where('warehouse_id', $warehouse->id)
        ->orderByDesc('moved_at')->orderByDesc('id')
        ->value('balance_after'), '0', 2);
}

/**
 * Perintah produksi berstatus released dengan satu/lebih baris material [product, planned qty].
 *
 * @param  list<array{0: Product, 1: string}>  $materials
 * @param  array<string, mixed>  $overrides
 */
function postingOrder(array $world, array $materials, array $overrides = []): ProductionOrder
{
    $order = ProductionOrder::factory()->create([
        'product_id' => Product::factory()->create(['type' => 'finished_good'])->id,
        'branch_id' => $world['branch']->id,
        'company_id' => $world['branch']->company_id,
        'source_warehouse_id' => $world['source']->id,
        'target_warehouse_id' => $world['target']->id,
        'department_id' => $world['department']->id,
        'status' => 'released',
        'quantity' => '10',
        'created_by' => $world['user']->id,
        'actual_start_date' => null,
        'actual_end_date' => null,
        'total_cost' => 0,
        'material_cost' => 0,
        ...$overrides,
    ]);

    foreach ($materials as [$product, $planned]) {
        ProductionOrderItem::factory()->create([
            'production_order_id' => $order->id,
            'product_id' => $product->id,
            'quantity_planned' => $planned,
            'quantity_used' => 0,
            'unit_cost' => 0,
            'cost' => 0,
            'warehouse_id' => null,
        ]);
    }

    return $order;
}

/**
 * @return array{debit: string, credit: string}
 */
function postingJournalTotals(int $journalEntryId): array
{
    $lines = JournalEntry::query()->findOrFail($journalEntryId)->lines;

    return [
        'debit' => $lines->reduce(fn (string $c, $l): string => bcadd($c, (string) $l->debit, 2), '0.00'),
        'credit' => $lines->reduce(fn (string $c, $l): string => bcadd($c, (string) $l->credit, 2), '0.00'),
    ];
}

/**
 * Saldo bersih (debit - credit) akun pada seluruh jurnal sumber order.
 */
function postingAccountNet(ProductionOrder $order, Account $account): string
{
    $net = '0.00';

    foreach (JournalEntry::query()->where('source_type', ProductionOrder::class)->where('source_id', $order->id)->with('lines')->get() as $journal) {
        foreach ($journal->lines->where('account_id', $account->id) as $line) {
            $net = bcsub(bcadd($net, (string) $line->debit, 2), (string) $line->credit, 2);
        }
    }

    return $net;
}

function postingMaterial(string $cost = '100.00'): Product
{
    return Product::factory()->create(['type' => 'raw_material', 'cost' => $cost, 'tracking_mode' => 'none']);
}

describe('Issue material (released -> in_progress)', function () {
    test('mengonsumsi stok, mengisi biaya baris dari moving average, dan memposting WIP DR 11320 / CR 11300', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();

        $response = postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        $order->refresh();
        $item = $order->items()->firstOrFail();
        $movement = StockMovement::query()->where('movement_type', 'production_consume')->firstOrFail();

        expect($response->json('data.status'))->toBe('in_progress')
            ->and($order->status)->toBe('in_progress')
            ->and($order->actual_start_date->toDateString())->toBe($today)
            ->and(postingBalance($material, $world['source']))->toBe('40.00')
            ->and((string) $movement->quantity_out)->toBe('10.00')
            ->and((string) $item->quantity_used)->toBe('10.0000')
            ->and((string) $item->unit_cost)->toBe('100.00')
            ->and((string) $item->cost)->toBe('1000.00')
            ->and($item->stock_movement_id)->toBe($movement->id)
            ->and((string) $order->material_cost)->toBe('1000.00')
            ->and($order->wip_journal_entry_id)->not->toBeNull()
            ->and(postingJournalTotals($order->wip_journal_entry_id))->toBe(['debit' => '1000.00', 'credit' => '1000.00'])
            ->and(postingAccountNet($order, $world['accounts']['11320']))->toBe('1000.00')
            ->and(postingAccountNet($order, $world['accounts']['11300']))->toBe('-1000.00');
    });

    test('override kuantitas terpakai per baris dihormati', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $item = $order->items()->firstOrFail();

        postJson("/api/production-orders/{$order->ulid}/issue", [
            'issue_date' => now()->toDateString(),
            'items' => [['id' => $item->id, 'quantity_used' => '4']],
        ])->assertOk();

        expect((string) $order->refresh()->material_cost)->toBe('400.00')
            ->and(postingBalance($material, $world['source']))->toBe('46.00');
    });

    test('stok kurang ditolak 422 dan tidak menulis apa pun', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '3', '100.00');
        $order = postingOrder($world, [[$material, '10']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertStatus(422);

        expect($order->refresh()->status)->toBe('released')
            ->and(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(0)
            ->and(JournalEntry::query()->where('source_type', ProductionOrder::class)->count())->toBe(0);
    });

    test('status selain released ditolak 422', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');

        foreach (['draft', 'in_progress', 'completed', 'cancelled'] as $status) {
            $order = postingOrder($world, [[$material, '1']], ['status' => $status]);

            postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])
                ->assertStatus(422)
                ->assertJsonPath('error_code', 'manufacturing.production_order_not_released');
        }
    });

    test('akun WIP tidak terkonfigurasi gagal tertutup dan membatalkan konsumsi stok', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        Setting::set('manufacturing_wip_account_id', '999999');

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'accounting.gl_setting_not_configured');

        expect($order->refresh()->status)->toBe('released')
            ->and(postingBalance($material, $world['source']))->toBe('50.00')
            ->and(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(0);
    });

    test('validasi input: tanggal wajib, angka ilmiah ditolak, baris asing ditolak', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $other = postingOrder($world, [[$material, '1']]);
        $foreignItem = $other->items()->firstOrFail();
        $item = $order->items()->firstOrFail();

        postJson("/api/production-orders/{$order->ulid}/issue", [])->assertStatus(422)->assertJsonValidationErrors('issue_date');
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => ['x']])->assertStatus(422);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString(), 'items' => [['id' => $item->id, 'quantity_used' => '1e5']]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.quantity_used');
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString(), 'items' => [['id' => $foreignItem->id]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.id');
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString(), 'items' => 'x'])->assertStatus(422);
    });
});

describe('Complete (in_progress -> completed)', function () {
    /**
     * Order sudah di-issue: material 10 x 100 = 1000.
     */
    function postingIssuedOrder(array $world, ?Product $material = null): ProductionOrder
    {
        $material ??= postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        return $order->refresh();
    }

    test('output barang jadi pada biaya aktual dan jurnal DR 11300 / CR 11320 / CR 51100 seimbang tanpa varians', function () {
        $world = postingWorld();
        $order = postingIssuedOrder($world);

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => '10',
            'quantity_scrapped' => '1',
            'overhead_cost' => '500.00',
        ])->assertOk()->assertJsonPath('data.status', 'completed');

        $order->refresh();
        $output = StockMovement::query()->where('movement_type', 'production_output')->firstOrFail();

        expect((string) $output->quantity_in)->toBe('10.00')
            ->and((int) $output->warehouse_id)->toBe($world['target']->id)
            ->and((string) $output->unit_cost)->toBe('150.00')
            ->and(postingBalance($order->product, $world['target']))->toBe('10.00')
            ->and((string) $order->quantity_completed)->toBe('10.0000')
            ->and((string) $order->quantity_scrapped)->toBe('1.0000')
            ->and((string) $order->overhead_cost)->toBe('500.00')
            ->and((string) $order->variance_cost)->toBe('0.00')
            ->and((string) $order->total_cost)->toBe('1500.00')
            ->and($order->actual_end_date->toDateString())->toBe(now()->toDateString())
            ->and(postingJournalTotals($order->completion_journal_entry_id))->toBe(['debit' => '1500.00', 'credit' => '1500.00'])
            ->and(postingAccountNet($order, $world['accounts']['11320']))->toBe('0.00')
            ->and(postingAccountNet($order, $world['accounts']['51100']))->toBe('-500.00')
            ->and(postingAccountNet($order, $world['accounts']['51200']))->toBe('0.00');
    });

    test('varians pembulatan: kurang nilai FG menjadi CR 51200, lebih menjadi DR 51200, DR tetap sama dengan CR', function (string $quantity, string $expectedVariance, string $expectedNet) {
        $world = postingWorld();
        $order = postingIssuedOrder($world);

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => $quantity,
            'overhead_cost' => '250.00',
        ])->assertOk();

        $order->refresh();
        $totals = postingJournalTotals($order->completion_journal_entry_id);

        expect((string) $order->variance_cost)->toBe($expectedVariance)
            ->and($totals['debit'])->toBe($totals['credit'])
            ->and(postingAccountNet($order, $world['accounts']['51200']))->toBe($expectedNet)
            ->and((string) $order->total_cost)->toBe('1250.00');
    })->with([
        'FG lebih besar (3 x 416.67)' => ['3', '-0.01', '-0.01'],
        'FG lebih kecil (7 x 178.57)' => ['7', '0.01', '0.01'],
    ]);

    test('departemen order hanya melekat pada baris beban 51100/51200, tidak pada neraca 11300/11320', function () {
        $world = postingWorld();
        $order = postingIssuedOrder($world);

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => '3',
            'overhead_cost' => '250.00',
        ])->assertOk();

        $order->refresh();
        $journals = JournalEntry::query()->whereIn('id', [$order->wip_journal_entry_id, $order->completion_journal_entry_id])->with('lines.account')->get();

        foreach ($journals->flatMap->lines as $line) {
            if (in_array($line->account->code, ['51100', '51200'], true)) {
                expect($line->department_id)->toBe($world['department']->id);
            } else {
                expect($line->department_id)->toBeNull();
            }
        }

        expect($journals->flatMap->lines->pluck('account.code')->unique()->values()->all())->toContain('51100', '51200', '11300', '11320');
    });

    test('overhead default dari versi BOM: standard_overhead_cost x kuantitas / standard_batch_size', function () {
        $world = postingWorld();
        $header = BomHeader::factory()->create(['finished_product_id' => Product::factory()->create(['type' => 'finished_good'])->id]);
        $version = BomVersion::factory()->create([
            'bom_header_id' => $header->id, 'version_number' => 1, 'status' => 'active',
            'standard_batch_size' => '4', 'standard_overhead_cost' => '100.00',
        ]);
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']], ['bom_version_id' => $version->id, 'quantity' => '10']);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => '10',
        ])->assertOk();

        expect((string) $order->refresh()->overhead_cost)->toBe('250.00')
            ->and((string) $order->total_cost)->toBe('1250.00');
    });

    test('status bukan in_progress, kuantitas nol, dan tanggal sebelum mulai ditolak 422', function () {
        $world = postingWorld();
        $released = postingOrder($world, [[postingMaterial(), '1']]);

        postJson("/api/production-orders/{$released->ulid}/complete", ['completion_date' => now()->toDateString(), 'quantity_completed' => '1'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_in_progress');

        $order = postingIssuedOrder($world);

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => now()->toDateString(), 'quantity_completed' => '0'])
            ->assertStatus(422)->assertJsonValidationErrors('quantity_completed');
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => now()->toDateString(), 'quantity_completed' => '0.001'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_invalid_output');
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => now()->subDays(3)->toDateString(), 'quantity_completed' => '1'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_date_before_start');

        expect($order->refresh()->status)->toBe('in_progress');
    });

    test('tanpa gudang tujuan ditolak 422 dan seluruh penyelesaian dibatalkan', function () {
        $world = postingWorld();
        $order = postingIssuedOrder($world);
        $order->forceFill(['target_warehouse_id' => null])->save();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => now()->toDateString(), 'quantity_completed' => '1'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_no_target_warehouse');

        expect(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0);
    });
});

describe('Lot WMS polimorfik', function () {
    test('lot material dipilih manual lewat product_lot_id (document_lot_allocations production_order_items)', function () {
        $world = postingWorld();
        $material = Product::factory()->create(['type' => 'raw_material', 'tracking_mode' => Product::TRACKING_LOT, 'cost' => '100.00']);
        postingStock($material, $world['source'], '30', '100.00');
        $lotAttributes = ['branch_id' => $world['branch']->id, 'company_id' => $world['branch']->company_id, 'product_id' => $material->id, 'warehouse_id' => $world['source']->id, 'qty_reserved' => 0, 'unit_cost' => '100.00', 'status' => ProductLot::STATUS_ACTIVE, 'expiry_date' => now()->addYear()->toDateString()];
        $lotA = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-A', 'qty_on_hand' => '15']);
        $lotB = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-B', 'qty_on_hand' => '15']);
        $order = postingOrder($world, [[$material, '10']]);
        $item = $order->items()->firstOrFail();

        postJson("/api/production-orders/{$order->ulid}/issue", [
            'issue_date' => now()->toDateString(),
            'items' => [['id' => $item->id, 'product_lot_id' => $lotB->id]],
        ])->assertOk();

        $allocation = DocumentLotAllocation::query()->where('document_item_type', 'production_order_items')->where('document_item_id', $item->id)->firstOrFail();

        expect($allocation->product_lot_id)->toBe($lotB->id)
            ->and((string) $lotB->refresh()->qty_on_hand)->toBe('5.00')
            ->and((string) $lotA->refresh()->qty_on_hand)->toBe('15.00');
    });

    test('tanpa lot manual: picking otomatis FIFO mengambil lot tertua', function () {
        $world = postingWorld();
        $material = Product::factory()->create(['type' => 'raw_material', 'tracking_mode' => Product::TRACKING_LOT, 'picking_strategy' => Product::PICKING_FIFO, 'cost' => '100.00']);
        postingStock($material, $world['source'], '30', '100.00');
        $lotAttributes = ['branch_id' => $world['branch']->id, 'company_id' => $world['branch']->company_id, 'product_id' => $material->id, 'warehouse_id' => $world['source']->id, 'qty_reserved' => 0, 'unit_cost' => '100.00', 'status' => ProductLot::STATUS_ACTIVE];
        $newer = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-NEW', 'qty_on_hand' => '15']);
        $older = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-OLD', 'qty_on_hand' => '15']);
        $newer->forceFill(['created_at' => now()->subDays(1)])->saveQuietly();
        $older->forceFill(['created_at' => now()->subDays(10)])->saveQuietly();
        $order = postingOrder($world, [[$material, '10']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        expect((string) $older->refresh()->qty_on_hand)->toBe('5.00')
            ->and((string) $newer->refresh()->qty_on_hand)->toBe('15.00');
    });

    test('picking otomatis FEFO mengambil lot dengan kedaluwarsa terdekat', function () {
        $world = postingWorld();
        $material = Product::factory()->create(['type' => 'raw_material', 'tracking_mode' => Product::TRACKING_LOT, 'picking_strategy' => Product::PICKING_FEFO, 'cost' => '100.00']);
        postingStock($material, $world['source'], '30', '100.00');
        $lotAttributes = ['branch_id' => $world['branch']->id, 'company_id' => $world['branch']->company_id, 'product_id' => $material->id, 'warehouse_id' => $world['source']->id, 'qty_reserved' => 0, 'unit_cost' => '100.00', 'status' => ProductLot::STATUS_ACTIVE];
        $late = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-LATE', 'qty_on_hand' => '15', 'expiry_date' => now()->addYear()->toDateString()]);
        $soon = ProductLot::query()->create([...$lotAttributes, 'lot_number' => 'LOT-SOON', 'qty_on_hand' => '15', 'expiry_date' => now()->addMonths(2)->toDateString()]);
        $order = postingOrder($world, [[$material, '10']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        expect((string) $soon->refresh()->qty_on_hand)->toBe('5.00')
            ->and((string) $late->refresh()->qty_on_hand)->toBe('15.00');
    });

    test('output produk ber-lot membuat lot masuk lewat document_lot_allocations production_orders dan reversal menariknya kembali', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $finished = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => Product::TRACKING_LOT]);
        $order = postingOrder($world, [[$material, '10']], ['product_id' => $finished->id]);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => '10',
            'overhead_cost' => '0.00',
            'inbound_lot' => ['lot_number' => 'FG-2026-0001', 'expiry_date' => now()->addYear()->toDateString()],
        ])->assertOk();

        $lot = ProductLot::query()->where('product_id', $finished->id)->where('lot_number', 'FG-2026-0001')->firstOrFail();

        expect((string) $lot->qty_on_hand)->toBe('10.00')
            ->and((int) $lot->warehouse_id)->toBe($world['target']->id)
            ->and(DocumentLotAllocation::query()->where('document_item_type', 'production_orders')->where('document_item_id', $order->id)->count())->toBe(1);

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => now()->toDateString(), 'reason' => 'Salah input'])->assertOk();

        expect((string) $lot->refresh()->qty_on_hand)->toBe('0.00');
    });

    test('produk jadi ber-lot tanpa data lot ditolak 422 dan penyelesaian dibatalkan', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $finished = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => Product::TRACKING_LOT]);
        $order = postingOrder($world, [[$material, '10']], ['product_id' => $finished->id]);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => now()->toDateString(), 'quantity_completed' => '10'])
            ->assertStatus(422);

        expect($order->refresh()->status)->toBe('in_progress')
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0);
    });
});

describe('Reverse (in_progress/completed -> cancelled)', function () {
    test('order selesai dibalik penuh: stok, lot, dan seluruh akun GL kembali ke nol', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '7', 'overhead_cost' => '250.00'])->assertOk();
        $order->refresh();

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Salah input'])
            ->assertOk()->assertJsonPath('data.status', 'cancelled');

        $order->refresh();

        expect($order->status)->toBe('cancelled')
            ->and($order->notes)->toContain('Salah input')
            ->and(postingBalance($material, $world['source']))->toBe('50.00')
            ->and(postingBalance($order->product, $world['target']))->toBe('0.00')
            ->and(StockMovement::query()->where('movement_type', 'production_consume_reversal')->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'production_output_reversal')->count())->toBe(1);

        foreach (['11300', '11320', '51100', '51200'] as $code) {
            expect(postingAccountNet($order, $world['accounts'][$code]))->toBe('0.00');
        }

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Ulang'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_reversible');
    });

    test('order in_progress dibalik: material kembali dan jurnal WIP dinolkan', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => now()->toDateString(), 'reason' => 'Batal'])->assertOk();

        expect(postingBalance($material, $world['source']))->toBe('50.00')
            ->and(postingAccountNet($order->refresh(), $world['accounts']['11320']))->toBe('0.00')
            ->and(postingAccountNet($order, $world['accounts']['11300']))->toBe('0.00');
    });

    test('status released ditolak 422; tanggal sebelum mulai ditolak 422; alasan wajib', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $released = postingOrder($world, [[$material, '1']]);

        postJson("/api/production-orders/{$released->ulid}/reverse", ['reversal_date' => now()->toDateString(), 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_reversible');

        $order = postingOrder($world, [[$material, '10']]);
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => now()->subDays(2)->toDateString(), 'reason' => 'x'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_date_before_start');
        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonValidationErrors('reason');
    });

    test('pembalikan yang membuat saldo material negatif tidak mungkin: output yang sudah dipakai menolak reversal', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])->assertOk();
        $order->refresh();
        postingStock($order->product, $world['target'], '0.00', '0.00');
        StockMovement::factory()->create([
            'product_id' => $order->product_id, 'warehouse_id' => $world['target']->id, 'movement_type' => 'sales',
            'quantity_in' => 0, 'quantity_out' => '8', 'unit_cost' => '100', 'moved_at' => now(), 'reference_type' => null, 'reference_id' => null, 'source_line_id' => null,
        ]);
        app(StockPostingService::class)->rebuildBalances([[$order->product_id, $world['target']->id]]);

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Batal'])->assertStatus(422);

        expect($order->refresh()->status)->toBe('completed')
            ->and(StockMovement::query()->where('movement_type', 'production_output_reversal')->count())->toBe(0);
    });
});

describe('Penguncian periode', function () {
    function postingCloseCurrentMonth(): void
    {
        PeriodClosing::factory()->closed()->create([
            'fiscal_year_id' => FiscalYear::query()->where('start_date', '<=', now()->toDateString())->where('end_date', '>=', now()->toDateString())->value('id'),
            'closing_type' => 'monthly',
            'period_year' => now()->year,
            'period_month' => now()->month,
            'retained_earnings_account_id' => Account::factory(),
        ]);
    }

    test('issue pada periode tertutup ditolak 422 secara atomik', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        postingCloseCurrentMonth();

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertStatus(422);

        expect($order->refresh()->status)->toBe('released')
            ->and(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(0)
            ->and(JournalEntry::query()->where('source_type', ProductionOrder::class)->count())->toBe(0);
    });

    test('complete dan reverse pada periode tertutup ditolak 422 tanpa efek samping', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postingCloseCurrentMonth();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10'])->assertStatus(422);
        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Batal'])->assertStatus(422);

        expect($order->refresh()->status)->toBe('in_progress')
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'production_consume_reversal')->count())->toBe(0)
            ->and(JournalEntry::query()->where('source_type', ProductionOrder::class)->count())->toBe(1);
    });
});

describe('Izin dan cakupan cabang', function () {
    test('tanpa izin aksi 403; order cabang lain 404 sebelum validasi', function () {
        $world = postingWorld(['production_order']);
        $material = postingMaterial();
        $order = postingOrder($world, [[$material, '1']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertForbidden();
        postJson("/api/production-orders/{$order->ulid}/complete", [])->assertForbidden();
        postJson("/api/production-orders/{$order->ulid}/reverse", [])->assertForbidden();

        $full = postingWorld();
        $foreignBranch = Branch::factory()->create();
        $foreign = postingOrder([...$full, 'branch' => $foreignBranch, 'source' => Warehouse::factory()->create(['branch_id' => $foreignBranch->id]), 'target' => Warehouse::factory()->create(['branch_id' => $foreignBranch->id])], [[$material, '1']]);
        Sanctum::actingAs($full['user'], ['*']);

        foreach (['issue', 'complete', 'reverse'] as $action) {
            postJson("/api/production-orders/{$foreign->ulid}/{$action}", ['bukan' => 'valid'])->assertNotFound();
        }

        postJson('/api/production-orders/01HZZZZZZZZZZZZZZZZZZZZZZZ/issue', [])->assertNotFound();
    });
});
