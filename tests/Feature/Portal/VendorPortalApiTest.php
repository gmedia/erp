<?php

use App\Actions\Portal\Vendor\SubmitVendorBillAction;
use App\Models\Account;
use App\Models\ApPayment;
use App\Models\ApPaymentAllocation;
use App\Models\Branch;
use App\Models\ChunkedUpload;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\PortalAccount;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ExportStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('portal');

/**
 * COA minimal idempoten: satu tahun fiskal terbuka + satu CoaVersion aktif untuk tanggal berjalan.
 * `ResolveControlAccountAction` menolak dua COA aktif untuk tanggal yang sama, jadi helper ini
 * mengembalikan baris yang sudah ada alih-alih membuat duplikat.
 *
 * @return array{fiscal_year: FiscalYear, coa_version: CoaVersion, inventory: Account, bank: Account}
 */
function vendorPortalCoa(): array
{
    $today = now()->toDateString();

    $fiscalYear = FiscalYear::query()
        ->where('start_date', '<=', $today)
        ->where('end_date', '>=', $today)
        ->first();

    if ($fiscalYear === null) {
        $fiscalYear = FiscalYear::query()->create([
            'name' => 'FY-' . now()->format('Y'),
            'start_date' => now()->startOfYear()->toDateString(),
            'end_date' => now()->endOfYear()->toDateString(),
            'status' => 'open',
        ]);
    }

    $coaVersion = CoaVersion::query()
        ->where('fiscal_year_id', $fiscalYear->id)
        ->where('status', 'active')
        ->first();

    if ($coaVersion === null) {
        $coaVersion = CoaVersion::query()->create([
            'name' => 'COA Portal ' . now()->format('Y'),
            'fiscal_year_id' => $fiscalYear->id,
            'status' => 'active',
        ]);
    }

    $inventory = Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->where('code', '11300')
        ->first();

    if ($inventory === null) {
        $inventory = Account::query()->create([
            'coa_version_id' => $coaVersion->id,
            'code' => '11300',
            'name' => 'Inventory',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => false,
        ]);
    }

    $bank = Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->where('code', '11110')
        ->first();

    if ($bank === null) {
        $bank = Account::query()->create([
            'coa_version_id' => $coaVersion->id,
            'code' => '11110',
            'name' => 'Cash in Bank',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => true,
        ]);
    }

    return [
        'fiscal_year' => $fiscalYear,
        'coa_version' => $coaVersion,
        'inventory' => $inventory,
        'bank' => $bank,
    ];
}

/**
 * @return array{company: Company, branch: Branch, supplier: Supplier, account: PortalAccount, warehouse: Warehouse, product: Product, coa: array<string, mixed>}
 */
function vendorPortalWorld(string $label = 'A', ?Company $company = null, ?Branch $branch = null): array
{
    // T5B-PR1 (#1292): gerbang portal kini per perusahaan (`companies.portal_enabled`),
    // bukan setting global tanpa `company_id`.
    $company ??= Company::factory()->create(['portal_enabled' => true]);
    $branch ??= Branch::factory()->create(['company_id' => $company->id]);

    $supplier = Supplier::factory()->create([
        'company_id' => $company->id,
        'branch_id' => $branch->id,
    ]);

    $account = PortalAccount::query()->create([
        'company_id' => $company->id,
        'portal_type' => PortalAccount::TYPE_SUPPLIER,
        'supplier_id' => $supplier->id,
        'name' => 'Vendor ' . $label,
        'email' => 'vendor-' . $label . '-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $warehouse = Warehouse::query()->create([
        'branch_id' => $branch->id,
        'code' => 'WH-' . $label . '-' . uniqid(),
        'name' => 'Gudang ' . $label,
    ]);

    $product = Product::factory()->create(['branch_id' => $branch->id]);

    return [
        'company' => $company,
        'branch' => $branch,
        'supplier' => $supplier,
        'account' => $account,
        'warehouse' => $warehouse,
        'product' => $product,
        'coa' => vendorPortalCoa(),
    ];
}

/**
 * @param  array{company: Company, account: PortalAccount}  $world
 */
function vendorPortalLogin(array $world): string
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
function vendorPortalHeaders(string $token): array
{
    return ['Authorization' => 'Bearer ' . $token];
}

/**
 * @param  array<string, mixed>  $overrides
 * @param  array<string, mixed>  $itemOverrides
 */
