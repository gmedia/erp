<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\DocumentLotAllocation;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PeriodClosing;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('pos');

/**
 * Akun GL standar POS termasuk akun kliring kekurangan stok 21160 (T6C-POS-PR8, #1259).
 *
 * @return array<string, Account>
 */
function pos8Accounts(CoaVersion $coa): array
{
    $definitions = [
        '11300' => ['Persediaan', 'asset', 'debit'],
        '51000' => ['Harga Pokok Penjualan', 'expense', 'debit'],
        '41000' => ['Pendapatan Penjualan', 'revenue', 'credit'],
        '41900' => ['Diskon Penjualan', 'revenue', 'debit'],
        '21300' => ['PPN Keluaran', 'liability', 'credit'],
        '11140' => ['Kas Laci POS', 'asset', 'debit'],
        '11130' => ['Kliring Payment Gateway', 'asset', 'debit'],
        '52210' => ['Beban Payment Gateway', 'expense', 'debit'],
        '41850' => ['Selisih Lebih Kas POS', 'revenue', 'credit'],
        '52220' => ['Selisih Kurang Kas POS', 'expense', 'debit'],
        '21160' => ['POS Inventory Shortage Clearing', 'liability', 'credit'],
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
function pos8Settings(array $accounts): void
{
    $keys = [
        'payment_gateway_clearing_account_id' => '11130',
        'payment_gateway_fee_expense_account_id' => '52210',
        'tax_ppn_output_default_account_id' => '21300',
        'pos_cash_overage_account_id' => '41850',
        'pos_cash_shortage_account_id' => '52220',
        'pos_cash_register_default_account_id' => '11140',
        'pos_inventory_shortage_clearing_account_id' => '21160',
    ];

    foreach ($keys as $key => $code) {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => 'accounting', 'value' => (string) $accounts[$code]->id, 'type' => 'string'],
        );
    }
}

function pos8Cashier(Branch $branch): User
{
    $user = User::factory()->create();
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $permission = Permission::query()->firstOrCreate(
        ['name' => 'pos.operate'],
        ['display_name' => 'Operasikan Kasir POS'],
    );
    $employee->permissions()->sync([$permission->id]);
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
 * @return array<string, mixed>
 */
function pos8World(array $options = []): array
{
    $company = Company::factory()->create(['name' => 'PT Contoh Nusantara']);
    $branch = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Utama']);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id, 'name' => 'Gudang Toko']);

    $year = (int) now()->year;
    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);

    $accounts = pos8Accounts($coa);
    pos8Settings($accounts);

    $taxGroup = TaxGroup::factory()->create([
        'company_id' => $company->id,
        'code' => 'PPN-POS8-' . $company->id,
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    $taxRule = TaxRule::factory()->create([
        'company_id' => $company->id,
        'tax_group_id' => $taxGroup->id,
        'code' => 'PPN-POS8-OUT-' . $company->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => '1.00000000',
        'is_inclusive' => false,
        'is_withholding' => false,
        'account_id' => $accounts['21300']->id,
        'effective_from' => now()->subYear()->toDateString(),
        'effective_to' => null,
        'is_active' => true,
    ]);

    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Umum',
        'status' => 'active',
    ]);
    $unit = Unit::factory()->create();
    $cost = (string) ($options['stock_cost'] ?? '5000.00');
    $tracking = (string) ($options['tracking'] ?? Product::TRACKING_NONE);
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'name' => 'Kopi Susu Gula Aren',
        'selling_price' => (string) ($options['product_price'] ?? '100000.00'),
        'cost' => $cost,
        'tracking_mode' => $tracking,
        'status' => 'active',
    ]);

    $user = pos8Cashier($branch);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-08',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $accounts['11140']->id,
        'default_walkin_customer_id' => $customer->id,
        'require_payment_proof' => (bool) ($options['require_proof'] ?? false),
        'rounding_step' => (int) ($options['rounding_step'] ?? 0),
        'receipt_header' => 'Jl. Contoh No. 1',
        'receipt_footer' => 'Terima kasih',
        'is_active' => true,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-POS8-' . $company->id,
        'cashier_user_id' => $user->id,
        'opened_at' => now(),
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-pos8-' . $company->id,
    ]);

    $stockQuantity = (string) ($options['stock_quantity'] ?? '100.00');
    $lots = [];
    $serials = [];

    if ($tracking === Product::TRACKING_LOT) {
        $lot = ProductLot::factory()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'lot_number' => 'LOT-POS8-0001',
            'expiry_date' => $options['lot_expiry'] ?? now()->addYear()->toDateString(),
            'qty_on_hand' => $stockQuantity,
            'qty_reserved' => '0.00',
            'unit_cost' => $cost,
            'status' => $options['lot_status'] ?? ProductLot::STATUS_ACTIVE,
        ]);
        $lots[] = $lot;
    }

    if ($tracking === Product::TRACKING_SERIAL) {
        $serialNumbers = $options['serial_numbers'] ?? ['SN-POS8-0001', 'SN-POS8-0002'];
        $dispatched = $options['dispatched_serials'] ?? [];
        $stockQuantity = number_format(count($serialNumbers), 2, '.', '');

        foreach ($serialNumbers as $serialNumber) {
            $serials[] = ProductSerial::factory()->create([
                'branch_id' => $branch->id,
                'company_id' => $company->id,
                'product_id' => $product->id,
                'warehouse_id' => $warehouse->id,
                'serial_number' => $serialNumber,
                'status' => in_array($serialNumber, $dispatched, true)
                    ? ProductSerial::STATUS_DISPATCHED
                    : ProductSerial::STATUS_IN_STOCK,
            ]);
        }
    }

    StockMovement::query()->create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $stockQuantity,
        'quantity_out' => '0.00',
        'balance_after' => $stockQuantity,
        'unit_cost' => $cost,
        'average_cost_after' => $cost,
        'reference_number' => 'GR-POS8-' . $company->id,
        'moved_at' => now()->subYears(2),
        'created_by' => $user->id,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'fiscalYear' => $fiscalYear,
        'coa' => $coa,
        'accounts' => $accounts,
        'taxGroup' => $taxGroup,
        'taxRule' => $taxRule,
        'customer' => $customer,
        'unit' => $unit,
        'product' => $product,
        'user' => $user,
        'terminal' => $terminal,
        'shift' => $shift,
        'lots' => $lots,
        'serials' => $serials,
    ];
}

