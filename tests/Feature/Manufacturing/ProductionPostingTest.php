<?php

use App\Models\Account;
use App\Models\BomHeader;
use App\Models\BomVersion;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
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
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\StockPostingService;
use App\Support\Accounting\BcMath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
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

/**
 * Dunia perusahaan lain: perusahaan, cabang, dan gudang baru (akun COA/setting dipakai bersama).
 *
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function postingForeignWorld(array $world): array
{
    $company = Company::factory()->create();
    $branch = Branch::factory()->create(['company_id' => $company->id]);

    return [
        ...$world,
        'company' => $company,
        'branch' => $branch,
        'source' => Warehouse::factory()->create(['branch_id' => $branch->id]),
        'target' => Warehouse::factory()->create(['branch_id' => $branch->id]),
    ];
}

/**
 * Login sebagai aktor ber-izin penuh milik perusahaan/cabang pada $world.
 *
 * @param  array<string, mixed>  $world
 */
function postingActAs(array $world, array $permissions = POSTING_PERMISSIONS): User
{
    $user = createTestUserWithPermissions($permissions);
    Employment::factory()->create([
        'employee_id' => $user->employee->id,
        'company_id' => $world['branch']->company_id,
        'branch_id' => $world['branch']->id,
        'is_current' => true,
    ]);
    Sanctum::actingAs($user, ['*']);

    return $user;
}

function postingCloseMonthFor(int $companyId): void
{
    PeriodClosing::factory()->closed()->create([
        'company_id' => $companyId,
        'fiscal_year_id' => FiscalYear::query()->where('start_date', '<=', now()->toDateString())->where('end_date', '>=', now()->toDateString())->value('id'),
        'closing_type' => 'monthly',
        'period_year' => now()->year,
        'period_month' => now()->month,
        'retained_earnings_account_id' => Account::factory(),
    ]);
}

describe('Isolasi perusahaan (view_all_branches tanpa view_all_companies)', function () {
    test('order perusahaan lain 404 pada issue/complete/reverse/show sebelum validasi dan tidak muncul di daftar', function () {
        $world = postingWorld([...POSTING_PERMISSIONS, 'view_all_branches']);
        $foreign = postingForeignWorld($world);
        $material = postingMaterial();
        $order = postingOrder($foreign, [[$material, '1']]);
        postingOrder($world, [[$material, '1']]);
        Sanctum::actingAs($world['user'], ['*']);

        foreach (['issue', 'complete', 'reverse'] as $action) {
            postJson("/api/production-orders/{$order->ulid}/{$action}", ['bukan' => 'valid'])->assertNotFound();
            postJson("/api/production-orders/{$order->ulid}/{$action}", ['issue_date' => ['x']])->assertNotFound();
        }

        $this->getJson("/api/production-orders/{$order->ulid}")->assertNotFound();

        $listed = collect($this->getJson('/api/production-orders')->assertOk()->json('data'))->pluck('ulid');

        expect($listed)->not->toContain($order->ulid)
            ->and($listed)->toHaveCount(1)
            ->and($order->refresh()->status)->toBe('released')
            ->and(StockMovement::query()->where('reference_type', ProductionOrder::class)->count())->toBe(0);
    });

    test('ringkasan KPI hanya menghitung order perusahaan aktif dan POST ke cabang perusahaan lain 403', function () {
        $world = postingWorld([...POSTING_PERMISSIONS, 'production_order.create', 'view_all_branches']);
        $foreign = postingForeignWorld($world);
        $material = postingMaterial();
        postingOrder($world, [[$material, '1']], ['status' => 'draft']);
        postingOrder($world, [[$material, '1']], ['status' => 'released']);
        postingOrder($foreign, [[$material, '1']], ['status' => 'completed']);
        postingOrder($foreign, [[$material, '1']], ['status' => 'draft']);
        Sanctum::actingAs($world['user'], ['*']);

        $this->getJson('/api/production-orders?per_page=1')
            ->assertOk()
            ->assertJsonPath('summary.total', 2)
            ->assertJsonPath('summary.draft', 1)
            ->assertJsonPath('summary.released', 1)
            ->assertJsonPath('summary.completed', 0);

        $this->postJson('/api/production-orders', ['branch_id' => $foreign['branch']->id])
            ->assertForbidden()
            ->assertJsonPath('error_code', 'company.scope_forbidden');
    });
});

