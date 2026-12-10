<?php

use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class)->group('pos');

/**
 * Akun GL minimum untuk rekonsiliasi varians POS (T6C-POS-PR11, #1265).
 *
 * @return array<string, Account>
 */
function pos11Accounts(CoaVersion $coa): array
{
    $definitions = [
        '11300' => ['Persediaan', 'asset', 'debit'],
        '51000' => ['Harga Pokok Penjualan', 'expense', 'debit'],
        '21160' => ['POS Inventory Shortage Clearing', 'liability', 'credit'],
        '11140' => ['Kas Laci POS', 'asset', 'debit'],
    ];

    $accounts = [];

    foreach ($definitions as $code => [$name, $type, $balance]) {
        $accounts[$code] = Account::factory()->create([
            'coa_version_id' => $coa->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'normal_balance' => $balance,
            'level' => 3,
            'is_active' => true,
        ]);
    }

    return $accounts;
}

/**
 * @param  array<string, Account>  $accounts
 */
function pos11Settings(array $accounts): void
{
    Setting::query()->updateOrCreate(
        ['key' => 'pos_inventory_shortage_clearing_account_id'],
        ['group' => 'accounting', 'value' => (string) $accounts['21160']->id, 'type' => 'string'],
    );
}

/**
 * @param  list<string>  $permissions
 */
function pos11User(Branch $branch, array $permissions): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => ucwords(str_replace(['.', '-', '_'], ' ', $name))],
        )->id;
    }

    if ($ids !== []) {
        $employee->permissions()->sync($ids);
    }

    Employment::factory()->create([
        'employee_id' => $employee->id,
        'branch_id' => $branch->id,
        'company_id' => $branch->company_id,
        'department_id' => null,
        'position_id' => null,
    ]);

    return $user->fresh();
}

/**
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function pos11World(array $options = []): array
{
    $company = Company::factory()->create(['name' => 'PT Contoh Niaga']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Toko']);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Gudang Toko']);

    $year = (int) now()->year;
    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = pos11Accounts($coa);
    pos11Settings($accounts);

    $unit = Unit::factory()->create();
    $tracking = (string) ($options['tracking'] ?? Product::TRACKING_NONE);
    $stockCost = (string) ($options['stock_cost'] ?? '5000.00');
    $stockQuantity = (string) ($options['stock_quantity'] ?? '1.00');

    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'name' => 'Kopi Susu Gula Aren',
        'selling_price' => '100000.00',
        'cost' => $stockCost,
        'tracking_mode' => $tracking,
        'status' => 'active',
    ]);

    $user = pos11User($branch, $options['permissions'] ?? [
        'pos.stock_variance.view',
        'pos.stock_variance.reconcile',
        'view_all_branches',
    ]);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-11',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $accounts['11140']->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'is_active' => true,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-POS11-' . $company->id,
        'cashier_user_id' => $user->id,
        'opened_at' => now(),
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-pos11-' . $company->id,
    ]);

    StockMovement::query()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $stockQuantity,
        'quantity_out' => '0.00',
        'balance_after' => $stockQuantity,
        'unit_cost' => $stockCost,
        'average_cost_after' => $stockCost,
        'reference_number' => 'GR-POS11-' . $company->id,
        'moved_at' => now()->subYears(2),
        'created_by' => $user->id,
    ]);

    $lots = [];

    if ($tracking === Product::TRACKING_LOT) {
        $lots[] = ProductLot::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'lot_number' => 'LOT-POS11-0001',
            'expiry_date' => $options['lot_expiry'] ?? now()->addYear()->toDateString(),
            'qty_on_hand' => $stockQuantity,
            'qty_reserved' => '0.00',
            'unit_cost' => $stockCost,
            'status' => $options['lot_status'] ?? ProductLot::STATUS_ACTIVE,
        ]);
    }

    $serials = [];

    if ($tracking === Product::TRACKING_SERIAL) {
        $count = max(1, (int) $stockQuantity);

        for ($index = 1; $index <= $count; $index++) {
            $serials[] = ProductSerial::factory()->create([
                'branch_id' => $branch->id,
                'company_id' => $company->id,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'serial_number' => 'SN-POS11-' . str_pad((string) $index, 4, '0', STR_PAD_LEFT),
                'status' => ProductSerial::STATUS_IN_STOCK,
            ]);
        }
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'unit' => $unit,
        'product' => $product,
        'user' => $user,
        'terminal' => $terminal,
        'shift' => $shift,
        'lots' => $lots,
        'serials' => $serials,
        'stock_quantity' => $stockQuantity,
        'stock_cost' => $stockCost,
    ];
}

/**
 * @param  list<array{0:int,1:string,2:string}>  $lines  [account_id, debit, credit]
 */