function vendorPortalPurchaseOrder(array $world, array $overrides = [], array $itemOverrides = []): PurchaseOrder
{
    $purchaseOrder = PurchaseOrder::query()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'warehouse_id' => $world['warehouse']->id,
        'order_date' => now()->toDateString(),
        'expected_delivery_date' => now()->addDays(7)->toDateString(),
        'payment_terms' => 'Net 30',
        'currency' => 'IDR',
        'subtotal' => '10000.00',
        'tax_amount' => '1100.00',
        'discount_amount' => '0.00',
        'grand_total' => '11100.00',
        'exchange_rate' => '1.000000',
        'status' => 'confirmed',
        'approved_at' => now(),
        'created_by' => null,
        ...$overrides,
    ]);

    $purchaseOrder->items()->create([
        'product_id' => $world['product']->id,
        'unit_id' => $world['product']->unit_id,
        'quantity' => '10.00',
        'quantity_received' => '0.00',
        'unit_price' => '1000.00',
        'discount_percent' => '0.00',
        'tax_percent' => '11.00',
        'line_total' => '11100.00',
        ...$itemOverrides,
    ]);

    return $purchaseOrder->refresh();
}

/**
 * @param  array<string, mixed>  $overrides
 */
function vendorPortalBill(array $world, array $overrides = []): SupplierBill
{
    return SupplierBill::query()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['coa']['fiscal_year']->id,
        'supplier_invoice_number' => 'INV-' . uniqid(),
        'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'payment_terms' => 'Net 30',
        'currency' => 'IDR',
        'subtotal' => '1000.00',
        'tax_amount' => '110.00',
        'discount_amount' => '0.00',
        'grand_total' => '1110.00',
        'exchange_rate' => '1.000000',
        'amount_paid' => '0.00',
        'amount_due' => '1110.00',
        'status' => 'confirmed',
        ...$overrides,
    ]);
}

/**
 * @param  array<string, mixed>  $overrides
 */
function vendorPortalPayment(array $world, array $overrides = []): ApPayment
{
    return ApPayment::query()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['coa']['fiscal_year']->id,
        'payment_date' => now()->toDateString(),
        'payment_method' => 'bank_transfer',
        'bank_account_id' => $world['coa']['bank']->id,
        'currency' => 'IDR',
        'total_amount' => '500.00',
        'exchange_rate' => '1.000000',
        'base_amount' => '500.00',
        'total_allocated' => '500.00',
        'total_unallocated' => '0.00',
        'reference' => 'TRF-' . uniqid(),
        'status' => 'confirmed',
        'created_by' => null,
        ...$overrides,
    ]);
}

/**
 * Menjalankan alur chunk upload portal vendor sampai `completed` dan mengembalikan token unggah.
 */
