<?php

use App\Actions\AccountingPosting\PostStockAdjustmentJournalAction;
use App\Actions\AccountingPosting\PostSupplierReturnJournalAction;
use App\Actions\AccountingPosting\ReverseDocumentJournalAction;
use App\Actions\AssetDepreciationRuns\PostDepreciationToJournalAction;
use App\Actions\JournalEntries\CreateJournalEntryAction;
use App\Models\Account;
use App\Models\Asset;
use App\Models\AssetDepreciationLine;
use App\Models\AssetDepreciationRun;
use App\Models\CoaVersion;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\StockAdjustment;
use App\Models\StockAdjustmentItem;
use App\Models\SupplierReturn;
use App\Models\SupplierReturnItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class)->group('locale');

/** @return array<string, array{0: string, 1: string}> */
function journalDescriptionTemplates(): array
{
    return [
        'accounting_posting.journal_description_pos_cogs' => ['POS Cost of Goods Sold :number', 'HPP POS :number'],
        'accounting_posting.journal_description_pos_order' => ['POS Order :number', 'Pesanan POS :number'],
        'accounting_posting.journal_description_pos_provisional_cogs' => ['POS Provisional Cost of Goods Sold :number', 'HPP Sementara POS :number'],
        'accounting_posting.journal_description_pos_refund' => ['POS Refund :number', 'Refund POS :number'],
        'accounting_posting.journal_description_pos_stock_variance_replenishment' => ['POS Stock Variance Replenishment :number', 'Pengisian Ulang Selisih Stok POS :number'],
        'accounting_posting.journal_description_pos_stock_variance_stocktake_absorption' => ['POS Stock Variance Stocktake Absorption :number', 'Penyerapan Stok Opname Selisih Stok POS :number'],
        'accounting_posting.journal_description_pos_void' => ['POS Void :number', 'Pembatalan POS :number'],
        'accounting_posting.journal_description_pos_void_cogs' => ['POS Void COGS :number', 'Pembatalan HPP POS :number'],
        'accounting_posting.journal_description_pos_void_inventory_clearing' => ['POS Void Inventory Clearing :number', 'Pembatalan Kliring Persediaan POS :number'],
        'accounting_posting.journal_description_stock_adjustment' => ['Stock Adjustment :number', 'Penyesuaian Stok :number'],
        'accounting_posting.journal_description_supplier_return' => ['Supplier Return :number', 'Retur Supplier :number'],
        'accounting_posting.reversal_description' => ['Reversal :description', 'Pembalik :description'],
    ];
}

/** @return array{fiscal_year: FiscalYear, inventory: Account, grir: Account, expense: Account} */
function journalDescriptionFixtures(): array
{
    $fiscalYear = FiscalYear::factory()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);
    $coaVersion = CoaVersion::factory()->create([
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);
    $account = fn (string $code, string $name, string $type, string $normal): Account => Account::factory()->create([
        'coa_version_id' => $coaVersion->id,
        'code' => $code,
        'name' => $name,
        'type' => $type,
        'normal_balance' => $normal,
        'is_active' => true,
    ]);

    return [
        'fiscal_year' => $fiscalYear,
        'inventory' => $account('11300', 'Inventory', 'asset', 'debit'),
        'grir' => $account('21150', 'Goods Received Not Invoiced', 'liability', 'credit'),
        'expense' => $account('51000', 'Cost of Goods Sold', 'expense', 'debit'),
    ];
}

test('journal description templates exist in en and id with matching placeholders', function () {
    $en = translationsAll('en');
    $id = translationsAll('id');
    foreach (journalDescriptionTemplates() as $key => [$enExpected, $idExpected]) {
        preg_match_all('/:[a-z_]+/', $enExpected, $enPlaceholders);
        preg_match_all('/:[a-z_]+/', $idExpected, $idPlaceholders);
        expect($en[$key] ?? null)->toBe($enExpected)
            ->and($id[$key] ?? null)->toBe($idExpected)
            ->and($idPlaceholders[0])->toEqualCanonicalizing($enPlaceholders[0]);
    }
});