function pos11PostJournal(string $description, string $date, int $branchId, array $lines, ?string $sourceType = null, ?int $sourceId = null): JournalEntry
{
    return app(CreateJournalEntryAction::class)->execute([
        'entry_date' => $date,
        'reference' => 'POS11-' . str()->ulid(),
        'description' => $description,
        'status' => 'posted',
        'journal_type' => 'system',
        'branch_id' => $branchId,
        'source_type' => $sourceType,
        'source_id' => $sourceId,
        'lines' => array_map(static fn (array $line): array => [
            'account_id' => $line[0],
            'branch_id' => $branchId,
            'debit' => $line[1],
            'credit' => $line[2],
            'memo' => $description,
        ], $lines),
    ]);
}

/**
 * Membuat pesanan POS + item + variance pending + jurnal HPP sementara dan HPP porsi teralokasi.
 *
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $options
 */
function pos11CreatePendingVariance(array $world, array $options = []): PosStockVariance
{
    $quantity = (string) ($options['quantity'] ?? '3.00');
    $allocated = (string) ($options['allocated'] ?? '1.00');
    $shortage = bcsub($quantity, $allocated, 2);
    $unitCost = (string) ($world['stock_cost'] ?? '5000.00');
    $provisional = bcmul($shortage, $unitCost, 2);
    $tracking = (string) $world['product']->tracking_mode;
    $withJournals = ($options['journals'] ?? true) === true;
    $lotStatus = $tracking === Product::TRACKING_NONE
        ? PosOrderItem::LOT_NOT_APPLICABLE
        : (bccomp($shortage, '0.00', 2) > 0
            ? PosOrderItem::LOT_PENDING_ASSIGNMENT
            : PosOrderItem::LOT_ALLOCATED);

    $order = PosOrder::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $world['terminal']->id,
        'pos_shift_id' => $world['shift']->id,
        'order_number' => 'POS-11-' . str()->ulid(),
        'client_idempotency_key' => 'pos11-' . str()->ulid(),
        'cashier_user_id' => $world['user']->id,
        'tax_treatment' => PosOrder::TAX_TREATMENT_DIGUNGGUNG,
        'transacted_at' => now()->subMinutes(10),
        'effective_posting_date' => now()->toDateString(),
        'tax_period_year' => (int) now()->year,
        'tax_period_month' => (int) now()->month,
        'tax_status' => PosOrder::TAX_STATUS_READY,
        'status' => PosOrder::STATUS_COMPLETED,
        'stock_reconciliation_status' => PosOrder::STOCK_SHORTAGE_PENDING,
        'subtotal' => bcmul($quantity, '100000.00', 2),
        'grand_total' => bcmul($quantity, '100000.00', 2),
        'paid_total' => bcmul($quantity, '100000.00', 2),
        'cogs_total' => bcmul($allocated, $unitCost, 2),
    ]);

    $item = PosOrderItem::query()->create([
        'pos_order_id' => $order->id,
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => $quantity,
        'allocated_quantity' => $allocated,
        'shortage_quantity' => $shortage,
        'unit_price' => '100000.00',
        'line_total' => bcmul($quantity, '100000.00', 2),
        'unit_cost_snapshot' => $unitCost,
        'lot_reconciliation_status' => $lotStatus,
    ]);

    $variance = PosStockVariance::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_order_id' => $order->id,
        'pos_order_item_id' => $item->id,
        'product_id' => $world['product']->id,
        'tracking_mode' => $tracking,
        'shortage_quantity' => $shortage,
        'provisional_unit_cost' => $unitCost,
        'provisional_cogs_amount' => $provisional,
        'status' => PosStockVariance::STATUS_PENDING_REVIEW,
        'notes' => 'Offline POS sync shortage; awaiting warehouse reconciliation.',
    ]);

    if ($withJournals && bccomp($shortage, '0.00', 2) > 0) {
        pos11PostJournal(
            'POS Provisional Cost of Goods Sold ' . $order->order_number,
            now()->toDateString(),
            (int) $world['branch']->id,
            [
                [(int) $world['accounts']['51000']->id, $provisional, '0.00'],
                [(int) $world['accounts']['21160']->id, '0.00', $provisional],
            ],
            PosOrder::class,
            $order->id,
        );
    }

    if (bccomp($allocated, '0.00', 2) > 0) {
        $allocatedCogs = bcmul($allocated, $unitCost, 2);

        StockMovement::query()->create([
            'product_id' => $world['product']->id,
            'warehouse_id' => $world['warehouse']->id,
            'movement_type' => 'sales',
            'reference_type' => PosOrder::class,
            'reference_id' => $order->id,
            'reference_number' => $order->order_number,
            'source_line_id' => $item->id,
            'quantity_in' => '0.00',
            'quantity_out' => $allocated,
            'balance_after' => bcsub((string) $world['stock_quantity'], $allocated, 2),
            'unit_cost' => $unitCost,
            'average_cost_after' => $unitCost,
            'moved_at' => now()->subDay(),
            'created_by' => $world['user']->id,
        ]);

        if ($withJournals) {
            pos11PostJournal(
                'POS Cost of Goods Sold ' . $order->order_number,
                now()->toDateString(),
                (int) $world['branch']->id,
                [
                    [(int) $world['accounts']['51000']->id, $allocatedCogs, '0.00'],
                    [(int) $world['accounts']['11300']->id, '0.00', $allocatedCogs],
                ],
                PosOrder::class,
                $order->id,
            );
        }
    }

    return $variance;
}

