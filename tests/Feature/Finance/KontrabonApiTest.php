<?php

use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\Kontrabon;
use App\Models\KontrabonItem;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\deleteJson;
use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;

uses(RefreshDatabase::class)->group('kontrabon');

/**
 * @return array{company: Company, branch: Branch, customer: Customer, supplier: Supplier, fiscalYear: FiscalYear}
 */
function kontrabonTestWorld(?Company $company = null): array
{
    $company ??= Company::factory()->create([
        'name' => 'PT Kontrabon Nusantara',
        'is_default' => true,
    ]);
    $branch = Branch::factory()->create([
        'company_id' => $company->id,
        'name' => 'Cabang Jakarta',
    ]);
    $customer = Customer::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pelanggan Distribusi',
    ]);
    $supplier = Supplier::factory()->create([
        'branch_id' => $branch->id,
        'name' => 'Pemasok Distribusi',
    ]);
    $fiscalYear = FiscalYear::factory()->create();

    return [
        'company' => $company,
        'branch' => $branch,
        'customer' => $customer,
        'supplier' => $supplier,
        'fiscalYear' => $fiscalYear,
    ];
}

/**
 * @param  list<string>  $extraPermissions
 */
function kontrabonTestUser(Branch $branch, array $extraPermissions = []): User
{
    return CreatesBranchScopedUser::make(
        $branch->id,
        ['kontrabon'],
        ['kontrabon.create', 'kontrabon.edit', 'kontrabon.delete', 'kontrabon.acknowledge', ...$extraPermissions],
    );
}

/**
 * @param  array<string, mixed>  $overrides
 */
