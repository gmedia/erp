<?php

use App\Actions\Pos\IssuePosTaxDocumentAction;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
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
use App\Models\ProductCategory;
use App\Models\ProductPrice;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\withHeaders;

uses(RefreshDatabase::class)->group('pos');

const POS_CONTRACT_PASSWORD = 'secret-password';

/**
 * @return array<int, Account>
 */
function posContractAccounts(CoaVersion $coa): array
{
    $definitions = [
        '11300' => ['Persediaan', 'asset', 'debit'],
        '51000' => ['Harga Pokok Penjualan', 'expense', 'debit'],
        '41000' => ['Pendapatan Penjualan', 'revenue', 'credit'],
        '41900' => ['Diskon Penjualan', 'revenue', 'debit'],
        '21300' => ['PPN Keluaran', 'liability', 'credit'],
        '11140' => ['Kas Laci POS', 'asset', 'debit'],
        '11120' => ['Kas Brankas', 'asset', 'debit'],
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
 * @param  array<int, Account>  $accounts
 */
function posContractSettings(array $accounts): void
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
 * @return array<int, Account>
 */
function posContractResolveAccounts(mixed $accounts, CoaVersion $coa): array
{
    if (is_array($accounts)) {
        $resolved = [];

        foreach ($accounts as $key => $account) {
            if ($account instanceof Account) {
                $resolved[(int) $key] = $account;
            }
        }

        if ($resolved !== []) {
            return $resolved;
        }
    }

    $created = posContractAccounts($coa);
    posContractSettings($created);

    return $created;
}

/**
 * @param  list<string>  $permissions
 */
function posContractUser(Branch $branch, array $permissions): User
{
    $user = User::factory()->create(['password' => POS_CONTRACT_PASSWORD]);
    $employee = Employee::factory()->create(['user_id' => $user->id]);
    $permissionIds = [];

    foreach ($permissions as $name) {
        $permissionIds[] = Permission::query()->firstOrCreate(
            ['name' => $name],
            ['display_name' => $name],
        )->id;
    }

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
function posContractWorld(array $options = []): array
{
    $company = $options['company'] ?? null;

    if (! $company instanceof Company) {
        $company = Company::factory()->create([
            'name' => $options['company_name'] ?? 'PT Contoh Retail Nusantara',
        ]);
    }

    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => $options['branch_name'] ?? 'Cabang Toko Utama',
    ]);
    $warehouse = Warehouse::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Gudang Toko',
    ]);

    $fiscalYear = $options['fiscal_year'] ?? null;
    $coa = $options['coa'] ?? null;

    if (! $fiscalYear instanceof FiscalYear) {
        $year = (int) now()->year;
        $fiscalYear = FiscalYear::factory()->create([
            'name' => (string) $year,
            'start_date' => "{$year}-01-01",
            'end_date' => "{$year}-12-31",
            'status' => 'open',
        ]);
    }

    if (! $coa instanceof CoaVersion) {
        $coa = CoaVersion::query()->create([
            'name' => 'COA ' . $fiscalYear->name . ' v1',
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);
    }

    $accounts = posContractResolveAccounts($options['accounts'] ?? null, $coa);

    $taxGroup = $options['tax_group'] ?? null;

    if (! $taxGroup instanceof TaxGroup) {
        $taxGroup = TaxGroup::factory()->create([
            'company_id' => $company->id,
            'code' => 'PPN-POSC-' . $company->id . '-' . $branch->id,
            'tax_category' => 'vat',
            'is_active' => true,
        ]);
    }

    $taxRule = $options['tax_rule'] ?? null;

    if (! $taxRule instanceof TaxRule) {
        $taxRule = TaxRule::factory()->create([
            'company_id' => $company->id,
            'tax_group_id' => $taxGroup->id,
            'code' => 'PPN-POSC-OUT-' . $company->id . '-' . $branch->id,
            'name' => 'PPN Keluaran 11%',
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
            'consultant_approved_at' => now(),
        ]);
    }

    $customer = Customer::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Umum',
        'status' => 'active',
    ]);
    $unit = Unit::factory()->create([
        'name' => $options['unit_name'] ?? ('Pcs-' . $company->id . '-' . $branch->id),
        'symbol' => $options['unit_symbol'] ?? ('pcs' . $branch->id),
    ]);
    $category = ProductCategory::factory()->create([
        'name' => $options['category_name'] ?? ('Minuman-' . $company->id . '-' . $branch->id),
    ]);
    $stockCost = (string) ($options['stock_cost'] ?? '5000.00');
    $product = Product::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
        'code' => $options['product_code'] ?? ('PRD-POSC-' . $company->id . '-' . $branch->id),
        'name' => $options['product_name'] ?? 'Kopi Susu Gula Aren',
        'type' => 'finished_good',
        'tracking_mode' => Product::TRACKING_NONE,
        'selling_price' => (string) ($options['product_price'] ?? '100000.00'),
        'cost' => $stockCost,
        'status' => 'active',
    ]);

    $cashier = posContractUser($branch, ['pos.operate']);
    $supervisor = posContractUser($branch, [
        'pos.operate',
        'pos.order.approve_void_refund',
        'pos.shift.approve_variance',
    ]);
    $otherCashier = posContractUser($branch, ['pos.operate']);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => $options['terminal_code'] ?? ('KSR-POSC-' . $company->id . '-' . $branch->id),
        'name' => 'Kasir Depan',
        'cash_drawer_account_id' => $accounts['11140']->id,
        'default_walkin_customer_id' => $customer->id,
        'require_payment_proof' => (bool) ($options['require_proof'] ?? false),
        'rounding_step' => (int) ($options['rounding_step'] ?? 0),
        'receipt_header' => 'Jl. Contoh No. 1',
        'receipt_footer' => 'Terima kasih',
        'is_active' => true,
    ]);

    $shift = null;

    if (($options['with_shift'] ?? true) === true) {
        $shift = PosShift::query()->create([
            'company_id' => $company->id,
            'branch_id' => $branch->id,
            'warehouse_id' => $warehouse->id,
            'pos_terminal_id' => $terminal->id,
            'shift_number' => 'SFT-POSC-' . $company->id . '-' . $branch->id,
            'cashier_user_id' => $cashier->id,
            'opened_at' => now(),
            'opening_cash_amount' => '0.00',
            'expected_cash_amount' => '0.00',
            'cash_variance_amount' => '0.00',
            'status' => PosShift::STATUS_OPEN,
            'client_idempotency_key' => 'shift-posc-' . $company->id . '-' . $branch->id,
        ]);
    }

    $stockQuantity = (string) ($options['stock_quantity'] ?? '100.00');

    StockMovement::query()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $stockQuantity,
        'quantity_out' => '0.00',
        'balance_after' => $stockQuantity,
        'unit_cost' => $stockCost,
        'average_cost_after' => $stockCost,
        'reference_number' => 'GR-POSC-' . $company->id . '-' . $branch->id,
        'moved_at' => now()->subYears(2),
        'created_by' => $cashier->id,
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
        'category' => $category,
        'product' => $product,
        'cashier' => $cashier,
        'supervisor' => $supervisor,
        'otherCashier' => $otherCashier,
        'terminal' => $terminal,
        'shift' => $shift,
    ];
}

function posContractToken(User $user, PosTerminal $terminal): string
{
    $newToken = $user->createToken('pos-contract:' . $terminal->code, ['pos:operate']);
    $newToken->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return $newToken->plainTextToken;
}

/**
 * @return array<string, string>
 */
function posContractHeaders(string $token): array
{
    app('auth')->forgetGuards();

    return [
        'Authorization' => 'Bearer ' . $token,
        'Accept' => 'application/json',
    ];
}

/**
 * @return array{verifier: string, challenge: string, state: string}
 */
function posContractPkce(): array
{
    $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

    return [
        'verifier' => $verifier,
        'challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        'state' => bin2hex(random_bytes(12)),
    ];
}

/**
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function posContractOrderPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'client_idempotency_key' => 'posc-' . str()->ulid(),
        'client_ref_id' => 'LOCAL-' . str()->ulid(),
        'mode' => 'checkout',
        'transacted_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '111000.00',
        ]],
    ], $overrides);
}

/**
 * @param  array<string, mixed>  $payload
 * @param  list<string>  $keys
 */
function posContractAssertKeys(array $payload, array $keys): void
{
    expect(array_keys($payload))->toEqualCanonicalizing($keys);
}

function posContractAssertDecimal(mixed $value): void
{
    expect($value)->toBeString()->toMatch('/\A-?\d+\.\d{2}\z/');
}

function posContractAssertUlid(mixed $value): void
{
    expect($value)->toBeString()->toHaveLength(26);
}

/**
 * @return array<int, array{debit: string, credit: string}>
 */
function posContractJournalLines(JournalEntry $entry): array
{
    $lines = [];

    foreach (JournalEntryLine::query()->where('journal_entry_id', $entry->id)->with('account')->get() as $line) {
        $code = (int) $line->account->code;
        $lines[$code] ??= ['debit' => '0.00', 'credit' => '0.00'];
        $lines[$code]['debit'] = bcadd($lines[$code]['debit'], (string) $line->debit, 2);
        $lines[$code]['credit'] = bcadd($lines[$code]['credit'], (string) $line->credit, 2);
    }

    ksort($lines);

    return $lines;
}

