<?php

use App\Models\Account;
use App\Models\AccountBalance;
use App\Models\ApprovalFlow;
use App\Models\Asset;
use App\Models\AssetDepreciationRun;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\PayrollRun;
use App\Models\Permission;
use App\Models\Pipeline;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\SubscriptionPlan;
use App\Models\Supplier;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\WithholdingTaxSlip;
use Database\Seeders\MenuSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\artisan;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;
use function Pest\Laravel\travelTo;

uses(RefreshDatabase::class)->group('operations');

/*
 * Dua perusahaan di satu pemasangan kosong, dari pemasangan sampai tutup bulan (#1988). Perusahaan pertama dibuat
 * erp:bootstrap-company, perusahaan kedua lewat API seperti di layar Perusahaan. Sama seperti GreenfieldInstallTest,
 * tes ini tidak menulis ke database langsung: model hanya dipakai untuk membaca.
 *
 * Administrator perusahaan pertama memegang `view_all_companies` dan menjadi penyetuju alur bawaan; administrator
 * perusahaan kedua tidak memegangnya, jadi terikat pada perusahaannya sendiri.
 */

const TCG_PASSWORD_ENV = 'ERP_TEST_TWO_COMPANY_PASSWORD';
const TCG_FIRST_ADMIN = 'owner@perusahaan-uji.example';
const TCG_SECOND_ADMIN = 'admin@nusantara-logistik.example';

const TCG_TAX_RULES = [
    'JASA-PPH23-PAYABLE' => ['PPH23-JASA-PAYABLE'],
    'JASA-PPH23-PREPAID' => ['PPH23-JASA-PREPAID'],
    'PPN-STD' => ['PPN-STD-IN', 'PPN-STD-OUT'],
];

function tcgActAs(string $email): void
{
    Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['*']);
}

function tcgAccountId(string $code): int
{
    return (int) Account::query()->where('code', $code)->sole()->id;
}

/** @param  array<string, string>  $headers */
function tcgCreate(string $path, array $payload, array $headers = []): int
{
    return (int) postJson("/api/{$path}", $payload, $headers)->assertCreated()->json('data.id');
}

/**
 * Pemasangan kosong dan perusahaan pertama, lalu masuk sebagai administratornya.
 *
 * @return array{company: int, admin: string, branch: int, warehouse: int}
 */
function tcgFirstCompany(): array
{
    seed(PermissionSeeder::class);
    seed(MenuSeeder::class);
    putenv(TCG_PASSWORD_ENV . '=GreenfieldPass1234!');

    artisan('erp:bootstrap-company', [
        '--name' => 'PT Bumi Sentosa Mandiri',
        '--tax-id' => '01.234.567.8-901.000',
        '--industry' => 'trading',
        '--fiscal-year' => '2026',
        '--admin-email' => TCG_FIRST_ADMIN,
        '--password-env' => TCG_PASSWORD_ENV,
    ])->assertSuccessful();

    tcgActAs(TCG_FIRST_ADMIN);

    return [
        'company' => Company::query()->sole()->id,
        'admin' => TCG_FIRST_ADMIN,
        'branch' => Branch::query()->sole()->id,
        'warehouse' => Warehouse::query()->sole()->id,
    ];
}

/**
 * Data acuan milik bersama semua perusahaan.
 *
 * @return array<string, int>
 */
function tcgSharedMasters(): array
{
    return [
        'department' => tcgCreate('departments', ['name' => 'Operasional']),
        'position' => tcgCreate('positions', ['name' => 'Staf']),
        'supplier_category' => tcgCreate('supplier-categories', ['name' => 'Barang Dagang']),
        'customer_category' => tcgCreate('customer-categories', ['name' => 'Ritel']),
        'product_category' => tcgCreate('product-categories', ['name' => 'Kelistrikan']),
        'asset_category' => tcgCreate('asset-categories', ['code' => 'PRL', 'name' => 'Peralatan Kantor']),
        'unit' => (int) Unit::query()->where('name', 'Buah')->sole()->id,
    ];
}

/**
 * Perusahaan kedua lewat API oleh administrator pertama. Nama cabang dan gudangnya sengaja sama dengan perusahaan pertama.
 *
 * @param  array<string, int>  $shared
 * @return array{company: int, admin: string, branch: int, warehouse: int}
 */
function tcgSecondCompany(array $shared): array
{
    $company = tcgCreate('companies', [
        'code' => 'NLM',
        'name' => 'PT Nusantara Logistik Mandiri',
        'tax_id' => '0987654321098000',
        'base_currency_id' => Currency::query()->where('code', 'IDR')->sole()->id,
    ]);
    $headers = ['X-Company-Id' => (string) $company];
    $branch = tcgCreate('branches', ['name' => 'Kantor Pusat'], $headers);
    $tenant = [
        'company' => $company,
        'admin' => TCG_SECOND_ADMIN,
        'branch' => $branch,
        'warehouse' => tcgCreate('warehouses', ['name' => 'Gudang Utama', 'code' => 'WH-MAIN', 'branch_id' => $branch], $headers),
    ];

    $employee = tcgHire($tenant, $shared, 'EMP-000200', 'Ratna Kusuma', TCG_SECOND_ADMIN, null, $headers);
    postJson("/api/employees/{$employee}/user", [
        'name' => 'Ratna Kusuma',
        'email' => TCG_SECOND_ADMIN,
        'password' => 'GreenfieldPass1234!',
    ], $headers)->assertOk();
    postJson("/api/employees/{$employee}/permissions", [
        'permissions' => Permission::query()->where('name', '!=', 'view_all_companies')->pluck('id')->all(),
    ], $headers)->assertOk();

    return $tenant;
}

