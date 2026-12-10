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
use App\Models\PosCashMovement;
use App\Models\PosOrder;
use App\Models\PosOrderItem;
use App\Models\PosPayment;
use App\Models\PosRefund;
use App\Models\PosShift;
use App\Models\PosStockVariance;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\patchJson;
use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('pos');

/**
 * Akun GL standar POS pada satu CoaVersion.
 *
 * @return array<string, Account>
 */
function posIsoAccounts(CoaVersion $coa): array
{
    $definitions = [
        '11100' => ['Bank', 'asset', 'debit'],
        '11130' => ['Kliring Payment Gateway', 'asset', 'debit'],
        '11140' => ['Kas Laci POS', 'asset', 'debit'],
        '11300' => ['Persediaan', 'asset', 'debit'],
        '21160' => ['Kliring Selisih Stok POS', 'liability', 'credit'],
        '21300' => ['PPN Keluaran', 'liability', 'credit'],
        '31000' => ['Modal Pemilik', 'equity', 'credit'],
        '41000' => ['Pendapatan Penjualan', 'revenue', 'credit'],
        '41850' => ['Selisih Lebih Kas POS', 'revenue', 'credit'],
        '41900' => ['Diskon Penjualan', 'revenue', 'debit'],
        '51000' => ['Harga Pokok Penjualan', 'expense', 'debit'],
        '52210' => ['Beban Payment Gateway', 'expense', 'debit'],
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
function posIsoSettings(array $accounts): void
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

    Setting::query()->updateOrCreate(
        ['key' => 'pos_shift_variance_approval_threshold'],
        ['group' => 'accounting', 'value' => '50000.00', 'type' => 'string'],
    );
}

/**
 * @param  list<string>  $permissions
 */
function posIsoUser(Branch $branch, array $permissions): User
{
    $user = User::factory()->create(['password' => bcrypt('password')]);
    $employee = Employee::factory()->create(['user_id' => $user->id]);

    $permissionIds = collect($permissions)
        ->map(fn (string $name): int => (int) Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => $name],
        )->id)
        ->all();

    $employee->permissions()->sync($permissionIds);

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
function posIsoWorld(array $options = []): array
{
    $company = Company::factory()->create([
        'name' => $options['company_name'] ?? 'PT Anugerah Retail Nusantara',
        'is_active' => true,
    ]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $branch->id]);

    $year = (int) ($options['fiscal_year'] ?? now()->year);
    $fiscalYear = FiscalYear::factory()->create([
        'name' => (string) $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
    $coa = CoaVersion::factory()->create(['fiscal_year_id' => $fiscalYear->id, 'status' => 'active']);
    $accounts = posIsoAccounts($coa);
    posIsoSettings($accounts);

    $taxGroup = TaxGroup::factory()->create([
        'company_id' => $company->id,
        'code' => 'PPN-ISO-' . $company->id,
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    TaxRule::factory()->create([
        'company_id' => $company->id,
        'tax_group_id' => $taxGroup->id,
        'code' => 'PPN-ISO-OUT-' . $company->id,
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
    $product = Product::factory()->create([
        'branch_id' => $branch->id,
        'unit_id' => $unit->id,
        'name' => 'Kopi Susu Gula Aren',
        'selling_price' => '100000.00',
        'cost' => '5000.00',
        'tracking_mode' => Product::TRACKING_NONE,
        'status' => 'active',
    ]);

    $cashier = posIsoUser($branch, ['pos.operate']);
    $supervisor = posIsoUser($branch, [
        'pos.operate',
        'pos.shift.approve_variance',
        'pos.order.approve_void_refund',
        'pos.stock_variance.view',
        'pos.stock_variance.reconcile',
    ]);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => $options['terminal_code'] ?? 'KSR-ISO-' . $company->id,
        'name' => 'Kasir Gerai',
        'cash_drawer_account_id' => $accounts['11140']->id,
        'default_walkin_customer_id' => $customer->id,
        'require_payment_proof' => false,
        'rounding_step' => 0,
        'is_active' => true,
    ]);

    $shift = null;

    if (($options['with_shift'] ?? true) === true) {
        $shift = PosShift::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'pos_terminal_id' => $terminal->id,
            'shift_number' => 'SFT-ISO-' . $company->id,
            'cashier_user_id' => $cashier->id,
            'opened_at' => now(),
            'opening_cash_amount' => '500000.00',
            'expected_cash_amount' => '500000.00',
            'status' => PosShift::STATUS_OPEN,
            'client_idempotency_key' => 'shift-iso-' . $company->id,
        ]);
    }

    StockMovement::query()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => '500.00',
        'quantity_out' => '0.00',
        'balance_after' => '500.00',
        'unit_cost' => '5000.00',
        'average_cost_after' => '5000.00',
        'reference_number' => 'GR-ISO-' . $company->id,
        'moved_at' => now()->subDay(),
        'created_by' => $cashier->id,
    ]);

    return [
        'company' => $company,
        'branch' => $branch,
        'warehouse' => $warehouse,
        'coa' => $coa,
        'accounts' => $accounts,
        'customer' => $customer,
        'unit' => $unit,
        'product' => $product,
        'cashier' => $cashier,
        'supervisor' => $supervisor,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

/**
 * @return array<string, string>
 */
function posIsoToken(User $user, PosTerminal $terminal): array
{
    app('auth')->forgetGuards();

    $token = $user->createToken('pos-iso-test', ['pos:operate']);
    $token->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return ['Authorization' => 'Bearer ' . $token->plainTextToken];
}

/**
 * @param  array<string, mixed>  $world
 * @return array<string, mixed>
 */
function posIsoOrderPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'client_idempotency_key' => 'pos-iso-' . str()->ulid(),
        'mode' => 'checkout',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '150000.00',
        ]],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $world
 * @return array{order: PosOrder, item: PosOrderItem, payment: PosPayment}
 */