function posContractAssertBalanced(JournalEntry $entry): void
{
    $debit = '0.00';
    $credit = '0.00';

    foreach (JournalEntryLine::query()->where('journal_entry_id', $entry->id)->get() as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    expect(bccomp($debit, $credit, 2))->toBe(0, "Journal {$entry->entry_number} is not balanced: {$debit} vs {$credit}");
}

/**
 * @param  array<string, mixed>  $order
 */
function posContractAssertOrderShape(array $order): void
{
    posContractAssertKeys($order, [
        'id',
        'ulid',
        'order_number',
        'client_ref_id',
        'client_idempotency_key',
        'pos_terminal_id',
        'pos_shift_id',
        'warehouse_id',
        'customer_id',
        'tax_treatment',
        'counterparty_name',
        'status',
        'stock_reconciliation_status',
        'currency',
        'subtotal',
        'discount_amount',
        'dpp_amount',
        'tax_amount',
        'rounding_amount',
        'grand_total',
        'paid_total',
        'change_amount',
        'cogs_total',
        'transacted_at',
        'effective_posting_date',
        'tax_period_year',
        'tax_period_month',
        'sales_journal_entry_id',
        'cogs_journal_entry_id',
        'notes',
        'items',
        'payments',
        'created_at',
        'updated_at',
    ]);

    expect($order['id'])->toBeInt()
        ->and($order['ulid'])->toBeString()->toHaveLength(26)
        ->and($order['order_number'])->toBeString()
        ->and($order['client_idempotency_key'])->toBeString()
        ->and($order['pos_terminal_id'])->toBeInt()
        ->and($order['pos_shift_id'])->toBeInt()
        ->and($order['warehouse_id'])->toBeInt()
        ->and($order['currency'])->toBe('IDR')
        ->and($order['transacted_at'])->toBeString()
        ->and($order['effective_posting_date'])->toMatch('/\A\d{4}-\d{2}-\d{2}\z/')
        ->and($order['tax_period_year'])->toBeInt()
        ->and($order['tax_period_month'])->toBeInt()
        ->and($order['items'])->toBeArray()
        ->and($order['payments'])->toBeArray();

    foreach ([
        'subtotal',
        'discount_amount',
        'dpp_amount',
        'tax_amount',
        'rounding_amount',
        'grand_total',
        'paid_total',
        'change_amount',
        'cogs_total',
    ] as $key) {
        posContractAssertDecimal($order[$key]);
    }

    /** @var array<string, mixed> $item */
    foreach ($order['items'] as $item) {
        posContractAssertKeys($item, [
            'id',
            'product_id',
            'unit_id',
            'quantity',
            'allocated_quantity',
            'unit_price',
            'discount_amount',
            'tax_rule_id',
            'dpp_multiplier_snapshot',
            'dpp_amount',
            'tax_amount',
            'line_total',
            'unit_cost_snapshot',
            'scanned_serial_numbers',
            'lot_reconciliation_status',
            'product_name',
        ]);

        expect($item['id'])->toBeInt()
            ->and($item['product_id'])->toBeInt()
            ->and($item['unit_id'])->toBeInt();

        foreach (['quantity', 'allocated_quantity', 'unit_price', 'discount_amount', 'dpp_amount', 'tax_amount', 'line_total', 'unit_cost_snapshot'] as $key) {
            posContractAssertDecimal($item[$key]);
        }
    }

    /** @var array<string, mixed> $payment */
    foreach ($order['payments'] as $payment) {
        posContractAssertKeys($payment, [
            'id',
            'ulid',
            'pos_order_id',
            'payment_method',
            'amount',
            'mdr_fee_amount',
            'net_amount',
            'target_account_id',
            'payment_intent_id',
            'external_reference',
            'proof_status',
            'proof_upload_path',
            'paid_at',
            'payment_intent',
        ]);

        expect($payment['id'])->toBeInt()
            ->and($payment['ulid'])->toBeString()->toHaveLength(26)
            ->and($payment['pos_order_id'])->toBe($order['id'])
            ->and($payment['target_account_id'])->toBeInt();

        foreach (['amount', 'mdr_fee_amount', 'net_amount'] as $key) {
            posContractAssertDecimal($payment[$key]);
        }
    }
}

test('public bootstrap and PKCE exchange match the Flutter v2.3 auth and terminal contract', function () {
    Setting::query()->updateOrCreate(
        ['key' => 'company_name'],
        ['group' => 'general', 'value' => 'PT Contoh Retail Nusantara', 'type' => 'string'],
    );

    $world = posContractWorld([
        'with_shift' => false,
        'require_proof' => true,
        'rounding_step' => 100,
    ]);

    $bootstrap = getJson('/api/pos/v1/bootstrap')->assertOk()->json();

    posContractAssertKeys($bootstrap, [
        'company_name',
        'company_logo_url',
        'theme_preset',
        'api_version',
        'pkce_required',
    ]);

    expect($bootstrap['company_name'])->toBe('PT Contoh Retail Nusantara')
        ->and($bootstrap['company_logo_url'])->toBeNull()
        ->and($bootstrap['theme_preset'])->toBeString()
        ->and($bootstrap['api_version'])->toBe('v1')
        ->and($bootstrap['pkce_required'])->toBeTrue();

    $pkce = posContractPkce();
    $session = postJson('/api/pos/v1/auth/session', [
        'code_challenge' => $pkce['challenge'],
        'code_challenge_method' => 'S256',
        'state' => $pkce['state'],
        'redirect_uri' => 'posclient://auth/callback',
    ])->assertCreated();

    posContractAssertKeys($session->json(), ['auth_id', 'state', 'authorize_url', 'expires_at']);
    expect($session->json('auth_id'))->toBeString()
        ->and($session->json('state'))->toBe($pkce['state'])
        ->and($session->json('authorize_url'))->toBeString()->toContain('pos_confirm=1')
        ->and($session->json('expires_at'))->toBeString();

    $authId = (string) $session->json('auth_id');
    $redirectTo = (string) postJson('/api/pos/v1/auth/authorize', [
        'auth_id' => $authId,
        'state' => $pkce['state'],
        'email' => $world['cashier']->email,
        'password' => POS_CONTRACT_PASSWORD,
        'terminal_ulid' => $world['terminal']->ulid,
    ])->assertOk()->assertJsonStructure(['redirect_to'])->json('redirect_to');

    expect($redirectTo)->toStartWith('posclient://auth/callback?code=');
    parse_str((string) parse_url($redirectTo, PHP_URL_QUERY), $query);

    $exchange = postJson('/api/pos/v1/auth/exchange', [
        'auth_id' => $authId,
        'code' => $query['code'],
        'code_verifier' => $pkce['verifier'],
    ])->assertOk();

    posContractAssertKeys($exchange->json(), ['access_token', 'token_type', 'abilities', 'terminal']);
    posContractAssertKeys($exchange->json('terminal'), ['ulid', 'code', 'name', 'branch_id', 'warehouse_id']);

    expect($exchange->json('access_token'))->toBeString()
        ->and((string) $exchange->json('access_token') !== '')->toBeTrue()
        ->and($exchange->json('token_type'))->toBe('Bearer')
        ->and($exchange->json('abilities'))->toBe(['pos:operate'])
        ->and($exchange->json('terminal.ulid'))->toBe($world['terminal']->ulid)
        ->and($exchange->json('terminal.code'))->toBe($world['terminal']->code)
        ->and($exchange->json('terminal.branch_id'))->toBeInt()
        ->and($exchange->json('terminal.warehouse_id'))->toBeInt();

    $headers = posContractHeaders((string) $exchange->json('access_token'));
    $profile = withHeaders($headers)->getJson('/api/pos/v1/profile')->assertOk();

    posContractAssertKeys($profile->json('data'), [
        'cashier',
        'company',
        'branch',
        'warehouse',
        'terminal',
        'active_shift',
    ]);
    posContractAssertKeys($profile->json('data.cashier'), ['id', 'name', 'email']);
    posContractAssertKeys($profile->json('data.company'), ['id', 'ulid', 'name', 'logo_url']);
    posContractAssertKeys($profile->json('data.branch'), ['id', 'name']);
    posContractAssertKeys($profile->json('data.warehouse'), ['id', 'code', 'name']);
    posContractAssertKeys($profile->json('data.terminal'), [
        'id',
        'ulid',
        'code',
        'name',
        'default_bin_id',
        'require_payment_proof',
        'rounding_step',
        'receipt_header',
        'receipt_footer',
    ]);

    expect($profile->json('data.cashier.id'))->toBe($world['cashier']->id)->toBeInt()
        ->and($profile->json('data.company.id'))->toBe($world['company']->id)->toBeInt()
        ->and($profile->json('data.company.ulid'))->toBe($world['company']->ulid)
        ->and($profile->json('data.branch.id'))->toBe($world['branch']->id)->toBeInt()
        ->and($profile->json('data.warehouse.id'))->toBe($world['warehouse']->id)->toBeInt()
        ->and($profile->json('data.terminal.id'))->toBe($world['terminal']->id)->toBeInt()
        ->and($profile->json('data.terminal.ulid'))->toBe($world['terminal']->ulid)
        ->and($profile->json('data.terminal.require_payment_proof'))->toBeTrue()
        ->and($profile->json('data.terminal.rounding_step'))->toBe(100)
        ->and($profile->json('data.active_shift'))->toBeNull();

    $cashiers = withHeaders($headers)->getJson('/api/pos/v1/cashiers')->assertOk();
    expect($cashiers->json('data'))->toBeArray();
    $firstCashier = $cashiers->json('data.0');
    expect($firstCashier)->toBeArray();
    posContractAssertKeys($firstCashier, ['id', 'name', 'email']);
    expect($firstCashier['id'])->toBeInt()
        ->and($firstCashier['name'])->toBeString()
        ->and($firstCashier['email'])->toBeString();

    $paymentProof = withHeaders($headers)->getJson('/api/pos/v1/settings/payment-proof')->assertOk();
    posContractAssertKeys($paymentProof->json('data'), ['require_payment_proof']);
    expect($paymentProof->json('data.require_payment_proof'))->toBeTrue();

    $receipt = withHeaders($headers)->getJson('/api/pos/v1/settings/receipt')->assertOk();
    posContractAssertKeys($receipt->json('data'), ['receipt_header', 'receipt_footer', 'rounding_step']);
    expect($receipt->json('data.receipt_header'))->toBe('Jl. Contoh No. 1')
        ->and($receipt->json('data.receipt_footer'))->toBe('Terima kasih')
        ->and($receipt->json('data.rounding_step'))->toBe(100);

    $components = withHeaders($headers)->getJson('/api/pos/v1/settings/receipt-components')->assertOk();
    posContractAssertKeys($components->json('data'), [
        'company_name',
        'company_logo',
        'branch_name',
        'header',
        'footer',
        'tax_breakdown',
        'payment_proof_notice',
    ]);
    expect($components->json('data.payment_proof_notice'))->toBeTrue();

    $nonPosToken = $world['cashier']->createToken('mobile_app')->plainTextToken;
    withHeaders(posContractHeaders($nonPosToken))
        ->getJson('/api/pos/v1/profile')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.token_scope_restricted');

    withHeaders(posContractHeaders((string) $exchange->json('access_token')))
        ->getJson('/api/me')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'pos.token_scope_restricted');
});

