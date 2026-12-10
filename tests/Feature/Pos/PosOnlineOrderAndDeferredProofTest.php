<?php

use App\Contracts\PaymentGateway\PaymentGatewayDriver;
use App\DTOs\PaymentGateway\CreatePaymentIntentInput;
use App\DTOs\PaymentGateway\GatewayIntentResult;
use App\DTOs\PaymentGateway\GatewayStatusInquiryResult;
use App\DTOs\PaymentGateway\VerifiedWebhookPayload;
use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PaymentGatewayConfig;
use App\Models\PaymentIntent;
use App\Models\Permission;
use App\Models\PosOrder;
use App\Models\PosPayment;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\PaymentGateway\PaymentGatewayManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class)->group('pos');

/**
 * Akun GL standar POS (kode produksi COA) pada satu CoaVersion.
 *
 * @return array<string, Account>
 */
function pos7Accounts(CoaVersion $coa): array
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
function pos7Settings(array $accounts): void
{
    $keys = [
        'payment_gateway_clearing_account_id' => '11130',
        'payment_gateway_fee_expense_account_id' => '52210',
        'tax_ppn_output_default_account_id' => '21300',
        'pos_cash_overage_account_id' => '41850',
        'pos_cash_shortage_account_id' => '52220',
        'pos_cash_register_default_account_id' => '11140',
    ];

    foreach ($keys as $key => $code) {
        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['group' => 'accounting', 'value' => (string) $accounts[$code]->id, 'type' => 'string'],
        );
    }
}

