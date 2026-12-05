<?php

use App\Actions\AccountingPosting\PostCreditNoteJournalAction;
use App\Actions\AccountingPosting\PostCustomerInvoiceJournalAction;
use App\Actions\AccountingPosting\PostSupplierBillJournalAction;
use App\Actions\Tax\SyncDocumentTaxLinesAction;
use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\CreditNote;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\TaxGroup;
use App\Models\TaxRule;
use Illuminate\Foundation\Testing\RefreshDatabase;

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
        'dpp_multiplier' => 0.11111111,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $line = TaxDocumentLine::query()->sole();

    // base = 1.000.000; dpp = 1.000.000 * 0,11111111 = 111.111,11; pajak = dpp * 12%.
    expect((float) $line->base_amount)->toBe(1000000.0)
        ->and((float) $line->dpp_amount)->toBe(111111.11)
        ->and((float) $line->tax_amount)->toBe(13333.33)
        ->and((float) $invoice->fresh()->tax_amount)->toBe(13333.33);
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
        'dpp_multiplier' => 0.11111111,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $invoice = taxEngineInvoice($fy, [[
        'account_id' => $coa['revenue']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'line_total' => 1120000,
    ]], ['grand_total' => 1120000, 'amount_due' => 1120000]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    $revenueLine = $entry->lines()->where('account_id', $coa['revenue']->id)->sole();
    $outputLine = $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole();
    $arLine = $entry->lines()->where('account_id', $coa['ar']->id)->sole();

    // Revenue = base 1.000.000 (BUKAN dpp 111.111,11 dan BUKAN line_total 1.120.000).
    expect((float) $revenueLine->credit)->toBe(1000000.0)
        ->and((float) $outputLine->credit)->toBe(13333.33)
        ->and((float) $arLine->debit)->toBe(1013333.33);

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
        'dpp_multiplier' => 0.11111111,
        'dpp_basis_type' => 'dpp_nilai_lain',
    ]);

    $creditNote = taxEngineCreditNote($fy, [[
        'account_id' => $coa['returns']->id,
        'quantity' => 1,
        'unit_price' => 1000000,
        'line_total' => 1120000,
    ]], ['grand_total' => 1120000]);

    app(SyncDocumentTaxLinesAction::class)->execute($creditNote, $group->id);

    $entry = app(PostCreditNoteJournalAction::class)->execute($creditNote->fresh());

    expect((float) $entry->lines()->where('account_id', $coa['returns']->id)->sole()->debit)->toBe(1000000.0)
        ->and((float) $entry->lines()->where('account_id', $coa['ppn_out']->id)->sole()->debit)->toBe(13333.33)
        ->and((float) $entry->lines()->where('account_id', $coa['ar']->id)->sole()->credit)->toBe(1013333.33);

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
    AccountMapping::query()->create([
        'source_account_id' => $ppnOutNew->id,
        'target_account_id' => $ppnOutOld->id,
        'type' => 'rename',
    ]);

    $group = taxEngineGroup();
    taxEngineRule($group, $ppnOutOld, ['rate_percent' => 11]);

    $invoice = taxEngineInvoice($fy2026, [[
        'account_id' => $revenue->id,
        'quantity' => 1,
        'unit_price' => 1000000,
    ]]);

    app(SyncDocumentTaxLinesAction::class)->execute($invoice, $group->id);

    $entry = app(PostCustomerInvoiceJournalAction::class)->execute($invoice->fresh());

    // Akun PPN keluaran jurnal 2026 harus akun CoA aktif (21310), bukan akun tahun lama.
    expect($entry->lines()->where('account_id', $ppnOutNew->id)->exists())->toBeTrue()
        ->and($entry->lines()->where('account_id', $ppnOutOld->id)->exists())->toBeFalse()
        ->and((float) $entry->lines()->where('account_id', $ppnOutNew->id)->sole()->credit)->toBe(110000.0)
        ->and((float) $entry->lines()->where('account_id', $ar->id)->sole()->debit)->toBe(1110000.0);
});
