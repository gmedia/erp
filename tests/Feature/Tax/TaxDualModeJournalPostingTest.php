<?php

use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\AccountingPosting\ResolveControlAccountAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\Tax\TaxCalculatorService;
use Database\Seeders\TaxRuleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

use function Pest\Laravel\seed;

uses(RefreshDatabase::class)->group('tax-engine');

/**
 * Setiap test membuat fixture sendiri (mandiri): tahun fiskal, CoA aktif, akun GL, dan dokumen.
 * Tarif di sini hanya data uji yang dibaca dari TaxRule; kode produksi tidak menanam tarif.
 */
function taxEngineFiscalYear(string $year = '2026'): FiscalYear
{
    return FiscalYear::factory()->create([
        'name' => $year,
        'start_date' => "{$year}-01-01",
        'end_date' => "{$year}-12-31",
        'status' => 'open',
    ]);
}

/**
 * @return array{coa: CoaVersion, ar: Account, ap: Account, revenue: Account, expense: Account, returns: Account, ppn_out: Account, ppn_in: Account, variance: Account, grir: Account}
 */
function taxEngineChartOfAccounts(?FiscalYear $fiscalYear = null): array
{
    $coa = CoaVersion::factory()->create([
        'fiscal_year_id' => ($fiscalYear ?? taxEngineFiscalYear())->id,
        'status' => 'active',
    ]);

    $make = fn (string $code, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coa->id,
        'code' => $code,
        'name' => "Akun {$code}",
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    return [
        'coa' => $coa,
        'ar' => $make('11200', 'asset', 'debit'),
        'ap' => $make('21100', 'liability', 'credit'),
        'revenue' => $make('41000', 'revenue', 'credit'),
        'expense' => $make('52000', 'expense', 'debit'),
        'returns' => $make('41900', 'revenue', 'debit'),
        'ppn_out' => $make('21300', 'liability', 'credit'),
        'ppn_in' => $make('11400', 'asset', 'debit'),
        'variance' => $make('51000', 'expense', 'debit'),
        'grir' => $make('21500', 'liability', 'credit'),
    ];
}

/**
 * Aturan pajak data-driven untuk satu grup. Nilai tarif/multiplier adalah input uji.
 */
function taxEngineRule(TaxGroup $group, Account $account, array $overrides = []): TaxRule
{
    return TaxRule::factory()->create(array_merge([
        'tax_group_id' => $group->id,
        'tax_type' => 'ppn_output',
        'rate_percent' => 12,
        'dpp_multiplier' => 1,
        'is_inclusive' => false,
        'is_withholding' => false,
        'is_creditable' => true,
        'account_id' => $account->id,
        'effective_from' => '2025-01-01',
        'effective_to' => null,
        'is_active' => true,
    ], $overrides));
}

function taxEngineGroup(): TaxGroup
{
    return TaxGroup::factory()->create(['is_active' => true]);
}

function taxEngineInvoice(FiscalYear $fy, array $items, array $attrs = []): CustomerInvoice
{
    $branch = Branch::factory()->create();

    $invoice = CustomerInvoice::factory()->sent()->create(array_merge([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fy->id,
        'invoice_number' => 'INV-2026-000001',
        'invoice_date' => '2026-03-15',
        'subtotal' => 0,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 0,
        'amount_received' => 0,
        'credit_note_amount' => 0,
        'amount_due' => 0,
    ], $attrs));

    foreach ($items as $item) {
        $invoice->items()->create(array_merge([
            'description' => 'Jasa',
            'quantity' => 1,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => 0,
        ], $item));
    }

    return $invoice->fresh();
}

function taxEngineBill(FiscalYear $fy, array $items, array $attrs = []): SupplierBill
{
    $branch = Branch::factory()->create();

    $bill = SupplierBill::factory()->confirmed()->create(array_merge([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fy->id,
        'bill_number' => 'BILL-2026-000001',
        'bill_date' => '2026-03-15',
        'subtotal' => 0,
        'tax_amount' => 0,
        'discount_amount' => 0,
        'grand_total' => 0,
        'amount_paid' => 0,
        'amount_due' => 0,
    ], $attrs));

    foreach ($items as $item) {
        $bill->items()->create(array_merge([
            'description' => 'Beban',
            'quantity' => 1,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => 0,
        ], $item));
    }

    return $bill->fresh();
}

function taxEngineCreditNote(FiscalYear $fy, array $items, array $attrs = []): CreditNote
{
    $branch = Branch::factory()->create();

    $creditNote = CreditNote::factory()->confirmed()->create(array_merge([
        'branch_id' => $branch->id,
        'fiscal_year_id' => $fy->id,
        'credit_note_number' => 'CN-2026-000001',
        'credit_note_date' => '2026-03-15',
        'subtotal' => 0,
        'tax_amount' => 0,
        'grand_total' => 0,
        'customer_invoice_id' => null,
    ], $attrs));

    foreach ($items as $item) {
        $creditNote->items()->create(array_merge([
            'description' => 'Retur',
            'quantity' => 1,
            'discount_percent' => 0,
            'tax_percent' => 0,
            'line_total' => 0,
        ], $item));
    }

    return $creditNote->fresh();
}

/**
 * Pesanan pembelian 2 unit x Rp500.000 yang kena PPN 11%, bertanggal 15 Maret 2026.
 */
function taxEnginePurchaseOrder(Branch $branch): PurchaseOrder
{
    $po = PurchaseOrder::factory()->create([
        'warehouse_id' => Warehouse::factory()->create(['branch_id' => $branch->id])->id,
        'order_date' => '2026-03-15',
        'subtotal' => 1000000,
        'tax_amount' => 0,
        'grand_total' => 0,
    ]);
    PurchaseOrderItem::query()->create([
        'purchase_order_id' => $po->id,
        'product_id' => Product::factory()->create()->id,
        'unit_id' => Unit::factory()->create()->id,
        'quantity' => 2,
        'unit_price' => 500000,
        'discount_percent' => 0,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]);

    return $po;
}

/**
 * Grup bawaan PPN-STD dari seeder: PPN keluaran dan PPN masukan, masing-masing 11%.
 */
function taxEngineStandardVatGroup(): TaxGroup
{
    seed(TaxRuleSeeder::class);
    $group = TaxGroup::query()->where('code', 'PPN-STD')->sole();

    expect($group->taxRules()->pluck('rate_percent', 'tax_type')->all())
        ->toEqual(['ppn_output' => '11.0000', 'ppn_input' => '11.0000']);

    return $group;
}

/**
 * Jumlah debit dan kredit suatu jurnal (harus sama: jurnal seimbang).
 *
 * @return array{debit: float, credit: float}
 */
function taxEngineTotals($journalEntry): array
{
    $lines = $journalEntry->lines()->get();

    return [
        'debit' => round((float) $lines->sum('debit'), 2),
        'credit' => round((float) $lines->sum('credit'), 2),
    ];
}

// ---------------------------------------------------------------------------
// Mode legacy (tanpa tax_document_lines): identik v1.4.0.
// ---------------------------------------------------------------------------

test('mode legacy: invoice tanpa tax_document_lines tetap memakai line_total bruto', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000, 'tax_amount' => 110000]);

    expect($invoice->taxDocumentLines()->count())->toBe(0);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice);

    expect(taxEngineTotals($entry))->toBe(['debit' => 1110000.0, 'credit' => 1110000.0])
        ->and((float) $entry->lines()->where('account_id', $coa['revenue']->id)->first()->credit)->toBe(1110000.0);
});