function vendorPortalUpload(string $token, ?string $content = null, string $fileName = 'tagihan-vendor.pdf'): string
{
    $content ??= '%PDF-1.4' . str_repeat('0', (1024 * 1024) - 8);

    $uploadId = postJson('/api/portal/v1/vendor/uploads', [
        'purpose' => SubmitVendorBillAction::ATTACHMENT_PURPOSE,
        'file_name' => $fileName,
        'file_size' => strlen($content),
    ], vendorPortalHeaders($token))->assertCreated()->json('data.upload_id');

    $chunkSize = (int) config('uploads.chunk_size');

    foreach (str_split($content, $chunkSize) as $index => $chunk) {
        test()->call(
            'PUT',
            "/api/portal/v1/vendor/uploads/{$uploadId}/chunks/{$index}",
            [],
            [],
            ['chunk' => UploadedFile::fake()->createWithContent('chunk', $chunk)],
            ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json'],
        )->assertOk();
    }

    postJson("/api/portal/v1/vendor/uploads/{$uploadId}/complete", [], vendorPortalHeaders($token))->assertOk();

    return $uploadId;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function vendorPortalBillPayload(PurchaseOrder $purchaseOrder, string $uploadId, array $overrides = []): array
{
    $item = $purchaseOrder->items()->firstOrFail();

    return [
        'purchase_order_id' => $purchaseOrder->id,
        'supplier_invoice_number' => 'VINV-' . uniqid(),
        'supplier_invoice_date' => now()->toDateString(),
        'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'payment_terms' => 'Net 30',
        'notes' => 'Tagihan vendor melalui portal',
        'attachment_upload_id' => $uploadId,
        'items' => [
            [
                'purchase_order_item_id' => $item->id,
                'quantity' => (string) $item->quantity,
                'unit_price' => (string) $item->unit_price,
                'discount_percent' => (string) $item->discount_percent,
                'tax_percent' => (string) $item->tax_percent,
                'description' => 'Barang sesuai PO',
            ],
        ],
        ...$overrides,
    ];
}

/**
 * Aturan PPN masukan PMK 131/2024 (12% x 11/12 = 11% efektif) untuk perusahaan world.
 *
 * @param  array{company: Company, coa: array<string, mixed>}  $world
 * @param  array<string, mixed>  $overrides
 */
function vendorPortalInputTaxRule(array $world, array $overrides = []): TaxRule
{
    $group = TaxGroup::factory()->create([
        'company_id' => $world['company']->id,
        'is_active' => true,
    ]);

    $inputVat = Account::query()
        ->where('coa_version_id', $world['coa']['coa_version']->id)
        ->where('code', '11400')
        ->first();

    if ($inputVat === null) {
        $inputVat = Account::query()->create([
            'coa_version_id' => $world['coa']['coa_version']->id,
            'code' => '11400',
            'name' => 'PPN Masukan',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => false,
        ]);
    }

    return TaxRule::factory()->create(array_merge([
        'company_id' => $world['company']->id,
        'tax_group_id' => $group->id,
        'code' => 'PPN-IN-12-NL',
        'name' => 'PPN Masukan 12% DPP Nilai Lain',
        'tax_type' => 'ppn_input',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $inputVat->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ], $overrides));
}

/**
 * PO 10 x 100.000 dengan snapshot pajak PMK 131/2024 pada barisnya.
 *
 * @param  array<string, mixed>  $world
 * @param  array<string, mixed>  $ruleOverrides
 * @return array{0: PurchaseOrder, 1: PurchaseOrderItem, 2: TaxRule}
 */
function vendorPortalTaxedPurchaseOrder(array $world, array $ruleOverrides = []): array
{
    $rule = vendorPortalInputTaxRule($world, $ruleOverrides);
    $purchaseOrder = vendorPortalPurchaseOrder($world, [
        'subtotal' => '1000000.00',
        'tax_amount' => '110000.00',
        'discount_amount' => '0.00',
        'grand_total' => '1110000.00',
    ], [
        'quantity' => '10.00',
        'unit_price' => '100000.00',
        'discount_percent' => '0.00',
        'tax_percent' => '12.00',
        'tax_rule_id' => $rule->id,
        'dpp_multiplier_snapshot' => '0.91666667',
        'dpp_amount' => '916666.67',
        'tax_amount' => '110000.00',
        'line_total' => '1110000.00',
    ]);

    return [$purchaseOrder, $purchaseOrder->items()->firstOrFail(), $rule];
}

beforeEach(function (): void {
    config()->set('uploads.disk', 'local');
    config()->set('uploads.chunks_disk', 'local');
    Storage::fake('local');
});

test('ringkasan portal vendor memakai BCMath dan hanya menghitung dokumen yang terlihat', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);

    vendorPortalPurchaseOrder($world);
    vendorPortalPurchaseOrder($world);
    vendorPortalPurchaseOrder($world, ['status' => 'fully_received']);
    vendorPortalPurchaseOrder($world, ['status' => 'draft']);

    vendorPortalBill($world, ['status' => 'confirmed', 'amount_due' => '1110.00']);
    vendorPortalBill($world, ['status' => 'paid', 'amount_due' => '0.00', 'amount_paid' => '1110.00']);
    vendorPortalPayment($world, ['total_amount' => '500.00']);
    vendorPortalPayment($world, ['total_amount' => '999.00', 'status' => 'draft']);
    SupplierBill::query()->create([
        'company_id' => $world['company']->id,
        'supplier_id' => $world['supplier']->id,
        'branch_id' => $world['branch']->id,
        'fiscal_year_id' => $world['coa']['fiscal_year']->id,
        'bill_date' => now()->toDateString(),
        'due_date' => now()->addDays(30)->toDateString(),
        'currency' => 'IDR',
        'subtotal' => '0.00',
        'tax_amount' => '0.00',
        'discount_amount' => '0.00',
        'grand_total' => '0.00',
        'amount_paid' => '0.00',
        'amount_due' => '0.00',
        'status' => 'draft',
        'portal_account_id' => $world['account']->id,
    ]);

    getJson('/api/portal/v1/vendor/summary', vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.open_purchase_orders_count', 2)
        ->assertJsonPath('data.submitted_bills_count', 1)
        ->assertJsonPath('data.pending_payment_amount', '1110.00')
        ->assertJsonPath('data.paid_amount_ytd', '500.00');
});