function posIsoForeignOrder(array $world, string $suffix): array
{
    $order = PosOrder::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'warehouse_id' => $world['warehouse']->id,
        'pos_terminal_id' => $world['terminal']->id,
        'pos_shift_id' => $world['shift']->id,
        'order_number' => 'POS-ISO-' . $suffix,
        'client_idempotency_key' => 'pos-iso-foreign-' . $suffix,
        'cashier_user_id' => $world['cashier']->id,
        'transacted_at' => now(),
        'effective_posting_date' => now()->toDateString(),
        'tax_period_year' => (int) now()->year,
        'tax_period_month' => (int) now()->month,
        'status' => PosOrder::STATUS_OPEN_BILL,
        'subtotal' => '100000.00',
        'grand_total' => '111000.00',
        'paid_total' => '0.00',
    ]);

    $item = PosOrderItem::query()->create([
        'pos_order_id' => $order->id,
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => '1.00',
        'unit_price' => '100000.00',
        'line_total' => '100000.00',
        'lot_reconciliation_status' => PosOrderItem::LOT_NOT_APPLICABLE,
    ]);

    $payment = PosPayment::query()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'pos_order_id' => $order->id,
        'payment_method' => PosPayment::METHOD_CASH,
        'amount' => '111000.00',
        'mdr_fee_amount' => '0.00',
        'net_amount' => '111000.00',
        'target_account_id' => $world['accounts']['11140']->id,
        'proof_status' => PosPayment::PROOF_NOT_REQUIRED,
        'paid_at' => now(),
    ]);

    return ['order' => $order, 'item' => $item, 'payment' => $payment];
}