describe('Penguncian periode multi-perusahaan', function () {
    test('penutupan periode perusahaan B tidak mengunci posting perusahaan A (termasuk biaya nol)', function () {
        $world = postingWorld();
        $foreign = postingForeignWorld($world);
        postingCloseMonthFor($foreign['company']->id);
        $material = postingMaterial('0.00');
        postingStock($material, $world['source'], '50', '0.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])->assertOk();

        expect($order->refresh()->status)->toBe('completed')
            ->and($order->wip_journal_entry_id)->toBeNull()
            ->and($order->completion_journal_entry_id)->toBeNull()
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(1);
    });

    test('periode tertutup perusahaan B menolak issue dan complete berbiaya nol milik B tanpa efek samping', function () {
        $world = postingWorld();
        $foreign = postingForeignWorld($world);
        postingActAs($foreign);
        $material = postingMaterial('0.00');
        postingStock($material, $foreign['source'], '50', '0.00');
        $issuable = postingOrder($foreign, [[$material, '10']]);
        $inProgress = postingOrder($foreign, [[$material, '5']], ['status' => 'in_progress', 'actual_start_date' => now()->subDay()->toDateString()]);
        postingCloseMonthFor($foreign['company']->id);
        $today = now()->toDateString();

        postJson("/api/production-orders/{$issuable->ulid}/issue", ['issue_date' => $today])->assertStatus(422)->assertJsonValidationErrors('entry_date');
        postJson("/api/production-orders/{$inProgress->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '5', 'overhead_cost' => '0.00'])->assertStatus(422);

        expect($issuable->refresh()->status)->toBe('released')
            ->and($inProgress->refresh()->status)->toBe('in_progress')
            ->and(StockMovement::query()->whereIn('movement_type', ['production_consume', 'production_output'])->count())->toBe(0);
    });
});

describe('Valuasi reversal output FG', function () {
    test('stok FG pra-ada pada biaya berbeda: valuasi stok setelah reversal sama dengan nilai awal dan GL 11300 order nol', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        postingStock($order->product, $world['target'], '10', '100.00');
        $today = now()->toDateString();

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '1000.00'])->assertOk();

        $afterOutput = StockMovement::query()->where('product_id', $order->product_id)->where('warehouse_id', $world['target']->id)->orderByDesc('moved_at')->orderByDesc('id')->firstOrFail();

        expect((string) $afterOutput->balance_after)->toBe('20.00')
            ->and((string) $afterOutput->average_cost_after)->toBe('150.00');

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Salah input'])->assertOk();

        $last = StockMovement::query()->where('product_id', $order->product_id)->where('warehouse_id', $world['target']->id)->orderByDesc('moved_at')->orderByDesc('id')->firstOrFail();
        $reversal = StockMovement::query()->where('movement_type', 'production_output_reversal')->firstOrFail();
        $valuation = bcmul((string) $last->balance_after, (string) $last->average_cost_after, 2);

        expect((string) $reversal->unit_cost)->toBe('200.00')
            ->and((string) $last->balance_after)->toBe('10.00')
            ->and((string) $last->average_cost_after)->toBe('100.00')
            ->and($valuation)->toBe('1000.00')
            ->and(postingAccountNet($order->refresh(), $world['accounts']['11300']))->toBe('0.00');
    });

    test('reversal ditolak 422 dan tidak menulis apa pun bila FG sudah terjual sebagian', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])->assertOk();
        $order->refresh();
        StockMovement::factory()->create([
            'product_id' => $order->product_id, 'warehouse_id' => $world['target']->id, 'movement_type' => 'sales',
            'quantity_in' => 0, 'quantity_out' => '3', 'unit_cost' => '100', 'moved_at' => now(), 'reference_type' => null, 'reference_id' => null, 'source_line_id' => null,
        ]);
        app(StockPostingService::class)->rebuildBalances([[$order->product_id, $world['target']->id]]);

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Batal'])->assertStatus(422);

        expect(StockMovement::query()->whereIn('movement_type', ['production_output_reversal', 'production_consume_reversal'])->count())->toBe(0)
            ->and(postingBalance($material, $world['source']))->toBe('40.00');
    });
});