function pos7Cashier(Branch $branch): User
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
function pos7World(array $options = []): array
{
    $company = Company::factory()->create(['name' => $options['company_name'] ?? 'PT Contoh Nusantara']);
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

    $accounts = pos7Accounts($coa);
    pos7Settings($accounts);

    $taxGroup = TaxGroup::factory()->create([
        'company_id' => $company->id,
        'code' => 'PPN-POS-' . $company->id,
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    $taxRule = TaxRule::factory()->create([
        'company_id' => $company->id,
        'tax_group_id' => $taxGroup->id,
        'code' => 'PPN-POS-OUT-' . $company->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => '11.0000',
        'dpp_basis_type' => 'full_price',
        'dpp_multiplier' => $options['tax_multiplier'] ?? '1.00000000',
        'is_inclusive' => (bool) ($options['tax_inclusive'] ?? false),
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
        'selling_price' => $options['product_price'] ?? '100000.00',
        'cost' => '5000.00',
        'tracking_mode' => Product::TRACKING_NONE,
        'status' => 'active',
    ]);

    $user = pos7Cashier($branch);

    $terminal = PosTerminal::query()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
        'warehouse_id' => $warehouse->id,
        'code' => 'KSR-07',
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
        'shift_number' => 'SFT-POS7-' . $company->id,
        'cashier_user_id' => $user->id,
        'opened_at' => now(),
        'status' => PosShift::STATUS_OPEN,
        'client_idempotency_key' => 'shift-pos7-' . $company->id,
    ]);

    $quantity = $options['stock_quantity'] ?? '100.00';
    $cost = $options['stock_cost'] ?? '5000.00';

    StockMovement::query()->create([
        'company_id' => $company->id,
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'movement_type' => 'goods_receipt',
        'quantity_in' => $quantity,
        'quantity_out' => '0.00',
        'balance_after' => $quantity,
        'unit_cost' => $cost,
        'average_cost_after' => $cost,
        'reference_number' => 'GR-POS7-' . $company->id,
        'moved_at' => now()->subDay(),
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
    ];
}

function pos7Token(User $user, PosTerminal $terminal): string
{
    $newToken = $user->createToken('pos7-test', ['pos:operate']);
    $newToken->accessToken->forceFill(['pos_terminal_id' => $terminal->id])->save();

    return $newToken->plainTextToken;
}

/**
 * @return array<string, string>
 */
function pos7Headers(string $token): array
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
function pos7OrderPayload(array $world, array $overrides = []): array
{
    return array_merge([
        'client_idempotency_key' => 'pos7-' . str()->ulid(),
        'mode' => 'checkout',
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
}

/**
 * @return array<string, array{debit: string, credit: string}>
 */
function pos7JournalLines(JournalEntry $entry): array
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

function pos7AssertBalanced(JournalEntry $entry): void
{
    $debit = '0.00';
    $credit = '0.00';

    foreach ($entry->lines()->get() as $line) {
        $debit = bcadd($debit, (string) $line->debit, 2);
        $credit = bcadd($credit, (string) $line->credit, 2);
    }

    expect(bccomp($debit, $credit, 2))->toBe(0, "Jurnal {$entry->entry_number} tidak seimbang: {$debit} vs {$credit}");
}

function pos7FakeQrisDriver(): PaymentGatewayDriver
{
    return new class implements PaymentGatewayDriver
    {
        public function driverKey(): string
        {
            return 'fake_pos_qris';
        }

        public function createIntent(PaymentGatewayConfig $config, CreatePaymentIntentInput $input): GatewayIntentResult
        {
            return new GatewayIntentResult(
                providerIntentId: 'prov-' . $input->merchantReference,
                presentation: ['qr_string' => '00020101021226'],
            );
        }

        public function cancelIntent(PaymentGatewayConfig $config, PaymentIntent $intent): void {}

        public function inquireStatus(PaymentGatewayConfig $config, PaymentIntent $intent): GatewayStatusInquiryResult
        {
            return new GatewayStatusInquiryResult(GatewayStatusInquiryResult::STATUS_PENDING);
        }

        public function verifyAndParseWebhook(PaymentGatewayConfig $config, Request $request): VerifiedWebhookPayload
        {
            throw new LogicException('not used');
        }
    };
}

test('open bill lalu pelunasan tunai memotong stok, menjurnal penjualan/HPP, dan struk bebas merek', function () {
    $world = pos7World(['rounding_step' => 1000, 'product_price' => '100050.00']);
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $created = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', [
        'client_idempotency_key' => 'open-bill-0001',
        'mode' => 'open_bill',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '1.00',
            'unit_price' => '100050.00',
        ]],
    ])->assertCreated();

    $ulid = $created->json('data.ulid');

    expect($created->json('data.status'))->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($created->json('data.sales_journal_entry_id'))->toBeNull()
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    $patched = $this->withHeaders($headers)->patchJson("/api/pos/v1/orders/{$ulid}", [
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100050.00',
        ]],
    ])->assertOk();

    expect($patched->json('data.subtotal'))->toBe('200100.00')
        ->and($patched->json('data.tax_amount'))->toBe('22011.00')
        ->and($patched->json('data.rounding_amount'))->toBe('-111.00')
        ->and($patched->json('data.grand_total'))->toBe('222000.00');

    $paid = $this->withHeaders($headers)->postJson("/api/pos/v1/orders/{$ulid}/payments", [
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222500.00']],
    ])->assertOk();

    expect($paid->json('data.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($paid->json('data.paid_total'))->toBe('222500.00')
        ->and($paid->json('data.change_amount'))->toBe('500.00')
        ->and($paid->json('data.cogs_total'))->toBe('10000.00');

    $order = PosOrder::query()->where('ulid', $ulid)->firstOrFail();

    $movement = StockMovement::query()
        ->where('reference_type', PosOrder::class)
        ->where('reference_id', $order->id)
        ->firstOrFail();

    expect($movement->movement_type)->toBe('sales')
        ->and((int) $movement->warehouse_id)->toBe((int) $world['warehouse']->id)
        ->and(bccomp((string) $movement->quantity_out, '2.00', 2))->toBe(0)
        ->and((string) $movement->unit_cost)->toBe('5000.00');

    $sales = $order->salesJournalEntry;
    $cogs = $order->cogsJournalEntry;

    expect($sales)->not->toBeNull()->and($cogs)->not->toBeNull();
    pos7AssertBalanced($sales);
    pos7AssertBalanced($cogs);

    $lines = pos7JournalLines($sales);

    expect($lines['11140']['debit'])->toBe('222000.00')
        ->and($lines['52220']['debit'])->toBe('111.00')
        ->and($lines['41000']['credit'])->toBe('200100.00')
        ->and($lines['21300']['credit'])->toBe('22011.00');

    $cogsLines = pos7JournalLines($cogs);

    expect($cogsLines['51000']['debit'])->toBe('10000.00')
        ->and($cogsLines['11300']['credit'])->toBe('10000.00');

    expect((string) PosShift::query()->whereKey($world['shift']->id)->value('expected_cash_amount'))->toBe('222000.00');

    $this->withHeaders($headers)->patchJson("/api/pos/v1/orders/{$ulid}", [
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '3.00',
            'unit_price' => '100050.00',
        ]],
    ])->assertStatus(409)->assertJsonPath('error_code', 'pos.order_not_open_bill');

    $receipt = $this->withHeaders($headers)->getJson("/api/pos/v1/orders/{$ulid}/receipt")->assertOk();

    expect($receipt->json('company.name'))->toBe('PT Contoh Nusantara')
        ->and($receipt->json('branch.name'))->toBe('Cabang Utama')
        ->and(implode("\n", $receipt->json('escpos.lines')))->toContain($order->order_number);

    $payload = strtolower((string) $receipt->getContent());

    // Nama merek disusun dari potongan agar berkas sumber tidak memuat literal merek apa pun;
    // struk wajib hanya memakai data perusahaan/cabang/terminal dari DB.
    foreach ([['g', 'm', 'e', 'd', 'i', 'a'], ['dok', 'fin'], ['dok', 'pos']] as $brandParts) {
        expect($payload)->not->toContain(implode('', $brandParts));
    }
});