function pos8Token(User $user, PosTerminal $terminal): string
{
    $newToken = $user->createToken('pos8-test', ['pos:operate']);
    $newToken->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return $newToken->plainTextToken;
}

/**
 * @return array<string, string>
 */
function pos8Headers(string $token): array
{
    return [
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function pos8Payload(array $world, array $overrides = []): array
{
    $order = array_merge([
        'client_idempotency_key' => 'pos8-' . str()->ulid(),
        'transacted_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => (string) $world['product']->selling_price,
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '111000.00',
        ]],
    ], $overrides);

    return ['orders' => [$order]];
}

/**
 * @return array<string, array{debit: string, credit: string}>
 */
function pos8JournalLines(JournalEntry $entry): array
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

function pos8AssertBalanced(JournalEntry $entry): void
{
    $debit = '0.00';
    $credit = '0.00';

    foreach ($entry->lines()->get() as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    expect(bccomp($debit, $credit, 2))->toBe(0, "Jurnal {$entry->entry_number} tidak seimbang: {$debit} vs {$credit}");
}

function pos8ProvisionalJournal(PosOrder $order): JournalEntry
{
    return JournalEntry::query()
        ->where('source_type', PosOrder::class)
        ->where('source_id', $order->id)
        ->where('description', 'like', 'POS Provisional Cost of Goods Sold%')
        ->firstOrFail();
}

function pos8InventoryJournalCredit(PosOrder $order): string
{
    $credit = '0.00';

    foreach (JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->get() as $entry) {
        $lines = pos8JournalLines($entry);
        $credit = bcadd($credit, $lines['11300']['credit'] ?? '0.00', 2);
    }

    return $credit;
}

test('sync offline stok penuh memotong stok, menjurnal HPP normal, dan tanpa variance', function () {
    $world = pos8World(['stock_quantity' => '10.00']);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-full-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222000.00']],
    ]))->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_ALLOCATED);

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect((string) $item->allocated_quantity)->toBe('2.00')
        ->and((string) $item->shortage_quantity)->toBe('0.00')
        ->and(bccomp((string) $movement->quantity_out, '2.00', 2))->toBe(0)
        ->and((string) $movement->unit_cost)->toBe('5000.00')
        ->and(PosStockVariance::query()->count())->toBe(0);

    $sales = $order->salesJournalEntry;
    $cogs = $order->cogsJournalEntry;

    expect($sales)->not->toBeNull()->and($cogs)->not->toBeNull();
    pos8AssertBalanced($sales);
    pos8AssertBalanced($cogs);

    $cogsLines = pos8JournalLines($cogs);

    expect($cogsLines['51000']['debit'])->toBe('10000.00')
        ->and($cogsLines['11300']['credit'])->toBe('10000.00')
        ->and(pos8InventoryJournalCredit($order))->toBe('10000.00');

    expect((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('222000.00');
});