describe('Anti-IDOR lintas perusahaan, cabang, dan terminal', function () {
    test('ULID pesanan, shift, dan pembayaran tenant lain ditolak 404 uniform', function () {
        $companyA = posIsoWorld(['company_name' => 'PT Sinar Retail Utama']);
        $companyB = posIsoWorld(['company_name' => 'PT Mitra Niaga Sejahtera', 'fiscal_year' => (int) now()->year - 1]);
        $headers = posIsoToken($companyA['cashier'], $companyA['terminal']);
        $foreign = posIsoForeignOrder($companyB, 'B1');

        getJson('/api/pos/v1/orders/' . $foreign['order']->ulid, $headers)
            ->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');
        getJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/receipt', $headers)
            ->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');
        getJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/payment-status', $headers)
            ->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');
        getJson('/api/pos/v1/shifts/' . $companyB['shift']->ulid, $headers)
            ->assertStatus(404);

        patchJson('/api/pos/v1/shifts/' . $companyB['shift']->ulid, [
            'client_idempotency_key' => 'pos-iso-close-' . str()->ulid(),
            'counted_cash_amount' => '500000.00',
        ], $headers)->assertStatus(404);

        postJson('/api/pos/v1/cash-movements', [
            'pos_shift_id' => $companyB['shift']->ulid,
            'movement_type' => PosCashMovement::TYPE_CASH_DROP,
            'amount' => '10000.00',
            'counter_account_id' => $companyA['accounts']['11100']->id,
            'client_idempotency_key' => 'pos-iso-mov-' . str()->ulid(),
        ], $headers)->assertStatus(404);

        patchJson('/api/pos/v1/orders/' . $foreign['order']->ulid, [
            'items' => [['product_id' => $companyB['product']->id, 'quantity' => '1.00']],
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        postJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/payments', [
            'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '111000.00']],
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        postJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/refunds', [
            'client_idempotency_key' => 'pos-iso-refund-' . str()->ulid(),
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'Permintaan pelanggan',
            'supervisor_email' => $companyA['supervisor']->email,
            'supervisor_password' => 'password',
            'items' => [['pos_order_item_id' => $foreign['item']->id, 'quantity' => '1.00']],
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        postJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/cancel', [
            'client_idempotency_key' => 'pos-iso-cancel-' . str()->ulid(),
            'reason' => 'Permintaan pelanggan',
            'supervisor_email' => $companyA['supervisor']->email,
            'supervisor_password' => 'password',
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        postJson('/api/pos/v1/payments/' . $foreign['payment']->ulid . '/proof', [
            'upload_id' => (string) str()->ulid(),
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        expect(PosRefund::query()->count())->toBe(0)
            ->and($companyB['shift']->fresh()->status)->toBe(PosShift::STATUS_OPEN);
    });

    test('pos_shift_id lintas perusahaan ditolak 422; konteks tetap terminal', function () {
        $companyA = posIsoWorld(['company_name' => 'PT Sinar Retail Utama']);
        $companyB = posIsoWorld(['company_name' => 'PT Mitra Niaga Sejahtera', 'fiscal_year' => (int) now()->year - 1]);
        posIsoSettings($companyA['accounts']);
        $headers = posIsoToken($companyA['cashier'], $companyA['terminal']);
        $key = 'pos-iso-sync-' . str()->ulid();

        postJson('/api/pos/v1/orders/sync', [
            'company_id' => $companyB['company']->id,
            'branch_id' => $companyB['branch']->id,
            'warehouse_id' => $companyB['warehouse']->id,
            'orders' => [[
                'client_idempotency_key' => $key,
                'pos_shift_id' => $companyB['shift']->id,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [[
                    'product_id' => $companyA['product']->id,
                    'quantity' => '1.00',
                ]],
                'payments' => [[
                    'method' => PosPayment::METHOD_CASH,
                    'amount' => '150000.00',
                ]],
            ]],
        ], [...$headers, 'X-Company-Id' => (string) $companyB['company']->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pos_shift_id');

        expect(PosOrder::query()->where('client_idempotency_key', $key)->count())->toBe(0);

        // Tanpa pos_shift_id eksplisit, shift terbuka milik terminal dipakai dan identitas palsu
        // pada body/query diabaikan.
        postJson('/api/pos/v1/orders/sync', [
            'company_id' => $companyB['company']->id,
            'branch_id' => $companyB['branch']->id,
            'warehouse_id' => $companyB['warehouse']->id,
            'orders' => [[
                'client_idempotency_key' => $key,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [[
                    'product_id' => $companyA['product']->id,
                    'quantity' => '1.00',
                ]],
                'payments' => [[
                    'method' => PosPayment::METHOD_CASH,
                    'amount' => '150000.00',
                ]],
            ]],
        ], [...$headers, 'X-Company-Id' => (string) $companyB['company']->id])->assertOk();

        $order = PosOrder::query()
            ->where('company_id', $companyA['company']->id)
            ->where('client_idempotency_key', $key)
            ->firstOrFail();

        expect((int) $order->company_id)->toBe((int) $companyA['company']->id)
            ->and((int) $order->branch_id)->toBe((int) $companyA['branch']->id)
            ->and((int) $order->warehouse_id)->toBe((int) $companyA['warehouse']->id)
            ->and((int) $order->pos_shift_id)->toBe((int) $companyA['shift']->id)
            ->and((int) $order->pos_shift_id)->not->toBe((int) $companyB['shift']->id);
    });

    test('company_id, branch_id, dan warehouse_id palsu pada body/query diabaikan', function () {
        $companyA = posIsoWorld(['company_name' => 'PT Sinar Retail Utama']);
        $companyB = posIsoWorld(['company_name' => 'PT Mitra Niaga Sejahtera', 'fiscal_year' => (int) now()->year - 1]);
        posIsoSettings($companyA['accounts']);
        $headers = posIsoToken($companyA['cashier'], $companyA['terminal']);
        $key = 'pos-iso-fake-' . str()->ulid();

        postJson(
            '/api/pos/v1/orders?company_id=' . $companyB['company']->id . '&branch_id=' . $companyB['branch']->id,
            posIsoOrderPayload($companyA, [
                'client_idempotency_key' => $key,
                'company_id' => $companyB['company']->id,
                'branch_id' => $companyB['branch']->id,
                'warehouse_id' => $companyB['warehouse']->id,
            ]),
            [...$headers, 'X-Company-Id' => (string) $companyB['company']->id],
        )->assertCreated();

        $order = PosOrder::query()
            ->where('company_id', $companyA['company']->id)
            ->where('client_idempotency_key', $key)
            ->firstOrFail();

        expect((int) $order->company_id)->toBe((int) $companyA['company']->id)
            ->and((int) $order->branch_id)->toBe((int) $companyA['branch']->id)
            ->and((int) $order->warehouse_id)->toBe((int) $companyA['warehouse']->id);

        $list = getJson(
            '/api/pos/v1/orders?company_id=' . $companyB['company']->id . '&branch_id=' . $companyB['branch']->id,
            [...$headers, 'X-Company-Id' => (string) $companyB['company']->id],
        )->assertOk()->json('data');

        $ulids = collect($list)->pluck('ulid')->all();

        expect($ulids)->toContain($order->ulid)
            ->and($ulids)->not->toContain(posIsoForeignOrder($companyB, 'B2')['order']->ulid);
    });

    test('anti-IDOR intra-perusahaan: cabang dan terminal lain dijawab 404', function () {
        $world = posIsoWorld(['company_name' => 'PT Sinar Retail Utama']);
        $headers = posIsoToken($world['cashier'], $world['terminal']);

        // Cabang kedua pada perusahaan yang sama.
        $branchTwo = Branch::factory()->create(['company_id' => $world['company']->id]);
        $warehouseTwo = Warehouse::factory()->create(['branch_id' => $branchTwo->id]);
        $terminalTwo = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $branchTwo->id,
            'warehouse_id' => $warehouseTwo->id,
            'code' => 'KSR-ISO-BR2-' . $world['company']->id,
            'name' => 'Kasir Cabang Dua',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
            'require_payment_proof' => false,
            'rounding_step' => 0,
            'is_active' => true,
        ]);
        $shiftTwo = PosShift::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $branchTwo->id,
            'warehouse_id' => $warehouseTwo->id,
            'pos_terminal_id' => $terminalTwo->id,
            'shift_number' => 'SFT-ISO-BR2-' . $world['company']->id,
            'cashier_user_id' => $world['cashier']->id,
            'opened_at' => now(),
            'opening_cash_amount' => '500000.00',
            'expected_cash_amount' => '500000.00',
            'status' => PosShift::STATUS_OPEN,
            'client_idempotency_key' => 'shift-iso-br2-' . $world['company']->id,
        ]);
        $branchTwoWorld = [
            ...$world,
            'branch' => $branchTwo,
            'warehouse' => $warehouseTwo,
            'terminal' => $terminalTwo,
            'shift' => $shiftTwo,
        ];
        $foreign = posIsoForeignOrder($branchTwoWorld, 'BR2');

        getJson('/api/pos/v1/orders/' . $foreign['order']->ulid, $headers)
            ->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');
        getJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/payment-status', $headers)
            ->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');
        getJson('/api/pos/v1/shifts/' . $shiftTwo->ulid, $headers)
            ->assertStatus(404);

        patchJson('/api/pos/v1/shifts/' . $shiftTwo->ulid, [
            'client_idempotency_key' => 'pos-iso-close-' . str()->ulid(),
            'counted_cash_amount' => '500000.00',
        ], $headers)->assertStatus(404);

        postJson('/api/pos/v1/cash-movements', [
            'pos_shift_id' => $shiftTwo->ulid,
            'movement_type' => PosCashMovement::TYPE_CASH_DROP,
            'amount' => '10000.00',
            'counter_account_id' => $world['accounts']['11100']->id,
            'client_idempotency_key' => 'pos-iso-mov-' . str()->ulid(),
        ], $headers)->assertStatus(404);

        postJson('/api/pos/v1/orders/' . $foreign['order']->ulid . '/payments', [
            'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '111000.00']],
        ], $headers)->assertStatus(404)->assertJsonPath('error_code', 'pos.resource_not_found');

        // Terminal lain pada cabang yang sama: shift bersifat terminal-scoped.
        $siblingTerminal = PosTerminal::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'code' => 'KSR-ISO-SIB-' . $world['company']->id,
            'name' => 'Kasir Terminal Sebelah',
            'cash_drawer_account_id' => $world['accounts']['11140']->id,
            'require_payment_proof' => false,
            'rounding_step' => 0,
            'is_active' => true,
        ]);
        $siblingHeaders = posIsoToken($world['cashier'], $siblingTerminal);

        getJson('/api/pos/v1/shifts/' . $world['shift']->ulid, $siblingHeaders)
            ->assertStatus(404);

        patchJson('/api/pos/v1/shifts/' . $world['shift']->ulid, [
            'client_idempotency_key' => 'pos-iso-close-' . str()->ulid(),
            'counted_cash_amount' => '500000.00',
        ], $siblingHeaders)->assertStatus(404);

        postJson('/api/pos/v1/cash-movements', [
            'pos_shift_id' => $world['shift']->ulid,
            'movement_type' => PosCashMovement::TYPE_CASH_DROP,
            'amount' => '10000.00',
            'counter_account_id' => $world['accounts']['11100']->id,
            'client_idempotency_key' => 'pos-iso-mov-' . str()->ulid(),
        ], $siblingHeaders)->assertStatus(404);

        // Back-office: supervisor cabang satu tidak melihat/menyetujui shift cabang dua.
        $branchSupervisor = posIsoUser($world['branch'], [
            'pos.shift.view',
            'pos.shift.approve_variance',
        ]);

        Sanctum::actingAs($branchSupervisor);

        getJson('/api/pos/shifts/' . $shiftTwo->ulid)->assertStatus(404);
        postJson('/api/pos/shifts/' . $shiftTwo->ulid . '/approve-variance')->assertStatus(404);
        getJson('/api/pos/shifts/' . $world['shift']->ulid)->assertOk();

        expect($shiftTwo->fresh()->status)->toBe(PosShift::STATUS_OPEN)
            ->and($world['shift']->fresh()->status)->toBe(PosShift::STATUS_OPEN);
    });
});