test('mode legacy: bill tanpa tax_document_lines tetap memakai line_total bruto', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);

    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000, 'tax_amount' => 110000]);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill);

    expect(taxEngineTotals($entry))->toBe(['debit' => 1110000.0, 'credit' => 1110000.0])
        ->and((float) $entry->lines()->where('account_id', $coa['expense']->id)->first()->debit)->toBe(1110000.0);
});

test('mode legacy: credit note tanpa tax_document_lines tetap memakai line_total bruto', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);

    $creditNote = taxEngineCreditNote($fy, [[
        'account_id' => $coa['returns']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'tax_amount' => 110000]);

    $entry = app(PostCreditNoteJournalAction::class)->execute($creditNote);

    expect(taxEngineTotals($entry))->toBe(['debit' => 1110000.0, 'credit' => 1110000.0])
        ->and((float) $entry->lines()->where('account_id', $coa['returns']->id)->first()->debit)->toBe(1110000.0);
});

// ---------------------------------------------------------------------------
// Mode Tax Engine: kalkulasi data-driven dan sinkronisasi header.
// ---------------------------------------------------------------------------

test('sinkronisasi: PPN standar mengisi tax_document_lines dan header tax_amount', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 2,
        'unit_price' => 500000,
        'tax_percent' => 11,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->where('taxable_type', CustomerInvoice::class)->sole();

    expect((float) $line->base_amount)->toBe(1000000.0)
        ->and((float) $line->dpp_amount)->toBe(1000000.0)
        ->and((float) $line->tax_amount)->toBe(110000.0)
        ->and((float) $line->dpp_idr)->toBe(1000000.0)
        ->and((float) $line->tax_amount_idr)->toBe(110000.0)
        ->and((float) $invoice->fresh()->tax_amount)->toBe(110000.0);
});