/**
 * @param  array<string, mixed>  $tenant
 * @param  array<string, int>  $shared
 * @param  array<string, string>  $headers
 */
function tcgHire(array $tenant, array $shared, string $code, string $name, string $email, ?int $salary, array $headers = []): string
{
    return postJson('/api/employees', [
        'employee_id' => $code,
        'name' => $name,
        'email' => $email,
        'current_employment' => [
            'department_id' => $shared['department'],
            'position_id' => $shared['position'],
            'branch_id' => $tenant['branch'],
            'company_id' => $tenant['company'],
            'salary' => $salary,
            'hire_date' => '2026-01-05',
            'employment_status' => 'regular',
        ],
    ], $headers)->assertCreated()->json('data.ulid');
}

/**
 * Data master yang isinya persis sama di kedua perusahaan: nama, kode, dan email.
 *
 * @param  array<string, mixed>  $tenant
 * @param  array<string, int>  $shared
 * @return array<string, array<string, mixed>>
 */
function tcgMasterPayloads(array $tenant, array $shared): array
{
    return [
        'suppliers' => [
            'name' => 'PT Sumber Makmur Sejahtera',
            'email' => 'penjualan@sumber-makmur.example',
            'branch_id' => $tenant['branch'],
            'category_id' => $shared['supplier_category'],
            'status' => 'active',
        ],
        'customers' => [
            'name' => 'Toko Cahaya Abadi',
            'email' => 'pembelian@cahaya-abadi.example',
            'address' => 'Jl. Pahlawan No. 21, Semarang',
            'branch_id' => $tenant['branch'],
            'category_id' => $shared['customer_category'],
            'status' => 'active',
        ],
        'products' => [
            'code' => 'BRG-0001',
            'name' => 'Lampu LED 12 Watt',
            'type' => 'purchased_good',
            'product_category_id' => $shared['product_category'],
            'unit_id' => $shared['unit'],
            'cost' => 100000,
            'selling_price' => 150000,
            'billing_model' => 'one_time',
            'status' => 'active',
        ],
        'assets' => [
            'asset_code' => 'FA-2026-0001',
            'name' => 'Mesin Fotokopi Kantor',
            'asset_category_id' => $shared['asset_category'],
            'branch_id' => $tenant['branch'],
            'purchase_date' => '2026-11-01',
            'purchase_cost' => $tenant['asset_cost'],
            'currency' => 'IDR',
            'status' => 'active',
            'depreciation_method' => 'straight_line',
            'depreciation_start_date' => '2026-11-01',
            'useful_life_months' => 48,
            'salvage_value' => 0,
            'depreciation_expense_account_id' => tcgAccountId('53000'),
            'accumulated_depr_account_id' => tcgAccountId('12200'),
        ],
    ];
}

/**
 * Lengkapi perusahaan dengan data master dan pajaknya sendiri, masuk sebagai administratornya.
 *
 * @param  array<string, mixed>  $tenant
 * @param  array<string, int>  $shared
 * @return array<string, mixed>
 */
function tcgFurnish(array $tenant, array $shared, int $assetCost): array
{
    tcgActAs($tenant['admin']);
    $tenant['asset_cost'] = $assetCost;
    $payloads = tcgMasterPayloads($tenant, $shared);
    $owned = fn (string $path): array => collect(getJson("/api/{$path}?owned=1&is_active=1&per_page=100")->assertOk()->json('data'))
        ->pluck('id', 'code')->all();

    return [
        ...$tenant,
        'unit' => $shared['unit'],
        'department' => $shared['department'],
        'supplier' => tcgCreate('suppliers', $payloads['suppliers']),
        'customer' => tcgCreate('customers', $payloads['customers']),
        'product' => tcgCreate('products', $payloads['products']),
        'asset' => tcgCreate('assets', $payloads['assets']),
        'tax_groups' => $owned('tax-groups'),
        'tax_rules' => $owned('tax-rules'),
    ];
}

/**
 * Empat dokumen yang merujuk pajak.
 *
 * @param  array<string, mixed>  $tenant
 * @return array<string, array{0: string, 1: class-string, 2: array<string, mixed>}>
 */