test('vendor dapat mengonfirmasi PO terbuka dan konfirmasi ulang idempoten', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    getJson('/api/portal/v1/vendor/purchase-orders', vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $purchaseOrder->ulid)
        ->assertJsonPath('data.0.items_count', 1);

    getJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrder->ulid}", vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.ulid', $purchaseOrder->ulid)
        ->assertJsonPath('data.items.0.id', $purchaseOrder->items()->first()->id);

    postJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrder->ulid}/acknowledge", [], vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.ulid', $purchaseOrder->ulid)
        ->assertJsonPath('data.supplier_acknowledged_at', fn ($value): bool => is_string($value) && $value !== '');

    $acknowledgedAt = $purchaseOrder->refresh()->supplier_acknowledged_at;

    expect($acknowledgedAt)->not->toBeNull()
        ->and($purchaseOrder->supplier_acknowledged_by_portal_account_id)->toBe($world['account']->id);

    postJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrder->ulid}/acknowledge", [], vendorPortalHeaders($token))
        ->assertOk();

    expect($purchaseOrder->refresh()->supplier_acknowledged_at->equalTo($acknowledgedAt))->toBeTrue();
});

test('PO yang sudah selesai tidak dapat dikonfirmasi vendor', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world, ['status' => 'fully_received']);

    postJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrder->ulid}/acknowledge", [], vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('purchase_order');
});

test('alur chunk upload 1 MB lalu pengajuan tagihan draft tanpa jurnal GL', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    $uploadId = vendorPortalUpload($token);

    $upload = ChunkedUpload::query()->findOrFail($uploadId);

    expect($upload->portal_account_id)->toBe($world['account']->id)
        ->and($upload->company_id)->toBe($world['company']->id)
        ->and($upload->user_id)->toBeNull()
        ->and($upload->status)->toBe(ChunkedUpload::STATUS_COMPLETED)
        ->and($upload->received_chunks)->toBe(1);

    $response = postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, $uploadId),
        vendorPortalHeaders($token),
    )->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.bill_number', fn ($value): bool => is_string($value) && preg_match('/^BILL-\d{4}-\d{6}$/', $value) === 1)
        ->assertJsonPath('data.purchase_order.ulid', $purchaseOrder->ulid)
        ->assertJsonPath('data.submitted_via_portal', true)
        ->assertJsonPath('data.subtotal', '10000.00')
        ->assertJsonPath('data.tax_amount', '1100.00')
        ->assertJsonPath('data.grand_total', '11100.00')
        ->assertJsonPath('data.attachment_original_name', 'tagihan-vendor.pdf');

    $bill = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    expect($bill->status)->toBe('draft')
        ->and($bill->bill_number)->toMatch('/^BILL-\d{4}-\d{6}$/')
        // PSAK 10: snapshot kurs & base_* wajib terisi pada `bill_date` (bukan null).
        ->and((string) $bill->exchange_rate)->toBe('1.000000')
        ->and((string) $bill->base_subtotal)->toBe('10000.00')
        ->and((string) $bill->base_tax_amount)->toBe('1100.00')
        ->and((string) $bill->base_grand_total)->toBe('11100.00')
        ->and($bill->journal_entry_id)->toBeNull()
        ->and($bill->portal_account_id)->toBe($world['account']->id)
        ->and($bill->purchase_order_id)->toBe($purchaseOrder->id)
        ->and($bill->attachment_path)->toStartWith('portal/supplier-bills/')
        ->and($bill->items()->count())->toBe(1)
        ->and($bill->items()->first()->purchase_order_item_id)->toBe($purchaseOrder->items()->first()->id)
        ->and($bill->items()->first()->account_id)->toBe($world['coa']['inventory']->id);

    Storage::disk(ExportStorage::privateDiskName())->assertExists($bill->attachment_path);

    $upload->refresh();

    expect($upload->status)->toBe(ChunkedUpload::STATUS_USED)
        ->and($upload->used_at)->not->toBeNull();

    expect(JournalEntry::query()->where('source_type', SupplierBill::class)->where('source_id', $bill->id)->exists())->toBeFalse();
});

test('pengajuan tagihan vendor penuh mewarisi snapshot aturan pajak PMK 131/2024 dari PO', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    [$purchaseOrder, $purchaseOrderItem, $rule] = vendorPortalTaxedPurchaseOrder($world);

    // Mutasi aturan hidup setelah PO dibuat: tagihan wajib memakai multiplier snapshot PO (11/12).
    $rule->update(['dpp_multiplier' => '1.00000000']);

    $response = postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token)),
        vendorPortalHeaders($token),
    )->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00');

    $bill = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $item = $bill->items()->firstOrFail();

    expect($item->purchase_order_item_id)->toBe($purchaseOrderItem->id)
        ->and($item->tax_rule_id)->toBe($rule->id)
        ->and((string) $item->tax_percent)->toBe('12.00')
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $item->dpp_amount)->toBe('916666.67')
        ->and((string) $item->tax_amount)->toBe('110000.00')
        ->and((string) $item->line_total)->toBe('1110000.00')
        ->and((string) $bill->subtotal)->toBe('1000000.00')
        ->and((string) $bill->discount_amount)->toBe('0.00')
        ->and((string) $bill->tax_amount)->toBe('110000.00')
        ->and((string) $bill->grand_total)->toBe('1110000.00')
        // Draf portal menyimpan snapshot di baris; tidak membuat tax_document_lines yatim.
        ->and(TaxDocumentLine::query()
            ->where('taxable_type', SupplierBill::class)
            ->where('taxable_id', $bill->id)
            ->count())->toBe(0);
});