test('sinkronisasi: DPP Nilai Lain (multiplier 11/12) menghitung dpp dan pajak dari data rule', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 12,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->sole();

    // base = 1.000.000; dpp = 1.000.000 * 0,91666667 = 916.666,67; pajak = dpp * 12% = 110.000,00.
    expect((float) $line->base_amount)->toBe(1000000.0)
        ->and((float) $line->dpp_amount)->toBe(916666.67)
        ->and((float) $line->tax_amount)->toBe(110000.0)
        ->and((float) $invoice->fresh()->tax_amount)->toBe(110000.0);
});

test('reverse calc inklusif 11/12 @12% pada 100.000: base + tax tepat sama dengan gross', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'dpp_basis_type' => 'dpp_nilai_lain',
        'is_inclusive' => true,
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 100000,
        'tax_percent' => 12,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->sole();

    // gross 100.000 / (1 + 0,91666667 * 12%) = 100.000 / 1,11 = 90.090,09; pajak = 9.909,91.
    expect((float) $line->base_amount + (float) $line->tax_amount)->toBe(100000.0)
        ->and((float) $line->base_amount)->toBe(90090.09)
        ->and((float) $line->tax_amount)->toBe(9909.91);
});

test('reverse calc inklusif 100.000 @11% (tak habis dibagi): base + tax tepat sama dengan gross', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => true,
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 100000,
        'tax_percent' => 11,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->sole();

    expect(round((float) $line->base_amount + (float) $line->tax_amount, 2))->toBe(100000.0);
});

test('reverse calc inklusif: base + tax_amount tepat sama dengan nominal tanpa selisih pembulatan', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 11,
        'dpp_multiplier' => 1,
        'is_inclusive' => true,
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1110000,
        'tax_percent' => 11,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->sole();

    expect((float) $line->base_amount)->toBe(1000000.0)
        ->and((float) $line->tax_amount)->toBe(110000.0)
        ->and(round((float) $line->base_amount + (float) $line->tax_amount, 2))->toBe(1110000.0);
});

test('sinkronisasi: replace atomik menghapus baris lama saat dokumen disinkronkan ulang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
    ]]);

    $action = app(SyncDocumentTaxLinesAction::class);
    $action->execute($invoice, $group->id);
    $action->execute($invoice, $group->id);

    expect(TaxDocumentLine::query()->count())->toBe(1);
});

// ---------------------------------------------------------------------------
// Dual-mode jurnal dengan tax_document_lines.
// ---------------------------------------------------------------------------

test('jurnal invoice mode tax: revenue memakai base_amount dan DPP Nilai Lain seimbang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 12,
        'line_total' => 1120000,
    ]], ['grand_total' => 1120000, 'amount_due' => 1120000]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    $revenueLine = $entry->lines()->where('account_id', $coa['revenue']->id)->sole();
    $outputLine = $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole();
    $arLine = $entry->lines()->where('account_id', $coa['ar']->id)->sole();

    // Revenue = base 1.000.000 (BUKAN dpp 916.666,67 dan BUKAN line_total 1.120.000).
    expect((float) $revenueLine->credit)->toBe(1000000.0)
        ->and((float) $outputLine->credit)->toBe(110000.0)
        ->and((float) $arLine->debit)->toBe(1110000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('jurnal invoice mode tax: tax_amount header tersinkron dan AR = base + PPN non-withholding', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    expect((float) $invoice->fresh()->tax_amount)->toBe(110000.0);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['ar']->id)->sole()->debit)->toBe(1110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole()->credit)->toBe(110000.0);
});