function tcgTaxedDocuments(array $tenant, int $groupId, int $outputRuleId, int $withholdingRuleId): array
{
    $sales = [
        'customer_id' => $tenant['customer'],
        'branch_id' => $tenant['branch'],
        'items' => [[
            'item_type' => 'service',
            'description' => 'Jasa pemasangan lampu',
            'quantity' => 1,
            'unit_price' => 1000000,
            'tax_group_id' => $groupId,
            'tax_rule_id' => $outputRuleId,
        ]],
    ];

    return [
        'penawaran' => ['sales-quotations', SalesQuotation::class, [...$sales, 'quotation_date' => '2026-11-09']],
        'pesanan' => ['sales-orders', SalesOrder::class, [...$sales, 'order_date' => '2026-11-10']],
        'paket langganan' => ['subscription-plans', SubscriptionPlan::class, [
            'product_id' => $tenant['product'],
            'name' => 'Perawatan Bulanan',
            'code' => 'PKT-BULANAN',
            'billing_interval' => 'monthly',
            'price' => '250000.00',
            'tax_group_id' => $groupId,
        ]],
        'bukti potong' => ['withholding-tax-slips', WithholdingTaxSlip::class, [
            'branch_id' => $tenant['branch'],
            'direction' => WithholdingTaxSlip::DIRECTION_PAYABLE_WITHHELD,
            'slip_number' => 'BP-2026-0001',
            'slip_date' => '2026-11-12',
            'tax_rule_id' => $withholdingRuleId,
            'dpp_amount' => '5000000.00',
            'counterparty_name' => 'PT Sumber Makmur Sejahtera',
        ]],
    ];
}

/**
 * Ajukan dokumen sebagai administrator perusahaannya, lalu setujui oleh penyetuju alur bawaan.
 *
 * @param  array<string, mixed>  $tenant
 */
function tcgSubmitAndApprove(array $tenant, string $entityType, string $ulid): void
{
    $transitions = getJson("/api/entity-states/{$entityType}/{$ulid}")->assertOk()->json('data.available_transitions');
    postJson("/api/entity-states/{$entityType}/{$ulid}/transition", [
        'transition_id' => collect($transitions)->firstWhere('code', 'submit')['id'],
    ])->assertOk();

    tcgActAs(TCG_FIRST_ADMIN);
    postJson('/api/my-approvals/' . getJson('/api/my-approvals')->json('pending.0.approval_request_id') . '/approve')->assertOk();
    tcgActAs($tenant['admin']);
}

/**
 * Permintaan, pesanan, penerimaan, tagihan, lalu pembayaran barang seharga Rp100.000.
 *
 * @param  array<string, mixed>  $tenant
 */