test('sync offline stok kurang parsial tetap 200, variance pending_review, dan GL 11300 cocok kartu stok', function () {
    $world = pos8World(['stock_quantity' => '1.00']);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-partial-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '3.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '333000.00']],
    ]))->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING);

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();
    $variance = PosStockVariance::query()->firstOrFail();

    expect((string) $item->allocated_quantity)->toBe('1.00')
        ->and((string) $item->shortage_quantity)->toBe('2.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_NOT_APPLICABLE)
        ->and(bccomp((string) $movement->quantity_out, '1.00', 2))->toBe(0)
        ->and((string) $variance->status)->toBe(PosStockVariance::STATUS_PENDING_REVIEW)
        ->and((string) $variance->shortage_quantity)->toBe('2.00')
        ->and((string) $variance->provisional_unit_cost)->toBe('5000.00')
        ->and((string) $variance->provisional_cogs_amount)->toBe('10000.00');

    $cogs = $order->cogsJournalEntry;
    expect($cogs)->not->toBeNull();
    pos8AssertBalanced($cogs);

    $cogsLines = pos8JournalLines($cogs);
    expect($cogsLines['51000']['debit'])->toBe('5000.00')
        ->and($cogsLines['11300']['credit'])->toBe('5000.00');

    $provisional = pos8ProvisionalJournal($order);
    pos8AssertBalanced($provisional);

    $provisionalLines = pos8JournalLines($provisional);
    expect($provisionalLines['51000']['debit'])->toBe('10000.00')
        ->and($provisionalLines['21160']['credit'])->toBe('10000.00');

    // Nilai GL 11300 wajib sama persis dengan kartu stok (qty keluar x unit cost movement).
    $stockValue = bcmul((string) $movement->quantity_out, (string) $movement->unit_cost, 2);

    expect(pos8InventoryJournalCredit($order))->toBe($stockValue)
        ->and((string) $order->cogs_total)->toBe('5000.00');
});

test('sync offline lot kedaluwarsa tidak membuat lot negatif dan tetap menyimpan omzet', function () {
    $world = pos8World([
        'tracking' => Product::TRACKING_LOT,
        'stock_quantity' => '2.00',
        'lot_status' => ProductLot::STATUS_EXPIRED,
        'lot_expiry' => now()->subDay()->toDateString(),
    ]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-expired-lot-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222000.00']],
    ]))->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING);

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $lot = ProductLot::query()->firstOrFail();
    $variance = PosStockVariance::query()->firstOrFail();

    expect(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and((string) $item->allocated_quantity)->toBe('0.00')
        ->and((string) $item->shortage_quantity)->toBe('2.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_PENDING_ASSIGNMENT)
        ->and((string) $variance->tracking_mode)->toBe(Product::TRACKING_LOT)
        ->and((string) $variance->status)->toBe(PosStockVariance::STATUS_PENDING_REVIEW)
        ->and(bccomp((string) $lot->qty_on_hand, '0.00', 2))->toBeGreaterThanOrEqual(0)
        ->and((string) $order->cogs_total)->toBe('0.00')
        ->and($order->cogs_journal_entry_id)->toBeNull();

    $provisional = pos8ProvisionalJournal($order);
    pos8AssertBalanced($provisional);

    $lines = pos8JournalLines($provisional);
    expect($lines['51000']['debit'])->toBe('10000.00')
        ->and($lines['21160']['credit'])->toBe('10000.00')
        ->and(pos8InventoryJournalCredit($order))->toBe('0.00');
});