test('catalog price tax and payment-method sync payloads expose exact client field types and pagination keys', function () {
    $world = posContractWorld([
        'require_proof' => true,
        'rounding_step' => 100,
        'stock_quantity' => '35.00',
        'product_price' => '12000.00',
        'unit_name' => 'Pcs',
        'unit_symbol' => 'pcs',
        'category_name' => 'Minuman',
    ]);

    ProductPrice::query()->create([
        'product_id' => $world['product']->id,
        'branch_id' => $world['branch']->id,
        'company_id' => $world['company']->id,
        'price' => '15000.50',
        'currency' => 'IDR',
        'min_qty' => 1,
        'is_tax_inclusive' => false,
        'priority' => 0,
        'is_active' => true,
        'effective_from' => now()->subDay()->toDateString(),
    ]);

    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $products = withHeaders($headers)->getJson('/api/pos/v1/products?per_page=1')->assertOk();
    posContractAssertKeys($products->json('meta'), ['current_page', 'last_page', 'per_page', 'total']);
    expect($products->json('meta'))->toMatchArray([
        'current_page' => 1,
        'last_page' => 1,
        'per_page' => 1,
        'total' => 1,
    ]);

    $product = $products->json('data.0');
    posContractAssertKeys($product, [
        'id',
        'code',
        'sku',
        'name',
        'type',
        'tracking_mode',
        'unit',
        'category',
        'unit_price',
        'is_tax_inclusive',
        'currency',
        'available_quantity',
        'tax',
    ]);
    posContractAssertKeys($product['unit'], ['id', 'name', 'symbol']);
    posContractAssertKeys($product['category'], ['id', 'name']);
    posContractAssertKeys($product['tax'], [
        'tax_rule_id',
        'code',
        'name',
        'rate',
        'dpp_multiplier',
        'is_inclusive',
    ]);

    expect($product['id'])->toBe($world['product']->id)->toBeInt()
        ->and($product['code'])->toBe($world['product']->code)
        ->and($product['sku'])->toBe($world['product']->code)
        ->and($product['name'])->toBe('Kopi Susu Gula Aren')
        ->and($product['type'])->toBe('finished_good')
        ->and($product['tracking_mode'])->toBe('none')
        ->and($product['unit']['id'])->toBe($world['unit']->id)->toBeInt()
        ->and($product['unit']['name'])->toBe('Pcs')
        ->and($product['unit']['symbol'])->toBe('pcs')
        ->and($product['category']['id'])->toBe($world['category']->id)->toBeInt()
        ->and($product['category']['name'])->toBe('Minuman')
        ->and($product['unit_price'])->toBe('15000.50')
        ->and($product['is_tax_inclusive'])->toBeFalse()
        ->and($product['currency'])->toBe('IDR')
        ->and($product['available_quantity'])->toBe('35.00')
        ->and($product['tax']['tax_rule_id'])->toBe($world['taxRule']->id)->toBeInt()
        ->and($product['tax']['code'])->toBe($world['taxRule']->code)
        ->and($product['tax']['name'])->toBe('PPN Keluaran 11%')
        ->and($product['tax']['rate'])->toBe('11.0000')
        ->and($product['tax']['dpp_multiplier'])->toBe('1.00000000')
        ->and($product['tax']['is_inclusive'])->toBeFalse();

    $categories = withHeaders($headers)->getJson('/api/pos/v1/product-categories')->assertOk();
    $category = collect($categories->json('data'))->firstWhere('id', $world['category']->id);
    expect($category)->toBeArray();
    posContractAssertKeys($category, ['id', 'name']);
    expect($category['id'])->toBeInt()
        ->and($category['name'])->toBe('Minuman');

    $charges = withHeaders($headers)->getJson('/api/pos/v1/charges-and-taxes')->assertOk();
    posContractAssertKeys($charges->json('data'), ['taxes', 'rounding_step']);
    expect($charges->json('data.rounding_step'))->toBe(100)->toBeInt();
    posContractAssertKeys($charges->json('data.taxes.0'), [
        'tax_rule_id',
        'code',
        'name',
        'rate',
        'dpp_multiplier',
        'is_inclusive',
    ]);
    expect($charges->json('data.taxes.0.tax_rule_id'))->toBe($world['taxRule']->id)->toBeInt();

    $applicable = withHeaders($headers)->getJson('/api/pos/v1/orders/applicable-charges')->assertOk();
    posContractAssertKeys($applicable->json('data'), ['charges', 'taxes', 'rounding_step']);
    expect($applicable->json('data.charges'))->toBe([])
        ->and($applicable->json('data.rounding_step'))->toBe(100)
        ->and($applicable->json('data.taxes.0.tax_rule_id'))->toBe($world['taxRule']->id);

    $methods = withHeaders($headers)->getJson('/api/pos/v1/payment-methods')->assertOk();
    $methodRows = $methods->json('data');
    expect(array_column($methodRows, 'code'))->toBe([
        'cash',
        'qris_static',
        'card_edc',
        'bank_transfer',
    ]);

    foreach ($methodRows as $method) {
        posContractAssertKeys($method, ['code', 'enabled', 'require_payment_proof']);
        expect($method['enabled'])->toBeTrue()
            ->and($method['require_payment_proof'])->toBeBool();
    }

    expect($methodRows[0]['require_payment_proof'])->toBeFalse()
        ->and($methodRows[1]['require_payment_proof'])->toBeTrue()
        ->and($methodRows[2]['require_payment_proof'])->toBeTrue()
        ->and($methodRows[3]['require_payment_proof'])->toBeTrue();
});

