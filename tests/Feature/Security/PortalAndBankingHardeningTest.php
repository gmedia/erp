<?php

use App\Models\Account;
use App\Models\ApDisbursementBatch;
use App\Models\ApPayment;
use App\Models\BankReconciliation;
use App\Models\BankReconciliationRule;
use App\Models\Branch;
use App\Models\Company;
use App\Models\CoretaxExportBatch;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\PjapConfig;
use App\Models\PortalAccount;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\Warehouse;
use App\Support\ExportStorage;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('portal-banking-hardening');

/**
 * @return array{company: Company, branch: Branch, fiscal_year: FiscalYear}
 */
function pbhWorld(string $label, bool $portalEnabled = true): array
{
    $company = Company::factory()->create([
        'is_default' => false,
        'portal_enabled' => $portalEnabled,
    ]);
    $branch = Branch::factory()->create(['company_id' => $company->id]);
    $fiscalYear = FiscalYear::factory()->create(['status' => 'open']);

    return ['company' => $company, 'branch' => $branch, 'fiscal_year' => $fiscalYear];
}

/**
 * @param  array{company: Company, branch: Branch, fiscal_year: FiscalYear}  $world
 * @return array{company: Company, branch: Branch, fiscal_year: FiscalYear, customer: Customer, account: PortalAccount}
 */
function pbhCustomerWorld(string $label): array
{
    $world = pbhWorld($label);
    $customer = Customer::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);
    $account = PortalAccount::query()->create([
        'company_id' => $world['company']->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'supplier_id' => null,
        'name' => 'Pelanggan ' . $label,
        'email' => 'pelanggan-' . strtolower($label) . '-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    return [...$world, 'customer' => $customer, 'account' => $account];
}

/**
 * @param  array{company: Company, branch: Branch, fiscal_year: FiscalYear}  $world
 * @return array{company: Company, branch: Branch, fiscal_year: FiscalYear, supplier: Supplier, warehouse: Warehouse, account: PortalAccount}
 */
function pbhVendorWorld(string $label): array
{
    $world = pbhWorld($label);
    $supplier = Supplier::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);
    $warehouse = Warehouse::factory()->create(['branch_id' => $world['branch']->id]);
    $account = PortalAccount::query()->create([
        'company_id' => $world['company']->id,
        'portal_type' => PortalAccount::TYPE_SUPPLIER,
        'customer_id' => null,
        'supplier_id' => $supplier->id,
        'name' => 'Pemasok ' . $label,
        'email' => 'pemasok-' . strtolower($label) . '-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    return [...$world, 'supplier' => $supplier, 'warehouse' => $warehouse, 'account' => $account];
}

/**
 * @param  array{company: Company, account: PortalAccount}  $world
 */
function pbhPortalToken(array $world): string
{
    return postJson('/api/portal/v1/auth/login', [
        'company_code' => $world['company']->code,
        'email' => $world['account']->email,
        'password' => 'password',
    ])->assertOk()->json('access_token');
}

/**
 * @return array<string, string>
 */
function pbhPortalHeaders(string $token): array
{
    return ['Authorization' => 'Bearer ' . $token];
}

/**
 * @param  array{company: Company, branch: Branch, fiscal_year: FiscalYear, customer: Customer}  $world
 * @param  array<string, mixed>  $overrides
 */
function pbhCustomerInvoice(array $world, array $overrides = []): CustomerInvoice
{
    return CustomerInvoice::factory()->sent()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'customer_id' => $world['customer']->id,
        ...$overrides,
    ]);
}

test('login portal dibatasi oleh limiter portal-auth', function () {
    $world = pbhCustomerWorld('Laju');

    RateLimiter::for('portal-auth', fn (Request $request) => Limit::perMinute(2)->by($request->ip()));
    RateLimiter::clear('127.0.0.1');

    $payload = [
        'company_code' => $world['company']->code,
        'email' => $world['account']->email,
        'password' => 'kata-sandi-salah',
    ];

    postJson('/api/portal/v1/auth/login', $payload)
        ->assertStatus(401)
        ->assertJsonPath('error_code', 'portal.invalid_credentials');

    postJson('/api/portal/v1/auth/login', $payload)
        ->assertStatus(401)
        ->assertJsonPath('error_code', 'portal.invalid_credentials');

    postJson('/api/portal/v1/auth/login', $payload)->assertStatus(429);

    RateLimiter::clear('127.0.0.1');
});