/**
 * @return array<string, array{debit: string, credit: string}>
 */
function pos11JournalLines(JournalEntry $entry): array
{
    $lines = [];

    foreach ($entry->lines()->with('account')->get() as $line) {
        $code = (string) $line->account->code;
        $lines[$code] ??= ['debit' => '0.00', 'credit' => '0.00'];
        $lines[$code]['debit'] = bcadd($lines[$code]['debit'], (string) $line->debit, 2);
        $lines[$code]['credit'] = bcadd($lines[$code]['credit'], (string) $line->credit, 2);
    }

    return $lines;
}

/**
 * @return array{debit: string, credit: string}
 */
function pos11AccountTotals(int $accountId): array
{
    $totals = DB::table('journal_entry_lines')
        ->where('account_id', $accountId)
        ->selectRaw('COALESCE(SUM(debit), 0) as debit, COALESCE(SUM(credit), 0) as credit')
        ->first();

    return [
        'debit' => bcadd((string) ($totals->debit ?? '0'), '0', 2),
        'credit' => bcadd((string) ($totals->credit ?? '0'), '0', 2),
    ];
}

function pos11StockOutValue(Warehouse $warehouse, Product $product): string
{
    $value = '0.00';

    foreach (StockMovement::query()->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->get() as $movement) {
        $value = bcadd($value, bcmul((string) $movement->quantity_out, (string) $movement->unit_cost, 2), 2);
    }

    return $value;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function pos11ReconcilePayload(array $overrides = []): array
{
    return array_merge(['resolution_mode' => 'resolved_via_receipt'], $overrides);
}

test('replenishment mode memotong stok susulan tanpa mengubah unit_cost historis dan menutup kliring 21160', function () {
    $world = pos11World(['stock_quantity' => '2.00']);
    $variance = pos11CreatePendingVariance($world);
    $historical = StockMovement::query()->where('reference_type', PosOrder::class)->firstOrFail();

    $replenishment = StockMovement::query()->create([
        'product_id' => $world['product']->id,
        'warehouse_id' => $world['warehouse']->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '5.00',
        'quantity_out' => '0.00',
        'balance_after' => '6.00',
        'unit_cost' => '8000.00',
        'average_cost_after' => '8000.00',
        'reference_number' => 'GR-POS11-REPLENISH',
        'moved_at' => now()->addMinute(),
        'created_by' => $world['user']->id,
    ]);

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertOk()
        ->assertJsonPath('data.status', PosStockVariance::STATUS_RESOLVED_VIA_RECEIPT)
        ->assertJsonPath('data.pos_order.stock_reconciliation_status', PosOrder::STOCK_RECONCILED);

    $variance->refresh();
    $movement = StockMovement::query()
        ->where('reference_type', PosStockVariance::class)
        ->where('reference_id', $variance->id)
        ->firstOrFail();

    expect($variance->resolved_by)->toBe($world['user']->id)
        ->and($variance->resolved_at)->not->toBeNull()
        ->and($variance->resolution_journal_entry_id)->not->toBeNull()
        ->and(bccomp((string) $movement->quantity_out, '2.00', 2))->toBe(0)
        ->and((string) $movement->unit_cost)->toBe('7500.00')
        ->and($movement->moved_at->greaterThanOrEqualTo($replenishment->moved_at))->toBeTrue()
        ->and((string) $historical->refresh()->unit_cost)->toBe('5000.00');

    $entry = JournalEntry::query()
        ->where('source_type', PosStockVariance::class)
        ->where('source_id', $variance->id)
        ->firstOrFail();
    $lines = pos11JournalLines($entry);

    expect($lines['21160'])->toBe(['debit' => '10000.00', 'credit' => '0.00'])
        ->and($lines['11300'])->toBe(['debit' => '0.00', 'credit' => '15000.00'])
        ->and($lines['51000'])->toBe(['debit' => '5000.00', 'credit' => '0.00']);

    $clearing = pos11AccountTotals((int) $world['accounts']['21160']->id);
    $inventory = pos11AccountTotals((int) $world['accounts']['11300']->id);

    expect($clearing['debit'])->toBe('10000.00')
        ->and($clearing['credit'])->toBe('10000.00')
        ->and($inventory['credit'])->toBe(pos11StockOutValue($world['warehouse'], $world['product']));

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();

    expect((string) $order->stock_reconciliation_status)->toBe(PosOrder::STOCK_RECONCILED)
        ->and((string) $item->allocated_quantity)->toBe('3.00')
        ->and((string) $item->shortage_quantity)->toBe('0.00');
});

test('replenishment mode lot menolak 422 saat stok belum cukup, 403 tanpa izin override, dan sukses dengan izin', function () {
    $world = pos11World([
        'tracking' => Product::TRACKING_LOT,
        'stock_quantity' => '2.00',
        'lot_status' => ProductLot::STATUS_EXPIRED,
        'lot_expiry' => now()->subDay()->toDateString(),
    ]);
    $variance = pos11CreatePendingVariance($world, ['quantity' => '2.00', 'allocated' => '0.00']);

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'pos.variance_replenishment_stock_insufficient');

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload([
        'allow_expired_lot' => true,
    ]))->assertStatus(403);

    $overrideUser = pos11User($world['branch'], [
        'pos.stock_variance.view',
        'pos.stock_variance.reconcile',
        'product_lot.override_expired',
    ]);

    Sanctum::actingAs($overrideUser);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload([
        'allow_expired_lot' => true,
    ]))->assertOk()
        ->assertJsonPath('data.status', PosStockVariance::STATUS_RESOLVED_VIA_RECEIPT);

    $lot = ProductLot::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();

    expect((string) $lot->qty_on_hand)->toBe('0.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_RESOLVED)
        ->and((string) $item->shortage_quantity)->toBe('0.00');
});