test('sync offline serial hanya mengalokasikan serial in_stock yang dipindai', function () {
    $world = pos8World([
        'tracking' => Product::TRACKING_SERIAL,
        'serial_numbers' => ['SN-POS8-0001', 'SN-POS8-0002'],
        'dispatched_serials' => ['SN-POS8-0002'],
    ]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-serial-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
            'scanned_serial_numbers' => ['SN-POS8-0001', 'SN-POS8-0002'],
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $variance = PosStockVariance::query()->firstOrFail();

    expect($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and((string) $item->allocated_quantity)->toBe('1.00')
        ->and((string) $item->shortage_quantity)->toBe('1.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_PENDING_ASSIGNMENT)
        ->and((string) $variance->tracking_mode)->toBe(Product::TRACKING_SERIAL)
        ->and(ProductSerial::query()->where('serial_number', 'SN-POS8-0001')->value('status'))->toBe(ProductSerial::STATUS_DISPATCHED)
        ->and(ProductSerial::query()->where('serial_number', 'SN-POS8-0002')->value('status'))->toBe(ProductSerial::STATUS_DISPATCHED);

    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect(bccomp((string) $movement->quantity_out, '1.00', 2))->toBe(0)
        ->and(pos8InventoryJournalCredit($order))->toBe(bcmul((string) $movement->quantity_out, (string) $movement->unit_cost, 2));
});

test('sync offline menyimpan bukti bayar pending_upload lalu dapat disusulkan', function () {
    Storage::fake('local');
    Storage::fake('public');

    $world = pos8World(['require_proof' => true]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-proof-0001',
        'payments' => [[
            'method' => PosPayment::METHOD_BANK_TRANSFER,
            'amount' => '111000.00',
        ]],
    ]))->assertOk();

    $paymentUlid = (string) $response->json('data.0.order.payments.0.ulid');

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.payments.0.proof_status'))->toBe(PosPayment::PROOF_PENDING_UPLOAD)
        ->and($response->json('data.0.order.payments.0.proof_upload_path'))->toBeNull();

    $upload = completedChunkedUpload($world['user'], 'pos_payment_proof', 'struk-transfer.jpg');

    $proof = $this->withHeaders($headers)
        ->postJson("/api/pos/v1/payments/{$paymentUlid}/proof", ['upload_id' => $upload->id])
        ->assertOk();

    $path = (string) $proof->json('data.proof_upload_path');

    expect($proof->json('data.proof_status'))->toBe(PosPayment::PROOF_UPLOADED)
        ->and($path)->not->toBe('');

    Storage::disk('public')->assertExists($path);
});

test('double sync batch dengan client_idempotency_key sama tidak menggandakan pesanan, stok, atau jurnal', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $payload = pos8Payload($world, ['client_idempotency_key' => 'sync-idem-0001']);

    $first = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', $payload)->assertOk();
    $second = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', $payload)->assertOk();

    expect($first->json('data.0.sync_outcome'))->toBe('synced')
        ->and($second->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and($second->json('data.0.order.ulid'))->toBe($first->json('data.0.order.ulid'));

    $order = PosOrder::query()->firstOrFail();

    expect(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->where('reference_id', $order->id)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->count())->toBe(2);
});

test('sync offline melewati period closing memakai effective_posting_date April tetapi masa pajak Maret', function () {
    // Patok waktu setelah April agar effective_posting_date April jatuh di masa lalu dan
    // penjaga kronologis movement memakai now() seperti yang diuji.
    Carbon::setTestNow('2027-05-15 10:00:00');

    try {
        $world = pos8World();
        $year = (int) now()->year;

        PeriodClosing::factory()->create([
            'fiscal_year_id' => $world['fiscalYear']->id,
            'company_id' => $world['company']->id,
            'period_year' => $year,
            'period_month' => 3,
            'closing_type' => 'monthly',
            'status' => 'closed',
            'retained_earnings_account_id' => $world['accounts']['41000']->id,
            'created_by' => $world['user']->id,
        ]);

        $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

        $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
            'client_idempotency_key' => 'sync-closed-period-0001',
            'transacted_at' => "{$year}-03-31 22:15:00",
            'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
            'counterparty_name' => 'PT Pembeli Korporat',
            'counterparty_npwp_16' => '0123456789012345',
            'counterparty_nitku_22' => '0123456789012345678901',
        ]))->assertOk();

        $order = PosOrder::query()->firstOrFail();
        $movement = StockMovement::query()
            ->where('reference_type', PosOrder::class)
            ->where('reference_id', $order->id)
            ->firstOrFail();

        expect($response->json('data.0.sync_outcome'))->toBe('synced')
            ->and($order->effective_posting_date->format('Y-m-d'))->toBe("{$year}-04-01")
            ->and($order->tax_period_year)->toBe($year)
            ->and($order->tax_period_month)->toBe(3)
            ->and((string) $order->tax_status)->toBe(PosOrder::TAX_STATUS_PENDING_CLOSED_PERIOD_REVIEW)
            ->and($order->salesJournalEntry?->entry_date->format('Y-m-d'))->toBe("{$year}-04-01")
            // Penjaga kronologis: movement stok jatuh di now() (bukan tanggal efektif lampau) agar
            // rebuildBalances tidak menulis ulang unit_cost historis movement yang sudah ada.
            ->and($movement->moved_at->format('Y-m-d'))->toBe(now()->toDateString());
    } finally {
        Carbon::setTestNow();
    }
});