function kontrabonTestInvoice(
    Branch $branch,
    Customer $customer,
    FiscalYear $fiscalYear,
    array $overrides = [],
): CustomerInvoice {
    return CustomerInvoice::factory()->sent()->create(array_merge([
        'invoice_number' => 'INV-KTR-' . strtoupper(uniqid()),
        'customer_id' => $customer->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'invoice_date' => '2026-01-05',
        'due_date' => '2026-01-31',
        'status' => 'sent',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 100000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 100000,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 100000,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $overrides
 */
function kontrabonTestBill(
    Branch $branch,
    Supplier $supplier,
    FiscalYear $fiscalYear,
    array $overrides = [],
): SupplierBill {
    return SupplierBill::factory()->confirmed()->create(array_merge([
        'bill_number' => 'BILL-KTR-' . strtoupper(uniqid()),
        'supplier_id' => $supplier->id,
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fiscalYear->id,
        'bill_date' => '2026-01-05',
        'due_date' => '2026-01-31',
        'status' => 'confirmed',
        'currency' => 'IDR',
        'exchange_rate' => 1,
        'subtotal' => 200000,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 200000,
        'amount_paid' => 0,
        'withholding_tax_amount' => 0,
        'amount_due' => 200000,
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $payload
 */
function kontrabonTestCreateReceivable(Branch $branch, Customer $customer, CustomerInvoice $invoice, array $payload = []): Kontrabon
{
    $response = postJson('/api/kontrabons', array_merge([
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $branch->id,
        'customer_id' => $customer->id,
        'items' => [
            ['customer_invoice_id' => $invoice->id],
        ],
        'notes' => 'Kontrabon penagihan triwulanan',
    ], $payload))->assertCreated();

    return Kontrabon::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
}

/**
 * @param  array<string, mixed>  $payload
 */
function kontrabonTestCreatePayable(Branch $branch, Supplier $supplier, SupplierBill $bill, array $payload = []): Kontrabon
{
    $response = postJson('/api/kontrabons', array_merge([
        'type' => Kontrabon::TYPE_PAYABLE,
        'branch_id' => $branch->id,
        'supplier_id' => $supplier->id,
        'items' => [
            ['supplier_bill_id' => $bill->id],
        ],
        'notes' => 'Kontrabon pembayaran pemasok',
    ], $payload))->assertCreated();

    return Kontrabon::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();
}

/**
 * @return array<string, mixed>
 */
function kontrabonTestAcknowledgePayload(array $overrides = []): array
{
    return array_merge([
        'receipt_date' => '2026-02-05',
        'agreed_due_date' => '2026-03-15',
        'recipient_name' => 'Siti Rahmawati',
        'reference_number' => 'BAST-KTR-001',
        'notes' => 'Disetujui bersama',
    ], $overrides);
}

test('AR flow: create, acknowledge, and cancel shift due date with zero GL posting', function () {
    $world = kontrabonTestWorld();
    $invoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear'], [
        'currency' => 'USD',
        'exchange_rate' => '15500.000000',
        'grand_total' => 100,
        'amount_due' => 100,
        'subtotal' => 100,
    ]);
    Sanctum::actingAs(kontrabonTestUser($world['branch']));

    $baselineJournalCount = JournalEntry::count();

    $response = postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $world['branch']->id,
        'customer_id' => $world['customer']->id,
        'items' => [
            ['customer_invoice_id' => $invoice->id],
        ],
        'notes' => 'Kontrabon penagihan triwulanan',
    ])->assertCreated()
        ->assertJsonPath('data.type', Kontrabon::TYPE_RECEIVABLE)
        ->assertJsonPath('data.status', Kontrabon::STATUS_DRAFT)
        ->assertJsonPath('data.items_count', 1)
        ->assertJsonPath('data.items.0.customer_invoice_id', $invoice->id);

    $kontrabon = Kontrabon::query()->where('ulid', $response->json('data.ulid'))->firstOrFail();

    expect($kontrabon->ulid)->toHaveLength(26)
        ->and($kontrabon->company_id)->toBe($world['company']->id)
        ->and($kontrabon->branch_id)->toBe($world['branch']->id)
        ->and(JournalEntry::count())->toBe($baselineJournalCount);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk()
        ->assertJsonPath('data.status', Kontrabon::STATUS_ACKNOWLEDGED)
        ->assertJsonPath('data.receipt_date', '2026-02-05')
        ->assertJsonPath('data.agreed_due_date', '2026-03-15')
        ->assertJsonPath('data.recipient_name', 'Siti Rahmawati')
        ->assertJsonPath('data.reference_number', 'BAST-KTR-001')
        ->assertJsonPath('data.items.0.due_date', '2026-03-15')
        ->assertJsonPath('data.items.0.original_due_date', '2026-01-31')
        ->assertJsonPath('data.items.0.exchange_rate', '15500.000000');

    $invoice->refresh();

    expect($invoice->original_due_date?->toDateString())->toBe('2026-01-31')
        ->and($invoice->due_date->toDateString())->toBe('2026-03-15')
        ->and($invoice->active_kontrabon_id)->toBe($kontrabon->id)
        ->and((string) $invoice->exchange_rate)->toBe('15500.000000')
        ->and(JournalEntry::count())->toBe($baselineJournalCount);

    postJson("/api/kontrabons/{$kontrabon->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', Kontrabon::STATUS_CANCELLED);

    $invoice->refresh();

    expect($invoice->due_date->toDateString())->toBe('2026-01-31')
        ->and($invoice->active_kontrabon_id)->toBeNull()
        ->and((string) $invoice->exchange_rate)->toBe('15500.000000')
        ->and(JournalEntry::count())->toBe($baselineJournalCount);
});

test('AP flow: create, acknowledge, and cancel shift due date with zero GL posting', function () {
    $world = kontrabonTestWorld();
    $bill = kontrabonTestBill($world['branch'], $world['supplier'], $world['fiscalYear'], [
        'currency' => 'USD',
        'exchange_rate' => '16000.000000',
        'grand_total' => 200,
        'amount_due' => 200,
        'subtotal' => 200,
    ]);
    Sanctum::actingAs(kontrabonTestUser($world['branch']));

    $baselineJournalCount = JournalEntry::count();
    $kontrabon = kontrabonTestCreatePayable($world['branch'], $world['supplier'], $bill);

    expect($kontrabon->status)->toBe(Kontrabon::STATUS_DRAFT)
        ->and(JournalEntry::count())->toBe($baselineJournalCount);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk()
        ->assertJsonPath('data.status', Kontrabon::STATUS_ACKNOWLEDGED)
        ->assertJsonPath('data.items.0.supplier_bill_id', $bill->id)
        ->assertJsonPath('data.items.0.due_date', '2026-03-15')
        ->assertJsonPath('data.items.0.original_due_date', '2026-01-31')
        ->assertJsonPath('data.items.0.exchange_rate', '16000.000000');

    $bill->refresh();

    expect($bill->original_due_date?->toDateString())->toBe('2026-01-31')
        ->and($bill->due_date->toDateString())->toBe('2026-03-15')
        ->and($bill->active_kontrabon_id)->toBe($kontrabon->id)
        ->and((string) $bill->exchange_rate)->toBe('16000.000000')
        ->and(JournalEntry::count())->toBe($baselineJournalCount);

    postJson("/api/kontrabons/{$kontrabon->ulid}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', Kontrabon::STATUS_CANCELLED);

    $bill->refresh();

    expect($bill->due_date->toDateString())->toBe('2026-01-31')
        ->and($bill->active_kontrabon_id)->toBeNull()
        ->and((string) $bill->exchange_rate)->toBe('16000.000000')
        ->and(JournalEntry::count())->toBe($baselineJournalCount);
});

test('AR aging bucket shifts from overdue to current on agreed due date', function () {
    $world = kontrabonTestWorld();
    $invoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear']);
    Sanctum::actingAs(kontrabonTestUser($world['branch'], ['ar_aging_report']));

    getJson('/api/reports/ar-aging?as_of_date=2026-02-15')
        ->assertOk()
        ->assertJsonPath('data.0.aging_buckets.1_30', '100000.00')
        ->assertJsonPath('data.0.aging_buckets.current', '0.00');

    $kontrabon = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk();

    getJson('/api/reports/ar-aging?as_of_date=2026-02-15')
        ->assertOk()
        ->assertJsonPath('data.0.aging_buckets.current', '100000.00')
        ->assertJsonPath('data.0.aging_buckets.1_30', '0.00');
});

test('AP aging bucket shifts from overdue to current on agreed due date', function () {
    $world = kontrabonTestWorld();
    $bill = kontrabonTestBill($world['branch'], $world['supplier'], $world['fiscalYear']);
    Sanctum::actingAs(kontrabonTestUser($world['branch'], ['ap_aging_report']));

    getJson('/api/reports/ap-aging?as_of_date=2026-02-15')
        ->assertOk()
        ->assertJsonPath('data.0.aging_buckets.days_1_30', '200000.00')
        ->assertJsonPath('data.0.aging_buckets.current', '0.00');

    $kontrabon = kontrabonTestCreatePayable($world['branch'], $world['supplier'], $bill);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk();

    getJson('/api/reports/ap-aging?as_of_date=2026-02-15')
        ->assertOk()
        ->assertJsonPath('data.0.aging_buckets.current', '200000.00')
        ->assertJsonPath('data.0.aging_buckets.days_1_30', '0.00');
});

test('acknowledged kontrabon completes when all linked documents are paid and cannot be cancelled', function () {
    $world = kontrabonTestWorld();
    $invoiceA = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear']);
    $invoiceB = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear'], [
        'invoice_number' => 'INV-KTR-SECOND',
    ]);
    Sanctum::actingAs(kontrabonTestUser($world['branch']));

    $kontrabon = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoiceA, [
        'items' => [
            ['customer_invoice_id' => $invoiceA->id],
            ['customer_invoice_id' => $invoiceB->id],
        ],
    ]);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk();

    // Satu dokumen lunas: belum semua, status tetap acknowledged.
    $invoiceA->update(['status' => 'paid', 'amount_received' => 100000, 'amount_due' => 0]);

    expect($kontrabon->fresh()->status)->toBe(Kontrabon::STATUS_ACKNOWLEDGED);

    // Pembatalan ditolak karena ada dokumen yang sudah diselesaikan setelah pengakuan.
    postJson("/api/kontrabons/{$kontrabon->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.document_settled');

    // Semua dokumen lunas: kontrabon otomatis completed.
    $invoiceB->update(['status' => 'paid', 'amount_received' => 100000, 'amount_due' => 0]);

    $kontrabon->refresh();

    expect($kontrabon->status)->toBe(Kontrabon::STATUS_COMPLETED)
        ->and($kontrabon->completed_at)->not->toBeNull();

    postJson("/api/kontrabons/{$kontrabon->ulid}/cancel")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.document_settled');

    expect($invoiceA->fresh()->due_date->toDateString())->toBe('2026-03-15')
        ->and($invoiceA->fresh()->active_kontrabon_id)->toBe($kontrabon->id);
});

test('acknowledge rejects mixed parties, ineligible documents, and documents locked by another kontrabon', function () {
    $world = kontrabonTestWorld();
    $otherCustomer = Customer::factory()->create(['branch_id' => $world['branch']->id]);
    $invoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear']);
    $paidInvoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear'], [
        'status' => 'paid',
        'amount_received' => 100000,
        'amount_due' => 0,
    ]);
    $otherCustomerInvoice = kontrabonTestInvoice($world['branch'], $otherCustomer, $world['fiscalYear']);

    Sanctum::actingAs(kontrabonTestUser($world['branch']));

    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $world['branch']->id,
        'customer_id' => $world['customer']->id,
        'items' => [['customer_invoice_id' => $paidInvoice->id]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'kontrabon.document_ineligible');

    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $world['branch']->id,
        'customer_id' => $world['customer']->id,
        'items' => [['customer_invoice_id' => $otherCustomerInvoice->id]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'kontrabon.document_ineligible');

    $first = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice);
    $second = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice, [
        'notes' => 'Draft kedua untuk faktur yang sama',
    ]);

    postJson("/api/kontrabons/{$first->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk();

    postJson("/api/kontrabons/{$second->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.document_locked');

    expect($invoice->fresh()->active_kontrabon_id)->toBe($first->id);
});

test('draft-only update/delete, acknowledge lifecycle guards, and ULID-only route binding', function () {
    $world = kontrabonTestWorld();
    $invoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear']);
    $otherInvoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear'], [
        'invoice_number' => 'INV-KTR-UPDATE',
    ]);
    Sanctum::actingAs(kontrabonTestUser($world['branch']));

    $kontrabon = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice);

    putJson("/api/kontrabons/{$kontrabon->ulid}", [
        'notes' => 'Catatan diperbarui',
        'items' => [['customer_invoice_id' => $otherInvoice->id]],
    ])->assertOk()
        ->assertJsonPath('data.notes', 'Catatan diperbarui')
        ->assertJsonPath('data.items.0.customer_invoice_id', $otherInvoice->id);

    expect(KontrabonItem::query()->where('kontrabon_id', $kontrabon->id)->count())->toBe(1);

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertOk();

    putJson("/api/kontrabons/{$kontrabon->ulid}", ['notes' => 'Tidak boleh berubah'])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.not_draft');

    deleteJson("/api/kontrabons/{$kontrabon->ulid}")
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.not_draft');

    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'kontrabon.invalid_status');

    getJson("/api/kontrabons/{$kontrabon->ulid}")
        ->assertOk()
        ->assertJsonPath('data.ulid', $kontrabon->ulid);

    getJson('/api/kontrabons/' . $kontrabon->id)->assertNotFound();
    getJson('/api/kontrabons/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();

    $draft = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice);
    deleteJson("/api/kontrabons/{$draft->ulid}")->assertNoContent();

    expect(Kontrabon::query()->whereKey($draft->id)->exists())->toBeFalse()
        ->and(KontrabonItem::query()->where('kontrabon_id', $draft->id)->exists())->toBeFalse();
});