test('client_idempotency_key membuat checkout idempoten: satu pesanan, satu movement, satu pasang jurnal', function () {
    $world = pos7World();
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));
    $payload = pos7OrderPayload($world, ['client_idempotency_key' => 'idem-pos-0001']);

    $first = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', $payload)->assertCreated();
    $second = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', $payload)->assertOk();

    expect($second->json('data.ulid'))->toBe($first->json('data.ulid'))
        ->and($second->json('data.status'))->toBe(PosOrder::STATUS_COMPLETED);

    $order = PosOrder::query()->firstOrFail();

    expect(PosOrder::query()->count())->toBe(1)
        ->and(PosPayment::query()->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(1)
        ->and(JournalEntry::query()->where('source_type', PosOrder::class)->where('source_id', $order->id)->count())->toBe(2)
        ->and((string) StockMovement::query()->where('reference_type', PosOrder::class)->value('quantity_out'))->toBe('1.00');
});

test('split payment tunai + EDC dengan bukti upload dan MDR menjurnal kliring bersih', function () {
    Storage::fake('local');
    Storage::fake('public');

    $world = pos7World(['require_proof' => true]);
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));
    $upload = completedChunkedUpload($world['user'], 'pos_payment_proof', 'struk-edc.jpg');

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'split-pos-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [
            ['method' => PosPayment::METHOD_CASH, 'amount' => '100000.00'],
            [
                'method' => PosPayment::METHOD_CARD_EDC,
                'amount' => '122000.00',
                'mdr_fee_amount' => '2000.00',
                'upload_id' => $upload->id,
            ],
        ],
    ]))->assertCreated();

    expect($response->json('data.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($response->json('data.change_amount'))->toBe('0.00');

    $edc = collect($response->json('data.payments'))->firstWhere('payment_method', PosPayment::METHOD_CARD_EDC);

    expect($edc)->not->toBeNull()
        ->and($edc['proof_status'])->toBe(PosPayment::PROOF_UPLOADED)
        ->and($edc['net_amount'])->toBe('120000.00');

    Storage::disk('public')->assertExists((string) $edc['proof_upload_path']);

    $order = PosOrder::query()->firstOrFail();
    pos7AssertBalanced($order->salesJournalEntry);

    $lines = pos7JournalLines($order->salesJournalEntry);

    expect($lines['11140']['debit'])->toBe('100000.00')
        ->and($lines['11130']['debit'])->toBe('122000.00')
        ->and($lines['11130']['credit'])->toBe('2000.00')
        ->and($lines['52210']['debit'])->toBe('2000.00')
        ->and($lines['41000']['credit'])->toBe('200000.00')
        ->and($lines['21300']['credit'])->toBe('22000.00');
});

