<?php

use App\Models\Account;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Setting;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('data-migration');

/**
 * @return array<string, mixed>
 */
function cdryWorld(): array
{
    $company = Company::factory()->create(['is_default' => true]);
    $branchA = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Utama']);
    $branchB = Branch::factory()->create(['company_id' => $company->id, 'name' => 'Cabang Bandung']);

    $fiscalYear = FiscalYear::query()->create([
        'name' => '2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'open',
    ]);

    $coaVersion = CoaVersion::query()->create([
        'name' => 'COA Cutover 2026',
        'fiscal_year_id' => $fiscalYear->id,
        'status' => 'active',
    ]);

    $definitions = [
        '11110' => ['Cash in Bank', 'asset', 'current_asset', 'debit', true],
        '11200' => ['Accounts Receivable', 'asset', 'current_asset', 'debit', false],
        '11300' => ['Inventory', 'asset', 'current_asset', 'debit', false],
        '12100' => ['Equipment', 'asset', 'non_current_asset', 'debit', false],
        '12200' => ['Accumulated Depreciation', 'asset', 'non_current_asset', 'credit', false],
        '21100' => ['Accounts Payable', 'liability', 'current_liability', 'credit', false],
        '22100' => ['Long-term Loan', 'liability', 'non_current_liability', 'credit', false],
        '31000' => ['Owner Capital', 'equity', null, 'credit', false],
        '39900' => ['Opening Balance Clearing', 'equity', null, 'credit', false],
        '41000' => ['Sales Revenue', 'revenue', null, 'credit', false],
    ];

    $accounts = [];

    foreach ($definitions as $code => [$name, $type, $subType, $normalBalance, $isCashFlow]) {
        $accounts[$code] = Account::query()->create([
            'coa_version_id' => $coaVersion->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normalBalance,
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => $isCashFlow,
        ]);
    }

    Setting::query()->updateOrCreate(
        ['key' => 'migration_opening_clearing_account_id'],
        ['group' => 'accounting', 'value' => (string) $accounts['39900']->id, 'type' => 'string'],
    );

    $category = ProductCategory::factory()->create();
    $unit = Unit::factory()->create();
    $product = Product::factory()->create([
        'code' => 'PRD-001',
        'name' => 'Bahan Baku Utama',
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
        'product_category_id' => $category->id,
        'unit_id' => $unit->id,
        'tracking_mode' => Product::TRACKING_NONE,
    ]);
    $warehouse = Warehouse::factory()->create([
        'code' => 'WH-A',
        'name' => 'Gudang Utama',
        'company_id' => $company->id,
        'branch_id' => $branchA->id,
    ]);
    $user = CreatesBranchScopedUser::make($branchA->id, ['data_migration'], ['data_migration.create']);

    return [
        'company' => $company,
        'branchA' => $branchA,
        'branchB' => $branchB,
        'fiscalYear' => $fiscalYear,
        'coaVersion' => $coaVersion,
        'accounts' => $accounts,
        'category' => $category,
        'unit' => $unit,
        'product' => $product,
        'warehouse' => $warehouse,
        'user' => $user,
    ];
}

/**
 * @param  list<array<string, mixed>>  $rows
 * @param  array<string, mixed>  $options
 */
function cdryBatch(array $world, string $entityType, array $rows, array $options = []): MigrationBatch
{
    $batch = MigrationBatch::query()->create([
        'company_id' => $world['company']->id,
        'created_by' => $world['user']->id,
        'name' => $options['name'] ?? 'Cutover ' . $entityType,
        'status' => $options['status'] ?? MigrationBatch::STATUS_STAGED,
        'source_system' => 'excel_standard',
        'entity_type' => $entityType,
        'total_rows' => count($rows),
        'valid_rows' => count($rows),
        'invalid_rows' => 0,
        'metadata' => $options['metadata'] ?? (isset($options['cutover_date']) ? ['cutover_date' => $options['cutover_date']] : []),
    ]);

    foreach ($rows as $index => $row) {
        cdryAddRow($batch, $index + 2, $row);
    }

    return $batch;
}