test('cross-company and cross-branch isolation is enforced on every kontrabon action', function () {
    $worldA = kontrabonTestWorld();
    $companyB = Company::factory()->create(['name' => 'PT Mitra Lintas', 'is_default' => false]);
    $branchB = Branch::factory()->create(['company_id' => $companyB->id, 'name' => 'Cabang Surabaya']);
    $customerB = Customer::factory()->create(['branch_id' => $branchB->id]);
    $supplierB = Supplier::factory()->create(['branch_id' => $branchB->id]);
    $fiscalYearB = FiscalYear::factory()->create();
    $invoiceB = kontrabonTestInvoice($branchB, $customerB, $fiscalYearB);
    $billB = kontrabonTestBill($branchB, $supplierB, $fiscalYearB);

    $branchA2 = Branch::factory()->create([
        'company_id' => $worldA['company']->id,
        'name' => 'Cabang Bandung',
    ]);
    $customerA2 = Customer::factory()->create(['branch_id' => $branchA2->id]);
    $invoiceA2 = kontrabonTestInvoice($branchA2, $customerA2, $worldA['fiscalYear']);

    $invoiceA = kontrabonTestInvoice($worldA['branch'], $worldA['customer'], $worldA['fiscalYear']);
    $userA = kontrabonTestUser($worldA['branch']);
    $userB = kontrabonTestUser($branchB);

    Sanctum::actingAs($userA);
    $kontrabonA = kontrabonTestCreateReceivable($worldA['branch'], $worldA['customer'], $invoiceA);

    // Dokumen perusahaan/cabang lain tidak dapat ditautkan ke kontrabon perusahaan A.
    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $worldA['branch']->id,
        'customer_id' => $worldA['customer']->id,
        'items' => [['customer_invoice_id' => $invoiceB->id]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'kontrabon.document_ineligible');

    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $worldA['branch']->id,
        'customer_id' => $worldA['customer']->id,
        'items' => [['customer_invoice_id' => $invoiceA2->id]],
    ])->assertStatus(422)->assertJsonPath('error_code', 'kontrabon.document_ineligible');

    Sanctum::actingAs($userB);

    getJson('/api/kontrabons')->assertOk()->assertJsonCount(0, 'data');
    getJson("/api/kontrabons/{$kontrabonA->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    putJson("/api/kontrabons/{$kontrabonA->ulid}", ['notes' => 'Upaya lintas perusahaan'])
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    deleteJson("/api/kontrabons/{$kontrabonA->ulid}")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/kontrabons/{$kontrabonA->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');
    postJson("/api/kontrabons/{$kontrabonA->ulid}/cancel")
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'company.scope_forbidden');

    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_PAYABLE,
        'branch_id' => $worldA['branch']->id,
        'supplier_id' => $supplierB->id,
        'items' => [['supplier_bill_id' => $billB->id]],
    ])->assertStatus(403)->assertJsonPath('error_code', 'company.scope_forbidden');

    // Isolasi cabang dalam perusahaan yang sama: cabang lain -> 404.
    $userA2 = kontrabonTestUser($branchA2);
    Sanctum::actingAs($userA2);
    $kontrabonA2 = kontrabonTestCreateReceivable($branchA2, $customerA2, $invoiceA2);

    Sanctum::actingAs($userA);

    getJson('/api/kontrabons')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.ulid', $kontrabonA->ulid);

    getJson("/api/kontrabons/{$kontrabonA2->ulid}")->assertNotFound();
    postJson("/api/kontrabons/{$kontrabonA2->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertNotFound();
});