test('stocktake-absorbed mode tidak membuat StockMovement kedua dan mereklasifikasi 21160 ke 51000', function () {
    $world = pos11World(['stock_quantity' => '1.00']);
    $variance = pos11CreatePendingVariance($world);
    $movementCount = StockMovement::query()->count();

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload([
        'resolution_mode' => 'resolved_via_stocktake',
        'notes' => 'Diserap opname fisik rak.',
    ]))->assertOk()
        ->assertJsonPath('data.status', PosStockVariance::STATUS_RESOLVED_VIA_STOCKTAKE)
        ->assertJsonPath('data.notes', 'Diserap opname fisik rak.');

    expect(StockMovement::query()->count())->toBe($movementCount);

    $entry = JournalEntry::query()
        ->where('source_type', PosStockVariance::class)
        ->where('source_id', $variance->id)
        ->firstOrFail();
    $lines = pos11JournalLines($entry);

    expect($lines['21160'])->toBe(['debit' => '10000.00', 'credit' => '0.00'])
        ->and($lines['51000'])->toBe(['debit' => '0.00', 'credit' => '10000.00']);

    $clearing = pos11AccountTotals((int) $world['accounts']['21160']->id);

    expect($clearing['debit'])->toBe('10000.00')
        ->and($clearing['credit'])->toBe('10000.00');

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();

    expect((string) $order->stock_reconciliation_status)->toBe(PosOrder::STOCK_RECONCILED)
        ->and((string) $item->allocated_quantity)->toBe('1.00')
        ->and((string) $item->shortage_quantity)->toBe('0.00');
});

test('replenishment mode serial mengeluarkan serial in_stock dari gudang toko', function () {
    $world = pos11World([
        'tracking' => Product::TRACKING_SERIAL,
        'stock_quantity' => '2.00',
    ]);
    $variance = pos11CreatePendingVariance($world, ['quantity' => '2.00', 'allocated' => '0.00']);

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertOk()
        ->assertJsonPath('data.status', PosStockVariance::STATUS_RESOLVED_VIA_RECEIPT);

    expect(ProductSerial::query()->where('status', ProductSerial::STATUS_DISPATCHED)->count())->toBe(2)
        ->and((string) PosOrderItem::query()->firstOrFail()->shortage_quantity)->toBe('0.00');
});