describe('Isolasi keras token pos:operate', function () {
    test('token non-terminal (session SPA, token umum, token pos tanpa terminal) ditolak 403 di endpoint terminal', function () {
        $world = posIsoWorld();
        $endpoints = [
            '/api/pos/v1/profile',
            '/api/pos/v1/shifts',
            '/api/pos/v1/orders',
        ];

        $generalToken = $world['supervisor']->createToken('erp-general', ['*']);
        expect($generalToken->accessToken->pos_terminal_id)->toBeNull();

        $generalHeaders = ['Authorization' => 'Bearer ' . $generalToken->plainTextToken];

        foreach ($endpoints as $path) {
            getJson($path, $generalHeaders)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'pos.token_scope_restricted');
        }

        app('auth')->forgetGuards();

        $unboundToken = $world['cashier']->createToken('unbound-pos', ['pos:operate']);
        expect($unboundToken->accessToken->pos_terminal_id)->toBeNull();

        $unboundHeaders = ['Authorization' => 'Bearer ' . $unboundToken->plainTextToken];

        foreach ($endpoints as $path) {
            getJson($path, $unboundHeaders)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'pos.token_scope_restricted');
        }

        app('auth')->forgetGuards();

        Sanctum::actingAs($world['supervisor'], ['*']);

        foreach ($endpoints as $path) {
            getJson($path)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'pos.token_scope_restricted');
        }
    });

    test('token kasir ditolak di endpoint umum, back-office POS, dan unggahan non-POS', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);

        foreach ([
            '/api/me',
            '/api/customers',
            '/api/branches',
            '/api/pos/terminals',
            '/api/pos/shifts',
            '/api/pos/stock-variances',
        ] as $path) {
            getJson($path, $headers)
                ->assertStatus(403)
                ->assertJsonPath('error_code', 'pos.token_scope_restricted');
        }

        postJson('/api/uploads', [
            'purpose' => 'company_logo',
            'file_name' => 'logo.png',
            'file_size' => 1024,
        ], $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');

        postJson('/api/uploads', [
            'file_name' => 'logo.png',
        ], $headers)->assertStatus(403)->assertJsonPath('error_code', 'pos.token_scope_restricted');

        postJson('/api/uploads', [
            'purpose' => 'pos_payment_proof',
            'file_name' => 'bukti-transfer.jpg',
            'file_size' => 2048,
        ], $headers)->assertCreated();

        getJson('/api/pos/v1/orders', $headers)->assertOk();
    });
});