test('sync offline tanpa AccountMapping tahun fiskal baru menyimpan late_period_review tanpa kehilangan data', function () {
    $world = pos8World();
    $nextYear = (int) now()->year + 1;

    $nextFiscalYear = FiscalYear::factory()->create([
        'name' => (string) $nextYear,
        'start_date' => "{$nextYear}-01-01",
        'end_date' => "{$nextYear}-12-31",
        'status' => 'open',
    ]);
    CoaVersion::factory()->create(['fiscal_year_id' => $nextFiscalYear->id, 'status' => 'active']);

    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-late-period-0001',
        'transacted_at' => "{$nextYear}-01-15 10:00:00",
        'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
        'counterparty_name' => 'PT Pembeli Korporat',
        'counterparty_npwp_16' => '0123456789012345',
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();

    expect($response->json('data.0.sync_outcome'))->toBe('late_period_review')
        ->and((string) $order->status)->toBe(PosOrder::STATUS_LATE_PERIOD_REVIEW)
        ->and($order->effective_posting_date->format('Y-m-d'))->toBe("{$nextYear}-01-15")
        ->and($order->sales_journal_entry_id)->toBeNull()
        ->and($order->cogs_journal_entry_id)->toBeNull()
        ->and(PosOrderItem::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('sync open bill offline idempoten tanpa memotong stok atau menjurnal', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $payload = pos8Payload($world, [
        'client_idempotency_key' => 'sync-open-bill-0001',
        'mode' => 'open_bill',
        'payments' => [],
    ]);

    $first = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/open-bills/sync', $payload)->assertOk();
    $second = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/open-bills/sync', $payload)->assertOk();

    expect($first->json('data.0.sync_outcome'))->toBe('open_bill_synced')
        ->and($first->json('data.0.order.status'))->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($second->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('sync offline lot aktif teralokasi parsial tanpa lot negatif', function () {
    $world = pos8World([
        'tracking' => Product::TRACKING_LOT,
        'stock_quantity' => '1.00',
        'lot_expiry' => now()->addYear()->toDateString(),
    ]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-lot-partial-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '3.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '333000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $lot = ProductLot::query()->firstOrFail();
    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();
    $variance = PosStockVariance::query()->firstOrFail();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and((string) $item->allocated_quantity)->toBe('1.00')
        ->and((string) $item->shortage_quantity)->toBe('2.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_PENDING_ASSIGNMENT)
        ->and(bccomp((string) $movement->quantity_out, '1.00', 2))->toBe(0)
        ->and((string) $lot->fresh()->qty_on_hand)->toBe('0.00')
        ->and((string) $variance->tracking_mode)->toBe(Product::TRACKING_LOT)
        ->and((string) $variance->shortage_quantity)->toBe('2.00')
        ->and((string) $order->cogs_total)->toBe('5000.00');
});

test('sync offline backdated tidak memilih lot yang kedaluwarsa sebelum tanggal movement', function () {
    $world = pos8World([
        'tracking' => Product::TRACKING_LOT,
        'stock_quantity' => '2.00',
        // Lot masih berlaku pada effective_posting_date (3 hari lalu) tetapi sudah kedaluwarsa
        // sebelum tanggal movement efektif (now). pickingQuery() akan menolak lot ini, jadi
        // perencanaan harus memakai tanggal movement agar tidak berakhir 422 wms.lot_insufficient.
        'lot_expiry' => now()->subDay()->toDateString(),
    ]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-lot-expiry-gap-0001',
        'transacted_at' => now()->subDays(3)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and((string) $item->allocated_quantity)->toBe('0.00')
        ->and((string) $item->shortage_quantity)->toBe('2.00')
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_PENDING_ASSIGNMENT)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and((string) PosStockVariance::query()->firstOrFail()->tracking_mode)->toBe(Product::TRACKING_LOT)
        ->and((string) $order->cogs_total)->toBe('0.00');
});

test('sync offline dua baris SKU sama tidak mengover-alokasi stok tersedia', function () {
    $world = pos8World(['stock_quantity' => '3.00']);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-duplicate-sku-0001',
        'items' => [
            [
                'product_id' => $world['product']->id,
                'quantity' => '2.00',
                'unit_price' => '100000.00',
            ],
            [
                'product_id' => $world['product']->id,
                'quantity' => '2.00',
                'unit_price' => '100000.00',
            ],
        ],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '444000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $items = PosOrderItem::query()->orderBy('id')->get();
    $movements = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->orderBy('id')
        ->get();
    $totalOut = '0.00';

    foreach ($movements as $movement) {
        $totalOut = bcadd($totalOut, (string) $movement->quantity_out, 2);
    }

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and($items)->toHaveCount(2)
        ->and((string) $items[0]->allocated_quantity)->toBe('2.00')
        ->and((string) $items[0]->shortage_quantity)->toBe('0.00')
        ->and((string) $items[1]->allocated_quantity)->toBe('1.00')
        ->and((string) $items[1]->shortage_quantity)->toBe('1.00')
        ->and($movements)->toHaveCount(2)
        ->and(bccomp($totalOut, '3.00', 2))->toBe(0)
        ->and((string) PosStockVariance::query()->firstOrFail()->shortage_quantity)->toBe('1.00')
        ->and((string) $order->cogs_total)->toBe('15000.00');
});

test('sync offline dua baris SKU serial sama tidak mengklaim serial yang sama dua kali', function () {
    $world = pos8World([
        'tracking' => Product::TRACKING_SERIAL,
        'serial_numbers' => ['SN-POS8-0001', 'SN-POS8-0002'],
    ]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-duplicate-serial-0001',
        'items' => [
            [
                'product_id' => $world['product']->id,
                'quantity' => '2.00',
                'unit_price' => '100000.00',
                'scanned_serial_numbers' => ['SN-POS8-0001', 'SN-POS8-0002'],
            ],
            [
                'product_id' => $world['product']->id,
                'quantity' => '2.00',
                'unit_price' => '100000.00',
                'scanned_serial_numbers' => ['SN-POS8-0001', 'SN-POS8-0002'],
            ],
        ],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '444000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $items = PosOrderItem::query()->orderBy('id')->get();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and((string) $items[0]->allocated_quantity)->toBe('2.00')
        ->and((string) $items[0]->shortage_quantity)->toBe('0.00')
        ->and((string) $items[1]->allocated_quantity)->toBe('0.00')
        ->and((string) $items[1]->shortage_quantity)->toBe('2.00')
        ->and(DocumentLotAllocation::query()
            ->where('document_item_type', 'pos_order_items')
            ->where('document_item_id', $items[0]->id)
            ->count())->toBe(2)
        ->and(DocumentLotAllocation::query()
            ->where('document_item_type', 'pos_order_items')
            ->where('document_item_id', $items[1]->id)
            ->count())->toBe(0)
        ->and(ProductSerial::query()->where('status', ProductSerial::STATUS_IN_STOCK)->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->where('reference_id', $order->id)->count())->toBe(1);
});

test('batch dengan client_idempotency_key duplikat diproses sekali', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $order = pos8Payload($world, ['client_idempotency_key' => 'sync-batch-duplicate-0001'])['orders'][0];

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', [
        'orders' => [$order, $order],
    ])->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.1.sync_outcome'))->toBe('already_synced')
        ->and($response->json('data.1.order.ulid'))->toBe($response->json('data.0.order.ulid'))
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->count())->toBe(2);
});

test('retry sync idempoten dengan upload_id yang sudah terpakai tetap 200', function () {
    Storage::fake('local');
    Storage::fake('public');

    $world = pos8World(['require_proof' => true]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $upload = completedChunkedUpload($world['user'], 'pos_payment_proof', 'struk-retry-sync.jpg');

    $payload = pos8Payload($world, [
        'client_idempotency_key' => 'sync-upload-retry-0001',
        'payments' => [[
            'method' => PosPayment::METHOD_BANK_TRANSFER,
            'amount' => '111000.00',
            'upload_id' => $upload->id,
        ]],
    ]);

    $first = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', $payload)->assertOk();
    $second = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', $payload)->assertOk();

    expect($first->json('data.0.sync_outcome'))->toBe('synced')
        ->and($first->json('data.0.order.payments.0.proof_status'))->toBe(PosPayment::PROOF_UPLOADED)
        ->and($second->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and($second->json('data.0.order.ulid'))->toBe($first->json('data.0.order.ulid'))
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and($upload->fresh()->used_at)->not->toBeNull();
});

test('batch menolak dua pesanan baru dengan upload_id yang sama', function () {
    Storage::fake('local');
    Storage::fake('public');

    $world = pos8World(['require_proof' => true]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $upload = completedChunkedUpload($world['user'], 'pos_payment_proof', 'struk-batch-duplicate.jpg');

    $payment = [
        'method' => PosPayment::METHOD_BANK_TRANSFER,
        'amount' => '111000.00',
        'upload_id' => $upload->id,
    ];

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', [
        'orders' => [
            pos8Payload($world, [
                'client_idempotency_key' => 'sync-upload-batch-a-0001',
                'payments' => [$payment],
            ])['orders'][0],
            pos8Payload($world, [
                'client_idempotency_key' => 'sync-upload-batch-b-0001',
                'payments' => [$payment],
            ])['orders'][0],
        ],
    ]);

    $response->assertStatus(422)->assertJsonValidationErrors(['orders.1.payments.0.upload_id']);

    expect(PosOrder::query()->count())->toBe(0)
        ->and($upload->fresh()->used_at)->toBeNull();
});

test('sync offline tanpa periode terbuka dan dua CoaVersion aktif dikarantina tanpa 422 coa_ambiguous', function () {
    $world = pos8World(['tracking' => Product::TRACKING_LOT]);

    // Dua CoaVersion aktif pada tahun fiskal yang sama: resolveVersion() ambigu. Karena
    // postingDate null, persistPayments tidak boleh memanggil resolveLeafCounterpart (422).
    CoaVersion::factory()->create([
        'fiscal_year_id' => $world['fiscalYear']->id,
        'status' => 'active',
    ]);

    $futureDate = now()->addYears(5)->toDateString();
    $future = $futureDate . ' 10:00:00';
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-late-null-posting-0001',
        'transacted_at' => $future,
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $payment = PosPayment::query()->firstOrFail();

    expect($response->json('data.0.sync_outcome'))->toBe('late_period_review')
        ->and((string) $order->status)->toBe(PosOrder::STATUS_LATE_PERIOD_REVIEW)
        ->and((string) $order->stock_reconciliation_status)->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and($order->effective_posting_date->format('Y-m-d'))->toBe($futureDate)
        ->and((string) $item->lot_reconciliation_status)->toBe(PosOrderItem::LOT_PENDING_ASSIGNMENT)
        ->and($payment->target_account_id)->toBe($world['accounts']['11140']->id)
        ->and($order->sales_journal_entry_id)->toBeNull()
        ->and($order->cogs_journal_entry_id)->toBeNull()
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('payload pesanan tunggal tanpa pembungkus orders dinormalisasi', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));
    $order = pos8Payload($world, ['client_idempotency_key' => 'sync-single-payload-0001'])['orders'][0];

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', $order)->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(1);
});

test('sync offline menghitung diskon, pembulatan kas, dan MDR non-tunai', function () {
    $world = pos8World(['rounding_step' => 100]);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-discount-rounding-mdr-0001',
        'discount_amount' => '1000.00',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
            'discount_amount' => '5000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_QRIS_STATIC,
            'amount' => '104300.00',
            'mdr_fee_amount' => '2400.00',
        ]],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $payment = PosPayment::query()->firstOrFail();
    $sales = $order->salesJournalEntry;

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and((string) $order->subtotal)->toBe('100000.00')
        ->and((string) $order->discount_amount)->toBe('6000.00')
        ->and((string) $order->dpp_amount)->toBe('94000.00')
        ->and((string) $order->tax_amount)->toBe('10340.00')
        ->and((string) $order->rounding_amount)->toBe('-40.00')
        ->and((string) $order->grand_total)->toBe('104300.00')
        ->and((string) $payment->amount)->toBe('104300.00')
        ->and((string) $payment->mdr_fee_amount)->toBe('2400.00')
        ->and((string) $payment->net_amount)->toBe('101900.00');

    expect($sales)->not->toBeNull();
    pos8AssertBalanced($sales);

    $lines = pos8JournalLines($sales);

    expect($lines['41000']['credit'])->toBe('100000.00')
        ->and($lines['21300']['credit'])->toBe('10340.00')
        ->and($lines['41900']['debit'])->toBe('6000.00')
        ->and($lines['52220']['debit'])->toBe('40.00')
        ->and($lines['52210']['debit'])->toBe('2400.00');
});

test('sync offline menolak unit_id yang tidak sesuai produk', function () {
    $world = pos8World();
    $otherUnit = Unit::factory()->create();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-unit-mismatch-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'unit_id' => $otherUnit->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
    ]));

    $response->assertStatus(422)->assertJsonValidationErrors(['items.0.unit_id']);
    expect(PosOrder::query()->count())->toBe(0);
});

