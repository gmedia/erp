<?php

use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\CustomerInvoices\SendPaymentRemindersAction;
use App\Models\Account;
use App\Models\ApprovalFlow;
use App\Models\ApprovalFlowStep;
use App\Models\Asset;
use App\Models\AssetMaintenance;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Employment;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRfq;
use App\Models\SalesOrder;
use App\Models\Setting;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierReturn;
use App\Models\TaxGroup;
use App\Models\TaxInvoice;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\Warehouse;
use Database\Seeders\CoaSeeder;
use Database\Seeders\PurchasingPipelineSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;

use function Pest\Laravel\getJson;
use function Pest\Laravel\postJson;
use function Pest\Laravel\putJson;
use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('operations');

const W15_ADMIN_PERMISSIONS = [
    'view_all_companies',
    'budget', 'budget.create', 'budget.edit',
    'purchase_request', 'purchase_request.create', 'purchase_request.edit',
    'purchase_rfq', 'purchase_rfq.create', 'purchase_rfq.edit', 'purchase_rfq.award',
    'blanket_agreement', 'blanket_agreement.create', 'blanket_agreement.activate', 'blanket_agreement.release',
    'purchase_order', 'purchase_order.create', 'purchase_order.edit',
    'goods_receipt', 'goods_receipt.create',
    'supplier_bill', 'supplier_bill.create', 'supplier_bill.edit',
    'supplier_return', 'supplier_return.create', 'supplier_return.edit',
    'tax_report', 'tax_report.create', 'tax_report.edit',
    'sales_promotion', 'sales_promotion.create', 'sales_promotion.edit', 'sales_promotion.redeem',
    'sales_order', 'sales_order.create', 'sales_order.edit', 'sales_order.approve',
    'delivery_order', 'delivery_order.create', 'delivery_order.edit', 'delivery_order.dispatch',
    'customer_invoice', 'customer_invoice.create', 'customer_invoice.edit',
    'support_ticket', 'support_ticket.create', 'support_ticket.manage',
    'asset_maintenance_schedule', 'asset_maintenance_schedule.create', 'asset_maintenance_schedule.edit',
    'intercompany_transaction', 'intercompany_transaction.create',
    'stock_monitor',
    'trial_balance_report',
    'income_statement_report',
    'management_performance_measure', 'management_performance_measure.create',
    'journal_entry', 'journal_entry.create',
    'posting_journal', 'posting_journal.edit',
];

function w15Account(CoaVersion $coaVersion, string $code): Account
{
    return Account::query()
        ->where('coa_version_id', $coaVersion->id)
        ->where('code', $code)
        ->sole();
}

/**
 * Saldo bersih (debit dikurangi kredit) per kode akun untuk satu jurnal.
 *
 * @return array<string, string>
 */
function w15JournalBalances(JournalEntry $entry): array
{
    $balances = [];

    foreach ($entry->lines()->with('account')->get() as $line) {
        $code = $line->account->code;
        $net = bcsub((string) $line->debit, (string) $line->credit, 2);
        $balances[$code] = bcadd($balances[$code] ?? '0.00', $net, 2);
    }

    return $balances;
}

/**
 * Ringkasan neraca saldo: total debit/kredit, status seimbang, dan saldo bersih per kode akun.
 *
 * @return array{rows: list<array<string, mixed>>, debit: string, credit: string, balanced: bool, net_by_code: array<string, string>}
 */
function w15TrialBalance(int $fiscalYearId): array
{
    $rows = getJson('/api/reports/trial-balance?fiscal_year_id=' . $fiscalYearId)
        ->assertOk()
        ->json('report');

    $debit = '0.00';
    $credit = '0.00';
    $netByCode = [];

    foreach ($rows as $row) {
        $rowDebit = number_format((float) $row['debit'], 2, '.', '');
        $rowCredit = number_format((float) $row['credit'], 2, '.', '');
        $debit = bcadd($debit, $rowDebit, 2);
        $credit = bcadd($credit, $rowCredit, 2);
        $netByCode[(string) $row['code']] = bcsub($rowDebit, $rowCredit, 2);
    }

    return [
        'rows' => $rows,
        'debit' => $debit,
        'credit' => $credit,
        'balanced' => bccomp($debit, $credit, 2) === 0,
        'net_by_code' => $netByCode,
    ];
}

