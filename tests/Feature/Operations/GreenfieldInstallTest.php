<?php

use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeSalaryComponent;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\PayrollRun;
use App\Models\Unit;
use App\Models\User;
use App\Models\Warehouse;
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
 * Pemasangan kosong sesuai docs/operations/pilot-go-live-checklist.md (#1949): PermissionSeeder, MenuSeeder,
 * lalu erp:bootstrap-company. Setelah itu semua langkah lewat API; tes ini tidak boleh menulis ke database
 * langsung, karena yang diuji justru apakah pengaturan bawaannya sudah cukup.
 */

const GREENFIELD_ADMIN_EMAIL = 'owner@perusahaan-uji.example';
const GREENFIELD_PASSWORD_ENV = 'ERP_TEST_GREENFIELD_PASSWORD';

function greenfieldInstall(): void
{
    seed(PermissionSeeder::class);
    seed(MenuSeeder::class);

    putenv(GREENFIELD_PASSWORD_ENV . '=GreenfieldPass1234!');

    artisan('erp:bootstrap-company', [
        '--name' => 'PT Bumi Sentosa Mandiri',
        '--tax-id' => '01.234.567.8-901.000',
        '--industry' => 'trading',
        '--fiscal-year' => '2026',
        '--admin-email' => GREENFIELD_ADMIN_EMAIL,
        '--password-env' => GREENFIELD_PASSWORD_ENV,
    ])->assertSuccessful();

    greenfieldActAs(GREENFIELD_ADMIN_EMAIL);
}

function greenfieldActAs(string $email): void
{
    Sanctum::actingAs(User::query()->where('email', $email)->firstOrFail(), ['*']);
}

function greenfieldAccountId(string $code): int
{
    return (int) Account::query()->where('code', $code)->sole()->id;
}

/** Saldo debit dikurangi kredit satu akun dari jurnal yang sudah diposting. */
function greenfieldBalance(string $code): string
{
    return bcadd((string) JournalEntryLine::query()
        ->where('account_id', greenfieldAccountId($code))
        ->whereHas('journalEntry', fn ($entry) => $entry->where('status', 'posted'))
        ->selectRaw('COALESCE(SUM(debit - credit), 0) as balance')
        ->value('balance'), '0', 2);
}

/**
 * Data yang memang harus diisi perusahaan sendiri: departemen, jabatan, kategori, mitra, dan barang.
 *
 * @return array{department: int, position: int, supplier: int, customer: int, product: int, unit: int}
 */
function greenfieldMasterData(): array
{
    $branchId = Branch::query()->sole()->id;
    $create = fn (string $url, array $payload): int => (int) postJson($url, $payload)->assertCreated()->json('data.id');

    $unit = (int) Unit::query()->where('name', 'Buah')->sole()->id;

    return [
        'department' => $create('/api/departments', ['name' => 'Operasional']),
        'position' => $create('/api/positions', ['name' => 'Staf']),
        'supplier' => $create('/api/suppliers', [
            'name' => 'PT Sumber Makmur Sejahtera',
            'branch_id' => $branchId,
            'category_id' => $create('/api/supplier-categories', ['name' => 'Barang Dagang']),
            'status' => 'active',
        ]),
        'customer' => $create('/api/customers', [
            'name' => 'Toko Cahaya Abadi',
            'email' => 'pembelian@cahaya-abadi.example',
            'address' => 'Jl. Pahlawan No. 21, Semarang',
            'branch_id' => $branchId,
            'category_id' => $create('/api/customer-categories', ['name' => 'Ritel']),
            'status' => 'active',
        ]),
        'product' => $create('/api/products', [
            'code' => 'BRG-0001',
            'name' => 'Lampu LED 12 Watt',
            'type' => 'purchased_good',
            'product_category_id' => $create('/api/product-categories', ['name' => 'Kelistrikan']),
            'unit_id' => $unit,
            'cost' => 100000,
            'selling_price' => 150000,
            'billing_model' => 'one_time',
            'status' => 'active',
        ]),
        'unit' => $unit,
    ];
}

/** Ajukan dokumen dari layar status, lalu setujui dari kotak masuk persetujuan. */
function greenfieldSubmitAndApprove(string $entityType, string $ulid): void
{
    $transitions = getJson("/api/entity-states/{$entityType}/{$ulid}")->assertOk()->json('data.available_transitions');

    postJson("/api/entity-states/{$entityType}/{$ulid}/transition", [
        'transition_id' => collect($transitions)->firstWhere('code', 'submit')['id'],
    ])->assertOk();

    postJson('/api/my-approvals/' . getJson('/api/my-approvals')->json('pending.0.approval_request_id') . '/approve')->assertOk();
}

/** Permintaan, pesanan, penerimaan, tagihan, lalu pembayaran 10 barang seharga Rp100.000. */
function greenfieldBuy(array $master): void
{
    $branchId = Branch::query()->sole()->id;
    $warehouseId = Warehouse::query()->sole()->id;
    $fiscalYearId = FiscalYear::query()->sole()->id;
    $line = ['product_id' => $master['product'], 'unit_id' => $master['unit'], 'quantity' => 10];

    $request = postJson('/api/purchase-requests', [
        'branch_id' => $branchId,
        'department_id' => $master['department'],
        'request_date' => '2026-11-02',
        'priority' => 'normal',
        'status' => 'draft',
        'items' => [$line + ['estimated_unit_price' => 100000]],
    ])->assertCreated()->json('data');

    greenfieldSubmitAndApprove('purchase_request', $request['ulid']);
    getJson("/api/purchase-requests/{$request['ulid']}")->assertJsonPath('data.status', 'approved');

    $order = postJson('/api/purchase-orders', [
        'supplier_id' => $master['supplier'],
        'warehouse_id' => $warehouseId,
        'order_date' => '2026-11-03',
        'currency' => 'IDR',
        'status' => 'draft',
        'items' => [$line + ['unit_price' => 100000, 'purchase_request_item_id' => $request['items'][0]['id']]],
    ])->assertCreated()->json('data');

    greenfieldSubmitAndApprove('purchase_order', $order['ulid']);
    getJson("/api/purchase-orders/{$order['ulid']}")->assertJsonPath('data.status', 'confirmed');

    $receipt = postJson('/api/goods-receipts', [
        'purchase_order_id' => $order['id'],
        'warehouse_id' => $warehouseId,
        'receipt_date' => '2026-11-05',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $order['items'][0]['id'],
            'product_id' => $master['product'],
            'unit_id' => $master['unit'],
            'quantity_received' => 10,
            'quantity_accepted' => 10,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()->json('data');

    $bill = postJson('/api/supplier-bills', [
        'supplier_id' => $master['supplier'],
        'branch_id' => $branchId,
        'fiscal_year_id' => $fiscalYearId,
        'purchase_order_id' => $order['id'],
        'goods_receipt_id' => $receipt['id'],
        'bill_date' => '2026-11-06',
        'due_date' => '2026-12-06',
        'currency' => 'IDR',
        'status' => 'confirmed',
        'items' => [[
            'product_id' => $master['product'],
            'purchase_order_item_id' => $order['items'][0]['id'],
            'goods_receipt_item_id' => $receipt['items'][0]['id'],
            'account_id' => greenfieldAccountId('11300'),
            'description' => 'Lampu LED 12 Watt',
            'quantity' => 10,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()->json('data');

    postJson('/api/ap-payments', [
        'supplier_id' => $master['supplier'],
        'branch_id' => $branchId,
        'fiscal_year_id' => $fiscalYearId,
        'payment_date' => '2026-11-07',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => greenfieldAccountId('11110'),
        'currency' => 'IDR',
        'total_amount' => 1000000,
        'status' => 'confirmed',
        'allocations' => [['supplier_bill_id' => $bill['id'], 'allocated_amount' => 1000000]],
    ])->assertCreated();
}

/** Pesanan tanpa akun pendapatan, surat jalan, faktur, lalu penerimaan uang 4 barang seharga Rp150.000. */
function greenfieldSell(array $master): void
{
    $branchId = Branch::query()->sole()->id;
    $warehouseId = Warehouse::query()->sole()->id;

    $order = postJson('/api/sales-orders', [
        'customer_id' => $master['customer'],
        'branch_id' => $branchId,
        'default_warehouse_id' => $warehouseId,
        'order_date' => '2026-11-10',
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $master['product'],
            'warehouse_id' => $warehouseId,
            'unit_id' => $master['unit'],
            'quantity' => 4,
            'unit_price' => 150000,
        ]],
    ])->assertCreated()->json('data');

    $confirmed = postJson("/api/sales-orders/{$order['ulid']}/confirm")->assertOk()->json('data');

    $delivery = postJson('/api/delivery-orders', [
        'sales_order_id' => $order['id'],
        'warehouse_id' => $warehouseId,
        'delivery_date' => '2026-11-11',
        'items' => [['sales_order_item_id' => $confirmed['items'][0]['id'], 'quantity_delivered' => 4]],
    ])->assertCreated()->json('data');

    postJson("/api/delivery-orders/{$delivery['ulid']}/dispatch")->assertOk();
    postJson("/api/delivery-orders/{$delivery['ulid']}/deliver")->assertOk();

    $invoiceId = postJson("/api/sales-orders/{$order['ulid']}/create-invoice")->assertCreated()->json('data.id');
    putJson("/api/customer-invoices/{$invoiceId}", ['status' => 'sent'])->assertOk();

    postJson('/api/ar-receipts', [
        'customer_id' => $master['customer'],
        'branch_id' => $branchId,
        'fiscal_year_id' => FiscalYear::query()->sole()->id,
        'receipt_date' => '2026-11-20',
        'payment_method' => 'bank_transfer',
        'bank_account_id' => greenfieldAccountId('11110'),
        'currency' => 'IDR',
        'total_amount' => 600000,
        'status' => 'confirmed',
        'allocations' => [['customer_invoice_id' => $invoiceId, 'allocated_amount' => 600000]],
    ])->assertCreated();
}

/** Karyawan baru dari formulir karyawan; gaji pokok hanya diisi di sana. */
function greenfieldHire(array $master, int $branchId, string $code, string $name, string $email, ?int $salary): string
{
    return postJson('/api/employees', [
        'employee_id' => $code,
        'name' => $name,
        'email' => $email,
        'current_employment' => [
            'department_id' => $master['department'],
            'position_id' => $master['position'],
            'branch_id' => $branchId,
            'company_id' => Company::query()->sole()->id,
            'salary' => $salary,
            'hire_date' => '2026-01-05',
            'employment_status' => 'regular',
        ],
    ])->assertCreated()->json('data.ulid');
}

function greenfieldHrProfile(string $employeeUlid): void
{
    putJson("/api/employees/{$employeeUlid}/hr-profile", [
        'ptkp_status' => 'TK/0',
        'marital_status' => 'single',
        'dependents_count' => 0,
        'tax_calculation_method' => 'gross',
        'jkk_risk_group' => 'low',
        'is_bpjs_kesehatan_enrolled' => true,
        'is_bpjs_ketenagakerjaan_enrolled' => true,
    ])->assertOk();
}

/** Payroll November untuk administrator dan satu staf kantor pusat, sampai status `calculated`. */
function greenfieldCalculatedPayroll(array $master): PayrollRun
{
    $branchId = Branch::query()->orderBy('id')->firstOrFail()->id;
    $staff = greenfieldHire($master, $branchId, 'EMP-000101', 'Sari Wulandari', 'sari@perusahaan-uji.example', 12000000);

    greenfieldHrProfile($staff);
    greenfieldHrProfile(Employee::query()->where('email', GREENFIELD_ADMIN_EMAIL)->sole()->ulid);

    $run = postJson('/api/payroll-runs', [
        'branch_id' => $branchId,
        'period_year' => 2026,
        'period_month' => 11,
        'run_type' => 'regular',
    ])->assertCreated()->json('data.ulid');

    postJson("/api/payroll-runs/{$run}/calculate")->assertOk()->assertJsonPath('data.status', 'calculated');

    return PayrollRun::query()->where('ulid', $run)->sole();
}

function greenfieldReadiness(string $code): array
{
    return collect(getJson('/api/system-health/readiness')->assertOk()->json('checks'))->firstWhere('code', $code);
}

beforeEach(function (): void {
    travelTo('2026-11-20 09:00:00');
    greenfieldInstall();
});

afterEach(function (): void {
    putenv(GREENFIELD_PASSWORD_ENV);
});

test('pemasangan kosong bisa membeli, menjual, menggaji, lalu tutup bulan tanpa mengubah database langsung', function () {
    $master = greenfieldMasterData();

    greenfieldBuy($master);

    // Persediaan masuk 10 x 100.000; utang dan GR/IR sudah lunas.
    expect(greenfieldBalance('11300'))->toBe('1000000.00')
        ->and(greenfieldBalance('21150'))->toBe('0.00')
        ->and(greenfieldBalance('21100'))->toBe('0.00');

    greenfieldSell($master);

    // Pendapatan masuk ke akun bawaan preset COA; HPP 4 x 100.000; piutang lunas.
    expect(greenfieldBalance('41000'))->toBe('-600000.00')
        ->and(greenfieldBalance('51000'))->toBe('400000.00')
        ->and(greenfieldBalance('11200'))->toBe('0.00');

    // Penyetuju payroll tidak boleh menerima gaji di cabang yang sama, jadi ditunjuk dari cabang lain
    // lewat layar Alur Persetujuan (lihat daftar periksa pemasangan).
    $directorBranch = (int) postJson('/api/branches', ['name' => 'Kantor Direksi'])->assertCreated()->json('data.id');
    $director = greenfieldHire($master, $directorBranch, 'EMP-000100', 'Bambang Hartono', 'bambang@perusahaan-uji.example', null);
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

    $run = greenfieldCalculatedPayroll($master);
    $item = $run->items()->where('gross_income', '>', 0)->sole();

    // Gaji dari formulir karyawan; JP 1% dari batas upah Rp11.086.300 yang berlaku sejak 1 Maret 2026.
    expect((string) $item->base_salary)->toBe('12000000.00')
        ->and((string) $item->bpjs_jp_employee)->toBe('110863.00')
        ->and((string) $item->net_pay)->toBe('10900097.00');

    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

    greenfieldActAs('bambang@perusahaan-uji.example');
    postJson('/api/my-approvals/' . getJson('/api/my-approvals')->json('pending.0.approval_request_id') . '/approve')->assertOk();

    greenfieldActAs(GREENFIELD_ADMIN_EMAIL);
    postJson("/api/payroll-runs/{$run->ulid}/post")->assertOk()->assertJsonPath('data.status', 'posted');
    postJson("/api/payroll-runs/{$run->ulid}/pay", [
        'payment_date' => '2026-11-30',
        'bank_account_id' => greenfieldAccountId('11110'),
    ])->assertOk()->assertJsonPath('data.status', 'paid');

    expect(greenfieldBalance('21210'))->toBe('0.00')
        ->and(greenfieldBalance('52100'))->toBe('12000000.00');

    // Penyusutan aset belum ikut diuji: aset baru tersimpan dengan `book_value` 0 sehingga dilewati saat
    // dihitung dan prosesnya kosong. Itu bug terpisah (#1950), bukan kekurangan pengaturan bawaan.

    $closing = postJson('/api/period-closings', [
        'fiscal_year_id' => FiscalYear::query()->sole()->id,
        'period_month' => 11,
        'period_year' => 2026,
        'closing_type' => 'monthly',
    ])->assertCreated()->json('data.id');

    postJson("/api/period-closings/{$closing}/close")->assertOk()->assertJsonPath('data.status', 'closed');

    $totals = JournalEntryLine::query()->selectRaw('SUM(debit) as debit, SUM(credit) as credit')->sole();

    expect(JournalEntry::query()->where('status', '!=', 'posted')->count())->toBe(0)
        ->and((string) $totals->debit)->toBe((string) $totals->credit);
});

test('payroll bisa diajukan dengan alur persetujuan bawaan, tetapi penerima gaji tetap tidak bisa menyetujuinya', function () {
    $master = greenfieldMasterData();

    expect(greenfieldReadiness('payroll_approval')['status'])->toBe('ok');

    $run = greenfieldCalculatedPayroll($master);

    postJson("/api/payroll-runs/{$run->ulid}/submit")->assertOk()->assertJsonPath('data.status', 'pending_approval');

    // Administrator adalah pengaju sekaligus penerima gaji di cabang ini. Pemisahan tugas itu disengaja,
    // jadi kesiapan go-live harus memperingatkannya sebelum payroll pertama tertahan.
    $approval = $run->approvalRequests()->sole();
    postJson("/api/my-approvals/{$approval->id}/approve")->assertForbidden();

    expect(greenfieldReadiness('payroll_approval')['status'])->toBe('warning');
});

test('gaji di formulir karyawan menjadi komponen gaji pokok', function () {
    $master = greenfieldMasterData();
    greenfieldHire($master, Branch::query()->sole()->id, 'EMP-000101', 'Sari Wulandari', 'sari@perusahaan-uji.example', 12000000);

    $component = EmployeeSalaryComponent::query()->with('payrollComponent')->sole();

    expect($component->payrollComponent->code)->toBe('BASIC_SALARY')
        ->and((string) $component->amount)->toBe('12000000.00')
        ->and($component->effective_from->toDateString())->toBe('2026-01-05')
        ->and($component->effective_to)->toBeNull();
});