describe('Idempotensi race dan replay', function () {
    test('kunci shift ganda hanya menghasilkan satu shift dan satu jurnal modal awal', function () {
        $world = posIsoWorld(['with_shift' => false]);
        $headers = posIsoToken($world['cashier'], $world['terminal']);
        $key = 'pos-iso-shift-' . str()->ulid();

        $payload = [
            'opening_cash_amount' => '100000.00',
            'counter_account_id' => $world['accounts']['11100']->id,
            'client_idempotency_key' => $key,
        ];

        postJson('/api/pos/v1/shifts', $payload, $headers)->assertCreated();
        postJson('/api/pos/v1/shifts', $payload, $headers)->assertCreated();

        expect(PosShift::query()->where('client_idempotency_key', $key)->count())->toBe(1)
            ->and(PosCashMovement::query()
                ->where('movement_type', PosCashMovement::TYPE_OPENING_FLOAT)
                ->where('client_idempotency_key', $key . '-opening-float')
                ->count())->toBe(1)
            ->and(JournalEntry::query()
                ->where('source_type', PosShift::class)
                ->where('reference', PosShift::query()->where('client_idempotency_key', $key)->value('shift_number'))
                ->count())->toBe(1);
    });

    test('replay pesanan checkout tidak membuat pesanan atau jurnal kedua', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);
        $key = 'pos-iso-order-' . str()->ulid();
        $payload = posIsoOrderPayload($world, ['client_idempotency_key' => $key]);

        postJson('/api/pos/v1/orders', $payload, $headers)->assertCreated();

        $order = PosOrder::query()->where('client_idempotency_key', $key)->firstOrFail();
        $journalCount = JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->count();

        postJson('/api/pos/v1/orders', $payload, $headers)->assertOk();

        expect(PosOrder::query()->where('client_idempotency_key', $key)->count())->toBe(1)
            ->and(JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->count())
            ->toBe($journalCount)
            ->and(JournalEntry::query()
                ->where('source_type', PosOrder::class)
                ->where('source_id', $order->id)
                ->where('description', 'like', 'POS Order %')
                ->count())->toBe(1);
    });

    test('replay refund dan sync hanya menghasilkan satu dokumen serta satu jurnal', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);

        $orderKey = 'pos-iso-refund-order-' . str()->ulid();
        postJson('/api/pos/v1/orders', posIsoOrderPayload($world, ['client_idempotency_key' => $orderKey]), $headers)
            ->assertCreated();

        $order = PosOrder::query()->where('client_idempotency_key', $orderKey)->firstOrFail();
        $item = $order->items()->orderBy('id')->firstOrFail();
        $refundKey = 'pos-iso-refund-' . str()->ulid();

        $refundPayload = [
            'client_idempotency_key' => $refundKey,
            'refund_mode' => PosRefund::MODE_PRODUCT_RETURN,
            'reason' => 'Produk tidak sesuai pesanan',
            'supervisor_email' => $world['supervisor']->email,
            'supervisor_password' => 'password',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => (string) $item->quantity]],
        ];

        postJson('/api/pos/v1/orders/' . $order->ulid . '/refunds', $refundPayload, $headers)->assertCreated();
        postJson('/api/pos/v1/orders/' . $order->ulid . '/refunds', $refundPayload, $headers)->assertOk();

        $refund = PosRefund::query()->where('client_idempotency_key', $refundKey)->firstOrFail();

        expect(PosRefund::query()->where('client_idempotency_key', $refundKey)->count())->toBe(1)
            ->and(StockMovement::query()
                ->where('reference_type', PosRefund::class)
                ->where('reference_id', $refund->id)
                ->count())->toBe(1)
            ->and(JournalEntry::query()
                ->where('source_type', PosRefund::class)
                ->where('source_id', $refund->id)
                ->count())->toBe(1);

        $syncKey = 'pos-iso-sync-replay-' . str()->ulid();
        $syncPayload = [
            'orders' => [[
                'client_idempotency_key' => $syncKey,
                'transacted_at' => now()->format('Y-m-d H:i:s'),
                'items' => [['product_id' => $world['product']->id, 'quantity' => '1.00']],
                'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '150000.00']],
            ]],
        ];

        postJson('/api/pos/v1/orders/sync', $syncPayload, $headers)->assertOk();
        $synced = PosOrder::query()->where('client_idempotency_key', $syncKey)->firstOrFail();
        $syncedJournals = JournalEntry::query()
            ->where('source_type', PosOrder::class)
            ->where('source_id', $synced->id)
            ->count();

        postJson('/api/pos/v1/orders/sync', $syncPayload, $headers)->assertOk();

        expect(PosOrder::query()->where('client_idempotency_key', $syncKey)->count())->toBe(1)
            ->and(StockMovement::query()
                ->where('reference_type', PosOrder::class)
                ->where('reference_id', $synced->id)
                ->count())->toBe(1)
            ->and(JournalEntry::query()
                ->where('source_type', PosOrder::class)
                ->where('source_id', $synced->id)
                ->count())->toBe($syncedJournals);
    });
});