describe('Presisi BCMath', function () {
    test('konsumsi 0.10 + 0.20 dari stok 0.30 lulus tanpa false 422 dan saldo menjadi nol', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '0.30', '100.00');
        $order = postingOrder($world, [[$material, '0.10'], [$material, '0.20']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        expect(postingBalance($material, $world['source']))->toBe('0.00')
            ->and((string) $order->refresh()->material_cost)->toBe('30.00');
    });

    test('biaya konsumsi dibulatkan half-up bukan dipotong', function (string $quantity, string $unitCost, string $expectedCost) {
        $world = postingWorld();
        $material = postingMaterial($unitCost);
        postingStock($material, $world['source'], '10', $unitCost);
        $order = postingOrder($world, [[$material, $quantity]]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();

        expect((string) $order->items()->firstOrFail()->cost)->toBe($expectedCost)
            ->and((string) $order->refresh()->material_cost)->toBe($expectedCost);
    })->with([
        '0.33 x 100.99' => ['0.33', '100.99', '33.33'],
        '3.33 x 30.03' => ['3.33', '30.03', '100.00'],
    ]);

    test('BcMath::round membulatkan bilangan negatif menjauhi nol', function () {
        expect(BcMath::round('-1.005', 2))->toBe('-1.01')
            ->and(BcMath::round('1.005', 2))->toBe('1.01')
            ->and(BcMath::round('-0.0050', 2))->toBe('-0.01');
    });

    test('quantity_completed tersimpan pada skala ledger stok (2 desimal)', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '9.9951', 'overhead_cost' => '0.00'])->assertOk();

        $output = StockMovement::query()->where('movement_type', 'production_output')->firstOrFail();

        expect((string) $output->quantity_in)->toBe('10.00')
            ->and((string) $order->refresh()->quantity_completed)->toBe('10.0000');
    });
});

describe('Jurnal penyelesaian', function () {
    test('nilai FG 0.00 tidak menulis baris GL DR 0.00 / CR 0.00 pada 11300', function () {
        $world = postingWorld();
        $material = postingMaterial('0.00');
        postingStock($material, $world['source'], '50', '0.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.01'])->assertOk();

        $order->refresh();
        $lines = JournalEntry::query()->findOrFail($order->completion_journal_entry_id)->lines()->with('account')->get();

        expect((string) StockMovement::query()->where('movement_type', 'production_output')->firstOrFail()->unit_cost)->toBe('0.00')
            ->and($lines->pluck('account.code')->all())->not->toContain('11300')
            ->and($lines->filter(fn ($l): bool => bccomp((string) $l->debit, '0', 2) === 0 && bccomp((string) $l->credit, '0', 2) === 0))->toHaveCount(0)
            ->and(postingJournalTotals($order->completion_journal_entry_id))->toBe(['debit' => '0.01', 'credit' => '0.01'])
            ->and((string) $order->variance_cost)->toBe('0.01');
    });

    test('rollover versi COA: issue, complete, reverse pada tahun fiskal berikutnya memakai akun versi baru', function () {
        $world = postingWorld();
        $nextYear = now()->year + 1;
        $fiscalYear = FiscalYear::factory()->create(['name' => (string) $nextYear, 'start_date' => "{$nextYear}-01-01", 'end_date' => "{$nextYear}-12-31", 'status' => 'open']);
        $version = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

        foreach (['11300' => 'asset', '11320' => 'asset', '51100' => 'expense', '51200' => 'expense'] as $code => $type) {
            Account::factory()->create(['coa_version_id' => $version->id, 'code' => $code, 'name' => "Akun {$code}", 'type' => $type, 'normal_balance' => 'debit', 'is_active' => true]);
        }

        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $issueDate = "{$nextYear}-01-05";

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $issueDate])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => "{$nextYear}-01-06", 'quantity_completed' => '10', 'overhead_cost' => '200.00'])->assertOk();

        $order->refresh();
        $versions = JournalEntry::query()->whereIn('id', [$order->wip_journal_entry_id, $order->completion_journal_entry_id])->with('lines.account')->get()
            ->flatMap->lines->pluck('account.coa_version_id')->unique()->values()->all();

        expect($versions)->toBe([$version->id]);

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => "{$nextYear}-01-07", 'reason' => 'Rollover'])->assertOk();

        expect($order->refresh()->status)->toBe('cancelled')
            ->and(postingBalance($material, $world['source']))->toBe('50.00');
    });
});

describe('Produk FG serial-tracked', function () {
    test('complete mencatat serial in_stock dan reverse menariknya kembali', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $finished = Product::factory()->create(['type' => 'finished_good', 'tracking_mode' => Product::TRACKING_SERIAL]);
        $order = postingOrder($world, [[$material, '10']], ['product_id' => $finished->id]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => $today,
            'quantity_completed' => '3',
            'overhead_cost' => '0.00',
            'inbound_lot' => ['serial_numbers' => ['SN-FG-0001', 'SN-FG-0002', 'SN-FG-0003']],
        ])->assertOk();

        expect(ProductSerial::query()->where('product_id', $finished->id)->where('status', ProductSerial::STATUS_IN_STOCK)->count())->toBe(3);

        postJson("/api/production-orders/{$order->ulid}/reverse", ['reversal_date' => $today, 'reason' => 'Salah input'])->assertOk();

        expect(ProductSerial::query()->where('product_id', $finished->id)->where('status', ProductSerial::STATUS_IN_STOCK)->count())->toBe(0)
            ->and(postingBalance($finished, $world['target']))->toBe('0.00');
    });
});