test('jurnal bill mode tax: PPN masukan creditable didebit ke akun PPN masukan dan AP = base + PPN', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], [
        'tax_type' => 'ppn_input',
        'rate_percent' => 11,
        'is_creditable' => true,
    ]);

    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['expense']->id)->sole()->debit)->toBe(1000000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_in']->id)->sole()->debit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ap']->id)->sole()->credit)->toBe(1110000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('jurnal bill mode tax: PPN masukan non-creditable dikapitalisasi ke beban, tidak ke PPN masukan', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], [
        'tax_type' => 'ppn_input',
        'rate_percent' => 11,
        'is_creditable' => false,
    ]);

    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['expense']->id)->sole()->debit)->toBe(1110000.0)
        ->and($entry->lines()->where('account_id', $coa['ppn_in']->id)->exists())->toBeFalse()
        ->and((float) $entry->lines()->where('account_id', $coa['ap']->id)->sole()->credit)->toBe(1110000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('jurnal credit note mode tax: retur memakai base_amount, PPN keluaran didebit, AR = base + PPN', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], [
        'rate_percent' => 12,
        'dpp_multiplier' => 0.91666667,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $creditNote = taxEngineCreditNote($fy, [[
        'account_id' => $coa['returns']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 12,
        'line_total' => 1120000,
    ]], ['grand_total' => 1120000]);

    app(SyncDocumentTaxLinesAction::class)->execute($creditNote, $group->id);

    $entry = app(PostCreditNoteJournalAction::class)->execute($creditNote->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['returns']->id)->sole()->debit)->toBe(1000000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole()->debit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ar']->id)->sole()->credit)->toBe(1110000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

// ---------------------------------------------------------------------------
// Resolusi akun lintas CoaVersion.
// ---------------------------------------------------------------------------

test('resolusi akun pajak lintas CoaVersion: akun rule tahun lama diterjemahkan ke CoA tahun jurnal', function () {
    // CoA lama (2025) menyimpan akun PPN keluaran 21300 yang dipakai rule.
    $fy2025 = FiscalYear::factory()->create([
        'name' => '2025',
        'start_date' => '2025-01-01',
        'end_date' => '2025-12-31',
        'status' => 'closed',
    ]);
    $coaOld = CoaVersion::factory()->create(['fiscal_year_id' => $fy2025->id, 'status' => 'archived']);
    $ppnOutOld = Account::factory()->create([
        'coa_version_id' => $coaOld->id,
        'code' => '21300',
        'type' => 'liability',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    // CoA aktif (2026) memakai kode 21310 untuk PPN keluaran; mapping menautkannya.
    $fy2026 = taxEngineFiscalYear('2026');
    $coaNew = CoaVersion::factory()->create(['fiscal_year_id' => $fy2026->id, 'status' => 'active']);
    $ar = Account::factory()->create(['coa_version_id' => $coaNew->id, 'code' => '11200', 'type' => 'asset', 'normal_balance' => 'debit', 'is_active' => true]);
    $revenue = Account::factory()->create(['coa_version_id' => $coaNew->id, 'code' => '41000', 'type' => 'revenue', 'normal_balance' => 'credit', 'is_active' => true]);
    $ppnOutNew = Account::factory()->create(['coa_version_id' => $coaNew->id, 'code' => '21310', 'type' => 'liability', 'normal_balance' => 'credit', 'is_active' => true]);
    // Arah kanonis ERP: source = COA lama, target = COA baru.
    AccountMapping::query()->create([
        'source_account_id' => $ppnOutOld->id,
        'target_account_id' => $ppnOutNew->id,
        'type' => 'rename',
    ]);

    $group = taxEngineGroup();
    taxEngineRule($group, $ppnOutOld, ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy2026, [[
        'account_id' => $revenue->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    // Akun PPN keluaran jurnal 2026 harus akun CoA aktif (21310), bukan akun tahun lama.
    expect($entry->lines()->where('account_id', $ppnOutNew->id)->exists())->toBeTrue()
        ->and($entry->lines()->where('account_id', $ppnOutOld->id)->exists())->toBeFalse()
        ->and((float) $entry->lines()->where('account_id', $ppnOutNew->id)->sole()->credit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $ar->id)->sole()->debit)->toBe(1110000.0);
});

/**
 * Dua CoA berdampingan: lama (2025, archived) dan baru (2026, active). Mengembalikan akun
 * PPN keluaran di kedua CoA. Setiap pemanggil membuat fixture sendiri (mandiri).
 *
 * @return array{fy2026: FiscalYear, coaNew: CoaVersion, coaOld: CoaVersion, ppnOld: Account, ppnNew: Account}
 */
function taxEngineTwoCoaVersions(string $oldCode, string $newCode): array
{
    $fy2025 = FiscalYear::factory()->create([
        'name' => '2025',
        'start_date' => '2025-01-01',
        'end_date' => '2025-12-31',
        'status' => 'closed',
    ]);
    $coaOld = CoaVersion::factory()->create(['fiscal_year_id' => $fy2025->id, 'status' => 'archived']);
    $ppnOld = Account::factory()->create([
        'coa_version_id' => $coaOld->id,
        'code' => $oldCode,
        'type' => 'liability',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    $fy2026 = taxEngineFiscalYear('2026');
    $coaNew = CoaVersion::factory()->create(['fiscal_year_id' => $fy2026->id, 'status' => 'active']);
    $ppnNew = Account::factory()->create([
        'coa_version_id' => $coaNew->id,
        'code' => $newCode,
        'type' => 'liability',
        'normal_balance' => 'credit',
        'is_active' => true,
    ]);

    return ['fy2026' => $fy2026, 'coaNew' => $coaNew, 'coaOld' => $coaOld, 'ppnOld' => $ppnOld, 'ppnNew' => $ppnNew];
}

test('resolusi lintas CoA: kode sama di CoA aktif dipakai (rollover tahunan tanpa perubahan kode)', function () {
    $v = taxEngineTwoCoaVersions('21300', '21300');

    $resolved = app(ResolveControlAccountAction::class)->resolveTaxAccount(
        $v['ppnOld']->id,
        'tax_ppn_output_default_account_id',
        '2026-03-15',
    );

    expect($resolved->id)->toBe($v['ppnNew']->id);
});

test('resolusi lintas CoA: mapping maju (source = COA lama, target = COA baru) dipakai', function () {
    $v = taxEngineTwoCoaVersions('21300', '21310');
    AccountMapping::query()->create([
        'source_account_id' => $v['ppnOld']->id,
        'target_account_id' => $v['ppnNew']->id,
        'type' => 'rename',
    ]);

    $resolved = app(ResolveControlAccountAction::class)->resolveTaxAccount(
        $v['ppnOld']->id,
        'tax_ppn_output_default_account_id',
        '2026-03-15',
    );

    expect($resolved->id)->toBe($v['ppnNew']->id);
});

test('resolusi lintas CoA: mapping balik (target = akun lama, source = akun CoA aktif) dipakai untuk dokumen backdated', function () {
    // Dokumen backdated 2025 harus jatuh di CoA 2025 yang AKTIF (resolveVersion hanya memilih
    // status active). CoA 2026 diarsipkan agar tidak ambigu. Rule menunjuk akun CoA lama.
    $v = taxEngineTwoCoaVersions('21300', '21310');
    $v['coaOld']->update(['status' => 'active']);
    $v['coaNew']->update(['status' => 'archived']);

    // Arah kanonis ERP: source = akun COA lama, target = akun COA baru.
    AccountMapping::query()->create([
        'source_account_id' => $v['ppnOld']->id,
        'target_account_id' => $v['ppnNew']->id,
        'type' => 'rename',
    ]);

    $resolved = app(ResolveControlAccountAction::class)->resolveTaxAccount(
        $v['ppnNew']->id,
        'tax_ppn_output_default_account_id',
        '2025-06-01',
    );

    expect($resolved->id)->toBe($v['ppnOld']->id);
});

test('resolusi lintas CoA: tanpa kode sama dan tanpa mapping, akun primer tidak diterjemahkan (422)', function () {
    $v = taxEngineTwoCoaVersions('21300', '21310');

    expect(fn () => app(ResolveControlAccountAction::class)->resolveTaxAccount(
        $v['ppnOld']->id,
        'tax_ppn_output_default_account_id',
        '2026-03-15',
    ))->toThrow(ValidationException::class);
});

test('resolusi lintas CoA: accountId null memakai Setting default pajak', function () {
    $v = taxEngineTwoCoaVersions('21300', '21300');
    Setting::set('tax_ppn_output_default_account_id', $v['ppnOld']->id);

    $resolved = app(ResolveControlAccountAction::class)->resolveTaxAccount(
        null,
        'tax_ppn_output_default_account_id',
        '2026-03-15',
    );

    expect($resolved->id)->toBe($v['ppnNew']->id);
});

test('resolusi lintas CoA: Setting default kosong menghasilkan 422, tidak menebak akun', function () {
    taxEngineTwoCoaVersions('21300', '21300');

    expect(fn () => app(ResolveControlAccountAction::class)->resolveTaxAccount(
        null,
        'tax_ppn_output_default_account_id',
        '2026-03-15',
    ))->toThrow(ValidationException::class);
});

// ---------------------------------------------------------------------------
// Item campuran, komposit PPh, GR price variance, sinkron header, dan guard input.
// ---------------------------------------------------------------------------

test('item campuran kena pajak + bebas pajak pada invoice: revenue utuh dan AR seimbang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    // Item 1 kena PPN; item 2 tanpa aturan pajak (bebas pajak) -> tetap memakai line_total.
    $taxable = ['account_id' => $coa['revenue']->id, 'quantity' => 1, 'unit_price' => 1000000, 'tax_percent' => 11, 'line_total' => 1110000];
    $exempt = ['account_id' => $coa['revenue']->id, 'quantity' => 1, 'unit_price' => 500000, 'line_total' => 500000];
    $invoice = taxEngineInvoice($fy, [$taxable, $exempt], ['grand_total' => 1610000, 'amount_due' => 1610000]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['revenue']->id)->sole()->credit)->toBe(1500000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole()->credit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ar']->id)->sole()->debit)->toBe(1610000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('item campuran kena pajak + bebas pajak pada bill: beban utuh dan AP seimbang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], ['tax_type' => 'ppn_input', 'rate_percent' => 11]);

    $taxable = ['account_id' => $coa['expense']->id, 'quantity' => 1, 'unit_price' => 1000000, 'tax_percent' => 11, 'line_total' => 1110000];
    $exempt = ['account_id' => $coa['expense']->id, 'quantity' => 1, 'unit_price' => 500000, 'line_total' => 500000];
    $bill = taxEngineBill($fy, [$taxable, $exempt], ['grand_total' => 1610000, 'amount_due' => 1610000]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['expense']->id)->sole()->debit)->toBe(1500000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_in']->id)->sole()->debit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ap']->id)->sole()->credit)->toBe(1610000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('item campuran kena pajak + bebas pajak pada credit note: retur utuh dan AR seimbang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $taxable = ['account_id' => $coa['returns']->id, 'quantity' => 1, 'unit_price' => 1000000, 'tax_percent' => 11, 'line_total' => 1110000];
    $exempt = ['account_id' => $coa['returns']->id, 'quantity' => 1, 'unit_price' => 500000, 'line_total' => 500000];
    $creditNote = taxEngineCreditNote($fy, [$taxable, $exempt], ['grand_total' => 1610000]);

    app(SyncDocumentTaxLinesAction::class)->execute($creditNote, $group->id);

    $entry = app(PostCreditNoteJournalAction::class)->execute($creditNote->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['returns']->id)->sole()->debit)->toBe(1500000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole()->debit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ar']->id)->sole()->credit)->toBe(1610000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('komposit PPN inklusif 11% + PPh 23 2%: PPh dari base pra-PPN, tanpa tax-on-tax, jurnal seimbang', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], [
        'tax_type' => 'ppn_input',
        'rate_percent' => 11,
        'is_inclusive' => true,
    ]);
    taxEngineRule($group, $coa['ppn_out'], [
        'tax_type' => 'pph_23',
        'rate_percent' => 2,
        'is_withholding' => true,
        'is_creditable' => false,
    ]);

    // Gross inklusif 1.110.000 -> base 1.000.000 + PPN 110.000. PPh 2% dari base = 20.000.
    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1110000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $pph = TaxDocumentLine::query()->where('is_withholding', true)->sole();
    expect((float) $pph->base_amount)->toBe(1000000.0)
        ->and((float) $pph->tax_amount)->toBe(20000.0);

    $bill->refresh();
    expect((float) $bill->tax_amount)->toBe(110000.0)
        ->and((float) $bill->grand_total)->toBe(1110000.0);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill);

    // PPh tidak masuk jurnal PPN; beban = base 1.000.000 (+ PPN non-creditable bila ada); seimbang.
    expect((float) $entry->lines()->where('account_id', $coa['expense']->id)->sole()->debit)->toBe(1000000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_in']->id)->sole()->debit)->toBe(110000.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('GR price variance: PPN creditable masuk PPN masukan; selisih harga ke 51000 pada base bersih', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], ['tax_type' => 'ppn_input', 'rate_percent' => 11, 'is_creditable' => true]);

    // GR: qty 10 @ 50.000 (nilai 500.000) dengan jurnal GR/IR berkredit 21500.
    $gr = GoodsReceipt::factory()->create();
    $grJournal = JournalEntry::factory()->create(['status' => 'posted']);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $grJournal->id,
        'account_id' => $coa['grir']->id,
        'debit' => 0,
        'credit' => 500000,
    ]);
    $gr->forceFill(['journal_entry_id' => $grJournal->id])->save();
    $grItem = GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $gr->id,
        'quantity_received' => 10,
        'quantity_accepted' => 10,
        'quantity_rejected' => 0,
        'unit_price' => 50000,
    ]);

    // Bill: qty 10 @ 51.000 (base 510.000), PPN 11% creditable.
    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'goods_receipt_item_id' => $grItem->id,
        'quantity' => 10,
        'unit_price' => 51000,
        'tax_percent' => 11,
        'line_total' => 566100,
    ]], ['grand_total' => 566100, 'amount_due' => 566100]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    // Selisih = base 510.000 - nilai GR 500.000 = 10.000 ke akun 51000 (debit).
    expect((float) $entry->lines()->where('account_id', $coa['variance']->id)->sole()->debit)->toBe(10000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['grir']->id)->sole()->debit)->toBe(500000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_in']->id)->sole()->debit)->toBe(56100.0);

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('GR price variance: PPN non-creditable ikut dikapitalisasi ke selisih, tidak ke PPN masukan', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], ['tax_type' => 'ppn_input', 'rate_percent' => 11, 'is_creditable' => false]);

    $gr = GoodsReceipt::factory()->create();
    $grJournal = JournalEntry::factory()->create(['status' => 'posted']);
    JournalEntryLine::factory()->create([
        'journal_entry_id' => $grJournal->id,
        'account_id' => $coa['grir']->id,
        'debit' => 0,
        'credit' => 500000,
    ]);
    $gr->forceFill(['journal_entry_id' => $grJournal->id])->save();
    $grItem = GoodsReceiptItem::factory()->create([
        'goods_receipt_id' => $gr->id,
        'quantity_received' => 10,
        'quantity_accepted' => 10,
        'quantity_rejected' => 0,
        'unit_price' => 50000,
    ]);

    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'goods_receipt_item_id' => $grItem->id,
        'quantity' => 10,
        'unit_price' => 51000,
        'tax_percent' => 11,
        'line_total' => 566100,
    ]], ['grand_total' => 566100, 'amount_due' => 566100]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $entry = app(PostSupplierBillJournalAction::class)->execute($bill->fresh());

    // Selisih = (base 510.000 + PPN non-creditable 56.100) - 500.000 = 66.100 ke 51000.
    expect((float) $entry->lines()->where('account_id', $coa['variance']->id)->sole()->debit)->toBe(66100.0)
        ->and($entry->lines()->where('account_id', $coa['ppn_in']->id)->exists())->toBeFalse();

    $totals = taxEngineTotals($entry);
    expect($totals['debit'])->toBe($totals['credit']);
});