beforeEach(function (): void {
    Carbon::setTestNow('2027-01-02 09:00:00');
    Mail::fake();

    // CoaSeeder menyiapkan COA 2025 (diarsipkan), COA 2026, dan COA 2027 yang sama-sama aktif.
    seed(CoaSeeder::class);

    Carbon::setTestNow('2026-01-05 09:00:00');

    $this->fy2026 = FiscalYear::query()->where('name', '2026')->firstOrFail();
    $this->fy2027 = FiscalYear::query()->where('name', '2027')->firstOrFail();
    $this->coa2026 = CoaVersion::query()->where('name', 'COA 2026 Enhanced')->firstOrFail();
    $this->coa2027 = CoaVersion::query()->where('name', 'COA 2027 Enhanced')->firstOrFail();

    $this->companyA = Company::factory()->create([
        'code' => 'KMS',
        'name' => 'PT Karya Mandiri Sentosa',
        'is_default' => true,
        'budget_control_mode' => Company::BUDGET_CONTROL_BLOCK,
    ]);
    $this->companyB = Company::factory()->create([
        'code' => 'NLM',
        'name' => 'PT Nusantara Logistik Mandiri',
        'is_default' => false,
    ]);

    $this->branchA = Branch::factory()->create(['company_id' => $this->companyA->id, 'name' => 'Kantor Pusat']);
    $this->branchB = Branch::factory()->create(['company_id' => $this->companyB->id, 'name' => 'Cabang Timur']);
    $this->warehouseA = Warehouse::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'code' => 'WH-KMS',
        'name' => 'Gudang Utama',
    ]);
    $this->warehouseB = Warehouse::factory()->create([
        'company_id' => $this->companyB->id,
        'branch_id' => $this->branchB->id,
        'code' => 'WH-NLM',
        'name' => 'Gudang Timur',
    ]);

    $this->department = Department::factory()->create(['name' => 'Pengadaan']);
    $this->unit = Unit::factory()->create(['name' => 'Buah', 'symbol' => 'pcs', 'company_id' => null]);
    $this->category = ProductCategory::factory()->create(['name' => 'Kelistrikan', 'company_id' => null]);

    // Produk bersama (company_id null) terlihat oleh kedua perusahaan untuk pairing antar entitas.
    $this->product = Product::factory()->create([
        'code' => 'LED-012',
        'name' => 'Lampu LED 12 Watt',
        'type' => 'purchased_good',
        'product_category_id' => $this->category->id,
        'unit_id' => $this->unit->id,
        'branch_id' => null,
        'cost' => 100000,
        'selling_price' => 250000,
        'billing_model' => 'one_time',
        'status' => 'active',
    ]);
    $this->product->forceFill(['company_id' => null])->save();

    $this->supplier = Supplier::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'name' => 'PT Sumber Teknik Mandiri',
        'email' => 'penjualan@sumber-teknik.example',
        'status' => 'active',
        'npwp_16' => '0123456789012345',
    ]);
    $this->supplierAlt = Supplier::factory()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'name' => 'PT Anugerah Listrik Nusantara',
        'email' => 'penawaran@anugerah-listrik.example',
        'status' => 'active',
    ]);
    $this->customer = Customer::factory()->active()->create([
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'name' => 'Toko Sinar Abadi',
        'email' => 'keuangan@sinar-abadi.example',
        'address' => 'Jl. Merdeka No. 18, Bandung',
        'payment_terms_days' => 30,
        'payment_reminders_enabled' => true,
        'credit_limit' => 0,
    ]);
    $this->customerB = Customer::factory()->active()->create([
        'company_id' => $this->companyB->id,
        'branch_id' => $this->branchB->id,
        'name' => 'PT Mitra Niaga Timur',
        'email' => 'pembelian@mitra-niaga.example',
        'payment_terms_days' => 30,
        'credit_limit' => 0,
    ]);

    $this->inputGroup = TaxGroup::factory()->create([
        'company_id' => $this->companyA->id,
        'code' => 'PPN-MASUKAN',
        'name' => 'PPN Masukan',
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    $this->outputGroup = TaxGroup::factory()->create([
        'company_id' => $this->companyA->id,
        'code' => 'PPN-KELUARAN',
        'name' => 'PPN Keluaran',
        'tax_category' => 'vat',
        'is_active' => true,
    ]);
    $this->inputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->companyA->id,
        'tax_group_id' => $this->inputGroup->id,
        'code' => 'PPN-IN-12-NL',
        'name' => 'PPN Masukan 12% DPP Nilai Lain',
        'tax_type' => 'ppn_input',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => w15Account($this->coa2026, '11400')->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);
    $this->outputRule = TaxRule::factory()->consultantApproved()->create([
        'company_id' => $this->companyA->id,
        'tax_group_id' => $this->outputGroup->id,
        'code' => 'PPN-OUT-12-NL',
        'name' => 'PPN Keluaran 12% DPP Nilai Lain',
        'tax_type' => 'ppn_output',
        'rate_percent' => '12.0000',
        'dpp_basis_type' => 'dpp_nilai_lain',
        'dpp_multiplier' => '0.91666667',
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => w15Account($this->coa2026, '21300')->id,
        'effective_from' => '2026-01-01',
        'effective_to' => null,
        'is_active' => true,
    ]);

    $this->admin = createCompanyUser($this->companyA, W15_ADMIN_PERMISSIONS);
    $this->approver = createCompanyUser($this->companyA, ['purchase_order', 'purchase_order.edit']);

    $approvalFlow = ApprovalFlow::factory()->create([
        'approvable_type' => PurchaseOrder::class,
        'code' => 'purchase_order_default',
        'name' => 'Persetujuan Default Pesanan Pembelian',
        'is_active' => true,
        'conditions' => null,
        'created_by' => $this->admin->id,
    ]);
    ApprovalFlowStep::factory()->create([
        'approval_flow_id' => $approvalFlow->id,
        'step_order' => 1,
        'name' => 'Persetujuan Manajer Pengadaan',
        'approver_type' => 'user',
        'approver_user_id' => $this->approver->id,
        'required_action' => 'approve',
    ]);

    Sanctum::actingAs($this->admin, ['*']);

    seed(PurchasingPipelineSeeder::class);
});

afterEach(function (): void {
    Carbon::setTestNow();
});