test('shift lifecycle opens, records drawer movements, closes with cash variance journal, and exposes X/Z report contract', function () {
    $world = posContractWorld(['with_shift' => false]);
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $openPayload = [
        'client_idempotency_key' => 'open-shift-contract-0001',
        'opening_cash_amount' => '100000.00',
        'counter_account_id' => $world['accounts']['11120']->id,
        'notes' => 'Shift pagi',
    ];

    $opened = withHeaders($headers)->postJson('/api/pos/v1/shifts', $openPayload)->assertCreated();
    $shift = $opened->json('data');

    posContractAssertKeys($shift, [
        'id',
        'ulid',
        'company_id',
        'branch_id',
        'warehouse_id',
        'pos_terminal_id',
        'shift_number',
        'cashier_user_id',
        'closed_by_user_id',
        'approved_variance_by_user_id',
        'status',
        'opened_at',
        'closed_at',
        'opening_cash_amount',
        'expected_cash_amount',
        'counted_cash_amount',
        'cash_variance_amount',
        'closing_journal_entry_id',
        'notes',
    ]);

    expect($shift['id'])->toBeInt()
        ->and($shift['ulid'])->toBeString()->toHaveLength(26)
        ->and($shift['company_id'])->toBe($world['company']->id)->toBeInt()
        ->and($shift['branch_id'])->toBe($world['branch']->id)->toBeInt()
        ->and($shift['warehouse_id'])->toBe($world['warehouse']->id)->toBeInt()
        ->and($shift['pos_terminal_id'])->toBe($world['terminal']->id)->toBeInt()
        ->and($shift['shift_number'])->toStartWith('SFT-')
        ->and($shift['cashier_user_id'])->toBe($world['cashier']->id)->toBeInt()
        ->and($shift['closed_by_user_id'])->toBeNull()
        ->and($shift['approved_variance_by_user_id'])->toBeNull()
        ->and($shift['status'])->toBe('open')
        ->and($shift['opened_at'])->toBeString()
        ->and($shift['closed_at'])->toBeNull()
        ->and($shift['opening_cash_amount'])->toBe('100000.00')
        ->and($shift['expected_cash_amount'])->toBe('100000.00')
        ->and($shift['counted_cash_amount'])->toBeNull()
        ->and($shift['cash_variance_amount'])->toBe('0.00')
        ->and($shift['closing_journal_entry_id'])->toBeNull()
        ->and($shift['notes'])->toBe('Shift pagi');

    $replayedOpen = withHeaders($headers)->postJson('/api/pos/v1/shifts', $openPayload)->assertCreated();
    expect($replayedOpen->json('data.ulid'))->toBe($shift['ulid'])
        ->and(PosShift::query()->count())->toBe(1);

    $openingMovement = PosCashMovement::query()
        ->where('pos_shift_id', $shift['id'])
        ->where('movement_type', PosCashMovement::TYPE_OPENING_FLOAT)
        ->firstOrFail();
    $openingJournal = JournalEntry::query()->findOrFail($openingMovement->journal_entry_id);

    posContractAssertBalanced($openingJournal);
    expect(posContractJournalLines($openingJournal))->toBe([
        '11120' => ['debit' => '0.00', 'credit' => '100000.00'],
        '11140' => ['debit' => '100000.00', 'credit' => '0.00'],
    ]);

    $profile = withHeaders($headers)->getJson('/api/pos/v1/profile')->assertOk();
    posContractAssertKeys($profile->json('data.active_shift'), [
        'ulid',
        'shift_number',
        'status',
        'cashier_user_id',
        'opened_at',
        'opening_cash_amount',
    ]);
    expect($profile->json('data.active_shift.ulid'))->toBe($shift['ulid'])
        ->and($profile->json('data.active_shift.status'))->toBe('open')
        ->and($profile->json('data.active_shift.opening_cash_amount'))->toBe('100000.00');

    $cashInPayload = [
        'pos_shift_id' => $shift['ulid'],
        'movement_type' => 'cash_in',
        'amount' => '50000.00',
        'counter_account_id' => $world['accounts']['11120']->id,
        'reason' => 'Tambah modal',
        'client_idempotency_key' => 'cash-in-contract-0001',
    ];

    $cashIn = withHeaders($headers)->postJson('/api/pos/v1/cash-movements', $cashInPayload)->assertCreated();
    $cashInData = $cashIn->json('data');

    posContractAssertKeys($cashInData, [
        'ulid',
        'pos_shift_id',
        'movement_type',
        'amount',
        'counter_account_id',
        'journal_entry_id',
        'reason',
        'created_by',
        'created_at',
        'expected_cash_amount',
    ]);

    expect($cashInData['ulid'])->toBeString()->toHaveLength(26)
        ->and($cashInData['pos_shift_id'])->toBe($shift['id'])->toBeInt()
        ->and($cashInData['movement_type'])->toBe('cash_in')
        ->and($cashInData['amount'])->toBe('50000.00')
        ->and($cashInData['counter_account_id'])->toBe($world['accounts']['11120']->id)->toBeInt()
        ->and($cashInData['journal_entry_id'])->toBeInt()
        ->and($cashInData['reason'])->toBe('Tambah modal')
        ->and($cashInData['created_by'])->toBe($world['cashier']->id)->toBeInt()
        ->and($cashInData['created_at'])->toBeString()
        ->and($cashInData['expected_cash_amount'])->toBe('150000.00');

    $cashInJournal = JournalEntry::query()->findOrFail($cashInData['journal_entry_id']);
    posContractAssertBalanced($cashInJournal);
    expect(posContractJournalLines($cashInJournal))->toBe([
        '11120' => ['debit' => '0.00', 'credit' => '50000.00'],
        '11140' => ['debit' => '50000.00', 'credit' => '0.00'],
    ]);

    $replayedCashIn = withHeaders($headers)->postJson('/api/pos/v1/cash-movements', $cashInPayload)->assertCreated();
    expect($replayedCashIn->json('data.ulid'))->toBe($cashInData['ulid'])
        ->and($replayedCashIn->json('data.expected_cash_amount'))->toBe('150000.00')
        ->and(PosCashMovement::query()->where('movement_type', PosCashMovement::TYPE_CASH_IN)->count())->toBe(1);

    $cashDrop = withHeaders($headers)->postJson('/api/pos/v1/cash-movements', [
        'pos_shift_id' => $shift['ulid'],
        'movement_type' => 'cash_drop',
        'amount' => '20000.00',
        'counter_account_id' => $world['accounts']['11120']->id,
        'client_idempotency_key' => 'cash-drop-contract-0001',
    ])->assertCreated()->json('data');

    expect($cashDrop['expected_cash_amount'])->toBe('130000.00');
    posContractAssertBalanced(JournalEntry::query()->findOrFail($cashDrop['journal_entry_id']));
    expect(posContractJournalLines(JournalEntry::query()->findOrFail($cashDrop['journal_entry_id'])))->toBe([
        '11120' => ['debit' => '20000.00', 'credit' => '0.00'],
        '11140' => ['debit' => '0.00', 'credit' => '20000.00'],
    ]);

    $movements = withHeaders($headers)
        ->getJson('/api/pos/v1/cash-movements?pos_shift_id=' . $shift['ulid'])
        ->assertOk()
        ->json('data');

    expect($movements)->toHaveCount(3)
        ->and(collect($movements)->pluck('movement_type')->sort()->values()->all())->toBe([
            'cash_drop',
            'cash_in',
            'opening_float',
        ]);
    posContractAssertKeys($movements[0], [
        'ulid',
        'pos_shift_id',
        'movement_type',
        'amount',
        'counter_account_id',
        'journal_entry_id',
        'reason',
        'created_by',
        'created_at',
    ]);

    $xReport = withHeaders($headers)
        ->getJson('/api/pos/v1/shifts/' . $shift['ulid'] . '/summary')
        ->assertOk()
        ->json('data');

    posContractAssertKeys($xReport, [
        'shift',
        'report_type',
        'opening_cash_amount',
        'cash_sales_amount',
        'cash_refunds_amount',
        'cash_in_amount',
        'cash_drop_amount',
        'petty_expense_amount',
        'expected_cash_amount',
        'counted_cash_amount',
        'cash_variance_amount',
        'movements',
        'generated_at',
    ]);
    expect($xReport['report_type'])->toBe('x_report')
        ->and($xReport['opening_cash_amount'])->toBe('100000.00')
        ->and($xReport['cash_sales_amount'])->toBe('0.00')
        ->and($xReport['cash_refunds_amount'])->toBe('0.00')
        ->and($xReport['cash_in_amount'])->toBe('50000.00')
        ->and($xReport['cash_drop_amount'])->toBe('20000.00')
        ->and($xReport['petty_expense_amount'])->toBe('0.00')
        ->and($xReport['expected_cash_amount'])->toBe('130000.00')
        ->and($xReport['counted_cash_amount'])->toBeNull()
        ->and($xReport['cash_variance_amount'])->toBe('0.00')
        ->and($xReport['movements'])->toHaveCount(3)
        ->and($xReport['generated_at'])->toBeString();

    $closePayload = [
        'client_idempotency_key' => 'close-shift-contract-0001',
        'counted_cash_amount' => '120000.00',
    ];

    $closed = withHeaders($headers)
        ->patchJson('/api/pos/v1/shifts/' . $shift['ulid'], $closePayload)
        ->assertOk()
        ->json('data');

    expect($closed['status'])->toBe('closed')
        ->and($closed['expected_cash_amount'])->toBe('130000.00')
        ->and($closed['counted_cash_amount'])->toBe('120000.00')
        ->and($closed['cash_variance_amount'])->toBe('-10000.00')
        ->and($closed['closed_by_user_id'])->toBe($world['cashier']->id)
        ->and($closed['approved_variance_by_user_id'])->toBeNull()
        ->and($closed['closed_at'])->toBeString()
        ->and($closed['closing_journal_entry_id'])->toBeInt();

    $closingJournal = JournalEntry::query()->findOrFail($closed['closing_journal_entry_id']);
    posContractAssertBalanced($closingJournal);
    expect(posContractJournalLines($closingJournal))->toBe([
        '11140' => ['debit' => '0.00', 'credit' => '10000.00'],
        '52220' => ['debit' => '10000.00', 'credit' => '0.00'],
    ]);

    $replayedClose = withHeaders($headers)
        ->patchJson('/api/pos/v1/shifts/' . $shift['ulid'], $closePayload)
        ->assertOk()
        ->json('data');
    expect($replayedClose['closed_at'])->toBe($closed['closed_at'])
        ->and(JournalEntry::query()->where('source_type', PosShift::class)->count())->toBe(2)
        ->and(JournalEntry::query()
            ->where('source_type', PosShift::class)
            ->where('description', 'like', 'Selisih kurang kas%')
            ->count())->toBe(1);

    $zReport = withHeaders($headers)
        ->getJson('/api/pos/v1/shifts/' . $shift['ulid'] . '/summary')
        ->assertOk()
        ->json('data');

    expect($zReport['report_type'])->toBe('z_report')
        ->and($zReport['counted_cash_amount'])->toBe('120000.00')
        ->and($zReport['cash_variance_amount'])->toBe('-10000.00')
        ->and($zReport['movements'])->toHaveCount(3);

    $shiftList = withHeaders($headers)->getJson('/api/pos/v1/shifts')->assertOk();
    posContractAssertKeys($shiftList->json('meta'), ['current_page', 'last_page', 'per_page', 'total']);
    expect($shiftList->json('data.0.ulid'))->toBe($shift['ulid'])
        ->and($shiftList->json('meta.total'))->toBe(1);
});