test('anti-IDOR portal pelanggan menolak faktur pelanggan lain dan lintas perusahaan', function () {
    $world = pbhCustomerWorld('Utama');

    // Cross-party dalam perusahaan yang SAMA: pelanggan lain di company/branch yang sama
    // tidak boleh terlihat oleh akun portal pelanggan pertama.
    $siblingCustomer = Customer::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);

    $ownInvoice = pbhCustomerInvoice($world);
    $siblingInvoice = pbhCustomerInvoice([...$world, 'customer' => $siblingCustomer]);

    // Cross-company: perusahaan lain tetap harus 404.
    $foreignWorld = pbhCustomerWorld('Asing');
    $foreignInvoice = pbhCustomerInvoice($foreignWorld);

    $headers = pbhPortalHeaders(pbhPortalToken($world));

    getJson('/api/portal/v1/customer/invoices/' . $ownInvoice->ulid, $headers)
        ->assertOk()
        ->assertJsonPath('data.ulid', $ownInvoice->ulid);

    getJson('/api/portal/v1/customer/invoices/' . $siblingInvoice->ulid, $headers)->assertNotFound();
    getJson('/api/portal/v1/customer/invoices/' . $foreignInvoice->ulid, $headers)->assertNotFound();

    getJson('/api/portal/v1/customer/invoices?per_page=100', $headers)
        ->assertOk()
        ->assertJsonMissing(['ulid' => $siblingInvoice->ulid])
        ->assertJsonMissing(['ulid' => $foreignInvoice->ulid]);
});

test('anti-IDOR portal vendor menolak pesanan, tagihan, dan pembayaran pemasok lain', function () {
    $world = pbhVendorWorld('Utama');

    // Cross-party dalam perusahaan yang SAMA: pemasok lain, gudang lain di branch yang sama.
    $siblingSupplier = Supplier::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);
    $siblingWarehouse = Warehouse::factory()->create(['branch_id' => $world['branch']->id]);

    // Cross-company: perusahaan lain tetap harus 404.
    $foreignWorld = pbhVendorWorld('Asing');

    $ownPo = PurchaseOrder::factory()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'warehouse_id' => $world['warehouse']->id,
        'status' => 'confirmed',
    ]);
    $siblingPo = PurchaseOrder::factory()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $siblingSupplier->id,
        'warehouse_id' => $siblingWarehouse->id,
        'status' => 'confirmed',
    ]);
    $foreignPo = PurchaseOrder::factory()->create([
        'company_id' => $foreignWorld['company']->id,
        'supplier_id' => $foreignWorld['supplier']->id,
        'warehouse_id' => $foreignWorld['warehouse']->id,
        'status' => 'confirmed',
    ]);

    $ownBill = SupplierBill::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
    ]);
    $siblingBill = SupplierBill::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $siblingSupplier->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
    ]);
    $foreignBill = SupplierBill::factory()->confirmed()->create([
        'company_id' => $foreignWorld['company']->id,
        'supplier_id' => $foreignWorld['supplier']->id,
        'branch_id' => $foreignWorld['branch']->id,
        'fiscal_year_id' => $foreignWorld['fiscal_year']->id,
    ]);

    $ownPayment = ApPayment::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
    ]);
    $siblingPayment = ApPayment::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $siblingSupplier->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
    ]);
    $foreignPayment = ApPayment::factory()->confirmed()->create([
        'company_id' => $foreignWorld['company']->id,
        'supplier_id' => $foreignWorld['supplier']->id,
        'branch_id' => $foreignWorld['branch']->id,
        'fiscal_year_id' => $foreignWorld['fiscal_year']->id,
    ]);

    $headers = pbhPortalHeaders(pbhPortalToken($world));

    getJson('/api/portal/v1/vendor/purchase-orders/' . $ownPo->ulid, $headers)->assertOk();
    getJson('/api/portal/v1/vendor/bills/' . $ownBill->ulid, $headers)->assertOk();
    getJson('/api/portal/v1/vendor/payments/' . $ownPayment->ulid, $headers)->assertOk();

    foreach ([$siblingPo->ulid, $foreignPo->ulid] as $ulid) {
        getJson('/api/portal/v1/vendor/purchase-orders/' . $ulid, $headers)->assertNotFound();
        postJson('/api/portal/v1/vendor/purchase-orders/' . $ulid . '/acknowledge', [], $headers)->assertNotFound();
    }

    foreach ([$siblingBill->ulid, $foreignBill->ulid] as $ulid) {
        getJson('/api/portal/v1/vendor/bills/' . $ulid, $headers)->assertNotFound();
    }

    foreach ([$siblingPayment->ulid, $foreignPayment->ulid] as $ulid) {
        getJson('/api/portal/v1/vendor/payments/' . $ulid, $headers)->assertNotFound();
    }
});