test('depreciation journal description localizes its period under id and keeps en wording', function () {
    $fixtures = journalDescriptionFixtures();
    $periods = [
        'en' => ['2026-05-01', '2026-05-31', 'Depreciation Run for May 2026'],
        'id' => ['2026-08-01', '2026-08-31', 'Run Penyusutan untuk Agt 2026'],
    ];
    foreach ($periods as $locale => [$start, $end, $description]) {
        app()->setLocale($locale);
        $asset = Asset::factory()->create([
            'purchase_cost' => 12000000,
            'salvage_value' => 0,
            'useful_life_months' => 60,
            'depreciation_start_date' => '2024-01-01',
            'depreciation_method' => 'straight_line',
            'status' => 'active',
            'book_value' => 12000000,
            'accumulated_depreciation' => 0,
            'depreciation_expense_account_id' => $fixtures['expense']->id,
            'accumulated_depr_account_id' => $fixtures['inventory']->id,
        ]);
        $run = AssetDepreciationRun::factory()->create([
            'fiscal_year_id' => $fixtures['fiscal_year']->id,
            'period_start' => $start,
            'period_end' => $end,
            'status' => 'calculated',
            'journal_entry_id' => null,
        ]);
        AssetDepreciationLine::factory()->create([
            'asset_depreciation_run_id' => $run->id,
            'asset_id' => $asset->id,
            'amount' => 200000,
            'accumulated_before' => 0,
            'accumulated_after' => 200000,
            'book_value_after' => 11800000,
        ]);
        app(PostDepreciationToJournalAction::class)->execute($run->fresh());
        expect(JournalEntry::query()->findOrFail($run->fresh()->journal_entry_id)->description)
            ->toBe($description);
    }
});

test('supplier return and stock adjustment journal descriptions are localized', function () {
    $fixtures = journalDescriptionFixtures();
    $expected = [
        'en' => ['Supplier Return SR-2026-en', 'Stock Adjustment SA-2026-en'],
        'id' => ['Retur Supplier SR-2026-id', 'Penyesuaian Stok SA-2026-id'],
    ];
    foreach ($expected as $locale => [$returnDescription, $adjustmentDescription]) {
        app()->setLocale($locale);
        $supplierReturn = SupplierReturn::factory()->create([
            'status' => 'confirmed',
            'return_number' => "SR-2026-{$locale}",
            'return_date' => '2026-04-01',
            'journal_entry_id' => null,
            'confirmed_at' => now(),
        ]);
        SupplierReturnItem::factory()->create([
            'supplier_return_id' => $supplierReturn->id,
            'quantity_returned' => 3,
            'unit_price' => 50000,
        ]);
        expect(app(PostSupplierReturnJournalAction::class)->execute($supplierReturn->fresh(['items', 'warehouse']))->description)
            ->toBe($returnDescription);

        $stockAdjustment = StockAdjustment::factory()->create([
            'status' => 'approved',
            'adjustment_number' => "SA-2026-{$locale}",
            'adjustment_date' => '2026-04-02',
            'adjustment_type' => 'damage',
            'journal_entry_id' => null,
            'approved_by' => User::factory(),
            'approved_at' => now(),
        ]);
        StockAdjustmentItem::factory()->create([
            'stock_adjustment_id' => $stockAdjustment->id,
            'quantity_adjusted' => -10,
            'unit_cost' => 50000,
            'total_cost' => 500000,
        ]);
        expect(app(PostStockAdjustmentJournalAction::class)->execute($stockAdjustment->fresh(['items', 'warehouse']))->description)
            ->toBe($adjustmentDescription);
    }
});

test('reverse document journal translates the wrapper without double-translating labels', function () {
    $fixtures = journalDescriptionFixtures();
    $expected = [
        'en' => 'Reversal POS Void POS-1 REF-en',
        'id' => 'Pembalik Pembatalan POS POS-1 REF-id',
    ];
    foreach ($expected as $locale => $description) {
        app()->setLocale($locale);
        $original = app(CreateJournalEntryAction::class)->execute([
            'entry_date' => '2026-03-10',
            'reference' => "ORIG-{$locale}",
            'description' => 'Original entry',
            'status' => 'posted',
            'journal_type' => 'system',
            'lines' => [
                ['account_id' => $fixtures['inventory']->id, 'debit' => 100, 'credit' => 0, 'memo' => 'm'],
                ['account_id' => $fixtures['grir']->id, 'debit' => 0, 'credit' => 100, 'memo' => 'm'],
            ],
        ]);
        $document = SupplierReturn::factory()->create([
            'status' => 'confirmed',
            'return_number' => "SR-REV-{$locale}",
            'return_date' => '2026-03-11',
            'journal_entry_id' => $original->id,
        ]);
        $reversal = app(ReverseDocumentJournalAction::class)->execute(
            $document,
            "REF-{$locale}",
            __('accounting_posting.journal_description_pos_void', ['number' => 'POS-1']),
            '2026-03-12',
            journalEntryId: $original->id,
        );
        expect($reversal->description)->toBe($description)->not->toContain('accounting_posting.');
    }
});