test('offline order batch sync is idempotent on exact replay and returns stable order and payment contract', function () {
    $world = posContractWorld(['stock_quantity' => '10.00']);
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $firstOrder = posContractOrderPayload($world, [
        'client_idempotency_key' => 'offline-batch-0001',
        'client_ref_id' => 'LOCAL-INV-0001',
        'transacted_at' => now()->subMinutes(10)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '111000.00',
        ]],
        'notes' => 'Order offline pertama',
    ]);
    $secondOrder = posContractOrderPayload($world, [
        'client_idempotency_key' => 'offline-batch-0002',
        'client_ref_id' => 'LOCAL-INV-0002',
        'transacted_at' => now()->subMinutes(5)->format('Y-m-d H:i:s'),
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '222000.00',
        ]],
    ]);
    $payload = ['orders' => [$firstOrder, $secondOrder]];

    $first = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/sync', $payload)
        ->assertOk();

    expect($first->json('data'))->toHaveCount(2);

    foreach ([0, 1] as $index) {
        posContractAssertKeys($first->json('data.' . $index), ['sync_outcome', 'order']);
        expect($first->json('data.' . $index . '.sync_outcome'))->toBe('synced');
        posContractAssertOrderShape($first->json('data.' . $index . '.order'));
    }

    $firstResult = $first->json('data.0.order');
    $secondResult = $first->json('data.1.order');

    expect($firstResult['client_ref_id'])->toBe('LOCAL-INV-0001')
        ->and($firstResult['client_idempotency_key'])->toBe('offline-batch-0001')
        ->and($firstResult['status'])->toBe(PosOrder::STATUS_COMPLETED)
        ->and($firstResult['stock_reconciliation_status'])->toBe(PosOrder::STOCK_ALLOCATED)
        ->and($firstResult['tax_treatment'])->toBe('digunggung')
        ->and($firstResult['counterparty_name'])->toBeNull()
        ->and($firstResult['pos_terminal_id'])->toBe($world['terminal']->id)
        ->and($firstResult['pos_shift_id'])->toBe($world['shift']->id)
        ->and($firstResult['warehouse_id'])->toBe($world['warehouse']->id)
        ->and($firstResult['customer_id'])->toBe($world['customer']->id)
        ->and($firstResult['subtotal'])->toBe('100000.00')
        ->and($firstResult['discount_amount'])->toBe('0.00')
        ->and($firstResult['dpp_amount'])->toBe('100000.00')
        ->and($firstResult['tax_amount'])->toBe('11000.00')
        ->and($firstResult['rounding_amount'])->toBe('0.00')
        ->and($firstResult['grand_total'])->toBe('111000.00')
        ->and($firstResult['paid_total'])->toBe('111000.00')
        ->and($firstResult['change_amount'])->toBe('0.00')
        ->and($firstResult['cogs_total'])->toBe('5000.00')
        ->and($firstResult['notes'])->toBe('Order offline pertama')
        ->and($firstResult['ulid'] === $secondResult['ulid'])->toBeFalse()
        ->and($firstResult['id'] === $secondResult['id'])->toBeFalse();

    expect($firstResult['items'][0])->toMatchArray([
        'product_id' => $world['product']->id,
        'unit_id' => $world['unit']->id,
        'quantity' => '1.00',
        'allocated_quantity' => '1.00',
        'unit_price' => '100000.00',
        'discount_amount' => '0.00',
        'tax_rule_id' => $world['taxRule']->id,
        'dpp_multiplier_snapshot' => '1.00000000',
        'dpp_amount' => '100000.00',
        'tax_amount' => '11000.00',
        'line_total' => '111000.00',
        'unit_cost_snapshot' => '5000.00',
        'lot_reconciliation_status' => 'not_applicable',
        'product_name' => 'Kopi Susu Gula Aren',
    ]);

    $firstPayment = $firstResult['payments'][0];
    expect($firstPayment)->toMatchArray([
        'pos_order_id' => $firstResult['id'],
        'payment_method' => PosPayment::METHOD_CASH,
        'amount' => '111000.00',
        'mdr_fee_amount' => '0.00',
        'net_amount' => '111000.00',
        'target_account_id' => $world['accounts']['11140']->id,
        'payment_intent_id' => null,
        'external_reference' => null,
        'proof_status' => PosPayment::PROOF_NOT_REQUIRED,
        'proof_upload_path' => null,
        'payment_intent' => null,
    ]);
    expect($firstPayment['id'])->toBeInt()
        ->and($firstPayment['ulid'])->toBeString()->toHaveLength(26)
        ->and($firstPayment['paid_at'])->toBeString();

    expect($secondResult['grand_total'])->toBe('222000.00')
        ->and($secondResult['items'][0]['allocated_quantity'])->toBe('2.00')
        ->and($secondResult['payments'][0]['amount'])->toBe('222000.00');

    $orderIds = PosOrder::query()->orderBy('id')->pluck('id')->all();
    expect($orderIds)->toHaveCount(2)
        ->and(PosPayment::query()->count())->toBe(2)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(2)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->count())->toBe(4)
        ->and(PosStockVariance::query()->count())->toBe(0)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('333000.00');

    $replay = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/sync', $payload)
        ->assertOk();

    expect($replay->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and($replay->json('data.1.sync_outcome'))->toBe('already_synced')
        ->and($replay->json('data.0.order.ulid'))->toBe($firstResult['ulid'])
        ->and($replay->json('data.1.order.ulid'))->toBe($secondResult['ulid'])
        ->and(PosOrder::query()->count())->toBe(2)
        ->and(PosPayment::query()->count())->toBe(2)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(2)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->count())->toBe(4)
        ->and(PosStockVariance::query()->count())->toBe(0)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('333000.00');

    $list = withHeaders($headers)->getJson('/api/pos/v1/orders?per_page=1')->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('meta.current_page'))->toBe(1)
        ->and($list->json('meta.last_page'))->toBe(2)
        ->and($list->json('meta.per_page'))->toBe(1)
        ->and($list->json('meta.total'))->toBe(2)
        ->and($list->json('links'))->toBeArray();
});

test('offline open bill sync uses exact open_bill_synced outcome and idempotent replay', function () {
    $world = posContractWorld();
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $payload = [
        'orders' => [[
            'client_idempotency_key' => 'offline-open-bill-0001',
            'client_ref_id' => 'LOCAL-OB-0001',
            'transacted_at' => now()->format('Y-m-d H:i:s'),
            'items' => [[
                'product_id' => $world['product']->id,
                'quantity' => '1.00',
                'unit_price' => '100000.00',
            ]],
        ]],
    ];

    $first = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/open-bills/sync', $payload)
        ->assertOk();

    posContractAssertKeys($first->json('data.0'), ['sync_outcome', 'order']);
    expect($first->json('data.0.sync_outcome'))->toBe('open_bill_synced');
    posContractAssertOrderShape($first->json('data.0.order'));

    $order = $first->json('data.0.order');
    expect($order['status'])->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($order['client_ref_id'])->toBe('LOCAL-OB-0001')
        ->and($order['grand_total'])->toBe('111000.00')
        ->and($order['paid_total'])->toBe('0.00')
        ->and($order['payments'])->toBe([])
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->count())->toBe(0);

    $replay = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/open-bills/sync', $payload)
        ->assertOk();

    expect($replay->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and($replay->json('data.0.order.ulid'))->toBe($order['ulid'])
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);
});