function tcgBuy(array $tenant, int $quantity): void
{
    tcgActAs($tenant['admin']);
    $fiscalYearId = FiscalYear::query()->sole()->id;
    $line = ['product_id' => $tenant['product'], 'unit_id' => $tenant['unit'], 'quantity' => $quantity];

    $request = postJson('/api/purchase-requests', [
        'branch_id' => $tenant['branch'],
        'department_id' => $tenant['department'],
        'request_date' => '2026-11-02',
        'priority' => 'normal',
        'status' => 'draft',
        'items' => [$line + ['estimated_unit_price' => 100000]],
    ])->assertCreated()->json('data');
    tcgSubmitAndApprove($tenant, 'purchase_request', $request['ulid']);

    $order = postJson('/api/purchase-orders', [
        'supplier_id' => $tenant['supplier'],
        'warehouse_id' => $tenant['warehouse'],
        'order_date' => '2026-11-03',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [$line + ['unit_price' => 100000, 'purchase_request_item_id' => $request['items'][0]['id']]],
    ])->assertCreated()->json('data');
    tcgSubmitAndApprove($tenant, 'purchase_order', $order['ulid']);
    getJson("/api/purchase-orders/{$order['ulid']}")->assertOk()->assertJsonPath('data.status', 'confirmed');

    $receipt = postJson('/api/goods-receipts', [
        'purchase_order_id' => $order['id'],
        'warehouse_id' => $tenant['warehouse'],
        'receipt_date' => '2026-11-05',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $order['items'][0]['id'],
            'product_id' => $tenant['product'],
            'unit_id' => $tenant['unit'],
            'quantity_received' => $quantity,
            'quantity_accepted' => $quantity,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()->json('data');

    $bill = postJson('/api/supplier-bills', [
        'supplier_id' => $tenant['supplier'],
        'branch_id' => $tenant['branch'],
        'fiscal_year_id' => $fiscalYearId,
        'purchase_order_id' => $order['id'],
        'goods_receipt_id' => $receipt['id'],
        'bill_date' => '2026-11-06',
        'due_date' => '2026-12-06',
        'currency' => 'IDR',
        'status' => 'confirmed',
        'items' => [[
            'product_id' => $tenant['product'],
            'purchase_order_item_id' => $order['items'][0]['id'],
            'goods_receipt_item_id' => $receipt['items'][0]['id'],
            'account_id' => tcgAccountId('11300'),
            'description' => 'Lampu LED 12 Watt',
            'quantity' => $quantity,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()->json('data');

    postJson('/api/ap-payments', [
        'supplier_id' => $tenant['supplier'],
        'branch_id' => $tenant['branch'],
        'fiscal_year_id' => $fiscalYearId,
        'payment_date' => '2026-11-07',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => tcgAccountId('11110'),
        'currency' => 'IDR',
        'total_amount' => $quantity * 100000,
        'status' => 'confirmed',
        'allocations' => [['supplier_bill_id' => $bill['id'], 'allocated_amount' => $quantity * 100000]],
    ])->assertCreated();
}

/**
 * Pesanan dengan PPN perusahaan sendiri, surat jalan, faktur, lalu penerimaan uang barang seharga Rp150.000.
 *
 * @param  array<string, mixed>  $tenant
 */
function tcgSell(array $tenant, int $quantity): void
{
    tcgActAs($tenant['admin']);

    $order = postJson('/api/sales-orders', [
        'customer_id' => $tenant['customer'],
        'branch_id' => $tenant['branch'],
        'default_warehouse_id' => $tenant['warehouse'],
        'order_date' => '2026-11-10',
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $tenant['product'],
            'warehouse_id' => $tenant['warehouse'],
            'unit_id' => $tenant['unit'],
            'quantity' => $quantity,
            'unit_price' => 150000,
            'tax_group_id' => $tenant['tax_groups']['PPN-STD'],
        ]],
    ])->assertCreated()->json('data');
    $confirmed = postJson("/api/sales-orders/{$order['ulid']}/confirm")->assertOk()->json('data');

    $delivery = postJson('/api/delivery-orders', [
        'sales_order_id' => $order['id'],
        'warehouse_id' => $tenant['warehouse'],
        'delivery_date' => '2026-11-11',
        'items' => [['sales_order_item_id' => $confirmed['items'][0]['id'], 'quantity_delivered' => $quantity]],
    ])->assertCreated()->json('data');
    postJson("/api/delivery-orders/{$delivery['ulid']}/dispatch")->assertOk();
    postJson("/api/delivery-orders/{$delivery['ulid']}/deliver")->assertOk();

    $invoiceId = postJson("/api/sales-orders/{$order['ulid']}/create-invoice")->assertCreated()->json('data.id');
    putJson("/api/customer-invoices/{$invoiceId}", ['status' => 'sent'])->assertOk();

    $total = $quantity * 166500;
    postJson('/api/ar-receipts', [
        'customer_id' => $tenant['customer'],
        'branch_id' => $tenant['branch'],
        'fiscal_year_id' => FiscalYear::query()->sole()->id,
        'receipt_date' => '2026-11-20',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => tcgAccountId('11110'),
        'currency' => 'IDR',
        'total_amount' => $total,
        'status' => 'confirmed',
        'allocations' => [['customer_invoice_id' => $invoiceId, 'allocated_amount' => $total]],
    ])->assertCreated();
}

/**
 * Hitung penyusutan November. Perusahaan aktif menentukan aset yang ikut.
 *
 * @param  array<string, mixed>  $tenant
 * @return array<string, mixed>
 */
function tcgCalculateDepreciation(array $tenant): array
{
    tcgActAs($tenant['admin']);

    return postJson('/api/asset-depreciation-runs/calculate', [
        'fiscal_year_id' => FiscalYear::query()->sole()->id,
        'period_start' => '2026-11-01',
        'period_end' => '2026-11-30',
    ])->assertOk()->json('run');
}

/**
 * @param  array<string, mixed>  $tenant
 * @param  array<string, mixed>  $run
 */
function tcgPostDepreciation(array $tenant, array $run): void
{
    tcgActAs($tenant['admin']);
    postJson("/api/asset-depreciation-runs/{$run['ulid']}/post")->assertOk()->assertJsonPath('run.status', 'posted');
}

/** Payroll November cabang pusat perusahaan pertama, disetujui direktur dari cabang lain, sampai terbayar. */
function tcgRunPayroll(array $tenant, array $shared): PayrollRun
{
    tcgActAs($tenant['admin']);
    $directors = [...$tenant, 'branch' => tcgCreate('branches', ['name' => 'Kantor Direksi'])];
    $director = tcgHire($directors, $shared, 'EMP-000100', 'Bambang Hartono', 'bambang@perusahaan-uji.example', null);
    $directorUserId = postJson("/api/employees/{$director}/user", [
        'name' => 'Bambang Hartono',
        'email' => 'bambang@perusahaan-uji.example',
        'password' => 'DirekturPass1234!',
    ])->assertOk()->json('user.id');

    $flow = ApprovalFlow::query()->where('approvable_type', PayrollRun::class)->sole();
    putJson("/api/approval-flows/{$flow->ulid}", ['steps' => [[
        'name' => 'Persetujuan Direksi',
        'approver_type' => 'user',
        'approver_user_id' => $directorUserId,
        'required_action' => 'approve',
    ]]])->assertOk();

    $staff = tcgHire($tenant, $shared, 'EMP-000101', 'Sari Wulandari', 'sari@perusahaan-uji.example', 12000000);

    foreach ([$staff, Employee::query()->where('email', TCG_FIRST_ADMIN)->sole()->ulid] as $employee) {
        putJson("/api/employees/{$employee}/hr-profile", [
            'ptkp_status' => 'TK/0',
            'marital_status' => 'single',
            'dependents_count' => 0,
            'tax_calculation_method' => 'gross',
            'jkk_risk_group' => 'low',
            'is_bpjs_kesehatan_enrolled' => true,
            'is_bpjs_ketenagakerjaan_enrolled' => true,
        ])->assertOk();
    }

    $url = '/api/payroll-runs/' . postJson('/api/payroll-runs', [
        'branch_id' => $tenant['branch'],
        'period_year' => 2026,
        'period_month' => 11,
        'run_type' => 'regular',
    ])->assertCreated()->json('data.ulid');
    postJson("{$url}/calculate")->assertOk()->assertJsonPath('data.status', 'calculated');
    postJson("{$url}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

    tcgActAs('bambang@perusahaan-uji.example');
    postJson('/api/my-approvals/' . getJson('/api/my-approvals')->json('pending.0.approval_request_id') . '/approve')->assertOk();

    tcgActAs($tenant['admin']);
    postJson("{$url}/post")->assertOk()->assertJsonPath('data.status', 'posted');
    postJson("{$url}/pay", ['payment_date' => '2026-11-30', 'bank_account_id' => tcgAccountId('11110')])
        ->assertOk()->assertJsonPath('data.status', 'paid');

    return PayrollRun::query()->sole();
}

/**
 * Saldo per kode akun (debit dikurangi kredit) dan laba rugi, seperti yang dilihat administrator perusahaan itu.
 *
 * @param  array<string, mixed>  $tenant
 * @return array{balances: array<int|string, float>, profit: array<string, float>}
 */
function tcgReports(array $tenant): array
{
    tcgActAs($tenant['admin']);
    $trialBalance = getJson('/api/reports/trial-balance')->assertOk()->json('report');
    $detailed = getJson('/api/reports/trial-balance-detailed?period_month=11&period_year=2026&per_page=100')->assertOk();
    $totals = getJson('/api/reports/income-statement')->assertOk()->json('report.totals');
    $balances = fn (array $rows, string $code, string $debit, string $credit): array => collect($rows)
        ->mapWithKeys(fn (array $row): array => [$row[$code] => round($row[$debit] - $row[$credit], 2)])
        ->filter()->all();

    $net = $balances($trialBalance, 'code', 'debit', 'credit');

    // Kedua neraca saldo membaca jurnal lewat jalur berbeda, jadi harus sepakat.
    expect($balances($detailed->json('data'), 'account_code', 'debit_balance', 'credit_balance'))->toEqual($net)
        ->and($detailed->json('summary.is_balanced'))->toBeTrue();

    return [
        'balances' => $net,
        'profit' => collect($totals)->only(['revenue', 'expense', 'net_income'])->map(fn ($amount): float => round($amount, 2))->all(),
    ];
}

/** Jurnal penyesuaian November Rp75.000; hanya diterima selama bulan itu masih terbuka. */
function tcgNovemberJournal(): array
{
    return [
        'entry_date' => '2026-11-25',
        'description' => 'Biaya administrasi bank',
        'lines' => [
            ['account_id' => tcgAccountId('51900'), 'debit' => 75000, 'credit' => 0],
            ['account_id' => tcgAccountId('11110'), 'debit' => 0, 'credit' => 75000],
        ],
    ];
}

beforeEach(function (): void {
    travelTo('2026-11-20 09:00:00');

    $first = tcgFirstCompany();
    $this->shared = tcgSharedMasters();
    $second = tcgSecondCompany($this->shared);
    $this->first = tcgFurnish($first, $this->shared, 12000000);
    $this->second = tcgFurnish($second, $this->shared, 24000000);
});

afterEach(function (): void {
    putenv(TCG_PASSWORD_ENV);
});

test('perusahaan kedua langsung siap dipakai dengan pajaknya sendiri dan pengaturan bersama', function () {
    foreach ([$this->first, $this->second] as $tenant) {
        $rules = TaxGroup::query()->where('company_id', $tenant['company'])->with('taxRules')->orderBy('code')->get()
            ->mapWithKeys(fn (TaxGroup $group): array => [$group->code => $group->taxRules->sortBy('code')->pluck('code')->all()]);

        expect($rules->all())->toBe(TCG_TAX_RULES)
            ->and(array_keys($tenant['tax_groups']))->toEqualCanonicalizing(array_keys(TCG_TAX_RULES))
            ->and(array_keys($tenant['tax_rules']))->toEqualCanonicalizing(array_merge(...array_values(TCG_TAX_RULES)));
    }

    expect(array_intersect($this->first['tax_groups'], $this->second['tax_groups']))->toBe([])
        ->and(array_intersect($this->first['tax_rules'], $this->second['tax_rules']))->toBe([])
        ->and(TaxRule::query()->whereNull('company_id')->count())->toBe(0);

    // COA, tahun fiskal, dan pipeline pembelian dipakai bersama; membuat perusahaan kedua tidak menggandakannya.
    expect(CoaVersion::query()->where('status', 'active')->count())->toBe(1)
        ->and(FiscalYear::query()->count())->toBe(1)
        ->and(Account::query()->where('code', '41000')->sole()->type)->toBe('revenue')
        ->and(Pipeline::query()->where('is_active', true)->pluck('code')->all())->toEqualCanonicalizing(['pr_lifecycle', 'po_lifecycle']);

    // Gaji di formulir karyawan menjadi komponen gaji pokok di kedua perusahaan.
    foreach ([[$this->first, 'EMP-000301', 12000000], [$this->second, 'EMP-000302', 9000000]] as [$tenant, $code, $salary]) {
        tcgActAs($tenant['admin']);
        $employee = tcgHire($tenant, $this->shared, $code, 'Dewi Lestari', strtolower($code) . '@karyawan.example', $salary);
        $component = EmployeeSalaryComponent::query()->with('payrollComponent')
            ->whereRelation('employee', 'ulid', $employee)->sole();

        expect($component->payrollComponent->code)->toBe('BASIC_SALARY')
            ->and((string) $component->amount)->toBe("{$salary}.00");
    }
});

test('kode, nama, dan email yang sama diterima di kedua perusahaan tetapi ditolak di dalam satu perusahaan', function () {
    // Data yang sama persis sudah dibuat di kedua perusahaan oleh beforeEach.
    foreach ([
        [Branch::class, 'name', 'Kantor Pusat'],
        [Warehouse::class, 'name', 'Gudang Utama'],
        [Warehouse::class, 'code', 'WH-MAIN'],
        [Supplier::class, 'name', 'PT Sumber Makmur Sejahtera'],
        [Supplier::class, 'email', 'penjualan@sumber-makmur.example'],
        [Customer::class, 'name', 'Toko Cahaya Abadi'],
        [Customer::class, 'email', 'pembelian@cahaya-abadi.example'],
        [Product::class, 'code', 'BRG-0001'],
        [Asset::class, 'asset_code', 'FA-2026-0001'],
        [TaxGroup::class, 'code', 'PPN-STD'],
    ] as [$model, $column, $value]) {
        expect($model::query()->where($column, $value)->orderBy('company_id')->pluck('company_id')->all())
            ->toBe([$this->first['company'], $this->second['company']]);
    }

    foreach ([$this->first, $this->second] as $tenant) {
        tcgActAs($tenant['admin']);
        $masters = tcgMasterPayloads($tenant, $this->shared);
        $plan = tcgTaxedDocuments($tenant, $tenant['tax_groups']['PPN-STD'], 0, 0)['paket langganan'][2];
        tcgCreate('subscription-plans', $plan);

        foreach ([
            ['branches', 'name', ['name' => 'Kantor Pusat']],
            ['warehouses', 'name', ['name' => 'Gudang Utama', 'code' => 'WH-02', 'branch_id' => $tenant['branch']]],
            ['warehouses', 'code', ['name' => 'Gudang Cadangan', 'code' => 'WH-MAIN', 'branch_id' => $tenant['branch']]],
            ['suppliers', 'email', $masters['suppliers']],
            ['customers', 'email', $masters['customers']],
            ['products', 'code', $masters['products']],
            ['assets', 'asset_code', $masters['assets']],
            ['subscription-plans', 'code', $plan],
            ['tax-groups', 'code', ['code' => 'PPN-STD', 'name' => 'PPN Standar', 'tax_category' => 'vat', 'is_active' => true]],
        ] as [$path, $column, $payload]) {
            postJson("/api/{$path}", $payload)->assertUnprocessable()->assertJsonValidationErrors($column);
        }
    }
});

test('dokumen menolak pajak perusahaan lain dan menghitung pajak perusahaannya sendiri', function () {
    foreach ([[$this->first, $this->second], [$this->second, $this->first]] as [$own, $other]) {
        tcgActAs($own['admin']);
        $group = $own['tax_groups']['PPN-STD'];
        $rule = $own['tax_rules']['PPN-STD-OUT'];
        $foreignGroup = tcgTaxedDocuments($own, $other['tax_groups']['PPN-STD'], $rule, $other['tax_rules']['PPH23-JASA-PAYABLE']);
        $foreignRule = tcgTaxedDocuments($own, $group, $other['tax_rules']['PPN-STD-OUT'], $other['tax_rules']['PPH23-JASA-PREPAID']);

        foreach ([...array_values($foreignGroup), $foreignRule['penawaran'], $foreignRule['pesanan'], $foreignRule['bukti potong']] as [$path, $model, $payload]) {
            $before = $model::query()->count();
            postJson("/api/{$path}", $payload)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
            expect($model::query()->count())->toBe($before);
        }

        $created = [];

        foreach (tcgTaxedDocuments($own, $group, $rule, $own['tax_rules']['PPH23-JASA-PAYABLE']) as $name => [$path, $model, $payload]) {
            $created[$name] = $model::query()->findOrFail(tcgCreate($path, $payload));
            expect($created[$name]->company_id)->toBe($own['company']);
        }

        // PPN 11% dari Rp1.000.000 dan PPh 23 2% dari Rp5.000.000, dengan aturan milik perusahaan itu.
        foreach (['penawaran', 'pesanan'] as $name) {
            expect($created[$name]->items()->sole()->only(['tax_group_id', 'tax_rule_id', 'tax_amount']))
                ->toBe(['tax_group_id' => $group, 'tax_rule_id' => $rule, 'tax_amount' => '110000.00']);
        }

        expect($created['paket langganan']->tax_group_id)->toBe($group)
            ->and($created['bukti potong']->tax_rule_id)->toBe($own['tax_rules']['PPH23-JASA-PAYABLE'])
            ->and((string) $created['bukti potong']->withholding_amount)->toBe('100000.00');
    }
});

test('nomor penawaran dan pesanan berlanjut di antara kedua perusahaan', function (string $document, string $column, string $prefix) {
    $numbers = array_map(function (array $tenant) use ($document, $column): string {
        tcgActAs($tenant['admin']);
        [$path, , $payload] = tcgTaxedDocuments($tenant, $tenant['tax_groups']['PPN-STD'], $tenant['tax_rules']['PPN-STD-OUT'], 0)[$document];

        return postJson("/api/{$path}", $payload)->assertCreated()->json("data.{$column}");
    }, [$this->first, $this->second, $this->second, $this->first]);

    expect($numbers)->toBe(["{$prefix}-2026-000001", "{$prefix}-2026-000002", "{$prefix}-2026-000003", "{$prefix}-2026-000004"]);
})->with([
    'penawaran' => ['penawaran', 'quotation_number', 'SQ'],
    'pesanan' => ['pesanan', 'order_number', 'SO'],
]);

test('penyusutan dan anggaran setiap perusahaan hanya memuat datanya sendiri', function () {
    // Perusahaan kedua mencatat lebih dulu, padahal run perusahaan pertama masih menunggu.
    $runs = [tcgCalculateDepreciation($this->first), tcgCalculateDepreciation($this->second)];
    tcgPostDepreciation($this->second, $runs[1]);
    tcgPostDepreciation($this->first, $runs[0]);

    $budgets = array_map(function (array $tenant): array {
        tcgActAs($tenant['admin']);

        return postJson('/api/budgets', [
            'fiscal_year_id' => FiscalYear::query()->sole()->id,
            'name' => 'Anggaran Operasional 2026',
            'budget_type' => 'operational',
            'lines' => [[
                'account_id' => tcgAccountId('53000'),
                'period_start' => '2026-11-01',
                'period_end' => '2026-11-30',
                'allocated_amount' => 1000000,
            ]],
        ])->assertCreated()->json('data');
    }, [$this->first, $this->second]);

    // Rp12.000.000 dan Rp24.000.000 selama 48 bulan.
    foreach ([[$this->first, 0, 250000], [$this->second, 1, 500000]] as [$tenant, $index, $amount]) {
        $other = 1 - $index;
        tcgActAs($tenant['admin']);

        $lines = getJson("/api/asset-depreciation-runs/{$runs[$index]['ulid']}/lines")->assertOk()->json('data');
        expect(array_column($lines, 'asset_id'))->toBe([$tenant['asset']])
            ->and(getJson('/api/asset-depreciation-runs')->assertOk()->json('data.*.id'))->toBe([$runs[$index]['id']])
            ->and(AssetDepreciationRun::query()->with('journalEntry')->findOrFail($runs[$index]['id'])->journalEntry->company_id)->toBe($tenant['company'])
            ->and(Asset::query()->findOrFail($tenant['asset'])->accumulated_depreciation)->toBe("{$amount}.00")
            ->and(getJson('/api/budgets')->assertOk()->json('data.*.id'))->toBe([$budgets[$index]['id']]);

        getJson("/api/reports/budget-variance?budget_id={$budgets[$index]['id']}")->assertOk()
            ->assertJsonPath('data.0.actual', $amount)
            ->assertJsonPath('data.0.available', 1000000 - $amount);

        foreach ([
            "/api/asset-depreciation-runs/{$runs[$other]['ulid']}/lines",
            "/api/budgets/{$budgets[$other]['ulid']}",
            "/api/reports/budget-variance?budget_id={$budgets[$other]['id']}",
        ] as $foreign) {
            getJson($foreign)->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
        }

        expect(tcgReports($tenant)['balances'])->toEqual(['12200' => -$amount, '53000' => $amount]);
    }
});

test('perusahaan pertama menutup bulan tanpa mengubah periode dan laporan perusahaan kedua', function () {
    tcgBuy($this->first, 10);
    tcgBuy($this->second, 5);
    tcgSell($this->second, 2);
    tcgSell($this->first, 4);

    foreach ([$this->first, $this->second] as $tenant) {
        tcgPostDepreciation($tenant, tcgCalculateDepreciation($tenant));
    }

    tcgActAs($this->second['admin']);
    tcgHire($this->second, $this->shared, 'EMP-000201', 'Agus Setiawan', 'agus@nusantara-logistik.example', 9000000);
    $payroll = tcgRunPayroll($this->first, $this->shared);

    expect($payroll->company_id)->toBe($this->first['company'])
        ->and($payroll->items()->with('employee')->get()->pluck('employee.email')->all())
        ->toEqualCanonicalizing([TCG_FIRST_ADMIN, 'sari@perusahaan-uji.example']);

    // Gaji Rp12.000.000: iuran perusahaan JKN 480.000, JHT 444.000, JP 221.726, JKK 64.800, dan JKM 36.000; iuran
    // karyawan 120.000, 240.000, dan 110.863; PPh 21 TER 5% dari 12.580.800.
    $firstReports = [
        'balances' => [
            '11110' => -1000000 + 666000 - 10900097,
            '11300' => 600000,
            '12200' => -250000,
            '21220' => -629040,
            '21230' => -600000,
            '21240' => -1117389,
            '21300' => -66000,
            '41000' => -600000,
            '51000' => 400000,
            '52100' => 12000000,
            '52120' => 1246526,
            '53000' => 250000,
        ],
        'profit' => ['revenue' => 600000, 'expense' => 13896526, 'net_income' => -13296526],
    ];
    $secondReports = [
        'balances' => [
            '11110' => -500000 + 333000,
            '11300' => 300000,
            '12200' => -500000,
            '21300' => -33000,
            '41000' => -300000,
            '51000' => 200000,
            '53000' => 500000,
        ],
        'profit' => ['revenue' => 300000, 'expense' => 700000, 'net_income' => -400000],
    ];

    expect(tcgReports($this->first))->toEqual($firstReports)
        ->and(tcgReports($this->second))->toEqual($secondReports);

    $november = [
        'fiscal_year_id' => FiscalYear::query()->sole()->id,
        'period_month' => 11,
        'period_year' => 2026,
        'closing_type' => 'monthly',
    ];
    tcgActAs($this->first['admin']);
    $closing = tcgCreate('period-closings', $november);
    postJson("/api/period-closings/{$closing}/close")->assertOk()
        ->assertJsonPath('data.status', 'closed')
        ->assertJsonPath('data.net_income', -13296526);

    // Hanya buku perusahaan pertama yang ditutup dan terkunci.
    postJson('/api/journal-entries', tcgNovemberJournal())->assertUnprocessable()->assertJsonValidationErrors('entry_date');
    expect(tcgReports($this->first))->toEqual($firstReports)
        ->and(tcgReports($this->second))->toEqual($secondReports)
        ->and(AccountBalance::query()->distinct()->pluck('company_id')->all())->toBe([$this->first['company']]);

    // Administrator perusahaan kedua tidak melihat penutupan, penggajian, maupun laporan perusahaan pertama.
    tcgActAs($this->second['admin']);
    expect(getJson('/api/period-closings')->assertOk()->json('data'))->toBe([])
        ->and(getJson('/api/payroll-runs')->assertOk()->json('data'))->toBe([]);
    getJson("/api/period-closings/{$closing}")->assertForbidden();
    getJson("/api/payroll-runs/{$payroll->ulid}")->assertNotFound();

    foreach (['trial-balance', 'trial-balance-detailed', 'income-statement'] as $report) {
        getJson("/api/reports/{$report}", ['X-Company-Id' => (string) $this->first['company']])
            ->assertForbidden()->assertJsonPath('error_code', 'company.scope_forbidden');
    }

    // November perusahaan kedua masih terbuka: jurnalnya diterima, dan hanya laporannya sendiri yang berubah.
    $journal = tcgCreate('journal-entries', tcgNovemberJournal());
    postJson('/api/posting-journals/post', ['ids' => [$journal]])->assertOk()->assertJsonPath('success_count', 1);

    $secondReports['balances']['11110'] -= 75000;
    $secondReports['balances']['51900'] = 75000;
    $secondReports['profit'] = ['revenue' => 300000, 'expense' => 775000, 'net_income' => -475000];
    expect(tcgReports($this->second))->toEqual($secondReports)
        ->and(tcgReports($this->first))->toEqual($firstReports);

    // Lalu bulan yang sama ditutup sendiri oleh perusahaan kedua.
    tcgActAs($this->second['admin']);
    $closing = tcgCreate('period-closings', $november);
    postJson("/api/period-closings/{$closing}/close")->assertOk()->assertJsonPath('data.net_income', -475000);
    postJson('/api/journal-entries', tcgNovemberJournal())->assertUnprocessable()->assertJsonValidationErrors('entry_date');

    expect(JournalEntry::query()->where('status', '!=', 'posted')->count())->toBe(0)
        ->and(JournalEntry::query()->distinct()->orderBy('company_id')->pluck('company_id')->all())
        ->toBe([$this->first['company'], $this->second['company']]);
});