test('rantai go-live lintas modul 2026 sampai 2027 berjalan konsisten dan buku seimbang', function (): void {
    // ------------------------------------------------------------------
    // 1. Anggaran aktif + pengadaan 2026: PR -> RFQ -> BPA -> PO PMK 131
    // ------------------------------------------------------------------
    $budget = postJson('/api/budgets', [
        'fiscal_year_id' => $this->fy2026->id,
        'name' => 'Anggaran Pengadaan 2026',
        'budget_type' => 'operational',
        'lines' => [[
            'account_id' => w15Account($this->coa2026, '11300')->id,
            'period_start' => '2026-01-01',
            'period_end' => '2026-12-31',
            'allocated_amount' => 5000000,
        ]],
    ])->assertCreated()->json('data');
    postJson("/api/budgets/{$budget['ulid']}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved');

    Carbon::setTestNow('2026-03-02 09:00:00');
    $purchaseRequest = postJson('/api/purchase-requests', [
        'branch_id' => $this->branchA->id,
        'department_id' => $this->department->id,
        'request_date' => '2026-03-02',
        'priority' => 'normal',
        'status' => 'draft',
        'items' => [[
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'quantity' => 10,
            'estimated_unit_price' => 100000,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'draft')
        ->assertJsonPath('data.estimated_amount', '1000000.00')
        ->json('data');

    Carbon::setTestNow('2026-03-03 09:00:00');
    $rfq = postJson('/api/purchase-rfqs', [
        'branch_id' => $this->branchA->id,
        'purchase_request_id' => $purchaseRequest['id'],
        'title' => 'Pengadaan Lampu LED 12 Watt',
        'due_date' => '2026-03-09',
        'currency_code' => 'IDR',
        'items' => [[
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'description' => 'Lampu LED 12 Watt',
            'quantity' => '10.0000',
            'target_unit_price' => '100000.0000',
        ]],
        'suppliers' => [
            ['supplier_id' => $this->supplier->id],
            ['supplier_id' => $this->supplierAlt->id],
        ],
    ])->assertCreated()->json('data');

    postJson("/api/purchase-rfqs/{$rfq['ulid']}/send")->assertOk()->assertJsonPath('data.status', 'sent');

    postJson("/api/purchase-rfqs/{$rfq['ulid']}/quotes", [
        'supplier_id' => $this->supplier->id,
        'purchase_rfq_item_id' => $rfq['items'][0]['id'],
        'unit_price' => '100000.0000',
        'lead_time_days' => 3,
    ])->assertOk();
    postJson("/api/purchase-rfqs/{$rfq['ulid']}/quotes", [
        'supplier_id' => $this->supplierAlt->id,
        'purchase_rfq_item_id' => $rfq['items'][0]['id'],
        'unit_price' => '105000.0000',
        'lead_time_days' => 5,
    ])->assertOk();

    $comparison = getJson("/api/purchase-rfqs/{$rfq['ulid']}/comparison")->assertOk()->json('data');
    expect($comparison['recommended_supplier_id'])->toBe($this->supplier->id)
        ->and($comparison['recommended_total_amount'])->toBe('1000000.00');

    postJson("/api/purchase-rfqs/{$rfq['ulid']}/award", [
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouseA->id,
        'order_date' => '2026-03-10',
    ])->assertOk();

    $awardedRfq = PurchaseRfq::query()->where('ulid', $rfq['ulid'])->firstOrFail();
    $rfqOrder = PurchaseOrder::query()->findOrFail($awardedRfq->awarded_purchase_order_id);
    expect($awardedRfq->status)->toBe('awarded')
        ->and($rfqOrder->status)->toBe(PurchaseOrder::STATUS_DRAFT)
        ->and((string) $rfqOrder->grand_total)->toBe('1000000.00');

    Carbon::setTestNow('2026-03-11 09:00:00');
    $agreement = postJson('/api/blanket-agreements', [
        'supplier_id' => $this->supplier->id,
        'title' => 'Kontrak Tahunan Lampu LED 2026',
        'currency_code' => 'IDR',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'max_amount' => '50000000.0000',
        'terms' => 'Harga tetap untuk pengadaan sepanjang tahun 2026.',
        'items' => [[
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'description' => 'Lampu LED 12 Watt',
            'agreed_unit_price' => '100000.0000',
            'contracted_qty' => '50.0000',
        ]],
    ])->assertCreated()->json('data');
    postJson("/api/blanket-agreements/{$agreement['ulid']}/activate")
        ->assertOk()
        ->assertJsonPath('data.status', 'active');

    Carbon::setTestNow('2026-03-15 09:00:00');
    $release = postJson("/api/blanket-agreements/{$agreement['ulid']}/release", [
        'warehouse_id' => $this->warehouseA->id,
        'release_date' => '2026-03-15',
        'notes' => 'Release pengadaan Maret 2026',
        'items' => [[
            'blanket_purchase_agreement_item_id' => $agreement['items'][0]['id'],
            'quantity' => '10.0000',
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.released_amount', '1000000.0000')
        ->assertJsonPath('agreement.committed_amount', '1000000.0000')
        ->json('data');

    $po = PurchaseOrder::query()->where('ulid', $release['purchase_order_ulid'])->firstOrFail();

    // Draf PO dari release BPA dilengkapi aturan PPN masukan PMK 131/2024 (12% x 11/12 = 11% efektif).
    Carbon::setTestNow('2026-03-15 10:00:00');
    putJson("/api/purchase-orders/{$po->ulid}", [
        'status' => 'draft',
        'items' => [[
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'quantity' => '10.00',
            'unit_price' => '100000.00',
            'discount_percent' => 0,
            'tax_rule_id' => $this->inputRule->id,
        ]],
    ])->assertOk()
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $this->inputRule->id)
        ->assertJsonPath('data.items.0.tax_percent', '12.00')
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '916666.67')
        ->assertJsonPath('data.items.0.tax_amount', '110000.00');

    $po->refresh();
    $poItem = $po->items()->sole();

    $poState = getJson("/api/entity-states/purchase_order/{$po->ulid}")->assertOk()->json('data');
    $submitTransition = collect($poState['available_transitions'])->firstWhere('code', 'submit');
    expect($submitTransition)->not->toBeNull();

    postJson("/api/entity-states/purchase_order/{$po->ulid}/transition", [
        'transition_id' => $submitTransition['id'],
    ])->assertOk();
    expect($po->refresh()->status)->toBe('pending_approval');

    Sanctum::actingAs($this->approver, ['*']);
    $pendingApproval = getJson('/api/my-approvals')->assertOk()->json('pending.0.approval_request_id');
    postJson("/api/my-approvals/{$pendingApproval}/approve")->assertOk();

    Sanctum::actingAs($this->admin, ['*']);
    expect($po->refresh()->status)->toBe('confirmed');

    Carbon::setTestNow('2026-03-18 09:00:00');
    $receipt = postJson('/api/goods-receipts', [
        'purchase_order_id' => $po->id,
        'warehouse_id' => $this->warehouseA->id,
        'receipt_date' => '2026-03-18',
        'status' => 'confirmed',
        'items' => [[
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'quantity_received' => 10,
            'quantity_accepted' => 10,
            'quantity_rejected' => 0,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()->json('data');

    $receiptEntry = JournalEntry::query()->findOrFail(
        GoodsReceipt::query()->findOrFail($receipt['id'])->journal_entry_id,
    );
    expect(w15JournalBalances($receiptEntry))->toEqual([
        '11300' => '1000000.00',
        '21150' => '-1000000.00',
    ]);

    Carbon::setTestNow('2026-03-20 09:00:00');
    $bill = postJson('/api/supplier-bills', [
        'supplier_id' => $this->supplier->id,
        'branch_id' => $this->branchA->id,
        'fiscal_year_id' => $this->fy2026->id,
        'purchase_order_id' => $po->id,
        'goods_receipt_id' => $receipt['id'],
        'bill_date' => '2026-03-20',
        'due_date' => '2026-04-19',
        'currency' => 'IDR',
        'status' => 'confirmed',
        'items' => [[
            'product_id' => $this->product->id,
            'purchase_order_item_id' => $poItem->id,
            'goods_receipt_item_id' => $receipt['items'][0]['id'],
            'account_id' => w15Account($this->coa2026, '11300')->id,
            'description' => 'Lampu LED 12 Watt',
            'quantity' => 10,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $this->inputRule->id)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '916666.67')
        ->assertJsonPath('data.items.0.tax_amount', '110000.00')
        ->json('data');

    $billEntry = JournalEntry::query()->findOrFail($bill['journal_entry_id']);
    expect(w15JournalBalances($billEntry))->toEqual([
        '21150' => '1000000.00',
        '11400' => '110000.00',
        '21100' => '-1110000.00',
    ]);

    Carbon::setTestNow('2026-03-25 09:00:00');
    $supplierReturn = postJson('/api/supplier-returns', [
        'purchase_order_id' => $po->id,
        'goods_receipt_id' => $receipt['id'],
        'supplier_id' => $this->supplier->id,
        'warehouse_id' => $this->warehouseA->id,
        'return_date' => '2026-03-25',
        'reason' => 'defective',
        'status' => 'confirmed',
        'items' => [[
            'goods_receipt_item_id' => $receipt['items'][0]['id'],
            'product_id' => $this->product->id,
            'unit_id' => $this->unit->id,
            'quantity_returned' => 3,
            'unit_price' => 100000,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'confirmed')
        ->json('data');

    $supplierReturnModel = SupplierReturn::query()->where('ulid', $supplierReturn['ulid'])->firstOrFail();
    expect(w15JournalBalances(JournalEntry::query()->findOrFail($supplierReturnModel->journal_entry_id)))->toEqual([
        '21150' => '300000.00',
        '11300' => '-300000.00',
    ]);

    $originalTaxInvoice = postJson('/api/tax-invoices', [
        'source_type' => SupplierBill::class,
        'source_id' => $bill['id'],
        'tax_invoice_number' => '0400260000000001',
        'tax_date' => '2026-03-20',
        'dpp_idr' => '916666.67',
        'ppn_idr' => '110000.00',
    ])->assertCreated()->json('data');
    postJson("/api/tax-invoices/{$originalTaxInvoice['ulid']}/ready")
        ->assertOk()
        ->assertJsonPath('data.status', 'ready_to_export');

    Carbon::setTestNow('2026-03-26 09:00:00');
    $notaRetur = postJson("/api/supplier-returns/{$supplierReturn['ulid']}/nota-retur", [
        'original_tax_invoice_id' => $originalTaxInvoice['id'],
        'tax_invoice_number' => 'NR-2026-0001',
        'tax_date' => '2026-03-26',
    ])->assertCreated()
        ->assertJsonPath('data.direction', 'input')
        ->assertJsonPath('data.document_kind', 'nota_retur')
        ->assertJsonPath('data.dpp_idr', '275000.00')
        ->assertJsonPath('data.ppn_idr', '33000.00')
        ->json('data');

    $notaReturModel = TaxInvoice::query()->where('ulid', $notaRetur['ulid'])->firstOrFail();
    expect(w15JournalBalances(JournalEntry::query()->findOrFail($notaReturModel->journal_entry_id)))->toEqual([
        '21150' => '33000.00',
        '11400' => '-33000.00',
    ]);

    // ------------------------------------------------------------------
    // 2. Penjualan & CRM 2026: promosi/kupon -> SO -> DO -> faktur PMK -> reminder
    // ------------------------------------------------------------------
    Carbon::setTestNow('2026-03-20 09:00:00');
    $promotion = postJson('/api/sales-promotions', [
        'code' => 'PROMO-MUSIM-2026',
        'name' => 'Diskon Musim Baru 10%',
        'description' => 'Diskon untuk pembelian Lampu LED 12 Watt.',
        'discount_type' => 'percent',
        'discount_value' => '10',
        'max_discount_amount' => '150000',
        'min_subtotal' => '500000',
        'applies_to' => 'all',
        'starts_at' => '2026-03-01',
        'ends_at' => '2026-12-31',
        'max_total_uses' => 50,
        'max_uses_per_customer' => 2,
        'is_stackable' => false,
        'priority' => 1,
        'is_active' => true,
        'requires_coupon' => true,
    ])->assertCreated()->json('data');
    postJson("/api/sales-promotions/{$promotion['ulid']}/coupons", [
        'code' => 'HEMAT10',
        'max_uses' => 20,
        'expires_at' => '2026-12-31',
    ])->assertCreated();

    $evaluation = postJson('/api/sales-promotions/evaluate', [
        'branch_id' => $this->branchA->id,
        'customer_id' => $this->customer->id,
        'coupon_code' => 'HEMAT10',
        'subtotal' => '1000000',
        'evaluated_at' => '2026-03-20 09:00:00',
    ])->assertOk()->json('data');
    expect($evaluation['total_discount'])->toBe('100000.0000')
        ->and($evaluation['final_total'])->toBe('900000.0000');

    Carbon::setTestNow('2026-03-20 10:00:00');
    $order = postJson('/api/sales-orders', [
        'customer_id' => $this->customer->id,
        'branch_id' => $this->branchA->id,
        'default_warehouse_id' => $this->warehouseA->id,
        'order_date' => '2026-03-20',
        'items' => [[
            'item_type' => 'stockable',
            'product_id' => $this->product->id,
            'warehouse_id' => $this->warehouseA->id,
            'unit_id' => $this->unit->id,
            'quantity' => 4,
            'unit_price' => 250000,
            'discount_percent' => 10,
            'tax_group_id' => $this->outputGroup->id,
            'tax_rule_id' => $this->outputRule->id,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.discount_amount', '100000.00')
        ->assertJsonPath('data.tax_amount', '99000.00')
        ->assertJsonPath('data.grand_total', '999000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $this->outputRule->id)
        ->json('data');

    $confirmedOrder = postJson("/api/sales-orders/{$order['ulid']}/confirm")
        ->assertOk()
        ->assertJsonPath('data.status', 'confirmed')
        ->json('data');

    postJson("/api/sales-promotions/{$promotion['ulid']}/redeem", [
        'coupon_code' => 'HEMAT10',
        'customer_id' => $this->customer->id,
        'subtotal' => '1000000',
        'reference_type' => 'sales_order',
        'reference_code' => $order['order_number'],
        'reference_id' => $order['id'],
        'redeemed_at' => '2026-03-20 10:05:00',
    ])->assertCreated()
        ->assertJsonPath('data.discount_amount', '100000.0000')
        ->assertJsonPath('data.coupon.code', 'HEMAT10');

    Carbon::setTestNow('2026-03-23 09:00:00');
    $delivery = postJson('/api/delivery-orders', [
        'sales_order_id' => $order['id'],
        'warehouse_id' => $this->warehouseA->id,
        'delivery_date' => '2026-03-23',
        'items' => [[
            'sales_order_item_id' => $confirmedOrder['items'][0]['id'],
            'quantity_delivered' => 4,
        ]],
    ])->assertCreated()->json('data');
    postJson("/api/delivery-orders/{$delivery['ulid']}/dispatch")
        ->assertOk()
        ->assertJsonPath('data.status', 'dispatched');
    postJson("/api/delivery-orders/{$delivery['ulid']}/deliver")
        ->assertOk()
        ->assertJsonPath('data.status', 'delivered');

    Carbon::setTestNow('2026-03-24 10:00:00');
    $invoicePayload = postJson("/api/sales-orders/{$order['ulid']}/create-invoice")
        ->assertCreated()
        ->json('data');
    $invoice = CustomerInvoice::query()->findOrFail($invoicePayload['id']);
    $invoiceItem = $invoice->items()->sole();

    expect($invoice->status)->toBe('draft')
        ->and((string) $invoice->grand_total)->toBe('999000.00')
        ->and((string) $invoice->tax_amount)->toBe('99000.00')
        ->and($invoiceItem->tax_rule_id)->toBe($this->outputRule->id)
        ->and((string) $invoiceItem->dpp_multiplier_snapshot)->toBe('0.91666667')
        ->and((string) $invoiceItem->dpp_amount)->toBe('825000.00')
        ->and((string) $invoiceItem->tax_amount)->toBe('99000.00')
        ->and((string) $invoiceItem->line_total)->toBe('999000.00');

    expect($invoice->taxDocumentLines()->sole()->tax_rule_id)->toBe($this->outputRule->id);

    putJson("/api/customer-invoices/{$invoice->ulid}", ['status' => 'sent'])
        ->assertOk()
        ->assertJsonPath('data.status', 'sent');

    $invoice->refresh();
    expect($invoice->journal_entry_id)->not->toBeNull();

    $invoiceEntry = JournalEntry::query()->findOrFail($invoice->journal_entry_id);
    expect(w15JournalBalances($invoiceEntry))->toEqual([
        '11200' => '999000.00',
        '41000' => '-900000.00',
        '21300' => '-99000.00',
    ]);

    Setting::set('payment_reminder_enabled', true);
    Setting::set('mail_host', 'smtp.example.com');
    Setting::set('mail_from_address', 'dokumen@karya-mandiri.example');

    Carbon::setTestNow($invoice->due_date->copy()->addDays(14)->setTime(1, 0));
    $reminderRun = app(SendPaymentRemindersAction::class)->execute();

    expect($reminderRun)->toMatchArray([
        'enabled' => true,
        'can_deliver' => true,
        'sent' => 1,
        'failed' => 0,
    ]);

    $reminder = $invoice->reminders()->sole();
    expect($reminder->stage)->toBe(2)
        ->and($reminder->days_overdue)->toBe(14)
        ->and((string) $reminder->amount_due)->toBe('999000.00')
        ->and($reminder->status)->toBe('sent');
    Mail::assertSentCount(1);

    getJson("/api/customer-invoices/{$invoice->ulid}/reminders")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.stage', 2);

    // ------------------------------------------------------------------
    // 3. Operasional & tata kelola: tiket SLA, jadwal aset, auto-doc, forecast
    // ------------------------------------------------------------------
    Carbon::setTestNow('2026-05-10 09:00:00');
    $ticket = postJson('/api/support-tickets', [
        'branch_id' => $this->branchA->id,
        'customer_id' => $this->customer->id,
        'customer_invoice_id' => $invoice->id,
        'subject' => 'Pertanyaan rincian PPN faktur Maret',
        'description' => 'Pelanggan meminta rincian PPN faktur pembelian Lampu LED.',
        'category' => 'billing',
        'priority' => 'high',
    ])->assertCreated()->json('data');

    expect($ticket['sla_state'])->toBe('on_track')
        ->and(Carbon::parse($ticket['first_response_due_at'])->equalTo(Carbon::parse('2026-05-10 13:00:00')))->toBeTrue()
        ->and(Carbon::parse($ticket['resolution_due_at'])->equalTo(Carbon::parse('2026-05-11 09:00:00')))->toBeTrue();

    Carbon::setTestNow('2026-05-10 09:30:00');
    postJson("/api/support-tickets/{$ticket['ulid']}/comments", [
        'body' => 'Kami sedang memeriksa rincian pajak faktur.',
        'is_internal' => false,
    ])->assertCreated();
    postJson("/api/support-tickets/{$ticket['ulid']}/transition", ['status' => 'resolved'])
        ->assertOk()
        ->assertJsonPath('data.sla_state', 'met');

    $asset = Asset::factory()->create([
        'asset_code' => 'FA-2026-0001',
        'name' => 'Chiller Pendingin Gudang',
        'branch_id' => $this->branchA->id,
        'purchase_date' => '2026-01-10',
        'purchase_cost' => 45000000,
        'status' => 'active',
        'depreciation_method' => 'straight_line',
        'depreciation_start_date' => '2026-02-01',
        'useful_life_months' => 60,
        'salvage_value' => 0,
        'accumulated_depreciation' => 0,
        'book_value' => 45000000,
    ]);
    $technician = Employee::factory()->create([
        'name' => 'Dedi Kurniawan',
        'email' => 'dedi.kurniawan@karya-mandiri.example',
    ]);
    Employment::factory()->create([
        'employee_id' => $technician->id,
        'company_id' => $this->companyA->id,
        'branch_id' => $this->branchA->id,
        'is_current' => true,
    ]);

    Carbon::setTestNow('2026-05-15 08:00:00');
    $schedule = postJson('/api/asset-maintenance-schedules', [
        'asset_id' => $asset->id,
        'title' => 'Servis Preventif Chiller',
        'maintenance_type' => 'preventive',
        'frequency' => 'monthly',
        'next_due_date' => '2026-05-15',
        'estimated_cost' => 250000,
        'assigned_to_employee_id' => $technician->id,
        'notes' => 'Pemeriksaan berkala filter dan tekanan refrigeran.',
        'is_active' => true,
    ])->assertCreated()->json('data');
    postJson("/api/asset-maintenance-schedules/{$schedule['ulid']}/generate", ['date' => '2026-05-15'])
        ->assertCreated()
        ->assertJsonPath('schedule.last_generated_for_date', '2026-05-15')
        ->assertJsonPath('schedule.next_due_date', '2026-06-15');

    expect(AssetMaintenance::query()->where('asset_id', $asset->id)->count())->toBe(1);

    Carbon::setTestNow('2026-05-15 09:00:00');
    $autoDocRule = postJson('/api/intercompany-auto-doc-rules', [
        'buyer_company_id' => $this->companyA->id,
        'seller_company_id' => $this->companyB->id,
        'buyer_branch_id' => $this->branchA->id,
        'seller_branch_id' => $this->branchB->id,
        'buyer_supplier_id' => $this->supplier->id,
        'seller_customer_id' => $this->customerB->id,
        'buyer_warehouse_id' => $this->warehouseA->id,
        'seller_warehouse_id' => $this->warehouseB->id,
        'is_enabled' => true,
        'auto_generate_so_from_po' => true,
        'auto_generate_bill_from_invoice' => false,
        'notes' => 'Pairing penjualan antar entitas grup.',
    ])->assertCreated()->json('data');

    $mirror = postJson("/api/intercompany-auto-doc-rules/{$autoDocRule['ulid']}/mirror-purchase-order", [
        'purchase_order_ulid' => $po->ulid,
    ])->assertCreated()
        ->assertJsonPath('data.target_status', 'draft')
        ->assertJsonPath('data.source_ulid', $po->ulid)
        ->json('data');

    $mirroredOrder = SalesOrder::query()->where('ulid', $mirror['target_ulid'])->with('items')->firstOrFail();
    expect($mirroredOrder->company_id)->toBe($this->companyB->id)
        ->and($mirroredOrder->status)->toBe(SalesOrder::STATUS_DRAFT)
        ->and($mirroredOrder->customer_id)->toBe($this->customerB->id)
        ->and($mirroredOrder->items)->toHaveCount(1)
        ->and($mirroredOrder->items->first()->product_id)->toBe($this->product->id)
        ->and((string) $mirroredOrder->grand_total)->toBe('1110000.00');

    getJson('/api/intercompany-auto-doc-links?source_type=purchase_order')
        ->assertOk()
        ->assertJsonPath('data.0.source_ulid', $po->ulid);

    getJson("/api/sales-orders/{$mirroredOrder->ulid}", ['X-Company-Id' => (string) $this->companyB->id])
        ->assertOk()
        ->assertJsonPath('data.ulid', $mirroredOrder->ulid);

    Carbon::setTestNow('2026-05-15 10:00:00');
    $forecast = getJson('/api/reports/demand-forecast?' . http_build_query([
        'product_id' => $this->product->id,
        'warehouse_id' => $this->warehouseA->id,
        'as_of_date' => '2026-05-15',
        'horizon_days' => 30,
        'lookback_days' => 90,
    ]))->assertOk()->json();

    expect($forecast['data'])->toHaveCount(1)
        ->and($forecast['data'][0]['product']['code'])->toBe('LED-012')
        ->and($forecast['data'][0]['available_stock'])->toBe('3.00')
        ->and($forecast['data'][0]['forecast_demand'])->toBe('1.33');

    // ------------------------------------------------------------------
    // 4. Neraca saldo 2026 seimbang
    // ------------------------------------------------------------------
    $tb2026 = w15TrialBalance($this->fy2026->id);

    expect($tb2026['balanced'])->toBeTrue()
        ->and($tb2026['debit'])->toBe('2109000.00')
        ->and($tb2026['credit'])->toBe('2109000.00')
        ->and($tb2026['net_by_code'])->toMatchArray([
            '11200' => '999000.00',
            '11300' => '300000.00',
            '11400' => '77000.00',
            '21100' => '-1110000.00',
            '21150' => '333000.00',
            '21300' => '-99000.00',
            '41000' => '-900000.00',
            '51000' => '400000.00',
        ]);

    // ------------------------------------------------------------------
    // 5. Rollover 2027 + resolusi akun lintas COA + PSAK 118 / MPM
    // ------------------------------------------------------------------
    Carbon::setTestNow('2027-01-05 09:00:00');

    expect($this->fy2027->status)->toBe('open')
        ->and($this->coa2027->status)->toBe('active')
        ->and(app(ResolveControlAccountAction::class)->execute('11200', '2027-01-05')->coa_version_id)
        ->toBe($this->coa2027->id);

    $invoice2027 = postJson('/api/customer-invoices', [
        'customer_id' => $this->customer->id,
        'branch_id' => $this->branchA->id,
        'fiscal_year_id' => $this->fy2027->id,
        'invoice_date' => '2027-01-05',
        'due_date' => '2027-02-04',
        'currency' => 'IDR',
        'status' => 'sent',
        'items' => [[
            'product_id' => $this->product->id,
            'account_id' => w15Account($this->coa2027, '41000')->id,
            'description' => 'Lampu LED 12 Watt',
            'quantity' => 2,
            'unit_id' => $this->unit->id,
            'unit_price' => 500000,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'tax_rule_id' => $this->outputRule->id,
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.status', 'sent')
        ->assertJsonPath('data.subtotal', '1000000.00')
        ->assertJsonPath('data.tax_amount', '110000.00')
        ->assertJsonPath('data.grand_total', '1110000.00')
        ->assertJsonPath('data.items.0.tax_rule_id', $this->outputRule->id)
        ->assertJsonPath('data.items.0.dpp_multiplier_snapshot', '0.91666667')
        ->assertJsonPath('data.items.0.dpp_amount', '916666.67')
        ->assertJsonPath('data.items.0.tax_amount', '110000.00')
        ->json('data');

    $invoice2027Model = CustomerInvoice::query()->findOrFail($invoice2027['id']);
    $journal2027 = JournalEntry::query()->findOrFail($invoice2027Model->journal_entry_id);

    expect(w15JournalBalances($journal2027))->toEqual([
        '11200' => '1110000.00',
        '41000' => '-1000000.00',
        '21300' => '-110000.00',
    ]);

    $journal2027Accounts = $journal2027->lines()->with('account')->get()
        ->map(static fn (JournalEntryLine $line): Account => $line->account);

    expect($journal2027Accounts->every(
        fn (Account $account): bool => $account->coa_version_id === $this->coa2027->id,
    ))->toBeTrue();

    Carbon::setTestNow('2027-01-06 09:00:00');
    $expenseJournal = postJson('/api/journal-entries', [
        'entry_date' => '2027-01-06',
        'description' => 'Beban operasional kantor Januari 2027',
        'lines' => [
            ['account_id' => w15Account($this->coa2027, '52000')->id, 'debit' => 100000, 'credit' => 0],
            ['account_id' => w15Account($this->coa2027, '11110')->id, 'debit' => 0, 'credit' => 100000],
        ],
    ])->assertCreated()->json('data');
    postJson('/api/posting-journals/post', ['ids' => [$expenseJournal['id']]])
        ->assertOk()
        ->assertJsonPath('success_count', 1);

    $tb2027 = w15TrialBalance($this->fy2027->id);

    // Saldo awal 2027 membawa akun neraca 2026 dan melipat laba 2026 (900.000 - 400.000) ke 9998-PYE.
    expect($tb2027['balanced'])->toBeTrue()
        ->and($tb2027['debit'])->toBe('2919000.00')
        ->and($tb2027['credit'])->toBe('2919000.00')
        ->and($tb2027['net_by_code'])->toMatchArray([
            '11110' => '-100000.00',
            '11200' => '2109000.00',
            '11300' => '300000.00',
            '11400' => '77000.00',
            '21100' => '-1110000.00',
            '21150' => '333000.00',
            '21300' => '-209000.00',
            '41000' => '-1000000.00',
            '52000' => '100000.00',
            '9998-PYE' => '-500000.00',
        ]);

    expect(bcadd($tb2026['debit'], $tb2027['debit'], 2))
        ->toBe(bcadd($tb2026['credit'], $tb2027['credit'], 2));

    Carbon::setTestNow('2027-01-07 09:00:00');
    $mpm = postJson('/api/management-performance-measures', [
        'code' => 'LABA_OPERASI_DISESUAIKAN',
        'name' => 'Laba Operasi Disesuaikan',
        'description' => 'Laba operasi sebelum beban operasional non-rutin.',
        'base_subtotal' => 'operating_profit',
        'sort_order' => 1,
        'adjustments' => [[
            'label' => 'Tambahkan kembali beban operasional non-rutin',
            'sign' => 'subtract',
            'account_codes' => ['52000'],
        ]],
    ])->assertCreated()
        ->assertJsonPath('data.code', 'LABA_OPERASI_DISESUAIKAN')
        ->json('data');

    getJson('/api/management-performance-measures')
        ->assertOk()
        ->assertJsonPath('data.0.ulid', $mpm['ulid']);

    $psak118 = getJson('/api/reports/income-statement?presentation=psak118&fiscal_year_id=' . $this->fy2027->id)
        ->assertOk()
        ->json();

    expect(round((float) $psak118['report']['totals']['operating_profit'], 2))->toBe(900000.0)
        ->and(round((float) $psak118['report']['totals']['net_profit'], 2))->toBe(900000.0)
        ->and($psak118['management_performance_measures'])->toHaveCount(1);

    $measure = $psak118['management_performance_measures'][0];

    expect($measure)->toMatchArray([
        'ulid' => $mpm['ulid'],
        'code' => 'LABA_OPERASI_DISESUAIKAN',
        'name' => 'Laba Operasi Disesuaikan',
        'base_subtotal' => 'operating_profit',
        'base_amount' => '900000.00',
        'adjustments_total' => '100000.00',
        'mpm_amount' => '1000000.00',
    ]);

    expect($measure['adjustments'])->toHaveCount(1)
        ->and($measure['adjustments'][0])->toMatchArray([
            'label' => 'Tambahkan kembali beban operasional non-rutin',
            'sign' => 'subtract',
            'account_codes' => ['52000'],
            'raw_amount' => '-100000.00',
            'signed_amount' => '100000.00',
        ]);

    $signedTotal = array_reduce(
        $measure['adjustments'],
        static fn (string $carry, array $adjustment): string => bcadd($carry, $adjustment['signed_amount'], 2),
        '0.00',
    );

    expect(bcadd($measure['base_amount'], $signedTotal, 2))->toBe($measure['mpm_amount']);
});