describe('Idempotensi dan input cacat', function () {
    test('issue dan complete ganda ditolak 422 tanpa menggandakan movement atau jurnal', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_released');
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_not_in_progress');

        expect(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(1)
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', ProductionOrder::class)->where('source_id', $order->id)->count())->toBe(2)
            ->and(postingBalance($material, $world['source']))->toBe('40.00');
    });

    test('complete dan reverse dengan input cacat selalu 422 (tidak pernah 500)', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        $badComplete = [
            [],
            ['completion_date' => [$today], 'quantity_completed' => '1'],
            ['completion_date' => $today, 'quantity_completed' => ['1']],
            ['completion_date' => $today, 'quantity_completed' => '1e2'],
            ['completion_date' => $today, 'quantity_completed' => '-1'],
            ['completion_date' => $today, 'quantity_completed' => '1', 'overhead_cost' => '1.234'],
            ['completion_date' => $today, 'quantity_completed' => '1', 'overhead_cost' => ['1']],
            ['completion_date' => $today, 'quantity_completed' => '1', 'inbound_lot' => 'x'],
            ['completion_date' => $today, 'quantity_completed' => '1', 'inbound_lot' => ['serial_numbers' => [['a']]]],
            ['completion_date' => '2026-02-30', 'quantity_completed' => '1'],
        ];

        foreach ($badComplete as $payload) {
            postJson("/api/production-orders/{$order->ulid}/complete", $payload)->assertStatus(422);
        }

        foreach ([[], ['reversal_date' => $today], ['reversal_date' => $today, 'reason' => ['x']], ['reversal_date' => ['x'], 'reason' => 'x'], ['reversal_date' => 'bukan-tanggal', 'reason' => 'x']] as $payload) {
            postJson("/api/production-orders/{$order->ulid}/reverse", $payload)->assertStatus(422);
        }

        expect($order->refresh()->status)->toBe('in_progress')
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0);
    });

    test('lot lintas cabang/perusahaan/gudang/produk ditolak dengan pesan seragam seperti lot yang tidak ada', function () {
        $world = postingWorld();
        $foreign = postingForeignWorld($world);
        Sanctum::actingAs($world['user'], ['*']);
        $material = Product::factory()->create(['type' => 'raw_material', 'tracking_mode' => Product::TRACKING_LOT, 'cost' => '100.00']);
        postingStock($material, $world['source'], '30', '100.00');
        $base = ['product_id' => $material->id, 'qty_reserved' => 0, 'unit_cost' => '100.00', 'status' => ProductLot::STATUS_ACTIVE, 'qty_on_hand' => '15'];
        $foreignLot = ProductLot::query()->create([...$base, 'branch_id' => $foreign['branch']->id, 'company_id' => $foreign['branch']->company_id, 'warehouse_id' => $world['source']->id, 'lot_number' => 'LOT-X']);
        $otherWarehouseLot = ProductLot::query()->create([...$base, 'branch_id' => $world['branch']->id, 'company_id' => $world['branch']->company_id, 'warehouse_id' => $world['target']->id, 'lot_number' => 'LOT-Y']);
        $otherProductLot = ProductLot::query()->create([...$base, 'product_id' => postingMaterial()->id, 'branch_id' => $world['branch']->id, 'company_id' => $world['branch']->company_id, 'warehouse_id' => $world['source']->id, 'lot_number' => 'LOT-Z']);
        $order = postingOrder($world, [[$material, '10']]);
        $item = $order->items()->firstOrFail();

        $messages = collect([$foreignLot->id, $otherWarehouseLot->id, $otherProductLot->id, 999999])->map(function (int $lotId) use ($order, $item): string {
            $response = postJson("/api/production-orders/{$order->ulid}/issue", [
                'issue_date' => now()->toDateString(),
                'items' => [['id' => $item->id, 'product_lot_id' => $lotId]],
            ])->assertStatus(422)->assertJsonValidationErrors('items.0.product_lot_id');

            return (string) $response->json('errors')['items.0.product_lot_id'][0];
        });

        expect($messages->unique())->toHaveCount(1)
            ->and($order->refresh()->status)->toBe('released')
            ->and(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(0);
    });
});