test('anti-IDOR rekonsiliasi bank menolak rekonsiliasi perusahaan lain', function () {
    Storage::fake('local');
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');

    $world = pbhWorld('Bank');
    $foreignWorld = pbhWorld('Bank Asing');
    $user = CreatesBranchScopedUser::make($world['branch']->id, [
        'bank_reconciliation',
        'bank_reconciliation.edit',
    ]);

    $account = Account::factory()->create();
    $ownReconciliation = BankReconciliation::factory()->create([
        'account_id' => $account->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'status' => 'in_progress',
    ]);
    $foreignReconciliation = BankReconciliation::factory()->create([
        'account_id' => Account::factory()->create()->id,
        'branch_id' => $foreignWorld['branch']->id,
        'fiscal_year_id' => $foreignWorld['fiscal_year']->id,
        'status' => 'in_progress',
    ]);

    Sanctum::actingAs($user, ['*']);

    getJson('/api/bank-reconciliations/' . $ownReconciliation->ulid . '/statement-lines')
        ->assertOk();

    getJson('/api/bank-reconciliations/' . $foreignReconciliation->ulid . '/statement-lines')
        ->assertNotFound();

    $upload = completedChunkedUpload(
        $user,
        'bank_statement_import',
        'mutasi-bank.csv',
        'text/plain',
        "date,description,amount\n2026-01-02,Biaya bank,-15000.00\n",
    );

    postJson('/api/bank-reconciliations/' . $foreignReconciliation->ulid . '/statement-imports', [
        'upload_id' => $upload->id,
    ])->assertNotFound();
});

test('anti-IDOR aturan rekonsiliasi bank menyembunyikan aturan perusahaan lain', function () {
    $world = pbhWorld('Aturan');
    $foreignWorld = pbhWorld('Aturan Asing');

    $ownRule = BankReconciliationRule::factory()->create([
        'company_id' => $world['company']->id,
        'name' => 'Aturan Rekonsiliasi Utama',
    ]);
    $foreignRule = BankReconciliationRule::factory()->create([
        'company_id' => $foreignWorld['company']->id,
        'name' => 'Aturan Rekonsiliasi Asing',
    ]);

    $user = CreatesBranchScopedUser::make($world['branch']->id, [
        'bank_reconciliation',
        'bank_reconciliation.edit',
        'bank_reconciliation.delete',
    ]);
    Sanctum::actingAs($user, ['*']);

    getJson('/api/bank-reconciliation-rules/' . $ownRule->ulid)
        ->assertOk()
        ->assertJsonPath('data.ulid', $ownRule->ulid);

    getJson('/api/bank-reconciliation-rules/' . $foreignRule->ulid)->assertNotFound();
    putJson('/api/bank-reconciliation-rules/' . $foreignRule->ulid, ['name' => 'Diambil Alih'])
        ->assertNotFound();
    deleteJson('/api/bank-reconciliation-rules/' . $foreignRule->ulid)->assertNotFound();

    getJson('/api/bank-reconciliation-rules?per_page=100')
        ->assertOk()
        ->assertJsonMissing(['ulid' => $foreignRule->ulid]);

    expect($foreignRule->refresh()->name)->toBe('Aturan Rekonsiliasi Asing');
});