test('qris_dynamic initiate membuat PaymentIntent ber-pos_order_id tanpa menutup pesanan', function () {
    $world = pos7World();
    $config = PaymentGatewayConfig::query()->create([
        'company_id' => $world['company']->id,
        'driver' => 'fake_pos_qris',
        'display_label' => 'QRIS Toko',
        'is_active' => true,
        'credentials_encrypted' => ['api_key' => 'kredensial-uji'],
        'webhook_secret_encrypted' => 'rahasia-webhook-uji',
        'supported_channels' => ['qris' => ['QRIS' => []]],
        'clearing_account_id' => $world['accounts']['11130']->id,
        'settlement_bank_account_id' => $world['accounts']['11140']->id,
        'fee_expense_account_id' => $world['accounts']['52210']->id,
    ]);
    $world['terminal']->forceFill(['payment_gateway_config_id' => $config->id])->save();

    app(PaymentGatewayManager::class)->extend('fake_pos_qris', fn () => pos7FakeQrisDriver());

    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'qris-pos-0001',
        'initiate_only' => true,
        'payments' => [['method' => PosPayment::METHOD_QRIS_DYNAMIC, 'amount' => '111000.00']],
    ]))->assertCreated();

    $order = PosOrder::query()->firstOrFail();
    $intent = PaymentIntent::query()->firstOrFail();

    expect($response->json('data.status'))->toBe(PosOrder::STATUS_OPEN_BILL)
        ->and($response->json('data.paid_total'))->toBe('0.00')
        ->and((int) $intent->pos_order_id)->toBe((int) $order->id)
        ->and($intent->status)->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT)
        ->and($intent->presentation_payload)->toBe(['qr_string' => '00020101021226'])
        ->and(PosPayment::query()->whereNotNull('payment_intent_id')->count())->toBe(1)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0)
        ->and(JournalEntry::query()->count())->toBe(0);

    $status = $this->withHeaders($headers)
        ->getJson('/api/pos/v1/orders/' . $response->json('data.ulid') . '/payment-status')
        ->assertOk();

    expect($status->json('remaining'))->toBe('111000.00')
        ->and($status->json('payment_intents.0.status'))->toBe(PaymentIntent::STATUS_AWAITING_PAYMENT);
});

test('deferred proof upload dua fase menyimpan bukti di disk privat', function () {
    Storage::fake('local');
    Storage::fake('public');

    $world = pos7World(['require_proof' => true]);
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $checkout = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'defer-proof-0001',
        'payments' => [[
            'method' => PosPayment::METHOD_BANK_TRANSFER,
            'amount' => '111000.00',
            'defer_proof_upload' => true,
        ]],
    ]))->assertCreated();

    expect($checkout->json('data.status'))->toBe(PosOrder::STATUS_COMPLETED)
        ->and($checkout->json('data.payments.0.proof_status'))->toBe(PosPayment::PROOF_PENDING_UPLOAD)
        ->and($checkout->json('data.payments.0.proof_upload_path'))->toBeNull();

    $paymentUlid = (string) $checkout->json('data.payments.0.ulid');
    $upload = completedChunkedUpload($world['user'], 'pos_payment_proof', 'struk-transfer.jpg');

    $proof = $this->withHeaders($headers)->postJson("/api/pos/v1/payments/{$paymentUlid}/proof", [
        'upload_id' => $upload->id,
    ])->assertOk();

    $path = (string) $proof->json('data.proof_upload_path');

    expect($proof->json('data.proof_status'))->toBe(PosPayment::PROOF_UPLOADED)
        ->and($path)->not->toBe('');

    Storage::disk('public')->assertExists($path);

    expect(PosPayment::query()->where('ulid', $paymentUlid)->value('proof_status'))->toBe(PosPayment::PROOF_UPLOADED);
});

test('terminal wajib bukti menolak pembayaran non-tunai tanpa upload atau defer', function () {
    $world = pos7World(['require_proof' => true]);
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'proof-required-0001',
        'payments' => [['method' => PosPayment::METHOD_CARD_EDC, 'amount' => '111000.00']],
    ]))->assertStatus(422);

    expect($response->json('error_code'))->toBe('pos.payment_proof_required')
        ->and(PosOrder::query()->count())->toBe(0)
        ->and(PosPayment::query()->count())->toBe(0);
});