test('sinkronisasi header: grand_total dan amount_due invoice mengikuti base + PPN dan kredit/retur', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 0,
    ], [
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 500000,
        'line_total' => 500000,
    ]], ['amount_received' => 200000, 'credit_note_amount' => 100000]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $invoice->refresh();
    // Base 1.000.000 (kena PPN) + 500.000 (bebas pajak) = 1.500.000; PPN 110.000; total 1.610.000.
    expect((float) $invoice->tax_amount)->toBe(110000.0)
        ->and((float) $invoice->grand_total)->toBe(1610000.0)
        ->and((float) $invoice->amount_due)->toBe(1310000.0);
});

test('sinkronisasi header: grand_total dan amount_due bill mengikuti base + PPN dikurangi pembayaran', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], ['tax_type' => 'ppn_input', 'rate_percent' => 11]);

    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 0,
    ]], ['amount_paid' => 300000]);

    app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);

    $bill->refresh();
    expect((float) $bill->tax_amount)->toBe(110000.0)
        ->and((float) $bill->grand_total)->toBe(1110000.0)
        ->and((float) $bill->amount_due)->toBe(810000.0);
});

test('tax_exchange_rate != 1: dpp_idr dan tax_amount_idr memakai kurs, nilai dokumen tetap IDR', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_out'], ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id, null, 15000);

    $line = TaxDocumentLine::query()->sole();

    expect((float) $line->tax_exchange_rate)->toBe(15000.0)
        ->and((float) $line->dpp_idr)->toBe(15000000000.0)
        ->and((float) $line->tax_amount_idr)->toBe(1650000000.0)
        ->and((float) $line->tax_amount)->toBe(110000.0);
});