test('stocktake memakai akun lawan kustom dan menolak akun kliring sendiri', function () {
    $world = pos11World(['stock_quantity' => '5.00']);
    $variance = pos11CreatePendingVariance($world);

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload([
        'resolution_mode' => 'resolved_via_stocktake',
        'counter_account_id' => $world['accounts']['21160']->id,
    ]))->assertStatus(422)
        ->assertJsonPath('error_code', 'pos.stock_variance_counter_account_invalid');

    $counter = Account::factory()->create([
        'coa_version_id' => $world['coa']->id,
        'code' => '52220',
        'name' => 'Selisih Kurang Persediaan',
        'type' => 'expense',
        'normal_balance' => 'debit',
        'level' => 3,
        'is_active' => true,
    ]);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload([
        'resolution_mode' => 'resolved_via_stocktake',
        'counter_account_id' => $counter->id,
    ]))->assertOk();

    $entry = JournalEntry::query()
        ->where('source_type', PosStockVariance::class)
        ->where('source_id', $variance->id)
        ->firstOrFail();
    $lines = pos11JournalLines($entry);

    expect($lines['21160'])->toBe(['debit' => '10000.00', 'credit' => '0.00'])
        ->and($lines['52220'])->toBe(['debit' => '0.00', 'credit' => '10000.00']);
});

test('index dan show back-office memakai scope perusahaan/cabang dan route key ULID', function () {
    $world = pos11World(['stock_quantity' => '5.00']);
    $first = pos11CreatePendingVariance($world);
    $second = pos11CreatePendingVariance($world, ['quantity' => '2.00', 'allocated' => '1.00']);

    $otherWorld = pos11World(['stock_quantity' => '5.00']);
    $foreign = pos11CreatePendingVariance($otherWorld, ['journals' => false]);

    Sanctum::actingAs($world['user']);

    $response = $this->getJson('/api/pos/stock-variances?status=pending_review&per_page=50')->assertOk();
    $rows = collect($response->json('data'));

    expect($rows)->toHaveCount(2)
        ->and($rows->pluck('ulid')->all())->toContain($first->ulid)
        ->and($rows->pluck('ulid')->all())->toContain($second->ulid)
        ->and($rows->every(fn (array $row): bool => $row['company_id'] === $world['company']->id))->toBeTrue()
        ->and($rows->first()['pos_order'])->not->toBeNull()
        ->and($rows->first()['product']['name'])->toBe('Kopi Susu Gula Aren');

    $this->getJson('/api/pos/stock-variances?product_id=' . $world['product']->id . '&branch_id=' . $world['branch']->id)
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/pos/stock-variances/' . $first->ulid)
        ->assertOk()
        ->assertJsonPath('data.ulid', $first->ulid)
        ->assertJsonPath('data.warehouse.name', 'Gudang Toko');

    $this->getJson('/api/pos/stock-variances/' . $foreign->ulid)->assertNotFound();

    config(['ulid.numeric_route_fallback' => false]);
    $this->getJson('/api/pos/stock-variances/' . $first->id)->assertNotFound();
});

test('keamanan: token kasir ditolak, izin reconcile wajib, lintas cabang 404, dan rekonsiliasi ulang 409', function () {
    $world = pos11World(['stock_quantity' => '5.00']);
    $variance = pos11CreatePendingVariance($world);

    $token = $world['user']->createToken('pos11-cashier', ['pos:operate']);
    $token->accessToken->forceFill(['pos_terminal_id' => $world['terminal']->id])->save();

    $this->withHeaders([
        'Authorization' => 'Bearer ' . $token->plainTextToken,
        'Accept' => 'application/json',
    ])->getJson('/api/pos/stock-variances')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.token_scope_restricted');

    $this->flushHeaders();

    $viewer = pos11User($world['branch'], ['pos.stock_variance.view']);
    Sanctum::actingAs($viewer);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertStatus(403);

    $otherBranch = Branch::factory()->create([
        'company_id' => $world['company']->id,
        'name' => 'Cabang Lain',
    ]);
    $branchUser = pos11User($otherBranch, [
        'pos.stock_variance.view',
        'pos.stock_variance.reconcile',
    ]);
    Sanctum::actingAs($branchUser);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertNotFound();

    Sanctum::actingAs($world['user']);

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertOk();

    $this->postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', pos11ReconcilePayload())
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.stock_variance_already_resolved');
});