describe('Kepemilikan gudang dan batas nilai', function () {
    test('gudang tujuan milik cabang lain ditolak 422 pada complete tanpa menulis output', function () {
        $world = postingWorld();
        $foreign = postingForeignWorld($world);
        Sanctum::actingAs($world['user'], ['*']);
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();
        $order->forceFill(['target_warehouse_id' => $foreign['target']->id])->save();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '0.00'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_warehouse_mismatch');

        expect(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0)
            ->and($order->refresh()->status)->toBe('in_progress');
    });

    test('gudang sumber milik cabang lain ditolak 422 pada issue tanpa mengonsumsi stok', function () {
        $world = postingWorld();
        $foreign = postingForeignWorld($world);
        Sanctum::actingAs($world['user'], ['*']);
        $material = postingMaterial();
        postingStock($material, $foreign['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']], ['source_warehouse_id' => $foreign['source']->id]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_warehouse_mismatch');

        expect(StockMovement::query()->where('movement_type', 'production_consume')->count())->toBe(0)
            ->and(postingBalance($material, $foreign['source']))->toBe('50.00');
    });

    test('overhead yang membuat total biaya melebihi decimal(15,2) ditolak 422 bukan 500', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);
        $today = now()->toDateString();
        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => $today])->assertOk();

        postJson("/api/production-orders/{$order->ulid}/complete", ['completion_date' => $today, 'quantity_completed' => '10', 'overhead_cost' => '9999999999999.99'])
            ->assertStatus(422)->assertJsonPath('error_code', 'manufacturing.production_order_cost_overflow');

        expect($order->refresh()->status)->toBe('in_progress')
            ->and(StockMovement::query()->where('movement_type', 'production_output')->count())->toBe(0);
    });
});

describe('Resource UI (T4B-PR6, #1106)', function () {
    test('detail memuat nomor jurnal WIP dan penyelesaian untuk tautan pencarian jurnal', function () {
        $world = postingWorld([...POSTING_PERMISSIONS, 'production_order.create']);
        $material = postingMaterial();
        postingStock($material, $world['source'], '50', '100.00');
        $order = postingOrder($world, [[$material, '10']]);

        postJson("/api/production-orders/{$order->ulid}/issue", ['issue_date' => now()->toDateString()])->assertOk();
        postJson("/api/production-orders/{$order->ulid}/complete", [
            'completion_date' => now()->toDateString(),
            'quantity_completed' => '10',
            'overhead_cost' => '500.00',
        ])->assertOk();

        $order->refresh();
        $wip = JournalEntry::query()->findOrFail($order->wip_journal_entry_id);
        $completion = JournalEntry::query()->findOrFail($order->completion_journal_entry_id);

        getJson("/api/production-orders/{$order->ulid}")
            ->assertOk()
            ->assertJsonPath('data.wip_journal.entry_number', $wip->entry_number)
            ->assertJsonPath('data.completion_journal.entry_number', $completion->entry_number)
            ->assertJsonPath('data.material_cost', '1000.00')
            ->assertJsonPath('data.overhead_cost', '500.00')
            ->assertJsonPath('data.total_cost', '1500.00')
            ->assertJsonPath('data.product.tracking_mode', $order->product->tracking_mode)
            ->assertJsonStructure(['data' => ['items' => [['product' => ['tracking_mode'], 'product_lot']]]]);
    });

    test('order tanpa jurnal mengembalikan wip_journal dan completion_journal null', function () {
        $world = postingWorld();
        $order = postingOrder($world, [[postingMaterial(), '1']]);

        getJson("/api/production-orders/{$order->ulid}")
            ->assertOk()
            ->assertJsonPath('data.wip_journal', null)
            ->assertJsonPath('data.completion_journal', null)
            ->assertJsonPath('data.sales_order', null);
    });

    test('daftar memuat ringkasan KPI per status yang dibatasi cabang pengguna', function () {
        $world = postingWorld();
        $material = postingMaterial();
        postingOrder($world, [[$material, '1']], ['status' => 'draft']);
        postingOrder($world, [[$material, '1']], ['status' => 'released']);
        postingOrder($world, [[$material, '1']], ['status' => 'released']);

        $foreignBranch = Branch::factory()->create();
        postingOrder([...$world, 'branch' => $foreignBranch], [[$material, '1']], ['status' => 'completed']);

        getJson('/api/production-orders?per_page=1')
            ->assertOk()
            ->assertJsonPath('summary.total', 3)
            ->assertJsonPath('summary.draft', 1)
            ->assertJsonPath('summary.released', 2)
            ->assertJsonPath('summary.in_progress', 0)
            ->assertJsonPath('summary.completed', 0)
            ->assertJsonPath('summary.cancelled', 0);
    });
});