test('offline stock shortage variance posts provisional COGS to clearing 21160 and stays single on replay', function () {
    $world = posContractWorld(['stock_quantity' => '1.00']);
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $payload = [
        'orders' => [posContractOrderPayload($world, [
            'client_idempotency_key' => 'offline-shortage-0001',
            'items' => [[
                'product_id' => $world['product']->id,
                'quantity' => '3.00',
                'unit_price' => '100000.00',
            ]],
            'payments' => [[
                'method' => PosPayment::METHOD_CASH,
                'amount' => '333000.00',
            ]],
        ])],
    ];

    $response = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/sync', $payload)
        ->assertOk();

    expect($response->json('data.0.sync_outcome'))->toBe('synced')
        ->and($response->json('data.0.order.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($response->json('data.0.order.stock_reconciliation_status'))->toBe(PosOrder::STOCK_SHORTAGE_PENDING)
        ->and($response->json('data.0.order.cogs_total'))->toBe('5000.00')
        ->and($response->json('data.0.order.items.0.quantity'))->toBe('3.00')
        ->and($response->json('data.0.order.items.0.allocated_quantity'))->toBe('1.00');

    $order = PosOrder::query()->with('items')->firstOrFail();
    $item = PosOrderItem::query()->firstOrFail();
    $variance = PosStockVariance::query()->firstOrFail();
    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect($item->shortage_quantity)->toBe('2.00')
        ->and($variance->status)->toBe(PosStockVariance::STATUS_PENDING_REVIEW)
        ->and($variance->shortage_quantity)->toBe('2.00')
        ->and($variance->provisional_unit_cost)->toBe('5000.00')
        ->and($variance->provisional_cogs_amount)->toBe('10000.00')
        ->and($variance->ulid)->toBeString()->toHaveLength(26)
        ->and($movement->quantity_out)->toBe('1.00')
        ->and($movement->unit_cost)->toBe('5000.00')
        ->and($order->cogs_journal_entry_id)->toBeInt();

    $normalCogs = JournalEntry::query()->findOrFail($order->cogs_journal_entry_id);
    posContractAssertBalanced($normalCogs);
    expect(posContractJournalLines($normalCogs))->toBe([
        '11300' => ['debit' => '0.00', 'credit' => '5000.00'],
        '51000' => ['debit' => '5000.00', 'credit' => '0.00'],
    ]);

    $provisional = JournalEntry::query()
        ->where('source_type', PosOrder::class)
        ->where('source_id', $order->id)
        ->where('description', 'like', 'POS Provisional Cost of Goods Sold%')
        ->firstOrFail();

    posContractAssertBalanced($provisional);
    expect(posContractJournalLines($provisional))->toBe([
        '21160' => ['debit' => '0.00', 'credit' => '10000.00'],
        '51000' => ['debit' => '10000.00', 'credit' => '0.00'],
    ]);

    $inventoryCredit = '0.00';

    foreach (JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->get() as $entry) {
        $inventoryCredit = bcadd($inventoryCredit, posContractJournalLines($entry)['11300']['credit'] ?? '0.00', 2);
    }

    expect($inventoryCredit)->toBe(bcmul((string) $movement->quantity_out, (string) $movement->unit_cost, 2))
        ->and($inventoryCredit)->toBe('5000.00');

    $replay = withHeaders($headers)
        ->postJson('/api/pos/v1/orders/sync', $payload)
        ->assertOk();

    expect($replay->json('data.0.sync_outcome'))->toBe('already_synced')
        ->and($replay->json('data.0.order.ulid'))->toBe($order->ulid)
        ->and(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(1)
        ->and(PosStockVariance::query()->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->count())->toBe(3)
        ->and(JournalEntry::query()
            ->where('source_type', PosOrder::class)
            ->where('description', 'like', 'POS Provisional Cost of Goods Sold%')
            ->count())->toBe(1);
});

test('split payment tender handling posts cash and card clearing with MDR and completes order', function () {
    $world = posContractWorld();
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $response = withHeaders($headers)->postJson('/api/pos/v1/orders', posContractOrderPayload($world, [
        'client_idempotency_key' => 'split-contract-0001',
        'client_ref_id' => 'LOCAL-SPLIT-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [
            [
                'method' => PosPayment::METHOD_CASH,
                'amount' => '100000.00',
            ],
            [
                'method' => PosPayment::METHOD_CARD_EDC,
                'amount' => '122000.00',
                'mdr_fee_amount' => '2000.00',
                'external_reference' => 'EDC-REF-001',
            ],
        ],
    ]))->assertCreated();

    posContractAssertOrderShape($response->json('data'));

    $order = $response->json('data');
    expect($order['status'])->toBe(PosOrder::STATUS_COMPLETED)
        ->and($order['subtotal'])->toBe('200000.00')
        ->and($order['dpp_amount'])->toBe('200000.00')
        ->and($order['tax_amount'])->toBe('22000.00')
        ->and($order['grand_total'])->toBe('222000.00')
        ->and($order['paid_total'])->toBe('222000.00')
        ->and($order['change_amount'])->toBe('0.00')
        ->and($order['cogs_total'])->toBe('10000.00')
        ->and($order['payments'])->toHaveCount(2);

    $payments = collect($order['payments'])->keyBy('payment_method');
    expect($payments['cash']['amount'])->toBe('100000.00')
        ->and($payments['cash']['mdr_fee_amount'])->toBe('0.00')
        ->and($payments['cash']['net_amount'])->toBe('100000.00')
        ->and($payments['cash']['target_account_id'])->toBe($world['accounts']['11140']->id)
        ->and($payments['card_edc']['amount'])->toBe('122000.00')
        ->and($payments['card_edc']['mdr_fee_amount'])->toBe('2000.00')
        ->and($payments['card_edc']['net_amount'])->toBe('120000.00')
        ->and($payments['card_edc']['target_account_id'])->toBe($world['accounts']['11130']->id)
        ->and($payments['card_edc']['external_reference'])->toBe('EDC-REF-001')
        ->and($payments['card_edc']['pos_order_id'])->toBe($order['id']);

    $salesJournal = JournalEntry::query()->findOrFail($order['sales_journal_entry_id']);
    posContractAssertBalanced($salesJournal);

    $lines = posContractJournalLines($salesJournal);
    expect($lines['11140']['debit'])->toBe('100000.00')
        ->and($lines['11130']['debit'])->toBe('122000.00')
        ->and($lines['11130']['credit'])->toBe('2000.00')
        ->and($lines['52210']['debit'])->toBe('2000.00')
        ->and($lines['41000']['credit'])->toBe('200000.00')
        ->and($lines['21300']['credit'])->toBe('22000.00');

    expect((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('100000.00');
});

test('two-stage split payment via payments endpoint preserves tender contract until settled', function () {
    $world = posContractWorld();
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $open = withHeaders($headers)->postJson('/api/pos/v1/orders', posContractOrderPayload($world, [
        'client_idempotency_key' => 'two-stage-split-0001',
        'mode' => 'open_bill',
        'payments' => [],
    ]))->assertCreated();

    $order = $open->json('data');
    expect($order['status'])->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($order['paid_total'])->toBe('0.00')
        ->and($order['payments'])->toBe([]);

    $partial = withHeaders($headers)->postJson('/api/pos/v1/orders/' . $order['ulid'] . '/payments', [
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '70000.00',
        ]],
    ])->assertOk();

    expect($partial->json('data.status'))->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($partial->json('data.paid_total'))->toBe('70000.00')
        ->and($partial->json('data.payments'))->toHaveCount(1)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('0.00');

    $settled = withHeaders($headers)->postJson('/api/pos/v1/orders/' . $order['ulid'] . '/payments', [
        'payments' => [[
            'method' => PosPayment::METHOD_CARD_EDC,
            'amount' => '41000.00',
        ]],
    ])->assertOk();

    posContractAssertOrderShape($settled->json('data'));

    expect($settled->json('data.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($settled->json('data.paid_total'))->toBe('111000.00')
        ->and($settled->json('data.change_amount'))->toBe('0.00')
        ->and($settled->json('data.payments'))->toHaveCount(2)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('70000.00');

    $salesJournal = JournalEntry::query()->findOrFail($settled->json('data.sales_journal_entry_id'));
    posContractAssertBalanced($salesJournal);
    $lines = posContractJournalLines($salesJournal);
    expect($lines['11140']['debit'])->toBe('70000.00')
        ->and($lines['11130']['debit'])->toBe('41000.00')
        ->and($lines['41000']['credit'])->toBe('100000.00')
        ->and($lines['21300']['credit'])->toBe('11000.00');
});

test('refund requires distinct supervisor SoD and locks refund payload contract', function () {
    $world = posContractWorld();
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $checkout = withHeaders($headers)->postJson('/api/pos/v1/orders', posContractOrderPayload($world, [
        'client_idempotency_key' => 'refund-order-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [[
            'method' => PosPayment::METHOD_CASH,
            'amount' => '222000.00',
        ]],
    ]))->assertCreated();

    $order = PosOrder::query()->where('ulid', $checkout->json('data.ulid'))->with('items')->firstOrFail();
    $item = $order->items->firstOrFail();
    $refundUrl = '/api/pos/v1/orders/' . $order->ulid . '/refunds';

    $basePayload = [
        'client_idempotency_key' => 'refund-cash-contract-0001',
        'refund_mode' => PosRefund::MODE_CASH,
        'reason' => 'customer_request',
        'notes' => 'Retur tunai',
        'items' => [[
            'pos_order_item_id' => $item->id,
            'quantity' => '1.00',
        ]],
    ];

    withHeaders($headers)->postJson($refundUrl, [
        ...$basePayload,
        'supervisor_email' => $world['cashier']->email,
        'supervisor_password' => POS_CONTRACT_PASSWORD,
    ])->assertStatus(403)->assertJsonPath('error_code', 'pos.void_refund_self_approval_forbidden');

    expect(PosRefund::query()->count())->toBe(0)
        ->and(JournalEntry::query()->where('source_type', PosRefund::class)->count())->toBe(0)
        ->and(DB::table('security_logs')->where('event', 'pos_void_refund_self_approval_forbidden')->exists())->toBeTrue();

    withHeaders($headers)->postJson($refundUrl, [
        ...$basePayload,
        'client_idempotency_key' => 'refund-cash-unauthorized-0001',
        'supervisor_email' => $world['otherCashier']->email,
        'supervisor_password' => POS_CONTRACT_PASSWORD,
    ])->assertStatus(403)->assertJsonPath('error_code', 'pos.void_refund_supervisor_unauthorized');

    $refundResponse = withHeaders($headers)->postJson($refundUrl, [
        ...$basePayload,
        'supervisor_email' => $world['supervisor']->email,
        'supervisor_password' => POS_CONTRACT_PASSWORD,
    ])->assertCreated();

    $refund = $refundResponse->json('data');
    posContractAssertKeys($refund, [
        'id',
        'ulid',
        'refund_number',
        'client_idempotency_key',
        'pos_order_id',
        'pos_shift_id',
        'warehouse_id',
        'refund_mode',
        'refunded_at',
        'effective_posting_date',
        'tax_period_year',
        'tax_period_month',
        'dpp_amount',
        'tax_amount',
        'grand_total',
        'journal_entry_id',
        'created_by',
        'approved_by_user_id',
        'reason',
        'notes',
        'items',
    ]);

    expect($refund['id'])->toBeInt()
        ->and($refund['ulid'])->toBeString()->toHaveLength(26)
        ->and($refund['refund_number'])->toBeString()
        ->and($refund['client_idempotency_key'])->toBe('refund-cash-contract-0001')
        ->and($refund['pos_order_id'])->toBe($order->id)->toBeInt()
        ->and($refund['pos_shift_id'])->toBe($world['shift']->id)->toBeInt()
        ->and($refund['warehouse_id'])->toBe($world['warehouse']->id)->toBeInt()
        ->and($refund['refund_mode'])->toBe(PosRefund::MODE_CASH)
        ->and($refund['refunded_at'])->toBeString()
        ->and($refund['effective_posting_date'])->toMatch('/\A\d{4}-\d{2}-\d{2}\z/')
        ->and($refund['tax_period_year'])->toBeInt()
        ->and($refund['tax_period_month'])->toBeInt()
        ->and($refund['dpp_amount'])->toBe('100000.00')
        ->and($refund['tax_amount'])->toBe('11000.00')
        ->and($refund['grand_total'])->toBe('111000.00')
        ->and($refund['journal_entry_id'])->toBeInt()
        ->and($refund['created_by'])->toBe($world['cashier']->id)->toBeInt()
        ->and($refund['approved_by_user_id'])->toBe($world['supervisor']->id)->toBeInt()
        ->and($refund['created_by'] === $refund['approved_by_user_id'])->toBeFalse()
        ->and($refund['reason'])->toBe('customer_request')
        ->and($refund['notes'])->toBe('Retur tunai')
        ->and($refund['items'])->toHaveCount(1);

    $refundItem = $refund['items'][0];
    posContractAssertKeys($refundItem, [
        'id',
        'pos_order_item_id',
        'product_id',
        'quantity',
        'dpp_amount',
        'tax_amount',
        'line_total',
        'returned_lot_allocations',
    ]);

    expect($refundItem['id'])->toBeInt()
        ->and($refundItem['pos_order_item_id'])->toBe($item->id)->toBeInt()
        ->and($refundItem['product_id'])->toBe($world['product']->id)->toBeInt()
        ->and($refundItem['quantity'])->toBe('1.00')
        ->and($refundItem['dpp_amount'])->toBe('100000.00')
        ->and($refundItem['tax_amount'])->toBe('11000.00')
        ->and($refundItem['line_total'])->toBe('111000.00')
        ->and($refundItem['returned_lot_allocations'])->toBeNull();

    $journal = JournalEntry::query()->findOrFail($refund['journal_entry_id']);
    posContractAssertBalanced($journal);
    expect(posContractJournalLines($journal))->toBe([
        '11140' => ['debit' => '0.00', 'credit' => '111000.00'],
        '21300' => ['debit' => '11000.00', 'credit' => '0.00'],
        '41000' => ['debit' => '100000.00', 'credit' => '0.00'],
    ]);

    expect((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('111000.00')
        ->and($order->fresh()->status)->toBe(PosOrder::STATUS_COMPLETED);

    $replay = withHeaders($headers)->postJson($refundUrl, [
        ...$basePayload,
        'supervisor_email' => $world['supervisor']->email,
        'supervisor_password' => POS_CONTRACT_PASSWORD,
    ])->assertOk();

    expect($replay->json('data.ulid'))->toBe($refund['ulid'])
        ->and(PosRefund::query()->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosRefund::class)->count())->toBe(1)
        ->and((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('111000.00');

    $list = withHeaders($headers)->getJson($refundUrl)->assertOk();
    expect($list->json('data'))->toHaveCount(1)
        ->and($list->json('data.0.ulid'))->toBe($refund['ulid']);
});

test('digunggung and B2B CoreTax order metadata flow into invoice issuance contract', function () {
    $world = posContractWorld();
    $headers = posContractHeaders(posContractToken($world['cashier'], $world['terminal']));

    $digunggungResponse = withHeaders($headers)->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($world, [
            'client_idempotency_key' => 'tax-digunggung-0001',
            'items' => [[
                'product_id' => $world['product']->id,
                'quantity' => '1.00',
                'unit_price' => '100000.00',
            ]],
            'payments' => [[
                'method' => PosPayment::METHOD_CASH,
                'amount' => '111000.00',
            ]],
        ])],
    ])->assertOk();

    $digunggungOrder = PosOrder::query()->where('ulid', $digunggungResponse->json('data.0.order.ulid'))->firstOrFail();
    $digunggungData = $digunggungResponse->json('data.0.order');

    expect($digunggungData['tax_treatment'])->toBe(PosOrder::TAX_TREATMENT_DIGUNGGUNG)
        ->and($digunggungData['counterparty_name'])->toBeNull()
        ->and($digunggungData['items'][0]['tax_rule_id'])->toBe($world['taxRule']->id)
        ->and($digunggungData['items'][0]['dpp_multiplier_snapshot'])->toBe('1.00000000')
        ->and($digunggungData['items'][0]['dpp_amount'])->toBe('100000.00')
        ->and($digunggungData['items'][0]['tax_amount'])->toBe('11000.00')
        ->and($digunggungOrder->counterparty_npwp_16)->toBeNull()
        ->and($digunggungOrder->counterparty_nik)->toBeNull()
        ->and($digunggungOrder->counterparty_nitku_22)->toBeNull()
        ->and($digunggungOrder->counterparty_address)->toBeNull();

    $issuedDigunggung = app(IssuePosTaxDocumentAction::class)->execute($digunggungOrder);

    expect($issuedDigunggung->tax_invoice_id)->toBeNull()
        ->and($issuedDigunggung->tax_status)->toBe(PosOrder::TAX_STATUS_READY)
        ->and(TaxInvoice::query()->count())->toBe(0);

    $digunggungLine = TaxDocumentLine::query()
        ->where('taxable_type', PosOrder::class)
        ->where('taxable_id', $digunggungOrder->id)
        ->firstOrFail();

    expect($digunggungLine->tax_rule_id)->toBe($world['taxRule']->id)
        ->and((string) $digunggungLine->dpp_multiplier_snapshot)->toBe('1.00000000')
        ->and((string) $digunggungLine->dpp_amount)->toBe('100000.00')
        ->and((string) $digunggungLine->tax_amount)->toBe('11000.00')
        ->and((string) $digunggungLine->tax_amount_idr)->toBe('11000.00');

    $b2bResponse = withHeaders($headers)->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($world, [
            'client_idempotency_key' => 'tax-b2b-npwp-0001',
            'items' => [[
                'product_id' => $world['product']->id,
                'quantity' => '2.00',
                'unit_price' => '100000.00',
            ]],
            'payments' => [[
                'method' => PosPayment::METHOD_CASH,
                'amount' => '222000.00',
            ]],
            'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
            'counterparty_name' => 'PT Pembeli Korporat',
            'counterparty_npwp_16' => '0123456789012345',
            'counterparty_nitku_22' => '0123456789012345678901',
            'counterparty_address' => 'Jl. Pajak No. 9',
        ])],
    ])->assertOk();

    $b2bOrder = PosOrder::query()->where('ulid', $b2bResponse->json('data.0.order.ulid'))->firstOrFail();
    $b2bData = $b2bResponse->json('data.0.order');

    expect($b2bData['tax_treatment'])->toBe(PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE)
        ->and($b2bData['counterparty_name'])->toBe('PT Pembeli Korporat')
        ->and($b2bOrder->counterparty_npwp_16)->toBe('0123456789012345')
        ->and($b2bOrder->counterparty_nik)->toBeNull()
        ->and($b2bOrder->counterparty_nitku_22)->toBe('0123456789012345678901')
        ->and($b2bOrder->counterparty_address)->toBe('Jl. Pajak No. 9');

    $issuedB2b = app(IssuePosTaxDocumentAction::class)->execute($b2bOrder);
    expect($issuedB2b->tax_invoice_id !== null)->toBeTrue()
        ->and($issuedB2b->tax_status)->toBe(PosOrder::TAX_STATUS_READY);

    $invoice = TaxInvoice::query()->findOrFail($issuedB2b->tax_invoice_id);
    expect($invoice->direction)->toBe(TaxInvoice::DIRECTION_OUTPUT)
        ->and($invoice->document_kind)->toBe(TaxInvoice::KIND_FAKTUR_PAJAK)
        ->and($invoice->source_type)->toBe(PosOrder::class)
        ->and($invoice->source_id)->toBe($b2bOrder->id)
        ->and($invoice->company_id)->toBe($world['company']->id)
        ->and($invoice->branch_id)->toBe($world['branch']->id)
        ->and($invoice->counterparty_name)->toBe('PT Pembeli Korporat')
        ->and($invoice->counterparty_npwp_16)->toBe('0123456789012345')
        ->and($invoice->counterparty_nik)->toBeNull()
        ->and($invoice->counterparty_nitku_22)->toBe('0123456789012345678901')
        ->and($invoice->counterparty_address)->toBe('Jl. Pajak No. 9')
        ->and($invoice->currency)->toBe('IDR')
        ->and((string) $invoice->dpp_idr)->toBe('200000.00')
        ->and((string) $invoice->ppn_idr)->toBe('22000.00')
        ->and($invoice->status)->toBe(TaxInvoice::STATUS_DRAFT);

    $b2bNikResponse = withHeaders($headers)->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($world, [
            'client_idempotency_key' => 'tax-b2b-nik-0001',
            'tax_treatment' => PosOrder::TAX_TREATMENT_STANDARD_TAX_INVOICE,
            'counterparty_name' => 'Budi Santoso',
            'counterparty_nik' => '3201234567890123',
            'counterparty_nitku_22' => '3201234567890123000001',
            'counterparty_address' => 'Jl. Melati No. 2',
        ])],
    ])->assertOk();

    $b2bNikOrder = PosOrder::query()->where('ulid', $b2bNikResponse->json('data.0.order.ulid'))->firstOrFail();
    $issuedB2bNik = app(IssuePosTaxDocumentAction::class)->execute($b2bNikOrder);
    $nikInvoice = TaxInvoice::query()->findOrFail($issuedB2bNik->tax_invoice_id);

    expect($nikInvoice->counterparty_name)->toBe('Budi Santoso')
        ->and($nikInvoice->counterparty_nik)->toBe('3201234567890123')
        ->and($nikInvoice->counterparty_npwp_16)->toBeNull()
        ->and($nikInvoice->counterparty_nitku_22)->toBe('3201234567890123000001')
        ->and($nikInvoice->counterparty_address)->toBe('Jl. Melati No. 2')
        ->and((string) $nikInvoice->dpp_idr)->toBe('100000.00')
        ->and((string) $nikInvoice->ppn_idr)->toBe('11000.00')
        ->and(TaxInvoice::query()->count())->toBe(2);
});