test('H2H AP menegakkan pemisahan tugas dan menyembunyikan batch perusahaan lain', function () {
    Storage::fake(ExportStorage::privateDiskName());

    $world = pbhWorld('H2H');
    $bankAccount = Account::factory()->create();
    $maker = CreatesBranchScopedUser::make($world['branch']->id, [
        'ap_disbursement_batches',
        'ap_disbursement_batches.create',
        'ap_disbursement_batches.approve',
    ]);
    $checker = CreatesBranchScopedUser::make($world['branch']->id, [
        'ap_disbursement_batches',
        'ap_disbursement_batches.approve',
        'ap_disbursement_batches.export',
    ]);

    $payment = ApPayment::factory()->confirmed()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['fiscal_year']->id,
        'bank_account_id' => $bankAccount->id,
        'currency' => 'IDR',
        'total_amount' => '1250000.00',
    ]);

    Sanctum::actingAs($maker, ['*']);

    $created = postJson('/api/ap-disbursement-batches', [
        'source_bank_account_id' => $bankAccount->id,
        'export_driver' => 'standard_corporate_csv',
        'items' => [[
            'ap_payment_id' => $payment->id,
            'beneficiary_name' => 'Pemasok Andalan',
            'beneficiary_bank_code' => '014',
            'beneficiary_account_number' => '8820000000001',
            'reference_note' => 'Pembayaran utang usaha',
        ]],
    ])->assertCreated()->json('data');

    postJson('/api/ap-disbursement-batches/' . $created['ulid'] . '/approve')
        ->assertForbidden()
        ->assertJsonPath('error_code', 'banking.h2h_self_approval_forbidden');

    Sanctum::actingAs($checker, ['*']);

    postJson('/api/ap-disbursement-batches/' . $created['ulid'] . '/approve')
        ->assertOk()
        ->assertJsonPath('data.status', ApDisbursementBatch::STATUS_APPROVED);

    $foreignBatch = ApDisbursementBatch::query()->create([
        'company_id' => pbhWorld('H2H Asing')['company']->id,
        'batch_number' => 'H2H-2026-000901',
        'source_bank_account_id' => $bankAccount->id,
        'export_driver' => 'standard_corporate_csv',
        'currency' => 'IDR',
        'payments_count' => 0,
        'total_amount' => '0.00',
        'status' => ApDisbursementBatch::STATUS_DRAFT,
        'prepared_by_user_id' => $maker->id,
    ]);

    Sanctum::actingAs($checker, ['*']);

    postJson('/api/ap-disbursement-batches/' . $foreignBatch->ulid . '/approve')
        ->assertNotFound();

    getJson('/api/ap-disbursement-batches/' . $foreignBatch->ulid . '/download')
        ->assertNotFound();
});

test('adapter PJAP nonaktif menolak pengiriman dan batch perusahaan lain tidak terlihat', function () {
    $world = pbhWorld('Pajak');
    $user = CreatesBranchScopedUser::make($world['branch']->id, [
        'coretax_export',
        'coretax_export.create',
    ]);

    $config = PjapConfig::query()->create([
        'company_id' => $world['company']->id,
        'driver' => PjapConfig::DRIVER_GENERIC_HTTPS,
        'endpoint_url' => 'https://pajak.example.com/api/v1/coretax',
        'is_active' => false,
        'updated_by_user_id' => $user->id,
    ]);

    $ownBatch = CoretaxExportBatch::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);

    Sanctum::actingAs($user, ['*']);

    getJson('/api/tax/pjap-config')
        ->assertOk()
        ->assertJsonPath('data.company_id', $world['company']->id)
        ->assertJsonPath('data.is_active', false)
        ->assertJsonPath('data.ulid', $config->ulid);

    postJson('/api/coretax-exports/batches/' . $ownBatch->ulid . '/submit-pjap')
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'tax.pjap_disabled');

    $foreignBatch = CoretaxExportBatch::factory()->create([
        'company_id' => pbhWorld('Pajak Asing')['company']->id,
    ]);

    $config->forceFill(['is_active' => true])->save();

    postJson('/api/coretax-exports/batches/' . $foreignBatch->ulid . '/submit-pjap')
        ->assertNotFound();
});