test('purchase order: cabang diresolusi dari warehouse, company dari cabang, tax_amount dan grand_total tersinkron', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    taxEngineRule($group, $coa['ppn_in'], ['tax_type' => 'ppn_input', 'rate_percent' => 11]);

    $branch = Branch::factory()->create();
    $po = taxEnginePurchaseOrder($branch);

    $lines = app(SyncDocumentTaxLinesAction::class)->execute($po, $group->id);

    $line = $lines->sole();
    expect($line->branch_id)->toBe($branch->id)
        ->and($line->company_id)->toBe($branch->company_id)
        ->and((float) $line->tax_amount)->toBe(110000.0)
        ->and((float) $po->fresh()->tax_amount)->toBe(110000.0)
        ->and((float) $po->fresh()->grand_total)->toBe(1110000.0);
});

// ---------------------------------------------------------------------------
// Issue #2005: grup bawaan PPN-STD memuat PPN keluaran DAN masukan. Dokumen pembelian hanya memakai PPN masukan.
// ---------------------------------------------------------------------------

test('pesanan pembelian dengan PPN-STD memakai PPN masukan 11% dan tetap membawa PPh, tanpa PPN keluaran', function () {
    $coa = taxEngineChartOfAccounts();
    $group = taxEngineStandardVatGroup();
    taxEngineRule($group, $coa['ap'], [
        'tax_type' => 'pph_23',
        'rate_percent' => 2,
        'is_withholding' => true,
        'is_creditable' => false,
    ]);
    $po = taxEnginePurchaseOrder(Branch::factory()->create());

    $lines = app(SyncDocumentTaxLinesAction::class)->execute($po, $group->id);

    expect($lines->pluck('tax_amount', 'tax_type')->all())->toEqual(['ppn_input' => '110000.00', 'pph_23' => '20000.00'])
        ->and((string) $po->fresh()->tax_amount)->toBe('110000.00')
        ->and((string) $po->fresh()->grand_total)->toBe('1110000.00');
});