test('pengajuan tagihan vendor parsial menghitung ulang snapshot pajak sesuai kuantitas ditagih', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    [$purchaseOrder, , $rule] = vendorPortalTaxedPurchaseOrder($world);

    $payload = vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token));
    $payload['items'][0]['quantity'] = '3.00';

    $response = postJson('/api/portal/v1/vendor/bills', $payload, vendorPortalHeaders($token))
        ->assertCreated()
        ->assertJsonPath('data.subtotal', '300000.00')
        ->assertJsonPath('data.tax_amount', '33000.00')
        ->assertJsonPath('data.grand_total', '333000.00');

    $bill = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $item = $bill->items()->firstOrFail();

    expect($item->tax_rule_id)->toBe($rule->id)
        ->and((string) $item->quantity)->toBe('3.00')
        ->and((string) $item->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $item->dpp_amount)->toBe('275000.00')
        ->and((string) $item->tax_amount)->toBe('33000.00')
        ->and((string) $item->line_total)->toBe('333000.00')
        ->and((string) $bill->subtotal)->toBe('300000.00')
        ->and((string) $bill->tax_amount)->toBe('33000.00')
        ->and((string) $bill->grand_total)->toBe('333000.00');
});

test('pengajuan tagihan vendor untuk baris PO lama tanpa tax_rule_id tetap memakai perilaku manual', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    $response = postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token)),
        vendorPortalHeaders($token),
    )->assertCreated()
        ->assertJsonPath('data.subtotal', '10000.00')
        ->assertJsonPath('data.tax_amount', '1100.00')
        ->assertJsonPath('data.grand_total', '11100.00');

    $bill = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $item = $bill->items()->firstOrFail();

    expect($item->tax_rule_id)->toBeNull()
        ->and($item->dpp_multiplier_snapshot)->toBeNull()
        ->and($item->dpp_amount)->toBeNull()
        ->and($item->tax_amount)->toBeNull()
        ->and((string) $item->tax_percent)->toBe('11.00')
        ->and((string) $item->line_total)->toBe('11100.00');
});

test('tagihan vendor menolak PO draft, kuantitas melebihi PO, dan harga melebihi PO', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);
    $uploadId = vendorPortalUpload($token);

    $draftPurchaseOrder = vendorPortalPurchaseOrder($world, ['status' => 'draft']);

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($draftPurchaseOrder, $uploadId),
        vendorPortalHeaders($token),
    )->assertStatus(422)->assertJsonValidationErrors('purchase_order_id');

    $exceededQuantity = vendorPortalBillPayload($purchaseOrder, $uploadId);
    $exceededQuantity['items'][0]['quantity'] = '11.00';

    postJson('/api/portal/v1/vendor/bills', $exceededQuantity, vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.quantity');

    $exceededPrice = vendorPortalBillPayload($purchaseOrder, $uploadId);
    $exceededPrice['items'][0]['unit_price'] = '1000.01';

    postJson('/api/portal/v1/vendor/bills', $exceededPrice, vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.unit_price');

    $withoutAttachment = vendorPortalBillPayload($purchaseOrder, $uploadId);
    unset($withoutAttachment['attachment_upload_id']);

    postJson('/api/portal/v1/vendor/bills', $withoutAttachment, vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('attachment_upload_id');
});

test('kuantitas kumulatif lintas tagihan tidak boleh melebihi kuantitas PO', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token)),
        vendorPortalHeaders($token),
    )->assertCreated();

    $secondBill = vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token));
    $secondBill['items'][0]['quantity'] = '1.00';

    postJson('/api/portal/v1/vendor/bills', $secondBill, vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.quantity');
});

test('nomor faktur pemasok duplikat ditolak', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    $invoiceNumber = 'VINV-DUPLICATE-' . uniqid();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token), ['supplier_invoice_number' => $invoiceNumber]),
        vendorPortalHeaders($token),
    )->assertCreated();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token), ['supplier_invoice_number' => $invoiceNumber]),
        vendorPortalHeaders($token),
    )->assertStatus(422)->assertJsonValidationErrors('supplier_invoice_number');
});