test('ULID lintas perusahaan/cabang menjadi 404 uniform', function () {
    $worldA = pos7World();
    $worldB = pos7World();

    $headersA = pos7Headers(pos7Token($worldA['user'], $worldA['terminal']));
    $headersB = pos7Headers(pos7Token($worldB['user'], $worldB['terminal']));

    $orderB = $this->withHeaders($headersB)->postJson('/api/pos/v1/orders', pos7OrderPayload($worldB, [
        'client_idempotency_key' => 'idor-b-0001',
        'mode' => 'open_bill',
        'payments' => [],
    ]))->assertCreated();

    $orderBUlid = (string) $orderB->json('data.ulid');

    $payment = PosPayment::query()->create([
        'company_id' => $worldB['company']->id,
        'branch_id' => $worldB['branch']->id,
        'pos_order_id' => PosOrder::query()->where('ulid', $orderBUlid)->value('id'),
        'payment_method' => PosPayment::METHOD_CARD_EDC,
        'amount' => '111000.00',
        'mdr_fee_amount' => '0.00',
        'net_amount' => '111000.00',
        'target_account_id' => $worldB['accounts']['11130']->id,
        'proof_status' => PosPayment::PROOF_PENDING_UPLOAD,
        'paid_at' => now(),
    ]);

    // Guard Sanctum menyimpan user antar-request dalam satu test; reset agar token A dipakai.
    $this->app['auth']->forgetGuards();

    $this->withHeaders($headersA)
        ->getJson("/api/pos/v1/orders/{$orderBUlid}")
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'pos.resource_not_found');

    $this->withHeaders($headersA)
        ->postJson("/api/pos/v1/payments/{$payment->ulid}/proof", ['upload_id' => str_repeat('a', 26)])
        ->assertStatus(404)
        ->assertJsonPath('error_code', 'pos.resource_not_found');
});

test('jurnal POS me-resolve akun ke CoaVersion tahun fiskal baru', function () {
    $world = pos7World();
    $nextYear = (int) now()->year + 1;

    $nextFiscalYear = FiscalYear::factory()->create([
        'name' => (string) $nextYear,
        'start_date' => "{$nextYear}-01-01",
        'end_date' => "{$nextYear}-12-31",
        'status' => 'open',
    ]);
    $nextCoa = CoaVersion::factory()->create(['fiscal_year_id' => $nextFiscalYear->id, 'status' => 'active']);
    $nextAccounts = pos7Accounts($nextCoa);

    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'rollover-0001',
        'transacted_at' => "{$nextYear}-01-15 10:00:00",
    ]))->assertCreated();

    $order = PosOrder::query()->firstOrFail();

    expect($order->effective_posting_date->format('Y-m-d'))->toBe("{$nextYear}-01-15")
        ->and($order->tax_period_year)->toBe($nextYear)
        ->and($order->tax_period_month)->toBe(1);

    pos7AssertBalanced($order->salesJournalEntry);

    $accountIds = $order->salesJournalEntry->lines()->pluck('account_id')->map(fn ($id): int => (int) $id)->all();

    expect($accountIds)->toContain($nextAccounts['41000']->id)
        ->and($accountIds)->toContain($nextAccounts['11140']->id)
        ->and($accountIds)->not->toContain($world['accounts']['41000']->id);

    expect((int) PosPayment::query()->firstOrFail()->target_account_id)->toBe($nextAccounts['11140']->id);
});

test('checkout online menolak stok gudang terminal yang tidak cukup', function () {
    $world = pos7World(['stock_quantity' => '1.00']);
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $response = $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'stock-short-0001',
        'items' => [[
            'product_id' => $world['product']->id,
            'quantity' => '2.00',
            'unit_price' => '100000.00',
        ]],
        'payments' => [['method' => PosPayment::METHOD_CASH, 'amount' => '222000.00']],
    ]))->assertStatus(422);

    expect($response->json('error_code'))->toBe('pos.insufficient_online_stock')
        ->and(PosOrder::query()->count())->toBe(0)
        ->and(StockMovement::query()->where('reference_type', PosOrder::class)->count())->toBe(0);
});

test('checkout ditolak 409 saat terminal tidak memiliki shift terbuka', function () {
    $world = pos7World();
    $world['shift']->forceFill(['status' => PosShift::STATUS_CLOSED, 'closed_at' => now()])->save();
    $headers = pos7Headers(pos7Token($world['user'], $world['terminal']));

    $this->withHeaders($headers)->postJson('/api/pos/v1/orders', pos7OrderPayload($world, [
        'client_idempotency_key' => 'no-shift-0001',
    ]))->assertStatus(409)->assertJsonPath('error_code', 'pos.shift_not_open');

    expect(PosOrder::query()->count())->toBe(0);
});