test('sync offline menolak pos_shift_id milik terminal perusahaan lain', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $otherCompany = Company::factory()->create(['name' => 'PT Tenant Lain']);
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);
    $otherWarehouse = Warehouse::factory()->create(['branch_id' => $otherBranch->id]);
    $otherTerminal = PosTerminal::query()->create([
        'company_id' => $otherCompany->id,
        'branch_id' => $otherBranch->id,
        'warehouse_id' => $otherWarehouse->id,
        'code' => 'KSR-LAIN',
        'name' => 'Kasir Tenant Lain',
        'cash_drawer_account_id' => $world['accounts']['11140']->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'is_active' => true,
    ]);
    $otherShift = PosShift::query()->create([
        'company_id' => $otherCompany->id,
        'branch_id' => $otherBranch->id,
        'warehouse_id' => $otherWarehouse->id,
        'pos_terminal_id' => $otherTerminal->id,
        'shift_number' => 'SFT-LAIN-0001',
        'cashier_user_id' => $world['user']->id,
        'opened_at' => now(),
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-tenant-lain-0001',
    ]);

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-shift-idor-0001',
        'pos_shift_id' => $otherShift->id,
    ]));

    $response->assertStatus(422)->assertJsonValidationErrors(['pos_shift_id']);
    expect(PosOrder::query()->count())->toBe(0);
});