test('daftar tagihan menyembunyikan draft internal tetapi menampilkan draft portal sendiri', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    $internalDraft = vendorPortalBill($world, ['status' => 'draft', 'portal_account_id' => null]);
    $portalDraft = vendorPortalBill($world, ['status' => 'draft', 'portal_account_id' => $world['account']->id]);
    $confirmed = vendorPortalBill($world, ['status' => 'confirmed']);

    getJson('/api/portal/v1/vendor/bills', vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.ulid', fn ($value): bool => in_array($value, [$portalDraft->ulid, $confirmed->ulid], true));

    getJson("/api/portal/v1/vendor/bills/{$internalDraft->ulid}", vendorPortalHeaders($token))->assertNotFound();
    getJson("/api/portal/v1/vendor/bills/{$portalDraft->ulid}", vendorPortalHeaders($token))->assertOk();
    getJson("/api/portal/v1/vendor/bills/{$confirmed->ulid}", vendorPortalHeaders($token))->assertOk();

    expect($purchaseOrder->ulid)->not->toBeNull();
});

test('pembayaran AP tercakup dan draft internal tidak terlihat', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);

    $bill = vendorPortalBill($world, ['status' => 'confirmed']);
    $payment = vendorPortalPayment($world, ['status' => 'confirmed']);
    $draftPayment = vendorPortalPayment($world, ['status' => 'draft']);

    ApPaymentAllocation::query()->create([
        'ap_payment_id' => $payment->id,
        'supplier_bill_id' => $bill->id,
        'allocated_amount' => '500.00',
    ]);

    getJson('/api/portal/v1/vendor/payments', vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $payment->ulid)
        ->assertJsonPath('data.0.allocations.0.bill_ulid', $bill->ulid);

    getJson("/api/portal/v1/vendor/payments/{$payment->ulid}", vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.allocations.0.allocated_amount', '500.00');

    getJson("/api/portal/v1/vendor/payments/{$draftPayment->ulid}", vendorPortalHeaders($token))->assertNotFound();
});

test('anti-IDOR satu perusahaan: resource dan token unggah supplier lain tidak dapat dipakai', function (): void {
    $worldA = vendorPortalWorld('A');
    $worldB = vendorPortalWorld('B', $worldA['company'], $worldA['branch']);

    $tokenA = vendorPortalLogin($worldA);
    $tokenB = vendorPortalLogin($worldB);

    $purchaseOrderB = vendorPortalPurchaseOrder($worldB);
    $billB = vendorPortalBill($worldB);
    $paymentB = vendorPortalPayment($worldB);
    $uploadA = vendorPortalUpload($tokenA);

    getJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrderB->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();
    postJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrderB->ulid}/acknowledge", [], vendorPortalHeaders($tokenA))->assertNotFound();
    getJson("/api/portal/v1/vendor/bills/{$billB->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();
    getJson("/api/portal/v1/vendor/payments/{$paymentB->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrderB, vendorPortalUpload($tokenA)),
        vendorPortalHeaders($tokenA),
    )->assertNotFound();

    // Guard Sanctum menyimpan user antar-request dalam satu tes; lupakan agar token B benar-benar dipakai.
    $this->app['auth']->forgetGuards();

    $hijackChunk = test()->call(
        'PUT',
        "/api/portal/v1/vendor/uploads/{$uploadA}/chunks/0",
        [],
        [],
        ['chunk' => UploadedFile::fake()->createWithContent('chunk', 'x')],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $tokenB, 'HTTP_ACCEPT' => 'application/json'],
    );

    $hijackChunk->assertNotFound();

    postJson("/api/portal/v1/vendor/uploads/{$uploadA}/complete", [], vendorPortalHeaders($tokenB))->assertNotFound();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrderB, $uploadA),
        vendorPortalHeaders($tokenB),
    )->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
});

test('anti-IDOR lintas perusahaan: seluruh resource supplier lain 404', function (): void {
    $worldA = vendorPortalWorld('A');
    $worldC = vendorPortalWorld('C');

    $tokenA = vendorPortalLogin($worldA);

    $purchaseOrderC = vendorPortalPurchaseOrder($worldC);
    $billC = vendorPortalBill($worldC);
    $paymentC = vendorPortalPayment($worldC);

    getJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrderC->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();
    postJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrderC->ulid}/acknowledge", [], vendorPortalHeaders($tokenA))->assertNotFound();
    getJson("/api/portal/v1/vendor/bills/{$billC->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();
    getJson("/api/portal/v1/vendor/payments/{$paymentC->ulid}", vendorPortalHeaders($tokenA))->assertNotFound();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrderC, vendorPortalUpload($tokenA)),
        vendorPortalHeaders($tokenA),
    )->assertNotFound();
});

