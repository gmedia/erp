<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\SecurityLog;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class)->group('pos');

const POS9_PASSWORD = 'secret-password';

/**
 * Akun GL standar POS pada satu CoaVersion (termasuk kliring 21160).
 *
 * @return array<string, Account>
 */
function pos9Accounts(CoaVersion $coa): array
{
    $definitions = [
        '11300' => ['Persediaan', 'asset', 'debit'],
        '51000' => ['Harga Pokok Penjualan', 'expense', 'debit'],
        '41000' => ['Pendapatan Penjualan', 'revenue', 'credit'],
        '41900' => ['Diskon Penjualan', 'revenue', 'debit'],
        '21300' => ['PPN Keluaran', 'liability', 'credit'],
        '11140' => ['Kas Laci POS', 'asset', 'debit'],
        '11130' => ['Kliring Payment Gateway', 'asset', 'debit'],
        '21160' => ['Kliring Selisih Stok POS', 'liability', 'credit'],
        '52210' => ['Beban Payment Gateway', 'expense', 'debit'],
        '41850' => ['Selisih Lebih Kas POS', 'revenue', 'credit'],
        '52220' => ['Selisih Kurang Kas POS', 'expense', 'debit'],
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
function pos9Settings(array $accounts): void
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

/**
 * @param  list<string>  $permissions
 */
function pos9User(Branch $branch, array $permissions): User
{
    $user = User::factory()->create(['password' => Hash::make(POS9_PASSWORD)]);
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $ids = [];

    foreach ($permissions as $name) {
        $ids[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => $name],
        )->id;
    }

    $employee->permissions()->sync($ids);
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
function pos9World(array $options = []): array
{
    $company = Company::factory()->create(['name' => 'PT Contoh Retail']);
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

    $accounts = pos9Accounts($coa);
    pos9Settings($accounts);

    $taxGroup = TaxGroup::factory()->create([
        'company_id' => $company->id,
        'code' => 'PPN-POS9-' . $company->id,
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    $taxRule = TaxRule::factory()->create([
        'company_id' => $company->id,
        'tax_group_id' => $taxGroup->id,
        'code' => 'PPN-POS9-OUT-' . $company->id,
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
    $tracking = (string) ($options['tracking'] ?? Product::TRACKING_NONE);
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'name' => 'Kopi Susu Gula Aren',
        'selling_price' => '100000.00',
        'cost' => '5000.00',
        'tracking_mode' => $tracking,
        'status' => 'active',
    ]);

    $cashier = pos9User($branch, ['pos.operate']);
    $supervisor = pos9User($branch, ['pos.operate', 'pos.order.approve_void_refund']);
    $otherCashier = pos9User($branch, ['pos.operate']);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-09',
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $accounts['11140']->id,
        'default_walkin_customer_id' => $customer->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'receipt_header' => 'Jl. Contoh No. 1',
        'receipt_footer' => 'Terima kasih',
        'is_active' => true,
    ]);

    $shift = PosShift::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'pos_terminal_id' => $terminal->id,
        'shift_number' => 'SFT-POS9-' . $company->id,
        'cashier_user_id' => $cashier->id,
        'opened_at' => now(),
        'opening_cash_amount' => '0.00',
        'expected_cash_amount' => '0.00',
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-pos9-' . $company->id,
    ]);

    StockMovement::query()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '100.00',
        'quantity_out' => '0.00',
        'balance_after' => '100.00',
        'unit_cost' => '5000.00',
        'average_cost_after' => '5000.00',
        'reference_number' => 'GR-POS9-' . $company->id,
        'moved_at' => now()->subDay(),
        'created_by' => $cashier->id,
    ]);

    if ($tracking === Product::TRACKING_LOT) {
        ProductLot::query()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'lot_number' => 'LOT-POS9-01',
            'qty_on_hand' => '100.00',
            'qty_reserved' => '0.00',
            'unit_cost' => '5000.00',
            'status' => ProductLot::STATUS_ACTIVE,
        ]);
    }

    if ($tracking === Product::TRACKING_SERIAL) {
        ProductSerial::query()->create([
            'branch_id' => $branch->id,
            'company_id' => $company->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouse->id,
            'serial_number' => 'SN-POS9-01',
            'status' => ProductSerial::STATUS_IN_STOCK,
        ]);
    }

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'coa' => $coa,
        'accounts' => $accounts,
        'taxRule' => $taxRule,
        'customer' => $customer,
        'unit' => $unit,
        'product' => $product,
        'cashier' => $cashier,
        'supervisor' => $supervisor,
        'otherCashier' => $otherCashier,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