/**
 * @param  array<string, mixed>  $payload
 * @param  array<string, mixed>  $errors
 */
function cdryAddRow(
    MigrationBatch $batch,
    int $rowNumber,
    array $payload,
    string $status = MigrationStagingRow::STATUS_VALID,
    array $errors = [],
): MigrationStagingRow {
    return MigrationStagingRow::query()->create([
        'migration_batch_id' => $batch->id,
        'company_id' => $batch->company_id,
        'row_number' => $rowNumber,
        'entity_type' => $batch->entity_type,
        'status' => $status,
        'payload' => $payload,
        'normalized_payload' => $payload,
        'errors' => $errors,
        'validation_errors' => $errors,
        'validated_at' => now(),
    ]);
}

/**
 * @return array<string, list<array<string, mixed>>>
 */
function cdryDefaultFinancialRows(array $world): array
{
    $branchA = (string) $world['branchA']->id;
    $branchB = (string) $world['branchB']->id;

    return [
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => [
            ['account_code' => '11110', 'debit' => '1000000.00', 'credit' => '0.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '11200', 'debit' => '500000.00', 'credit' => '0.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '11300', 'debit' => '300000.00', 'credit' => '0.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '12100', 'debit' => '200000.00', 'credit' => '0.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '12200', 'debit' => '0.00', 'credit' => '50000.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '21100', 'debit' => '0.00', 'credit' => '200000.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '1750000.00', 'branch_code' => $branchA, 'opening_date' => '2026-01-01'],
            ['account_code' => '11110', 'debit' => '400000.00', 'credit' => '0.00', 'branch_code' => $branchB, 'opening_date' => '2026-01-01'],
            ['account_code' => '11200', 'debit' => '100000.00', 'credit' => '0.00', 'branch_code' => $branchB, 'opening_date' => '2026-01-01'],
            ['account_code' => '21100', 'debit' => '0.00', 'credit' => '150000.00', 'branch_code' => $branchB, 'opening_date' => '2026-01-01'],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '350000.00', 'branch_code' => $branchB, 'opening_date' => '2026-01-01'],
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => [
            [
                'invoice_number' => 'INV-USD-001',
                'customer_code' => 'CUST-001',
                'invoice_date' => '2025-12-15',
                'due_date' => '2026-01-15',
                'total_amount' => '25.00',
                'outstanding_amount' => '25.00',
                'currency_code' => 'USD',
                'exchange_rate' => '16000',
                'branch_code' => $branchA,
            ],
            [
                'invoice_number' => 'INV-IDR-001',
                'customer_code' => 'CUST-002',
                'invoice_date' => '2025-12-20',
                'due_date' => '2026-01-20',
                'total_amount' => '100000.00',
                'outstanding_amount' => '100000.00',
                'currency_code' => 'IDR',
                'exchange_rate' => '1',
                'branch_code' => $branchA,
            ],
            [
                'invoice_number' => 'INV-B-001',
                'customer_code' => 'CUST-003',
                'invoice_date' => '2025-12-22',
                'due_date' => '2026-01-22',
                'total_amount' => '100000.00',
                'outstanding_amount' => '100000.00',
                'currency_code' => 'IDR',
                'exchange_rate' => '1',
                'branch_code' => $branchB,
            ],
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => [
            [
                'bill_number' => 'BILL-USD-001',
                'supplier_code' => 'SUP-001',
                'bill_date' => '2025-12-15',
                'due_date' => '2026-01-15',
                'total_amount' => '10.00',
                'outstanding_amount' => '10.00',
                'currency_code' => 'USD',
                'exchange_rate' => '16000',
                'branch_code' => $branchA,
            ],
            [
                'bill_number' => 'BILL-IDR-001',
                'supplier_code' => 'SUP-002',
                'bill_date' => '2025-12-20',
                'due_date' => '2026-01-20',
                'total_amount' => '40000.00',
                'outstanding_amount' => '40000.00',
                'currency_code' => 'IDR',
                'exchange_rate' => '1',
                'branch_code' => $branchA,
            ],
            [
                'bill_number' => 'BILL-B-001',
                'supplier_code' => 'SUP-003',
                'bill_date' => '2025-12-22',
                'due_date' => '2026-01-22',
                'total_amount' => '150000.00',
                'outstanding_amount' => '150000.00',
                'currency_code' => 'IDR',
                'exchange_rate' => '1',
                'branch_code' => $branchB,
            ],
        ],
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY => [
            [
                'product_code' => 'PRD-001',
                'warehouse_code' => 'WH-A',
                'quantity' => '30',
                'unit_cost' => '10000',
                'branch_code' => $branchA,
            ],
        ],
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS => [
            [
                'asset_code' => 'FA-001',
                'name' => 'Mesin Produksi',
                'acquisition_date' => '2024-06-01',
                'acquisition_cost' => '200000.00',
                'accumulated_depreciation' => '50000.00',
                'branch_code' => $branchA,
            ],
        ],
    ];
}

/**
 * @param  array<string, list<array<string, mixed>>>  $overrides
 * @return array<string, MigrationBatch>
 */
function cdryStageFinancialSet(array $world, array $overrides = []): array
{
    $rows = array_replace(cdryDefaultFinancialRows($world), $overrides);
    $batches = [];

    foreach ($rows as $entityType => $entityRows) {
        if ($entityRows === []) {
            continue;
        }

        $batches[$entityType] = cdryBatch($world, $entityType, $entityRows, ['cutover_date' => '2026-01-01']);
    }

    return $batches;
}

/**
 * @param  list<array<string, mixed>>  $summary
 * @return array<string, mixed>|null
 */
function cdrySummaryForBranch(array $summary, int $branchId): ?array
{
    foreach ($summary as $row) {
        if ((int) ($row['branch_id'] ?? 0) === $branchId) {
            return $row;
        }
    }

    return null;
}

/**
 * @param  array<string, Account>  $accounts
 * @param  list<array{0: string, 1: float|int, 2: float|int}>  $lines
 */
function cdryPostJournal(
    FiscalYear $fiscalYear,
    Company $company,
    array $accounts,
    string $entryNumber,
    string $entryDate,
    string $status,
    string $journalType,
    string $reference,
    array $lines,
    ?int $branchId = null,
): JournalEntry {
    $entry = JournalEntry::query()->create([
        'company_id' => $company->id,
        'fiscal_year_id' => $fiscalYear->id,
        'entry_number' => $entryNumber,
        'entry_date' => $entryDate,
        'reference' => $reference,
        'description' => 'Fixture ' . $entryNumber,
        'status' => $status,
        'journal_type' => $journalType,
        'branch_id' => $branchId,
    ]);

    foreach ($lines as [$code, $debit, $credit]) {
        JournalEntryLine::query()->create([
            'journal_entry_id' => $entry->id,
            'account_id' => $accounts[$code]->id,
            'branch_id' => $branchId,
            'debit' => $debit,
            'credit' => $credit,
            'memo' => 'Fixture',
        ]);
    }

    return $entry;
}

describe('dry-run reconciliation cutover', function () {
    it('diverts control accounts to 39900 and reconciles per branch with commit_ready true', function () {
        $world = cdryWorld();
        $batches = cdryStageFinancialSet($world);
        Sanctum::actingAs($world['user']);

        $response = postJson('/api/data-migration/reconcile-dry-run', [
            'cutover_date' => '2026-01-01',
        ])->assertOk();

        $data = $response->json('data');

        expect($data['commit_ready'])->toBeTrue()
            ->and($data['error_rows'])->toBe(0)
            ->and($data['is_balanced'])->toBeTrue()
            ->and($data['total_debit'])->toBe('3950000.00')
            ->and($data['total_credit'])->toBe('3950000.00')
            ->and($data['gl_ar_vs_open_ar_variance'])->toBe('0.00')
            ->and($data['gl_ap_vs_open_ap_variance'])->toBe('0.00')
            ->and($data['gl_inventory_vs_stock_variance'])->toBe('0.00')
            ->and($data['gl_fixed_asset_nbv_vs_register_variance'])->toBe('0.00')
            ->and($data['clearing_39900_summary'])->toHaveCount(2);

        $branchASummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchA']->id);
        $branchBSummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchB']->id);

        expect($branchASummary)->not->toBeNull()
            ->and($branchASummary['branch_name'])->toBe('Cabang Utama')
            ->and($branchASummary['gl_diverted_debit'])->toBe('1000000.00')
            ->and($branchASummary['gl_diverted_credit'])->toBe('250000.00')
            ->and($branchASummary['subledger_ar_credit'])->toBe('500000.00')
            ->and($branchASummary['subledger_ap_debit'])->toBe('200000.00')
            ->and($branchASummary['subledger_inventory_credit'])->toBe('300000.00')
            ->and($branchASummary['subledger_assets_credit'])->toBe('150000.00')
            ->and($branchASummary['net_39900_balance'])->toBe('0.00')
            ->and($branchASummary['is_zero'])->toBeTrue()
            ->and($branchBSummary)->not->toBeNull()
            ->and($branchBSummary['net_39900_balance'])->toBe('0.00')
            ->and($branchBSummary['is_zero'])->toBeTrue();

        $glBatchData = collect($data['batches'])->firstWhere('entity_type', MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES);
        $arBatchData = collect($data['batches'])->firstWhere('entity_type', MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES);

        expect($glBatchData)->not->toBeNull()
            ->and($glBatchData['diverted_lines'])->not->toBeEmpty()
            ->and($glBatchData['simulated_journal_entries'][0]['journal_type'])->toBe('opening')
            ->and($glBatchData['simulated_journal_entries'][0]['is_opening_balance'])->toBeTrue()
            ->and($glBatchData['simulated_journal_entries'][0]['reference'])->toStartWith('CUTOVER-OB-')
            ->and($glBatchData['simulated_journal_entries'][0]['tax_document_lines'])->toBe([])
            ->and(collect($glBatchData['simulated_journal_entries'][0]['lines'])->firstWhere('diverted_from_account_code', '11200')['account_code'] ?? null)->toBe('39900')
            ->and($arBatchData['documents'][0]['base_amount'])->toBe('400000.00')
            ->and($arBatchData['documents'][0]['exchange_rate'])->toBe('16000')
            ->and($arBatchData['documents'][0]['tax_document_line_count'])->toBe(0)
            ->and($arBatchData['simulated_journal_entries'][0]['journal_type'])->toBe('opening')
            ->and($arBatchData['simulated_journal_entries'][0]['reference'])->toBe('CUTOVER-OB-' . $batches[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES]->ulid);

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();
            expect($fresh->status)->toBe(MigrationBatch::STATUS_VALIDATED)
                ->and($fresh->dry_run_at)->not->toBeNull()
                ->and($fresh->dry_run_report)->toBeArray();
        }

        expect(JournalEntry::query()->count())->toBe(0)
            ->and(JournalEntryLine::query()->count())->toBe(0)
            ->and(CustomerInvoice::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0)
            ->and(TaxDocumentLine::query()->count())->toBe(0);
    });

    it('detects non-zero 39900 when open AR mismatches GL AR by 500000', function () {
        $world = cdryWorld();
        $branchA = (string) $world['branchA']->id;
        $branchB = (string) $world['branchB']->id;

        $batches = cdryStageFinancialSet($world, [
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => [
                [
                    'invoice_number' => 'INV-USD-001',
                    'customer_code' => 'CUST-001',
                    'invoice_date' => '2025-12-15',
                    'due_date' => '2026-01-15',
                    'total_amount' => '25.00',
                    'outstanding_amount' => '25.00',
                    'currency_code' => 'USD',
                    'exchange_rate' => '16000',
                    'branch_code' => $branchA,
                ],
                [
                    'invoice_number' => 'INV-IDR-001',
                    'customer_code' => 'CUST-002',
                    'invoice_date' => '2025-12-20',
                    'due_date' => '2026-01-20',
                    'total_amount' => '600000.00',
                    'outstanding_amount' => '600000.00',
                    'currency_code' => 'IDR',
                    'exchange_rate' => '1',
                    'branch_code' => $branchA,
                ],
                [
                    'invoice_number' => 'INV-B-001',
                    'customer_code' => 'CUST-003',
                    'invoice_date' => '2025-12-22',
                    'due_date' => '2026-01-22',
                    'total_amount' => '100000.00',
                    'outstanding_amount' => '100000.00',
                    'currency_code' => 'IDR',
                    'exchange_rate' => '1',
                    'branch_code' => $branchB,
                ],
            ],
        ]);

        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => array_map(static fn (MigrationBatch $batch): string => $batch->ulid, array_values($batches)),
        ])->assertOk()->json('data');

        expect($data['commit_ready'])->toBeFalse()
            ->and($data['error_rows'])->toBe(0)
            ->and($data['is_balanced'])->toBeTrue()
            ->and($data['gl_ar_vs_open_ar_variance'])->toBe('-500000.00')
            ->and($data['blocking_reason_codes'])->toContain('clearing_39900_nonzero')
            ->and($data['blocking_reason_codes'])->toContain('subledger_tie_out_mismatch');

        $branchASummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchA']->id);
        $branchBSummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchB']->id);

        expect($branchASummary['net_39900_balance'])->toBe('-500000.00')
            ->and($branchASummary['is_zero'])->toBeFalse()
            ->and($branchBSummary['net_39900_balance'])->toBe('0.00')
            ->and($branchBSummary['is_zero'])->toBeTrue();

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_DRY_RUN_FAILED);
        }
    });

    it('detects branch mismatch when open AR is posted to a different branch', function () {
        $world = cdryWorld();
        $branchA = (string) $world['branchA']->id;
        $branchB = (string) $world['branchB']->id;

        $arRows = cdryDefaultFinancialRows($world)[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES];

        foreach ($arRows as &$row) {
            if ($row['branch_code'] === $branchA) {
                $row['branch_code'] = $branchB;
            }
        }
        unset($row);

        $batches = cdryStageFinancialSet($world, [
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => $arRows,
        ]);

        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => array_map(static fn (MigrationBatch $batch): string => $batch->ulid, array_values($batches)),
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        expect($data['commit_ready'])->toBeFalse()
            ->and($data['gl_ar_vs_open_ar_variance'])->toBe('0.00')
            ->and($data['blocking_reason_codes'])->toContain('clearing_39900_nonzero')
            ->and($data['blocking_reason_codes'])->toContain('subledger_tie_out_mismatch');

        $branchASummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchA']->id);
        $branchBSummary = cdrySummaryForBranch($data['clearing_39900_summary'], $world['branchB']->id);

        expect($branchASummary['net_39900_balance'])->toBe('500000.00')
            ->and($branchASummary['is_zero'])->toBeFalse()
            ->and($branchBSummary['net_39900_balance'])->toBe('-500000.00')
            ->and($branchBSummary['is_zero'])->toBeFalse();

        $branchATieOut = collect($data['branch_tie_out'])->firstWhere('branch_id', $world['branchA']->id);
        $branchBTieOut = collect($data['branch_tie_out'])->firstWhere('branch_id', $world['branchB']->id);

        expect($branchATieOut['gl_ar_vs_open_ar_variance'])->toBe('500000.00')
            ->and($branchBTieOut['gl_ar_vs_open_ar_variance'])->toBe('-500000.00');
    });

    it('rejects closed fiscal year and period closing lock', function () {
        $world = cdryWorld();
        cdryStageFinancialSet($world);
        Sanctum::actingAs($world['user']);

        $world['fiscalYear']->update(['status' => 'closed']);

        $closed = postJson('/api/data-migration/reconcile-dry-run', [
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        expect($closed['commit_ready'])->toBeFalse()
            ->and($closed['period_check']['fiscal_year_open'])->toBeFalse()
            ->and($closed['period_check']['ok'])->toBeFalse()
            ->and($closed['period_check']['code'])->toBe('fiscal_year_closed')
            ->and($closed['blocking_reason_codes'])->toContain('fiscal_year_closed');

        $world['fiscalYear']->update(['status' => 'open']);

        PeriodClosing::query()->create([
            'company_id' => $world['company']->id,
            'fiscal_year_id' => $world['fiscalYear']->id,
            'period_month' => 1,
            'period_year' => 2026,
            'closing_type' => 'monthly',
            'status' => 'closed',
            'closed_at' => now(),
        ]);

        $locked = postJson('/api/data-migration/reconcile-dry-run', [
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        expect($locked['commit_ready'])->toBeFalse()
            ->and($locked['period_check']['fiscal_year_open'])->toBeTrue()
            ->and($locked['period_check']['period_locked'])->toBeTrue()
            ->and($locked['period_check']['code'])->toBe('period_locked')
            ->and($locked['blocking_reason_codes'])->toContain('period_locked');
    });

    it('rejects rows missing an explicit branch or using an invalid branch', function () {
        $world = cdryWorld();

        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
            ['account_code' => '11110', 'debit' => '100.00', 'credit' => '0.00'],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '100.00', 'branch_code' => 'CABANG-TIDAK-ADA'],
        ], ['cutover_date' => '2026-01-01']);

        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", [
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        $errors = collect($data['batches'][0]['errors']);
        $codes = $errors->pluck('code')->all();

        expect($data['commit_ready'])->toBeFalse()
            ->and($data['error_rows'])->toBeGreaterThanOrEqual(2)
            ->and($codes)->toContain('branch_required')
            ->and($codes)->toContain('invalid_branch')
            ->and($data['batches'][0]['simulated_journal_entries'])->toBe([]);

        expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_DRY_RUN_FAILED);
    });

    it('runs a single batch preview with control-account diversion and zero live writes', function () {
        $world = cdryWorld();
        $branchA = (string) $world['branchA']->id;

        $glBatch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
            ['account_code' => '11110', 'debit' => '1000000.00', 'credit' => '0.00', 'branch_code' => $branchA],
            ['account_code' => '11200', 'debit' => '500000.00', 'credit' => '0.00', 'branch_code' => $branchA],
            ['account_code' => '21100', 'debit' => '0.00', 'credit' => '200000.00', 'branch_code' => $branchA],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '1300000.00', 'branch_code' => $branchA],
        ], ['cutover_date' => '2026-01-01']);

        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$glBatch->ulid}/dry-run", [
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        $preview = $data['batches'][0];

        expect($preview['gl_impact'])->toBeTrue()
            ->and($preview['diverted_lines'])->toHaveCount(2)
            ->and($data['commit_ready'])->toBeFalse()
            ->and($data['clearing_39900_summary'][0]['net_39900_balance'])->toBe('300000.00')
            ->and(collect($preview['simulated_journal_entries'][0]['lines'])->firstWhere('diverted_from_account_code', '11200')['account_code'] ?? null)->toBe('39900')
            ->and(collect($preview['simulated_journal_entries'][0]['lines'])->firstWhere('diverted_from_account_code', '21100')['account_code'] ?? null)->toBe('39900');

        expect($glBatch->fresh()->dry_run_report)->toBeArray()
            ->and($glBatch->fresh()->dry_run_at)->not->toBeNull()
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and(JournalEntryLine::query()->count())->toBe(0)
            ->and(CustomerInvoice::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0)
            ->and(TaxDocumentLine::query()->count())->toBe(0);
    });

    it('validates master batch duplicate codes with zero GL impact', function () {
        $world = cdryWorld();

        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [
            ['customer_code' => 'CUST-001', 'name' => 'Pelanggan Satu'],
            ['customer_code' => 'CUST-001', 'name' => 'Pelanggan Duplikat'],
        ], ['cutover_date' => '2026-01-01']);

        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", [
            'cutover_date' => '2026-01-01',
        ])->assertOk()->json('data');

        $preview = $data['batches'][0];

        expect($preview['gl_impact'])->toBeFalse()
            ->and($preview['simulated_journal_entries'])->toBe([])
            ->and($preview['master_readiness']['ready'])->toBeFalse()
            ->and($preview['master_readiness']['duplicate_codes'])->toContain('CUST-001')
            ->and($data['commit_ready'])->toBeFalse()
            ->and(collect($preview['errors'])->pluck('code')->all())->toContain('duplicate_code')
            ->and(Customer::query()->count())->toBe(0);
    });
});