test('multi-company and branch scope isolation blocks cross-tenant sync and resource access', function () {
    $worldA = posContractWorld();

    $worldB = posContractWorld([
        'company_name' => 'PT Tenant Lain',
        'fiscal_year' => $worldA['fiscalYear'],
        'coa' => $worldA['coa'],
        'accounts' => $worldA['accounts'],
    ]);

    $worldA2 = posContractWorld([
        'company' => $worldA['company'],
        'branch_name' => 'Cabang Dua',
        'terminal_code' => 'KSR-POSC-BRANCH-2',
        'fiscal_year' => $worldA['fiscalYear'],
        'coa' => $worldA['coa'],
        'accounts' => $worldA['accounts'],
        'tax_group' => $worldA['taxGroup'],
        'tax_rule' => $worldA['taxRule'],
    ]);

    $tokenA = posContractToken($worldA['cashier'], $worldA['terminal']);
    $tokenB = posContractToken($worldB['cashier'], $worldB['terminal']);
    $tokenA2 = posContractToken($worldA2['cashier'], $worldA2['terminal']);

    $orderB = withHeaders(posContractHeaders($tokenB))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldB, [
            'client_idempotency_key' => 'tenant-b-order-0001',
        ])],
    ])->assertOk()->json('data.0.order');

    $orderA2 = withHeaders(posContractHeaders($tokenA2))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldA2, [
            'client_idempotency_key' => 'tenant-a2-order-0001',
        ])],
    ])->assertOk()->json('data.0.order');

    $profile = withHeaders(posContractHeaders($tokenA))->getJson(
        '/api/pos/v1/profile?company_id=' . $worldB['company']->id
        . '&branch_id=' . $worldB['branch']->id
        . '&warehouse_id=' . $worldB['warehouse']->id
    )->assertOk();

    expect($profile->json('data.company.id'))->toBe($worldA['company']->id)
        ->and($profile->json('data.branch.id'))->toBe($worldA['branch']->id)
        ->and($profile->json('data.warehouse.id'))->toBe($worldA['warehouse']->id)
        ->and($profile->json('data.terminal.ulid'))->toBe($worldA['terminal']->ulid);

    withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldA, [
            'client_idempotency_key' => 'tenant-cross-shift-0001',
            'pos_shift_id' => $worldB['shift']->id,
        ])],
    ])->assertStatus(422)->assertJsonValidationErrors(['pos_shift_id']);

    withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldA, [
            'client_idempotency_key' => 'tenant-cross-product-0001',
            'items' => [[
                'product_id' => $worldB['product']->id,
                'quantity' => '1.00',
                'unit_price' => '100000.00',
            ]],
        ])],
    ])->assertStatus(422)->assertJsonValidationErrors(['items.0.product_id']);

    withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldA, [
            'client_idempotency_key' => 'tenant-cross-customer-0001',
            'customer_id' => $worldB['customer']->id,
        ])],
    ])->assertStatus(422)->assertJsonValidationErrors(['customer_id']);

    withHeaders(posContractHeaders($tokenA))->postJson(
        '/api/pos/v1/orders/sync?company_id=' . $worldB['company']->id
        . '&branch_id=' . $worldB['branch']->id
        . '&warehouse_id=' . $worldB['warehouse']->id,
        [
            'company_id' => $worldB['company']->id,
            'branch_id' => $worldB['branch']->id,
            'warehouse_id' => $worldB['warehouse']->id,
            'orders' => [posContractOrderPayload($worldA, [
                'client_idempotency_key' => 'tenant-a-order-0001',
            ])],
        ],
    )->assertOk();

    $orderA = PosOrder::query()
        ->where('company_id', $worldA['company']->id)
        ->where('client_idempotency_key', 'tenant-a-order-0001')
        ->firstOrFail();

    expect($orderA->company_id)->toBe($worldA['company']->id)
        ->and($orderA->branch_id)->toBe($worldA['branch']->id)
        ->and($orderA->warehouse_id)->toBe($worldA['warehouse']->id)
        ->and($orderA->pos_terminal_id)->toBe($worldA['terminal']->id)
        ->and($orderA->pos_shift_id)->toBe($worldA['shift']->id);

    withHeaders(posContractHeaders($tokenA))
        ->getJson('/api/pos/v1/orders/' . $orderB['ulid'])
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'pos.resource_not_found');

    withHeaders(posContractHeaders($tokenA))
        ->getJson('/api/pos/v1/orders/' . $orderA2['ulid'])
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'pos.resource_not_found');

    withHeaders(posContractHeaders($tokenA))
        ->postJson('/api/pos/v1/orders/' . $orderB['ulid'] . '/cancel', ['reason' => 'customer_request'])
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'pos.resource_not_found');

    withHeaders(posContractHeaders($tokenA))
        ->getJson('/api/pos/v1/shifts/' . $worldB['shift']->ulid . '/summary')
        ->assertStatus(404);

    withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/cash-movements', [
        'pos_shift_id' => $worldB['shift']->ulid,
        'movement_type' => 'cash_in',
        'amount' => '1000.00',
        'counter_account_id' => $worldA['accounts']['11120']->id,
        'client_idempotency_key' => 'tenant-cross-movement-0001',
    ])->assertStatus(404);

    withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/cash-movements', [
        'pos_shift_id' => $worldA2['shift']->ulid,
        'movement_type' => 'cash_in',
        'amount' => '1000.00',
        'counter_account_id' => $worldA['accounts']['11120']->id,
        'client_idempotency_key' => 'tenant-cross-branch-movement-0001',
    ])->assertStatus(404);

    $sameKey = withHeaders(posContractHeaders($tokenA))->postJson('/api/pos/v1/orders/sync', [
        'orders' => [posContractOrderPayload($worldA, [
            'client_idempotency_key' => 'tenant-b-order-0001',
        ])],
    ])->assertOk();

    expect($sameKey->json('data.0.sync_outcome'))->toBe('synced')
        ->and($sameKey->json('data.0.order.ulid') === $orderB['ulid'])->toBeFalse()
        ->and(PosOrder::query()->where('company_id', $worldA['company']->id)->where('client_idempotency_key', 'tenant-b-order-0001')->exists())->toBeTrue()
        ->and(PosOrder::query()->where('company_id', $worldB['company']->id)->where('client_idempotency_key', 'tenant-b-order-0001')->value('ulid'))->toBe($orderB['ulid']);
});