test('sync offline tidak mencocokkan produk atau pelanggan global milik cabang perusahaan lain', function () {
    $world = pos8World();
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    $otherCompany = Company::factory()->create(['name' => 'PT Tenant Global']);
    $otherBranch = Branch::factory()->create(['company_id' => $otherCompany->id]);

    $foreignProduct = Product::factory()->create([
        'branch_id' => $otherBranch->id,
        'unit_id' => $world['unit']->id,
        'selling_price' => '100000.00',
        'status' => 'active',
    ]);
    $foreignProduct->forceFill(['company_id' => null])->saveQuietly();

    $productResponse = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-global-product-idor-0001',
        'items' => [[
            'product_id' => $foreignProduct->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
    ]));

    $productResponse->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id']);

    $foreignCustomer = Customer::factory()->create([
        'company_id' => $otherCompany->id,
        'branch_id' => $otherBranch->id,
        'name' => 'Pelanggan Tenant Lain',
        'status' => 'active',
    ]);
    $foreignCustomer->forceFill(['company_id' => null])->saveQuietly();

    $customerResponse = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-global-customer-idor-0001',
        'customer_id' => $foreignCustomer->id,
    ]));

    $customerResponse->assertStatus(422)->assertJsonValidationErrors(['customer_id']);

    expect(PosOrder::query()->count())->toBe(0);
});