function pos9Token(User $user, PosTerminal $terminal): string
{
    $newToken = $user->createToken('pos9-test', ['pos:operate']);
    $newToken->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return $newToken->plainTextToken;
}

/**
 * @return array<string, string>
 */
function pos9Headers(string $token): array
{
    return [
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, string>
 */
function pos9SupervisorPayload(array $world, ?User $supervisor = null): array
{
    $supervisor ??= $world['supervisor'];

    return [
        'supervisor_email' => (string) $supervisor->email,
        'supervisor_password' => POS9_PASSWORD,
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function pos9OpenBill(array $world): array
{
    $headers = pos9Headers(pos9Token($world['cashier'], $world['terminal']));

    $response = test()->withHeaders($headers)->postJson('/api/pos/v1/orders', [
        'client_idempotency_key' => 'pos9-open-' . str()->ulid(),
        'mode' => 'open_bill',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
    ])->assertCreated();

    return [
        'headers' => $headers,
        'order' => PosOrder::query()->where('ulid', $response->json('data.ulid'))->firstOrFail(),
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $options
 * @return array<string, mixed>
 */
function pos9Checkout(array $world, array $options = []): array
{
    $quantity = (string) ($options['quantity'] ?? '1.00');
    $unitPrice = (string) ($options['unit_price'] ?? '100000.00');
    $grandTotal = (string) ($options['payment_amount'] ?? bcmul($quantity, '111000.00', 2));
    $headers = pos9Headers(pos9Token($world['cashier'], $world['terminal']));

    $response = test()->withHeaders($headers)->postJson('/api/pos/v1/orders', [
        'client_idempotency_key' => 'pos9-checkout-' . str()->ulid(),
        'mode' => 'checkout',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => $grandTotal,
        ]],
    ])->assertCreated();

    $order = PosOrder::query()
        ->where('ulid', $response->json('data.ulid'))
        ->with('items')
        ->firstOrFail();

    return ['headers' => $headers, 'order' => $order];
}

/**
 * @return array<string, array{debit: string, credit: string}>
 */
function pos9JournalLines(JournalEntry $entry): array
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

function pos9AssertBalanced(JournalEntry $entry): void
{
    $debit = '0.00';
    $credit = '0.00';

    foreach ($entry->lines()->get() as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    expect(bccomp($debit, $credit, 2))->toBe(0, "Jurnal {$entry->entry_number} tidak seimbang: {$debit} vs {$credit}");
}

test('kasir membatalkan open bill tanpa supervisor: status cancelled, tanpa stok dan jurnal', function () {
    $world = pos9World();
    $open = pos9OpenBill($world);

    test()->withHeaders($open['headers'])
        ->postJson("/api/pos/v1/orders/{$open['order']->ulid}/cancel", ['reason' => 'customer_request'])
        ->assertOk();

    $order = $open['order']->fresh();

    expect($order->status)->toBe(PosOrder::STATUS_CANCELLED)
        ->and((int) $order->voided_by_user_id)->toBe((int) $world['cashier']->id)
        ->and($order->void_reason)->toBe('customer_request')
        ->and(JournalEntry::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0);
});

test('void pesanan completed menolak tanpa supervisor, self-approval, dan supervisor tanpa izin', function () {
    $world = pos9World();
    $checkout = pos9Checkout($world);
    $ulid = $checkout['order']->ulid;
    $url = "/api/pos/v1/orders/{$ulid}/cancel";

    test()->withHeaders($checkout['headers'])
        ->postJson($url, ['reason' => 'customer_request'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.void_refund_supervisor_unauthorized');

    test()->withHeaders($checkout['headers'])
        ->postJson($url, [
            'reason' => 'customer_request',
            ...pos9SupervisorPayload($world, $world['cashier']),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.void_refund_self_approval_forbidden');

    test()->withHeaders($checkout['headers'])
        ->postJson($url, [
            'reason' => 'customer_request',
            ...pos9SupervisorPayload($world, $world['otherCashier']),
        ])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.void_refund_supervisor_unauthorized');

    expect($checkout['order']->fresh()->status)->toBe(PosOrder::STATUS_COMPLETED)
        ->and(SecurityLog::query()->where('event', 'pos_void_refund_self_approval_forbidden')->exists())->toBeTrue()
        ->and(SecurityLog::query()->where('event', 'pos_void_refund_supervisor_unauthorized')->exists())->toBeTrue();
});

test('void pesanan completed oleh supervisor berbeda memulihkan stok lot dan membalik jurnal', function () {
    $world = pos9World(['tracking' => Product::TRACKING_LOT]);
    $checkout = pos9Checkout($world);
    $order = $checkout['order'];
    $item = $order->items->first();

    PosStockVariance::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_order_id' => $order->id,
        'pos_order_item_id' => $item->id,
        'product_id' => $world['product']->id,
        'tracking_mode' => 'lot',
        'shortage_quantity' => '0.10',
        'provisional_unit_cost' => '5000.00',
        'provisional_cogs_amount' => '500.00',
        'status' => PosStockVariance::STATUS_PENDING_REVIEW,
    ]);

    expect((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('99.00');

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/cancel", [
            'reason' => 'void_reason',
            ...pos9SupervisorPayload($world),
        ])
        ->assertOk();

    $order = $order->fresh();
    $variance = PosStockVariance::query()->firstOrFail();

    expect($order->status)->toBe(PosOrder::STATUS_VOIDED)
        ->and((int) $order->voided_by_user_id)->toBe((int) $world['supervisor']->id)
        ->and($order->void_reason)->toBe('void_reason')
        ->and((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('100.00')
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('0.00')
        ->and($variance->status)->toBe(PosStockVariance::STATUS_VOIDED)
        ->and($variance->resolution_journal_entry_id)->not->toBeNull();

    $returnMovement = StockMovement::query()
        ->where('movement_type', 'pos_return')
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect((int) $returnMovement->warehouse_id)->toBe((int) $world['warehouse']->id)
        ->and(bccomp((string) $returnMovement->quantity_in, '1.00', 2))->toBe(0)
        ->and((string) $returnMovement->unit_cost)->toBe('5000.00');

    $entries = JournalEntry::query()
        ->where('source_type', PosOrder::class)
        ->where('source_id', $order->id)
        ->orderBy('id')
        ->get();

    expect($entries)->toHaveCount(5);

    foreach ($entries as $entry) {
        pos9AssertBalanced($entry);
    }

    $salesReversal = $entries->first(fn (JournalEntry $entry): bool => str_starts_with((string) $entry->description, 'Reversal POS Void '));
    $clearingReversal = $entries->first(fn (JournalEntry $entry): bool => str_contains((string) $entry->description, 'Inventory Clearing'));

    expect($salesReversal)->not->toBeNull()->and($clearingReversal)->not->toBeNull();

    $salesLines = pos9JournalLines($salesReversal);
    $clearingLines = pos9JournalLines($clearingReversal);

    expect($salesLines['41000']['debit'])->toBe('100000.00')
        ->and($salesLines['21300']['debit'])->toBe('11000.00')
        ->and($salesLines['11140']['credit'])->toBe('111000.00')
        ->and($clearingLines['21160']['debit'])->toBe('500.00')
        ->and($clearingLines['51000']['credit'])->toBe('500.00');
});

test('refund tunai ber-SoD membalik pendapatan/PPN ke laci, mengurangi kas shift, tanpa menambah stok', function () {
    $world = pos9World();
    $checkout = pos9Checkout($world, ['quantity' => '2.00', 'payment_amount' => '222000.00']);
    $order = $checkout['order'];
    $item = $order->items->first();
    $payload = [
        'client_idempotency_key' => 'pos9-refund-cash-1',
        'refund_mode' => PosRefund::MODE_CASH,
        'reason' => 'customer_request',
        'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
        ...pos9SupervisorPayload($world),
    ];

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", $payload)
        ->assertCreated()
        ->assertJsonPath('data.refund_mode', PosRefund::MODE_CASH)
        ->assertJsonPath('data.dpp_amount', '100000.00')
        ->assertJsonPath('data.tax_amount', '11000.00')
        ->assertJsonPath('data.grand_total', '111000.00');

    $refund = PosRefund::query()->firstOrFail();
    $journal = $refund->journalEntry;

    expect($journal)->not->toBeNull();
    pos9AssertBalanced($journal);

    $lines = pos9JournalLines($journal);

    expect($lines['41000']['debit'])->toBe('100000.00')
        ->and($lines['21300']['debit'])->toBe('11000.00')
        ->and($lines['11140']['credit'])->toBe('111000.00')
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('111000.00')
        ->and(StockMovement::query()->where('movement_type', 'pos_return')->count())->toBe(0)
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_COMPLETED);

    // Replay idempotensi: tidak ada refund, jurnal, atau pengurangan kas kedua.
    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", $payload)
        ->assertOk();

    expect(PosRefund::query()->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosRefund::class)->count())->toBe(1)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('111000.00');

    test()->withHeaders($checkout['headers'])
        ->getJson("/api/pos/v1/orders/{$order->ulid}/refunds")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-cash-2',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => '2.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'pos.refund_exceeds_order');
});

test('refund product_return memulihkan lot, movement pos_return, dan pembalikan HPP secara idempoten', function () {
    $world = pos9World(['tracking' => Product::TRACKING_LOT]);
    $checkout = pos9Checkout($world, ['quantity' => '2.00', 'payment_amount' => '222000.00']);
    $order = $checkout['order'];
    $item = $order->items->first();
    $payload = [
        'client_idempotency_key' => 'pos9-refund-product-1',
        'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
        'reason' => 'damaged_product',
        'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
        ...pos9SupervisorPayload($world),
    ];

    expect((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('98.00');

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", $payload)
        ->assertCreated();

    $refund = PosRefund::query()->firstOrFail();
    $journal = $refund->journalEntry;

    expect((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('99.00')
        ->and(StockMovement::query()->where('movement_type', 'pos_return')->count())->toBe(1)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('111000.00')
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_COMPLETED);

    pos9AssertBalanced($journal);
    $lines = pos9JournalLines($journal);

    expect($lines['11300']['debit'])->toBe('5000.00')
        ->and($lines['51000']['credit'])->toBe('5000.00')
        ->and($lines['41000']['debit'])->toBe('100000.00')
        ->and($lines['21300']['debit'])->toBe('11000.00')
        ->and($lines['11140']['credit'])->toBe('111000.00');

    $movement = StockMovement::query()->where('movement_type', 'pos_return')->firstOrFail();
    expect($movement->lotAllocations()->whereNotNull('product_lot_id')->exists())->toBeTrue();

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", $payload)
        ->assertOk();

    expect(PosRefund::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('movement_type', 'pos_return')->count())->toBe(1)
        ->and((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('99.00');

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-product-2',
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'damaged_product',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => '2.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'pos.refund_exceeds_order');

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-product-3',
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'damaged_product',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertCreated();

    expect($order->fresh()->status)->toBe(PosOrder::STATUS_REFUNDED)
        ->and((string) ProductLot::query()->where('lot_number', 'LOT-POS9-01')->value('qty_on_hand'))->toBe('100.00');
});

test('refund product_return bertahap tidak memulihkan lot pertama melebihi alokasi penjualan asal', function () {
    $world = pos9World(['tracking' => Product::TRACKING_LOT]);

    // Ganti stok awal menjadi dua lot: A=3 (dipilih lebih dulu) dan B=2.
    ProductLot::query()->delete();
    StockMovement::query()->where('movement_type', 'goods_receipt')->delete();
    StockMovement::query()->create([
        'company_id' => $world['company']->id,
        'product_id' => $world['product']->id,
        'warehouse_id' => $world['warehouse']->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '5.00',
        'quantity_out' => '0.00',
        'balance_after' => '5.00',
        'unit_cost' => '5000.00',
        'average_cost_after' => '5000.00',
        'reference_number' => 'GR-POS9-MULTI',
        'moved_at' => now()->subDay(),
        'created_by' => $world['cashier']->id,
    ]);

    $lotA = ProductLot::query()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'product_id' => $world['product']->id,
        'warehouse_id' => $world['warehouse']->id,
        'lot_number' => 'LOT-POS9-A',
        'qty_on_hand' => '3.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);
    $lotB = ProductLot::query()->create([
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'product_id' => $world['product']->id,
        'warehouse_id' => $world['warehouse']->id,
        'lot_number' => 'LOT-POS9-B',
        'qty_on_hand' => '2.00',
        'qty_reserved' => '0.00',
        'unit_cost' => '5000.00',
        'status' => ProductLot::STATUS_ACTIVE,
    ]);

    $checkout = pos9Checkout($world, ['quantity' => '5.00', 'payment_amount' => '555000.00']);
    $order = $checkout['order'];
    $item = $order->items->first();

    expect((string) $lotA->fresh()->qty_on_hand)->toBe('0.00')
        ->and((string) $lotB->fresh()->qty_on_hand)->toBe('0.00');

    foreach ([['pos9-refund-multi-1', '2.00'], ['pos9-refund-multi-2', '3.00']] as [$key, $quantity]) {
        test()->withHeaders($checkout['headers'])
            ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
                'client_idempotency_key' => $key,
                'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
                'reason' => 'damaged_product',
                'items' => [['pos_order_item_id' => $item->id, 'quantity' => $quantity]],
                ...pos9SupervisorPayload($world),
            ])
            ->assertCreated();
    }

    expect((string) $lotA->fresh()->qty_on_hand)->toBe('3.00')
        ->and((string) $lotB->fresh()->qty_on_hand)->toBe('2.00')
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_REFUNDED);
});

test('refund product_return mengembalikan serial dispatched menjadi in_stock di gudang toko', function () {
    $world = pos9World(['tracking' => Product::TRACKING_SERIAL]);
    $checkout = pos9Checkout($world);
    $order = $checkout['order'];
    $item = $order->items->first();

    $serial = ProductSerial::query()->where('serial_number', 'SN-POS9-01')->firstOrFail();
    expect($serial->status)->toBe(ProductSerial::STATUS_DISPATCHED);

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-serial-1',
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'damaged_product',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertCreated();

    $serial = $serial->fresh();
    $movement = StockMovement::query()->where('movement_type', 'pos_return')->firstOrFail();

    expect($serial->status)->toBe(ProductSerial::STATUS_IN_STOCK)
        ->and((int) $serial->warehouse_id)->toBe((int) $world['warehouse']->id)
        ->and($movement->lotAllocations()->whereNotNull('product_serial_id')->exists())->toBeTrue()
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_REFUNDED);
});

test('refund non-tunai mengkredit kliring pembayaran asal dan tidak mengubah kas shift', function () {
    $world = pos9World();
    $headers = pos9Headers(pos9Token($world['cashier'], $world['terminal']));

    $response = test()->withHeaders($headers)->postJson('/api/pos/v1/orders', [
        'client_idempotency_key' => 'pos9-noncash-' . str()->ulid(),
        'mode' => 'checkout',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CARD_EDC,
            'amount' => '111000.00',
        ]],
    ])->assertCreated();

    $order = PosOrder::query()
        ->where('ulid', $response->json('data.ulid'))
        ->with('items')
        ->firstOrFail();

    test()->withHeaders($headers)
        ->postJson("/api/pos/v1/orders/{$order->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-noncash-1',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $order->items->first()->id, 'quantity' => '1.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertCreated();

    $refund = PosRefund::query()->firstOrFail();
    $lines = pos9JournalLines($refund->journalEntry);

    expect($lines['11130']['credit'])->toBe('111000.00')
        ->and(array_key_exists('11140', $lines))->toBeFalse()
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('0.00')
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_REFUNDED);
});

test('refund dan void menolak status, kuantitas, kredensial, serta kunci idempotensi yang tidak sah', function () {
    $world = pos9World();

    // Open bill belum boleh direfund; pembatalan kedua ditolak.
    $open = pos9OpenBill($world);
    $openItem = $open['order']->items()->firstOrFail();

    test()->withHeaders($open['headers'])
        ->postJson("/api/pos/v1/orders/{$open['order']->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-open-1',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $openItem->id, 'quantity' => '1.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.order_not_refundable');

    test()->withHeaders($open['headers'])
        ->postJson("/api/pos/v1/orders/{$open['order']->ulid}/cancel", ['reason' => 'customer_request'])
        ->assertOk();

    test()->withHeaders($open['headers'])
        ->postJson("/api/pos/v1/orders/{$open['order']->ulid}/cancel", ['reason' => 'customer_request'])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.order_not_voidable');

    // Refund penuh menutup pesanan; refund berikutnya ditolak.
    $checkout = pos9Checkout($world);
    $item = $checkout['order']->items->first();
    $fullKey = 'pos9-refund-full-1';
    $refundPayload = [
        'client_idempotency_key' => $fullKey,
        'refund_mode' => PosRefund::MODE_CASH,
        'reason' => 'customer_request',
        'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
        ...pos9SupervisorPayload($world),
    ];

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$checkout['order']->ulid}/refunds", $refundPayload)
        ->assertCreated();

    test()->withHeaders($checkout['headers'])
        ->postJson("/api/pos/v1/orders/{$checkout['order']->ulid}/refunds", [
            ...$refundPayload,
            'client_idempotency_key' => 'pos9-refund-full-2',
        ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.order_already_refunded');

    // Kunci idempotensi milik pesanan lain tidak boleh dibajak.
    $second = pos9Checkout($world);
    $secondItem = $second['order']->items->first();

    test()->withHeaders($second['headers'])
        ->postJson("/api/pos/v1/orders/{$second['order']->ulid}/refunds", [
            ...$refundPayload,
            'items' => [['pos_order_item_id' => $secondItem->id, 'quantity' => '1.00']],
        ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.idempotency_key_conflict');

    // Refund parsial lalu void: void ditolak karena sudah ada refund.
    $third = pos9Checkout($world);
    $thirdItem = $third['order']->items->first();

    test()->withHeaders($third['headers'])
        ->postJson("/api/pos/v1/orders/{$third['order']->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-partial-1',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $thirdItem->id, 'quantity' => '0.50']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertCreated();

    test()->withHeaders($third['headers'])
        ->postJson("/api/pos/v1/orders/{$third['order']->ulid}/cancel", [
            'reason' => 'void_reason',
            ...pos9SupervisorPayload($world),
        ])
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'pos.order_already_refunded');

    // Kuantitas nol dan password supervisor salah ditolak.
    test()->withHeaders($third['headers'])
        ->postJson("/api/pos/v1/orders/{$third['order']->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-zero-1',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $thirdItem->id, 'quantity' => '0.00']],
            ...pos9SupervisorPayload($world),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['items.0.quantity']);

    test()->withHeaders($third['headers'])
        ->postJson("/api/pos/v1/orders/{$third['order']->ulid}/refunds", [
            'client_idempotency_key' => 'pos9-refund-badpass-1',
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'customer_request',
            'items' => [['pos_order_item_id' => $thirdItem->id, 'quantity' => '0.25']],
            'supervisor_email' => (string) $world['supervisor']->email,
            'supervisor_password' => 'password-yang-salah',
        ])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.void_refund_supervisor_unauthorized');
});

test('daftar alasan cancel dan refund tersedia bagi terminal POS', function () {
    $world = pos9World();
    $headers = pos9Headers(pos9Token($world['cashier'], $world['terminal']));

    test()->withHeaders($headers)->getJson('/api/pos/v1/reasons/cancel')
        ->assertOk()
        ->assertJsonStructure(['data' => [['code', 'label']]]);

    test()->withHeaders($headers)->getJson('/api/pos/v1/reasons/refund')
        ->assertOk()
        ->assertJsonStructure(['data' => [['code', 'label']]]);
});