describe('Penegakan Segregation of Duties', function () {
    test('kasir dan penutup kas tidak dapat menyetujui selisih kasnya sendiri', function () {
        $world = posIsoWorld();
        $cashier = posIsoUser($world['branch'], ['pos.operate', 'pos.shift.approve_variance']);

        $shift = PosShift::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'pos_terminal_id' => $world['terminal']->id,
            'shift_number' => 'SFT-ISO-SOD-' . $world['company']->id,
            'cashier_user_id' => $cashier->id,
            'closed_by_user_id' => $cashier->id,
            'opened_at' => now()->subDay(),
            'opening_cash_amount' => '500000.00',
            'expected_cash_amount' => '500000.00',
            'counted_cash_amount' => '425000.00',
            'cash_variance_amount' => '-75000.00',
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'client_idempotency_key' => 'shift-iso-sod-' . $world['company']->id,
        ]);

        Sanctum::actingAs($cashier);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        Sanctum::actingAs($world['supervisor']);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')->assertOk();

        $shift->refresh();

        expect($shift->status)->toBe(PosShift::STATUS_CLOSED)
            ->and((int) $shift->approved_variance_by_user_id)->toBe((int) $world['supervisor']->id)
            ->and(JournalEntry::query()
                ->where('source_type', PosShift::class)
                ->where('source_id', $shift->id)
                ->count())->toBe(1);
    });

    test('penutup kas yang bukan kasir tetap tidak dapat menyetujui variansnya sendiri', function () {
        $world = posIsoWorld();
        $closer = posIsoUser($world['branch'], [
            'pos.operate',
            'pos.shift.approve_variance',
        ]);

        $shift = PosShift::query()->create([
            'company_id' => $world['company']->id,
            'branch_id' => $world['branch']->id,
            'warehouse_id' => $world['warehouse']->id,
            'pos_terminal_id' => $world['terminal']->id,
            'shift_number' => 'SFT-ISO-CLOSER-' . $world['company']->id,
            'cashier_user_id' => $world['cashier']->id,
            'closed_by_user_id' => $closer->id,
            'opened_at' => now()->subDay(),
            'opening_cash_amount' => '500000.00',
            'expected_cash_amount' => '500000.00',
            'counted_cash_amount' => '425000.00',
            'cash_variance_amount' => '-75000.00',
            'status' => PosShift::STATUS_CLOSING_REVIEW,
            'client_idempotency_key' => 'shift-iso-closer-' . $world['company']->id,
        ]);

        expect((int) $shift->closed_by_user_id)->not->toBe((int) $shift->cashier_user_id);

        Sanctum::actingAs($closer);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        expect($shift->fresh()->status)->toBe(PosShift::STATUS_CLOSING_REVIEW)
            ->and(JournalEntry::query()
                ->where('source_type', PosShift::class)
                ->where('source_id', $shift->id)
                ->count())->toBe(0);
    });

    test('tablet bersama: kasir kedua menutup shift kasir pertama dan tidak dapat menyetujui variansnya sendiri', function () {
        $world = posIsoWorld(['with_shift' => false]);
        $cashierA = posIsoUser($world['branch'], [
            'pos.operate',
            'pos.shift.approve_variance',
        ]);
        $headersA = posIsoToken($cashierA, $world['terminal']);

        postJson('/api/pos/v1/shifts', [
            'opening_cash_amount' => '500000.00',
            'counter_account_id' => $world['accounts']['11100']->id,
            'client_idempotency_key' => 'pos-iso-handover-open-' . str()->ulid(),
        ], $headersA)->assertCreated();

        $shift = PosShift::query()
            ->where('pos_terminal_id', $world['terminal']->id)
            ->firstOrFail();

        $cashierB = posIsoUser($world['branch'], [
            'pos.operate',
            'pos.shift.approve_variance',
        ]);
        $headersB = posIsoToken($cashierB, $world['terminal']);

        patchJson('/api/pos/v1/shifts/' . $shift->ulid, [
            'client_idempotency_key' => 'pos-iso-handover-' . str()->ulid(),
            'counted_cash_amount' => '425000.00',
        ], $headersB)->assertOk();

        $shift = $shift->fresh();

        expect($shift->status)->toBe(PosShift::STATUS_CLOSING_REVIEW)
            ->and((int) $shift->cashier_user_id)->toBe((int) $cashierA->id)
            ->and((int) $shift->closed_by_user_id)->toBe((int) $cashierB->id);

        Sanctum::actingAs($cashierB);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        Sanctum::actingAs($cashierA);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.variance_self_approval_forbidden');

        expect($shift->fresh()->status)->toBe(PosShift::STATUS_CLOSING_REVIEW);

        Sanctum::actingAs($world['supervisor']);
        postJson('/api/pos/shifts/' . $shift->ulid . '/approve-variance')->assertOk();

        $shift->refresh();

        expect($shift->status)->toBe(PosShift::STATUS_CLOSED)
            ->and((int) $shift->approved_variance_by_user_id)->toBe((int) $world['supervisor']->id)
            ->and((int) $shift->closed_by_user_id)->toBe((int) $cashierB->id);
    });

    test('void pesanan completed oleh kasir pembuatnya sendiri ditolak 403', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);
        $orderKey = 'pos-iso-self-void-' . str()->ulid();

        postJson('/api/pos/v1/orders', posIsoOrderPayload($world, ['client_idempotency_key' => $orderKey]), $headers)
            ->assertCreated();

        $order = PosOrder::query()->where('client_idempotency_key', $orderKey)->firstOrFail();

        expect($order->status)->toBe(PosOrder::STATUS_COMPLETED);

        postJson('/api/pos/v1/orders/' . $order->ulid . '/cancel', [
            'client_idempotency_key' => 'pos-iso-self-void-cancel-' . str()->ulid(),
            'reason' => 'Salah input pesanan',
            'supervisor_email' => $world['cashier']->email,
            'supervisor_password' => 'password',
        ], $headers)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.void_refund_self_approval_forbidden');

        expect($order->fresh()->status)->toBe(PosOrder::STATUS_COMPLETED)
            ->and(PosStockVariance::query()->where('pos_order_id', $order->id)->count())->toBe(0);
    });

    test('refund atas transaksi sendiri ditolak 403 tanpa membuat PosRefund', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);
        $orderKey = 'pos-iso-sod-order-' . str()->ulid();

        postJson('/api/pos/v1/orders', posIsoOrderPayload($world, ['client_idempotency_key' => $orderKey]), $headers)
            ->assertCreated();

        $order = PosOrder::query()->where('client_idempotency_key', $orderKey)->firstOrFail();
        $item = $order->items()->orderBy('id')->firstOrFail();

        postJson('/api/pos/v1/orders/' . $order->ulid . '/refunds', [
            'client_idempotency_key' => 'pos-iso-sod-refund-' . str()->ulid(),
            'refund_mode' => PosRefund::MODE_CASH,
            'reason' => 'Permintaan pelanggan',
            'supervisor_email' => $world['cashier']->email,
            'supervisor_password' => 'password',
            'items' => [['pos_order_item_id' => $item->id, 'quantity' => '1.00']],
        ], $headers)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.void_refund_self_approval_forbidden');

        expect(PosRefund::query()->where('pos_order_id', $order->id)->count())->toBe(0);
    });

    test('pegawai yang diterminasi langsung kehilangan akses terminal', function () {
        $world = posIsoWorld();
        $headers = posIsoToken($world['cashier'], $world['terminal']);

        Employment::query()
            ->where('employee_id', $world['cashier']->employee->id)
            ->update(['termination_date' => now()->subDay()->toDateString()]);

        getJson('/api/pos/v1/profile', $headers)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'pos.terminal_access_denied');
    });

    test('antrean selisih stok tidak dapat direkonsiliasi lintas perusahaan', function () {
        $companyA = posIsoWorld(['company_name' => 'PT Sinar Retail Utama']);
        $companyB = posIsoWorld(['company_name' => 'PT Mitra Niaga Sejahtera', 'fiscal_year' => (int) now()->year - 1]);
        $foreign = posIsoForeignOrder($companyB, 'V1');
        $variance = PosStockVariance::query()->create([
            'company_id' => $companyB['company']->id,
            'branch_id' => $companyB['branch']->id,
            'warehouse_id' => $companyB['warehouse']->id,
            'pos_order_id' => $foreign['order']->id,
            'pos_order_item_id' => $foreign['item']->id,
            'product_id' => $companyB['product']->id,
            'tracking_mode' => Product::TRACKING_NONE,
            'shortage_quantity' => '1.00',
            'provisional_unit_cost' => '5000.00',
            'provisional_cogs_amount' => '5000.00',
            'status' => PosStockVariance::STATUS_PENDING_REVIEW,
        ]);

        Sanctum::actingAs($companyA['supervisor']);
        postJson('/api/pos/stock-variances/' . $variance->ulid . '/reconcile', [
            'resolution_mode' => PosStockVariance::STATUS_RESOLVED_VIA_STOCKTAKE,
            'counter_account_id' => $companyA['accounts']['51000']->id,
        ])->assertStatus(404);

        expect($variance->fresh()->status)->toBe(PosStockVariance::STATUS_PENDING_REVIEW);
    });
});