test('sync offline backdated setelah GoodsReceipt baru tidak menulis ulang biaya historis', function () {
    $world = pos8World(['stock_quantity' => '10.00', 'stock_cost' => '5000.00']);
    $headers = pos8Headers(pos8Token($world['user'], $world['terminal']));

    // GoodsReceipt baru: +10 @ 7000 setelah stok awal 10 @ 5000, rata-rata menjadi 6000.
    $newReceipt = StockMovement::query()->create([
        'product_id' => $world['product']->id,
        'warehouse_id' => $world['warehouse']->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '10.00',
        'quantity_out' => '0.00',
        'balance_after' => '20.00',
        'unit_cost' => '7000.00',
        'average_cost_after' => '6000.00',
        'reference_number' => 'GR-POS8-BARU-' . $world['company']->id,
        'moved_at' => now()->subHour(),
        'created_by' => $world['user']->id,
    ]);
    $oldReceipt = StockMovement::query()
        ->where('reference_number', 'GR-POS8-' . $world['company']->id)
        ->firstOrFail();

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders/sync', pos8Payload($world, [
        'client_idempotency_key' => 'sync-backdated-after-gr-0001',
        'transacted_at' => now()->subDays(2)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '111000.00']],
    ]))->assertOk();

    $order = PosOrder::query()->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $posMovement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($posMovement->moved_at->greaterThanOrEqualTo($newReceipt->moved_at))->toBeTrue()
        ->and((string) $posMovement->unit_cost)->toBe('6000.00')
        ->and((string) $item->unit_cost_snapshot)->toBe('6000.00')
        ->and((string) $order->cogs_total)->toBe('6000.00')
        // Riwayat biaya movement lama tidak boleh berubah karena sync backdated.
        ->and((string) $oldReceipt->fresh()->unit_cost)->toBe('5000.00')
        ->and((string) $oldReceipt->fresh()->average_cost_after)->toBe('5000.00')
        ->and((string) $newReceipt->fresh()->unit_cost)->toBe('7000.00')
        ->and((string) $newReceipt->fresh()->average_cost_after)->toBe('6000.00');
});