test('URL numerik tidak pernah dipakai untuk resource portal', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);
    $bill = vendorPortalBill($world);
    $payment = vendorPortalPayment($world);

    getJson("/api/portal/v1/vendor/purchase-orders/{$purchaseOrder->id}", vendorPortalHeaders($token))->assertNotFound();
    getJson("/api/portal/v1/vendor/bills/{$bill->id}", vendorPortalHeaders($token))->assertNotFound();
    getJson("/api/portal/v1/vendor/payments/{$payment->id}", vendorPortalHeaders($token))->assertNotFound();
});

test('token customer dan staf internal ditolak 403 di endpoint vendor', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);

    $customer = Customer::factory()->create([
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
    ]);

    $customerAccount = PortalAccount::query()->create([
        'company_id' => $world['company']->id,
        'portal_type' => PortalAccount::TYPE_CUSTOMER,
        'customer_id' => $customer->id,
        'name' => 'Pelanggan Portal',
        'email' => 'customer-' . uniqid() . '@example.com',
        'password' => 'password',
        'is_active' => true,
    ]);

    $customerToken = vendorPortalLogin(['company' => $world['company'], 'account' => $customerAccount]);

    getJson('/api/portal/v1/vendor/summary', vendorPortalHeaders($customerToken))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.type_mismatch');

    $this->app['auth']->forgetGuards();

    $staff = User::factory()->create();
    Sanctum::actingAs($staff, ['*']);

    getJson('/api/portal/v1/vendor/summary')
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.external_account_required');

    $this->app['auth']->forgetGuards();

    $pat = $staff->createToken('internal', ['*']);

    getJson('/api/portal/v1/vendor/summary', vendorPortalHeaders($pat->plainTextToken))
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'portal.external_account_required');

    expect($token)->not->toBe('');
});

test('purpose unggahan selain lampiran tagihan vendor ditolak', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);

    postJson('/api/portal/v1/vendor/uploads', [
        'purpose' => 'company_logo',
        'file_name' => 'logo.svg',
        'file_size' => 100,
    ], vendorPortalHeaders($token))->assertStatus(422)->assertJsonValidationErrors('purpose');

    postJson('/api/portal/v1/vendor/uploads', [
        'purpose' => SubmitVendorBillAction::ATTACHMENT_PURPOSE,
        'file_name' => 'tagihan.exe',
        'file_size' => 100,
    ], vendorPortalHeaders($token))->assertStatus(422)->assertJsonValidationErrors('file_name');
});

test('staf AP yang menyunting dan mengonfirmasi tagihan vendor mempertahankan tautan baris PO', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);
    $purchaseOrderItem = $purchaseOrder->items()->firstOrFail();

    $response = postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token)),
        vendorPortalHeaders($token),
    )->assertCreated();

    $bill = SupplierBill::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
    $billItem = $bill->items()->firstOrFail();

    // Tagihan PO berstok wajib punya GR confirmed agar lolos 3-way match saat dikonfirmasi.
    $goodsReceipt = GoodsReceipt::factory()->create([
        'purchase_order_id' => $purchaseOrder->id,
        'warehouse_id' => $world['warehouse']->id,
        'gr_number' => 'GR-VPORTAL-' . uniqid(),
        'receipt_date' => now()->toDateString(),
        'status' => 'confirmed',
        'confirmed_by' => null,
        'confirmed_at' => now(),
    ]);
    GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $goodsReceipt->id,
        'purchase_order_item_id' => $purchaseOrderItem->id,
        'product_id' => $purchaseOrderItem->product_id,
        'unit_id' => $purchaseOrderItem->unit_id,
        'quantity_received' => '10',
        'quantity_accepted' => '10',
        'quantity_rejected' => 0,
        'unit_price' => '1000',
    ]);

    // Akun kontrol AP untuk posting jurnal saat konfirmasi.
    Account::query()->create([
        'coa_version_id' => $world['coa']['coa_version']->id,
        'code' => '21100',
        'name' => 'Accounts Payable',
        'type' => 'liability',
        'sub_type' => 'current_liability',
        'normal_balance' => 'credit',
        'level' => 1,
        'is_active' => true,
        'is_cash_flow' => false,
    ]);

    $staff = createTestUserWithPermissions(['supplier_bill', 'supplier_bill.edit']);

    // Perusahaan aktif staf = perusahaan tagihan (bukan perusahaan default hasil migrasi).
    Employment::factory()->create([
        'employee_id' => $staff->employee->id,
        'company_id' => $world['company']->id,
        'branch_id' => $world['branch']->id,
        'is_current' => true,
    ]);

    $this->app['auth']->forgetGuards();
    Sanctum::actingAs($staff, ['*']);

    $itemPayload = [
        'product_id' => $billItem->product_id,
        'account_id' => $billItem->account_id,
        'description' => $billItem->description,
        'quantity' => (string) $billItem->quantity,
        'unit_price' => (string) $billItem->unit_price,
        'discount_percent' => (string) $billItem->discount_percent,
        'tax_percent' => (string) $billItem->tax_percent,
    ];

    // Baris PO dari PO lain ditolak: tautan tidak boleh lintas dokumen.
    $otherPurchaseOrder = vendorPortalPurchaseOrder($world);

    putJson("/api/supplier-bills/{$bill->ulid}", [
        'items' => [[
            ...$itemPayload,
            'purchase_order_item_id' => $otherPurchaseOrder->items()->firstOrFail()->id,
        ]],
    ])->assertStatus(422)->assertJsonValidationErrors('items.0.purchase_order_item_id');

    // Staf AP menyunting items: tautan baris PO wajib ikut tersimpan (bukan null).
    putJson("/api/supplier-bills/{$bill->ulid}", [
        'items' => [[
            ...$itemPayload,
            'purchase_order_item_id' => $purchaseOrderItem->id,
        ]],
    ])->assertOk()->assertJsonPath('data.items.0.purchase_order_item_id', $purchaseOrderItem->id);

    putJson("/api/supplier-bills/{$bill->ulid}", ['status' => 'confirmed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed');

    expect($bill->refresh()->items()->firstOrFail()->purchase_order_item_id)->toBe($purchaseOrderItem->id);

    // Kembali ke sesi vendor: sisa kuantitas PO tetap terpakai, tagih ganda ditolak.
    $this->app['auth']->forgetGuards();

    $secondBill = vendorPortalBillPayload($purchaseOrder, vendorPortalUpload($token));
    $secondBill['items'][0]['quantity'] = '1.00';

    postJson('/api/portal/v1/vendor/bills', $secondBill, vendorPortalHeaders($token))
        ->assertStatus(422)
        ->assertJsonValidationErrors('items.0.quantity');
});