test('module permissions are required for kontrabon actions', function () {
    $world = kontrabonTestWorld();
    $invoice = kontrabonTestInvoice($world['branch'], $world['customer'], $world['fiscalYear']);
    $noPermission = createTestUserWithPermissions([]);
    $readOnly = CreatesBranchScopedUser::make($world['branch']->id, ['kontrabon']);
    $withEdit = CreatesBranchScopedUser::make(
        $world['branch']->id,
        ['kontrabon', 'kontrabon.create', 'kontrabon.edit'],
    );

    Sanctum::actingAs($noPermission);
    getJson('/api/kontrabons')->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    Sanctum::actingAs($readOnly);
    getJson('/api/kontrabons')->assertOk();
    postJson('/api/kontrabons', [
        'type' => Kontrabon::TYPE_RECEIVABLE,
        'branch_id' => $world['branch']->id,
        'customer_id' => $world['customer']->id,
        'items' => [['customer_invoice_id' => $invoice->id]],
    ])->assertStatus(403)->assertJsonPath('error_code', 'permission.denied');

    Sanctum::actingAs($withEdit);
    $kontrabon = kontrabonTestCreateReceivable($world['branch'], $world['customer'], $invoice);
    postJson("/api/kontrabons/{$kontrabon->ulid}/acknowledge", kontrabonTestAcknowledgePayload())
        ->assertStatus(403)
        ->assertJsonPath('error_code', 'permission.denied');
});