test('tagihan pemasok dengan PPN-STD dijurnal dengan PPN masukan 11% tanpa menyentuh PPN keluaran', function () {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineStandardVatGroup();
    $bill = taxEngineBill($fy, [[
        'account_id' => $coa['expense']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'tax_percent' => 11,
        'line_total' => 1110000,
    ]], ['grand_total' => 1110000, 'amount_due' => 1110000]);

    $lines = app(SyncDocumentTaxLinesAction::class)->execute($bill, $group->id);
    $bill->refresh();
    $entry = app(PostSupplierBillJournalAction::class)->execute($bill);

    expect($lines->pluck('tax_type')->all())->toBe(['ppn_input'])
        ->and((string) $bill->tax_amount)->toBe('110000.00')
        ->and((string) $bill->grand_total)->toBe('1110000.00')
        ->and((string) $bill->amount_due)->toBe('1110000.00')
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_in']->id)->sole()->debit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ap']->id)->sole()->credit)->toBe(1110000.0)
        ->and($entry->lines()->where('account_id', $coa['ppn_out']->id)->exists())->toBeFalse();
});

test('guard domain: multiplier negatif, tarif negatif, dan kurs <= 0 ditolak', function (array $overrides, float $rate) {
    $fy = taxEngineFiscalYear();
    $coa = taxEngineChartOfAccounts($fy);
    $group = taxEngineGroup();
    $rule = taxEngineRule($group, $coa['ppn_out'], $overrides);

    expect(fn () => app(TaxCalculatorService::class)->calculate($rule, 1000000, $rate))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'multiplier negatif' => [['dpp_multiplier' => -1], 1],
    'tarif negatif' => [['rate_percent' => -11], 1],
    'kurs nol' => [['rate_percent' => 11], 0],
    'kurs negatif' => [['rate_percent' => 11], -1],
]);