test('PO closed tidak dapat ditagih dan pembayaran belum diposting tidak pernah terlihat', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);

    $closedPurchaseOrder = vendorPortalPurchaseOrder($world, ['status' => 'closed']);

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($closedPurchaseOrder, vendorPortalUpload($token)),
        vendorPortalHeaders($token),
    )->assertStatus(422)->assertJsonValidationErrors('purchase_order_id');

    $pendingPayment = vendorPortalPayment($world, ['status' => 'pending_approval']);
    $cancelledPayment = vendorPortalPayment($world, ['status' => 'cancelled']);

    getJson('/api/portal/v1/vendor/payments', vendorPortalHeaders($token))
        ->assertOk()
        ->assertJsonCount(0, 'data');

    getJson("/api/portal/v1/vendor/payments/{$pendingPayment->ulid}", vendorPortalHeaders($token))->assertNotFound();
    getJson("/api/portal/v1/vendor/payments/{$cancelledPayment->ulid}", vendorPortalHeaders($token))->assertNotFound();
});

test('unggahan chunk milik staf internal tidak dapat dipakai akun portal vendor', function (): void {
    $world = vendorPortalWorld();
    $token = vendorPortalLogin($world);
    $purchaseOrder = vendorPortalPurchaseOrder($world);

    $staff = User::factory()->create();
    $content = '%PDF-1.4' . str_repeat('0', 1024);

    $staffUpload = ChunkedUpload::query()->create([
        'user_id' => $staff->id,
        'portal_account_id' => null,
        'company_id' => null,
        'purpose' => SubmitVendorBillAction::ATTACHMENT_PURPOSE,
        'original_name' => 'internal.pdf',
        'total_size' => strlen($content),
        'total_chunks' => 1,
        'received_chunks' => 1,
        'status' => ChunkedUpload::STATUS_COMPLETED,
        'stored_path' => 'chunks/internal.pdf',
        'expires_at' => now()->addHours(24),
    ]);

    test()->call(
        'PUT',
        "/api/portal/v1/vendor/uploads/{$staffUpload->id}/chunks/0",
        [],
        [],
        ['chunk' => UploadedFile::fake()->createWithContent('chunk', $content)],
        ['HTTP_AUTHORIZATION' => 'Bearer ' . $token, 'HTTP_ACCEPT' => 'application/json'],
    )->assertNotFound();

    postJson("/api/portal/v1/vendor/uploads/{$staffUpload->id}/complete", [], vendorPortalHeaders($token))
        ->assertNotFound();

    postJson(
        '/api/portal/v1/vendor/bills',
        vendorPortalBillPayload($purchaseOrder, $staffUpload->id),
        vendorPortalHeaders($token),
    )->assertStatus(422)->assertJsonValidationErrors('attachment_upload_id');
});