describe('FinancialReportService opening cash-flow guard', function () {
    it('treats a January 1 cutover opening entry as opening cash, not current-year cash flow', function () {
        $world = cdryWorld();
        $service = app(FinancialReportService::class);
        $branchId = $world['branchA']->id;

        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0001',
            '2026-01-01',
            'posted',
            'opening',
            'CUTOVER-OB-0001',
            [['11110', 1000000, 0], ['31000', 0, 1000000]],
            $branchId,
        );
        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0002',
            '2026-03-01',
            'posted',
            'general',
            'OPS-AR-001',
            [['11110', 300000, 0], ['41000', 0, 300000]],
            $branchId,
        );
        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0003',
            '2026-04-01',
            'posted',
            'general',
            'OPS-EQUIP-001',
            [['12100', 100000, 0], ['11110', 0, 100000]],
            $branchId,
        );
        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0004',
            '2026-05-01',
            'posted',
            'general',
            'OPS-LOAN-001',
            [['11110', 200000, 0], ['22100', 0, 200000]],
            $branchId,
        );

        $opening = $service->getOpeningCashBalance($world['fiscalYear']->id, null, $world['company']->id);
        $branchOpening = $service->getOpeningCashBalance($world['fiscalYear']->id, $branchId, $world['company']->id);
        $netChange = $service->getCashNetChange($world['fiscalYear']->id, null, $world['company']->id);
        $activities = $service->getCashFlowActivityTotals($world['fiscalYear']->id, null, $world['company']->id);
        $totals = $service->getCashFlowTotals($world['fiscalYear']->id, null, null, $world['company']->id);

        expect($opening)->toBe(1000000.0)
            ->and($branchOpening)->toBe(1000000.0)
            ->and($netChange)->toBe(400000.0)
            ->and($activities['operating'])->toBe(300000.0)
            ->and($activities['investing'])->toBe(-100000.0)
            ->and($activities['financing'])->toBe(200000.0)
            ->and(round($activities['operating'] + $activities['investing'] + $activities['financing'], 2))->toBe($netChange)
            ->and($totals['net_change'])->toBe(400000.0)
            ->and(round($opening + $netChange, 2))->toBe(1400000.0);

        $cashFlowRows = collect($service->getCashFlow($world['fiscalYear']->id, null, $world['company']->id));
        $cashRow = $cashFlowRows->firstWhere('code', '11110');

        expect((float) $cashRow['inflow'])->toBe(500000.0)
            ->and((float) $cashRow['outflow'])->toBe(100000.0);
    });

    it('treats a mid-year July 1 cutover entry as opening cash rather than financing cash flow', function () {
        $world = cdryWorld();
        $service = app(FinancialReportService::class);

        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0101',
            '2026-07-01',
            'posted',
            'opening',
            'CUTOVER-OB-0002',
            [['11110', 2000000, 0], ['31000', 0, 2000000]],
            $world['branchA']->id,
        );
        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0102',
            '2026-09-01',
            'posted',
            'general',
            'OPS-AR-002',
            [['11110', 100000, 0], ['41000', 0, 100000]],
            $world['branchA']->id,
        );

        $opening = $service->getOpeningCashBalance($world['fiscalYear']->id, null, $world['company']->id);
        $netChange = $service->getCashNetChange($world['fiscalYear']->id, null, $world['company']->id);
        $activities = $service->getCashFlowActivityTotals($world['fiscalYear']->id, null, $world['company']->id);

        expect($opening)->toBe(2000000.0)
            ->and($netChange)->toBe(100000.0)
            ->and($activities['operating'])->toBe(100000.0)
            ->and($activities['investing'])->toBe(0.0)
            ->and($activities['financing'])->toBe(0.0)
            ->and(round($activities['operating'] + $activities['investing'] + $activities['financing'], 2))->toBe($netChange)
            ->and(round($opening + $netChange, 2))->toBe(2100000.0);
    });

    it('counts prior cutover and operations once in year 2 without double-counting OPENING-FY rollover', function () {
        $world = cdryWorld();
        $service = app(FinancialReportService::class);
        $branchId = $world['branchA']->id;

        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0201',
            '2026-01-01',
            'posted',
            'opening',
            'CUTOVER-OB-0003',
            [['11110', 1000000, 0], ['31000', 0, 1000000]],
            $branchId,
        );
        cdryPostJournal(
            $world['fiscalYear'],
            $world['company'],
            $world['accounts'],
            'JV-2026-0202',
            '2026-03-01',
            'posted',
            'general',
            'OPS-AR-003',
            [['11110', 400000, 0], ['41000', 0, 400000]],
            $branchId,
        );

        $fy2027 = FiscalYear::query()->create([
            'name' => '2027',
            'start_date' => '2027-01-01',
            'end_date' => '2027-12-31',
            'status' => 'open',
        ]);
        $coa2027 = CoaVersion::query()->create([
            'name' => 'COA Cutover 2027',
            'fiscal_year_id' => $fy2027->id,
            'status' => 'active',
        ]);

        $accounts2027 = [];

        foreach ([
            '11110' => ['Cash in Bank', 'asset', 'current_asset', 'debit', true],
            '31000' => ['Owner Capital', 'equity', null, 'credit', false],
            '41000' => ['Sales Revenue', 'revenue', null, 'credit', false],
        ] as $code => [$name, $type, $subType, $normalBalance, $isCashFlow]) {
            $accounts2027[$code] = Account::query()->create([
                'coa_version_id' => $coa2027->id,
                'code' => $code,
                'name' => $name,
                'type' => $type,
                'sub_type' => $subType,
                'normal_balance' => $normalBalance,
                'level' => 1,
                'is_active' => true,
                'is_cash_flow' => $isCashFlow,
            ]);
        }

        cdryPostJournal(
            $fy2027,
            $world['company'],
            $accounts2027,
            'JV-2027-0001',
            '2027-01-01',
            'posted',
            'system',
            'OPENING-FY-' . $fy2027->id,
            [['11110', 1400000, 0], ['31000', 0, 1400000]],
            $branchId,
        );
        cdryPostJournal(
            $fy2027,
            $world['company'],
            $accounts2027,
            'JV-2027-0002',
            '2027-02-01',
            'posted',
            'general',
            'OPS-AR-2027',
            [['11110', 50000, 0], ['41000', 0, 50000]],
            $branchId,
        );

        $opening2027 = $service->getOpeningCashBalance($fy2027->id, null, $world['company']->id);
        $netChange2027 = $service->getCashNetChange($fy2027->id, null, $world['company']->id);
        $activities2027 = $service->getCashFlowActivityTotals($fy2027->id, null, $world['company']->id);
        $opening2026 = $service->getOpeningCashBalance($world['fiscalYear']->id, null, $world['company']->id);
        $netChange2026 = $service->getCashNetChange($world['fiscalYear']->id, null, $world['company']->id);

        expect($opening2026)->toBe(1000000.0)
            ->and($netChange2026)->toBe(400000.0)
            ->and(round($opening2026 + $netChange2026, 2))->toBe(1400000.0)
            ->and($opening2027)->toBe(1400000.0)
            ->and($netChange2027)->toBe(50000.0)
            ->and($activities2027['operating'])->toBe(50000.0)
            ->and($activities2027['investing'])->toBe(0.0)
            ->and($activities2027['financing'])->toBe(0.0)
            ->and(round($activities2027['operating'] + $activities2027['investing'] + $activities2027['financing'], 2))->toBe($netChange2027)
            ->and(round($opening2027 + $netChange2027, 2))->toBe(1450000.0);
    });
});
