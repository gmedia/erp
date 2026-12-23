<?php

use App\Models\Account;
use App\Models\AccountMapping;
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
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\TaxDocumentLine;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\DataMigration\CutoverDryRunReconciliationService;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\FinancialReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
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

/**
 * Payload staging valid per entitas; tiap kasus negatif hanya mengubah satu field.
 * Cabang diacu lewat nama agar kasus tidak bergantung pada id dinamis.
 *
 * @param  array<string, mixed>  $overrides
 * @param  list<string>  $remove
 * @return array<string, mixed>
 */
function cdryValidPayload(string $entityType, array $overrides = [], array $remove = []): array
{
    $payload = match ($entityType) {
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => [
            'account_code' => '11110',
            'debit' => '100.00',
            'credit' => '0.00',
            'branch_code' => 'Cabang Utama',
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => [
            'invoice_number' => 'INV-100',
            'customer_code' => 'CUST-100',
            'invoice_date' => '2025-12-15',
            'due_date' => '2026-01-15',
            'total_amount' => '100.00',
            'branch_code' => 'Cabang Utama',
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => [
            'bill_number' => 'BILL-100',
            'supplier_code' => 'SUP-100',
            'bill_date' => '2025-12-15',
            'due_date' => '2026-01-15',
            'total_amount' => '100.00',
            'branch_code' => 'Cabang Utama',
        ],
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY => [
            'product_code' => 'PRD-001',
            'warehouse_code' => 'WH-A',
            'quantity' => '2',
            'unit_cost' => '50',
            'branch_code' => 'Cabang Utama',
        ],
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS => [
            'asset_code' => 'FA-100',
            'name' => 'Forklift Gudang',
            'acquisition_date' => '2025-06-01',
            'acquisition_cost' => '1000.00',
            'accumulated_depreciation' => '100.00',
            'branch_code' => 'Cabang Utama',
        ],
        MigrationPresetRegistry::ENTITY_CUSTOMERS => ['customer_code' => 'CUST-100', 'name' => 'PT Pelanggan Satu'],
        MigrationPresetRegistry::ENTITY_SUPPLIERS => ['supplier_code' => 'SUP-100', 'name' => 'CV Pemasok Satu'],
        default => ['product_code' => 'PRD-100', 'name' => 'Bahan Baku Baru'],
    };

    $payload = array_merge($payload, $overrides);

    foreach ($remove as $field) {
        unset($payload[$field]);
    }

    return $payload;
}

/**
 * Satu batch berisi satu baris per kasus; tiap baris wajib menghasilkan tepat satu error berkode.
 *
 * @param  array<string, mixed>  $world
 * @param  list<array{0: array<string, mixed>, 1: list<string>, 2: string, 3: string}>  $cases  [override, hapus, kode, field]
 * @return array<string, mixed>
 */
function cdryAssertRowErrors(array $world, string $entityType, array $cases): array
{
    $rows = array_map(
        static fn (array $case): array => cdryValidPayload($entityType, $case[0], $case[1]),
        $cases,
    );
    $batch = cdryBatch($world, $entityType, $rows, ['cutover_date' => '2026-01-01']);
    Sanctum::actingAs($world['user']);

    $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
        ->assertOk()
        ->json('data');

    $expected = [];

    foreach ($cases as $index => $case) {
        $expected[$index + 2] = [$case[2] . ':' . $case[3]];
    }

    $errors = collect($data['batches'][0]['errors']);
    $actual = $errors
        ->groupBy('row_number')
        ->map(fn ($group) => $group->map(fn (array $error): string => $error['code'] . ':' . $error['field'])->values()->all())
        ->all();

    expect($actual)->toEqual($expected)
        ->and($errors->contains(fn (array $error): bool => str_starts_with((string) $error['message'], 'data_migration.')))->toBeFalse()
        ->and($data['batches'][0]['error_rows'])->toBe(count($cases))
        ->and($data['commit_ready'])->toBeFalse()
        ->and($batch->fresh()->status)->toBe(MigrationBatch::STATUS_DRY_RUN_FAILED);

    return $data;
}

/**
 * @param  array<string, array{0: string, 1: string, 2: string|null, 3: string}>  $definitions  kode => [nama, tipe, sub tipe, saldo normal]
 * @return array<string, Account>
 */
function cdryLegacyAccounts(array $definitions, string $versionName = 'COA Legacy 2025', string $status = 'archived'): array
{
    $version = CoaVersion::query()->create(['name' => $versionName, 'fiscal_year_id' => null, 'status' => $status]);
    $accounts = [];

    foreach ($definitions as $code => [$name, $type, $subType, $normalBalance]) {
        $accounts[$code] = Account::query()->create([
            'coa_version_id' => $version->id,
            'code' => $code,
            'name' => $name,
            'type' => $type,
            'sub_type' => $subType,
            'normal_balance' => $normalBalance,
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => false,
        ]);
    }

    return $accounts;
}

function cdrySetting(string $key, string $value, string $type = 'string'): void
{
    Setting::query()->updateOrCreate(['key' => $key], ['group' => 'accounting', 'value' => $value, 'type' => $type]);
}

describe('dry-run row validation per entity', function () {
    it('reports one coded error for every invalid general ledger row', function () {
        cdryAssertRowErrors(cdryWorld(), MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
            [[], ['account_code'], 'required_field', 'account_code'],
            [['account_code' => '99999'], [], 'unknown_account', 'account_code'],
            [['debit' => 'abc'], [], 'invalid_amount', 'debit'],
            [['credit' => '-5'], [], 'invalid_amount', 'debit'],
            [['credit' => '10.00'], [], 'invalid_amount', 'debit'],
            [[], ['branch_code'], 'branch_required', 'branch_code'],
            [['branch_code' => 'Cabang Hantu'], [], 'invalid_branch', 'branch_code'],
            [['branch_id' => '999999'], [], 'invalid_branch', 'branch_code'],
            [['branch_id' => 'abc'], [], 'invalid_branch', 'branch_code'],
        ]);
    });

    it('reports one coded error for every invalid open AR row', function () {
        cdryAssertRowErrors(cdryWorld(), MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES, [
            [[], ['customer_code'], 'required_field', 'customer_code'],
            [[], ['total_amount'], 'required_field', 'total_amount'],
            [['branch_code' => 'Cabang Hantu'], [], 'invalid_branch', 'branch_code'],
            [['total_amount' => 'abc'], [], 'invalid_amount', 'outstanding_amount'],
            [['total_amount' => '-10'], [], 'invalid_amount', 'outstanding_amount'],
            [['total_amount' => '=1+1'], [], 'invalid_amount', 'outstanding_amount'],
            [['total_amount' => 'Rp'], [], 'invalid_amount', 'outstanding_amount'],
            [['total_amount' => '5,'], [], 'invalid_amount', 'outstanding_amount'],
            [['total_amount' => '12abc'], [], 'invalid_amount', 'outstanding_amount'],
            [['outstanding_amount' => 'abc'], [], 'invalid_amount', 'outstanding_amount'],
            [['outstanding_amount' => '-1'], [], 'invalid_amount', 'outstanding_amount'],
            [['paid_amount' => 'abc'], [], 'invalid_amount', 'outstanding_amount'],
            [['paid_amount' => '150.00'], [], 'invalid_amount', 'outstanding_amount'],
            [['exchange_rate' => '0'], [], 'invalid_exchange_rate', 'exchange_rate'],
            [['exchange_rate' => 'kurs'], [], 'invalid_exchange_rate', 'exchange_rate'],
            [['exchange_rate' => true], [], 'invalid_exchange_rate', 'exchange_rate'],
        ]);
    });

    it('reports one coded error for every invalid open AP row', function () {
        cdryAssertRowErrors(cdryWorld(), MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS, [
            [[], ['supplier_code'], 'required_field', 'supplier_code'],
            [['branch_code' => 'Cabang Hantu'], [], 'invalid_branch', 'branch_code'],
            [['total_amount' => 'abc'], [], 'invalid_amount', 'outstanding_amount'],
            [['paid_amount' => '150.00'], [], 'invalid_amount', 'outstanding_amount'],
            [['exchange_rate' => '0'], [], 'invalid_exchange_rate', 'exchange_rate'],
        ]);
    });

    it('reports one coded error for every invalid opening inventory row', function () {
        cdryAssertRowErrors(cdryWorld(), MigrationPresetRegistry::ENTITY_OPENING_INVENTORY, [
            [[], ['product_code'], 'required_field', 'product_code'],
            [['branch_code' => 'Cabang Hantu'], [], 'invalid_branch', 'branch_code'],
            [['product_code' => 'PRD-404'], [], 'invalid_product_reference', 'product_code'],
            [['warehouse_code' => 'WH-404'], [], 'invalid_warehouse_reference', 'warehouse_code'],
            [['bin_code' => 'BIN-404'], [], 'invalid_bin_reference', 'bin_code'],
            [['lot_number' => 'LOT-404'], [], 'invalid_lot_reference', 'lot_number'],
            [['serial_number' => 'SN-404'], [], 'invalid_serial_reference', 'serial_number'],
            [['quantity' => '0'], [], 'invalid_quantity', 'quantity'],
            [['quantity' => 'abc'], [], 'invalid_quantity', 'quantity'],
            [['unit_cost' => '-1'], [], 'invalid_unit_cost', 'unit_cost'],
            [['unit_cost' => 'abc'], [], 'invalid_unit_cost', 'unit_cost'],
        ]);
    });

    it('reports one coded error for every invalid fixed asset row', function () {
        cdryAssertRowErrors(cdryWorld(), MigrationPresetRegistry::ENTITY_FIXED_ASSETS, [
            [[], ['name'], 'required_field', 'name'],
            [['branch_code' => 'Cabang Hantu'], [], 'invalid_branch', 'branch_code'],
            [['acquisition_cost' => '-1'], [], 'invalid_acquisition_cost', 'acquisition_cost'],
            [['acquisition_cost' => 'abc'], [], 'invalid_acquisition_cost', 'acquisition_cost'],
            [['accumulated_depreciation' => 'abc'], [], 'invalid_accumulated_depreciation', 'accumulated_depreciation'],
            [['accumulated_depreciation' => '-5'], [], 'invalid_accumulated_depreciation', 'accumulated_depreciation'],
            [['accumulated_depreciation' => '2000.00'], [], 'negative_net_book_value', 'accumulated_depreciation'],
        ]);
    });

    it('validates customer rows for names, branches, duplicate codes and duplicate emails', function () {
        $world = cdryWorld();
        Customer::factory()->create(['email' => 'sudah.ada@example.com', 'company_id' => $world['company']->id]);

        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [
            ['customer_code' => 'CUST-201'],
            ['customer_code' => 'CUST-202', 'name' => 'PT Dua', 'branch_code' => 'Cabang Hantu'],
            ['customer_code' => 'CUST-203', 'name' => 'PT Tiga', 'email' => 'tiga@example.com'],
            ['customer_code' => 'CUST-204', 'name' => 'PT Empat', 'email' => 'TIGA@example.com'],
            ['customer_code' => 'CUST-205', 'name' => 'PT Lima', 'email' => 'sudah.ada@example.com'],
            ['customer_code' => 'cust-203', 'name' => 'Kode Ganda'],
            ['customer_code' => 'CUST-206', 'name' => 'PT Enam', 'branch_code' => 'Cabang Bandung'],
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $preview = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data.batches.0');

        $actual = collect($preview['errors'])
            ->mapWithKeys(fn (array $error): array => [$error['row_number'] => $error['code'] . ':' . $error['field']])
            ->all();

        expect($actual)->toBe([
            2 => 'required_field:name',
            3 => 'invalid_branch:branch_code',
            5 => 'duplicate_email:email',
            6 => 'duplicate_email:email',
            7 => 'duplicate_code:customer_code',
        ])
            ->and($preview['master_readiness']['ready'])->toBeFalse()
            ->and($preview['master_readiness']['valid_rows'])->toBe(2)
            ->and($preview['master_readiness']['duplicate_codes'])->toBe(['cust-203'])
            ->and($preview['gl_impact'])->toBeFalse();
    });

    it('validates supplier and product rows against existing master data', function () {
        $world = cdryWorld();
        Supplier::factory()->create(['email' => 'pemasok.ada@example.com', 'company_id' => $world['company']->id]);

        $suppliers = cdryBatch($world, MigrationPresetRegistry::ENTITY_SUPPLIERS, [
            ['name' => 'CV Tanpa Kode'],
            ['supplier_code' => 'SUP-301', 'name' => 'CV Satu', 'email' => 'pemasok.ada@example.com'],
            ['supplier_code' => 'SUP-302', 'name' => 'CV Dua', 'email' => 'dua@example.com'],
        ], ['cutover_date' => '2026-01-01']);
        $products = cdryBatch($world, MigrationPresetRegistry::ENTITY_PRODUCTS, [
            ['product_code' => 'PRD-001', 'name' => 'Sama dengan produk yang sudah ada'],
            ['product_code' => 'PRD-401', 'name' => 'Item A', 'category_name' => 'Kategori Hantu'],
            ['product_code' => 'PRD-402', 'name' => 'Item B', 'unit_name' => 'Satuan Hantu'],
            ['product_code' => 'PRD-403', 'name' => 'Item C', 'category_name' => $world['category']->name, 'unit_name' => $world['unit']->name],
            ['name' => 'Item Tanpa Kode'],
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => [$suppliers->ulid, $products->ulid],
        ])->assertOk()->json('data');

        $summarize = static fn (array $preview): array => collect($preview['errors'])
            ->mapWithKeys(fn (array $error): array => [$error['row_number'] => $error['code'] . ':' . $error['field']])
            ->all();

        expect($summarize($data['batches'][0]))->toBe([
            2 => 'required_field:supplier_code',
            3 => 'duplicate_email:email',
        ])
            ->and($summarize($data['batches'][1]))->toBe([
                2 => 'duplicate_code:product_code',
                3 => 'invalid_category_reference:category_name',
                4 => 'invalid_unit_reference:unit_name',
                6 => 'required_field:product_code',
            ])
            ->and($data['batches'][1]['master_readiness']['duplicate_codes'])->toBe(['PRD-001'])
            ->and($data['commit_ready'])->toBeFalse();
    });

    it('accepts codes and emails used by another company but rejects the code of a shared product', function () {
        $world = cdryWorld();
        $other = Company::factory()->create();
        Customer::factory()->create(['email' => 'pembelian@perusahaan.contoh', 'company_id' => $other->id]);
        Supplier::factory()->create(['email' => 'penjualan@perusahaan.contoh', 'company_id' => $other->id]);
        Product::factory()->create(['code' => 'PRD-501', 'company_id' => $other->id, 'branch_id' => null]);
        $shared = Product::factory()->create(['code' => 'PRD-502', 'branch_id' => null]);
        DB::table('products')->where('id', $shared->id)->update(['company_id' => null]);

        $ulids = array_map(fn (string $type, array $rows): string => cdryBatch($world, $type, $rows, ['cutover_date' => '2026-01-01'])->ulid, [
            MigrationPresetRegistry::ENTITY_CUSTOMERS,
            MigrationPresetRegistry::ENTITY_SUPPLIERS,
            MigrationPresetRegistry::ENTITY_PRODUCTS,
        ], [
            [['customer_code' => 'CUST-501', 'name' => 'PT Cahaya Nusantara', 'email' => 'pembelian@perusahaan.contoh']],
            [['supplier_code' => 'SUP-501', 'name' => 'CV Sumber Makmur', 'email' => 'penjualan@perusahaan.contoh']],
            [['product_code' => 'PRD-501', 'name' => 'Meja Kerja'], ['product_code' => 'PRD-502', 'name' => 'Kursi Kerja']],
        ]);
        Sanctum::actingAs($world['user']);

        $batches = postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => $ulids])->assertOk()->json('data.batches');

        expect($batches[0]['errors'])->toBe([])
            ->and($batches[1]['errors'])->toBe([])
            ->and($batches[2]['master_readiness']['duplicate_codes'])->toBe(['PRD-502']);
    });

    it('surfaces staged validation errors and defaults the message for rows flagged invalid', function (string $entityType) {
        $world = cdryWorld();
        $batch = cdryBatch($world, $entityType, [], ['cutover_date' => '2026-01-01']);
        cdryAddRow($batch, 2, [], MigrationStagingRow::STATUS_INVALID, ['name' => ['Nama wajib diisi'], 'kode' => 'Kode tidak dikenal']);
        cdryAddRow($batch, 3, [], MigrationStagingRow::STATUS_INVALID);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');
        $preview = $data['batches'][0];
        $errors = collect($preview['errors']);

        expect($errors->where('row_number', 2)->map(fn (array $error): string => $error['field'] . '=' . $error['message'])->values()->all())
            ->toBe(['name=Nama wajib diisi', 'kode=Kode tidak dikenal'])
            ->and($errors->where('row_number', 3)->pluck('code')->all())->toBe(['staging_invalid'])
            ->and($errors->where('row_number', 3)->first()['field'])->toBeNull()
            ->and($errors->pluck('code')->unique()->values()->all())->toBe(['staging_invalid'])
            ->and($preview['error_rows'])->toBe(2)
            ->and($preview['valid_rows'])->toBe(0)
            ->and($data['commit_ready'])->toBeFalse();
    })->with([
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
        MigrationPresetRegistry::ENTITY_CUSTOMERS,
        MigrationPresetRegistry::ENTITY_SUPPLIERS,
        MigrationPresetRegistry::ENTITY_PRODUCTS,
    ]);
});

describe('dry-run input normalisation', function () {
    it('resolves branches by id, code, name and ULID and keeps the trial balance per branch', function () {
        $world = cdryWorld();
        $branchId = (string) $world['branchA']->id;
        $equityCredit = ['account_code' => '31000', 'debit' => '0.00'];

        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
            ['account_code' => '11110', 'debit' => '100.00', 'credit' => '0.00', 'branch_id' => $branchId],
            [...$equityCredit, 'credit' => '40.00', 'branch_code' => $branchId],
            [...$equityCredit, 'credit' => '30.00', 'branch_code' => '  cabang utama  '],
            [...$equityCredit, 'credit' => '30.00', 'branch_code' => $world['branchA']->ulid],
            ['account_code' => '11110', 'debit' => '0', 'credit' => '', 'branch_code' => 'Cabang Utama'],
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');
        $preview = $data['batches'][0];

        expect($preview['error_rows'])->toBe(0)
            ->and($preview['trial_balance'])->toHaveCount(1)
            ->and($preview['trial_balance'][0])->toMatchArray([
                'branch_id' => $world['branchA']->id,
                'branch_name' => 'Cabang Utama',
                'debit' => '100.00',
                'credit' => '100.00',
                'is_balanced' => true,
            ])
            ->and($preview['simulated_journal_entries'][0]['lines'])->toHaveCount(4)
            ->and($data['commit_ready'])->toBeTrue()
            ->and($batch->fresh()->status)->toBe(MigrationBatch::STATUS_VALIDATED);
    });

    it('normalises localized and typed amounts on open AR rows', function () {
        $world = cdryWorld();
        $cases = [
            [['total_amount' => 'Rp 1.500.000,50'], '1500000.50'],
            [['total_amount' => '1,234.56'], '1234.56'],
            [['total_amount' => '1.234'], '1234.00'],
            [['total_amount' => '12,5'], '12.50'],
            [['total_amount' => 3000], '3000.00'],
            [['total_amount' => 12.5], '12.50'],
            [['total_amount' => '+75'], '75.00'],
            [['total_amount' => '1.234.567'], '1234567.00'],
            [['total_amount' => 'US$ 20'], '20.00'],
            [['total_amount' => '0'], '0.00'],
            [['total_amount' => '100.00', 'paid_amount' => '40.00'], '60.00'],
            [['total_amount' => '100.00', 'paid_amount' => '100.00'], '0.00'],
        ];

        $batch = cdryBatch(
            $world,
            MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
            array_map(static fn (array $case): array => cdryValidPayload(MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES, $case[0]), $cases),
            ['cutover_date' => '2026-01-01'],
        );
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');
        $preview = $data['batches'][0];

        $expected = [];

        foreach ($cases as $index => $case) {
            $expected[$index + 2] = $case[1];
        }

        expect($preview['error_rows'])->toBe(0)
            ->and(collect($preview['documents'])->pluck('amount', 'row_number')->all())->toBe($expected)
            ->and($data['clearing_39900_summary'][0]['subledger_ar_credit'])->toBe('2740216.06')
            ->and($preview['simulated_journal_entries'][0]['lines'])->toHaveCount(20);
    });

    it('defaults missing or blank accumulated depreciation to zero for fixed assets', function () {
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_FIXED_ASSETS;

        $batch = cdryBatch($world, $entityType, [
            cdryValidPayload($entityType),
            cdryValidPayload($entityType, ['asset_code' => 'FA-101'], ['accumulated_depreciation']),
            cdryValidPayload($entityType, ['asset_code' => 'FA-102', 'accumulated_depreciation' => '']),
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $preview = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data.batches.0');
        $documents = collect($preview['documents']);

        expect($preview['error_rows'])->toBe(0)
            ->and($documents->pluck('accumulated_depreciation')->all())->toBe(['100.00', '0.00', '0.00'])
            ->and($documents->pluck('net_book_value')->all())->toBe(['900.00', '1000.00', '1000.00']);
    });

    it('keeps zero-value open AP bills and zero-cost opening inventory out of the simulated journal', function () {
        $world = cdryWorld();
        $apType = MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS;
        $inventoryType = MigrationPresetRegistry::ENTITY_OPENING_INVENTORY;
        $apBatch = cdryBatch($world, $apType, [cdryValidPayload($apType, ['total_amount' => '0'])], ['cutover_date' => '2026-01-01']);
        $inventoryBatch = cdryBatch($world, $inventoryType, [cdryValidPayload($inventoryType, ['unit_cost' => '0'])], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => [$apBatch->ulid, $inventoryBatch->ulid],
        ])->assertOk()->json('data');

        foreach ($data['batches'] as $preview) {
            expect($preview['error_rows'])->toBe(0)
                ->and($preview['documents'])->toHaveCount(1)
                ->and($preview['simulated_journal_entries'])->toBe([]);
        }

        expect($data['batches'][0]['documents'][0]['base_amount'])->toBe('0.00')
            ->and($data['batches'][1]['documents'][0]['total_cost'])->toBe('0.00')
            ->and($data['commit_ready'])->toBeTrue();
    });
});

describe('dry-run account prerequisites', function () {
    it('reports missing control accounts for every subledger preview', function () {
        $world = cdryWorld();
        Account::query()->whereIn('code', ['11200', '21100', '11300', '12100', '12200'])->delete();

        $batches = array_map(
            static fn (string $entityType): MigrationBatch => cdryBatch($world, $entityType, [cdryValidPayload($entityType)], ['cutover_date' => '2026-01-01']),
            [
                MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
                MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
                MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
                MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
            ],
        );
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => array_map(static fn (MigrationBatch $batch): string => $batch->ulid, $batches),
        ])->assertOk()->json('data');

        expect($data['control_accounts'])->toBe([
            'ar' => null,
            'ap' => null,
            'inventory' => null,
            'fixed_asset_cost' => null,
            'accumulated_depreciation' => null,
        ])
            ->and($data['clearing_account']['code'])->toBe('39900')
            ->and(collect($data['batches'])->map(fn (array $preview): array => collect($preview['errors'])->pluck('code')->unique()->values()->all())->all())
            ->toBe(array_fill(0, 4, ['control_account_missing']))
            ->and(collect($data['batches'])->pluck('error_rows')->all())->toBe([1, 1, 1, 2])
            ->and($data['blocking_reason_codes'])->toContain('control_account_missing', 'batch_validation_failed')
            ->and($data['commit_ready'])->toBeFalse();
    });

    it('reports a missing 39900 clearing account for GL rows and every subledger preview', function () {
        $world = cdryWorld();
        Setting::query()->where('key', 'migration_opening_clearing_account_id')->delete();
        Account::query()->where('code', '39900')->delete();

        $glBatch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
            cdryValidPayload(MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, ['account_code' => '11200']),
        ], ['cutover_date' => '2026-01-01']);
        $subledgerBatches = array_map(
            static fn (string $entityType): MigrationBatch => cdryBatch($world, $entityType, [cdryValidPayload($entityType)], ['cutover_date' => '2026-01-01']),
            [
                MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
                MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
                MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
                MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
            ],
        );
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', [
            'batch_ulids' => array_map(static fn (MigrationBatch $batch): string => $batch->ulid, [$glBatch, ...$subledgerBatches]),
        ])->assertOk()->json('data');

        $errorCodes = collect($data['batches'])
            ->map(fn (array $preview): array => collect($preview['errors'])->map(fn (array $error): string => $error['code'] . ':' . ($error['field'] ?? '-'))->all())
            ->all();

        expect($data['clearing_account'])->toBeNull()
            ->and($errorCodes)->toBe([
                ['clearing_account_missing:account_code'],
                ['clearing_account_missing:-'],
                ['clearing_account_missing:-'],
                ['clearing_account_missing:-'],
                ['clearing_account_missing:-'],
            ])
            ->and($data['blocking_reason_codes'])->toContain('clearing_account_missing')
            ->and($data['commit_ready'])->toBeFalse();
    });

    it('maps configured clearing and control accounts from a legacy COA to the active one', function () {
        $world = cdryWorld();
        $legacy = cdryLegacyAccounts([
            '39900' => ['Opening Balance Clearing', 'equity', null, 'credit'],
            '11200' => ['Accounts Receivable', 'asset', 'current_asset', 'debit'],
            'INV-OLD' => ['Inventory Legacy', 'asset', 'current_asset', 'debit'],
        ]);
        AccountMapping::query()->create([
            'source_account_id' => $legacy['INV-OLD']->id,
            'target_account_id' => $world['accounts']['11300']->id,
            'type' => 'rename',
        ]);
        cdrySetting('migration_opening_clearing_account_id', (string) $legacy['39900']->id);
        cdrySetting('ar_control_account_id', (string) $legacy['11200']->id, 'integer');
        cdrySetting('ap_control_account_id', '999999999');
        cdrySetting('inventory_account_id', (string) $legacy['INV-OLD']->id);
        cdrySetting('fixed_asset_account_id', 'bukan-angka');

        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [cdryValidPayload(MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES)], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');

        expect($data['clearing_account']['id'])->toBe($world['accounts']['39900']->id)
            ->and($data['control_accounts']['ar']['id'])->toBe($world['accounts']['11200']->id)
            ->and($data['control_accounts']['ap']['id'])->toBe($world['accounts']['21100']->id)
            ->and($data['control_accounts']['inventory']['id'])->toBe($world['accounts']['11300']->id)
            ->and($data['control_accounts']['fixed_asset_cost']['id'])->toBe($world['accounts']['12100']->id);
    });

    it('resolves GL account codes through account mappings and rejects ambiguous or unmapped ones', function () {
        $world = cdryWorld();
        $legacy = cdryLegacyAccounts([
            'OLD-CASH' => ['Kas Lama', 'asset', 'current_asset', 'debit'],
            'OLD-EQUITY' => ['Modal Lama', 'equity', null, 'credit'],
            'OLD-AMBIGUOUS' => ['Akun Ganda', 'asset', 'current_asset', 'debit'],
            'OLD-UNMAPPED' => ['Akun Tanpa Pemetaan', 'asset', 'current_asset', 'debit'],
        ]);
        $secondCash = Account::query()->create([
            'coa_version_id' => $world['coaVersion']->id,
            'code' => '11120',
            'name' => 'Cash on Hand',
            'type' => 'asset',
            'sub_type' => 'current_asset',
            'normal_balance' => 'debit',
            'level' => 1,
            'is_active' => true,
            'is_cash_flow' => true,
        ]);

        foreach ([
            [$legacy['OLD-CASH']->id, $world['accounts']['11110']->id],
            [$world['accounts']['31000']->id, $legacy['OLD-EQUITY']->id],
            [$legacy['OLD-AMBIGUOUS']->id, $world['accounts']['11110']->id],
            [$legacy['OLD-AMBIGUOUS']->id, $secondCash->id],
        ] as [$sourceId, $targetId]) {
            AccountMapping::query()->create(['source_account_id' => $sourceId, 'target_account_id' => $targetId, 'type' => 'rename']);
        }

        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        $batch = cdryBatch($world, $entityType, [
            cdryValidPayload($entityType, ['account_code' => 'OLD-CASH']),
            cdryValidPayload($entityType, ['account_code' => 'OLD-EQUITY', 'debit' => '0.00', 'credit' => '100.00']),
            cdryValidPayload($entityType, ['account_code' => 'OLD-AMBIGUOUS']),
            cdryValidPayload($entityType, ['account_code' => 'OLD-UNMAPPED']),
            cdryValidPayload($entityType, ['account_code' => 'NOWHERE-0000']),
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $preview = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data.batches.0');

        expect(collect($preview['errors'])->map(fn (array $error): string => $error['row_number'] . ':' . $error['code'])->all())
            ->toBe(['4:unknown_account', '5:unknown_account', '6:unknown_account'])
            ->and(collect($preview['simulated_journal_entries'][0]['lines'])->pluck('account_code')->all())->toBe(['11110', '31000']);
    });

    it('falls back to the 39900 account by code, then to any COA version, when no clearing setting exists', function () {
        $world = cdryWorld();
        Setting::query()->where('key', 'migration_opening_clearing_account_id')->delete();
        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [cdryValidPayload(MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES)], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $byCode = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data.clearing_account');

        $legacy = cdryLegacyAccounts(['39900' => ['Opening Balance Clearing', 'equity', null, 'credit']]);
        Account::query()->whereKey($world['accounts']['39900']->id)->delete();

        $anyVersion = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data.clearing_account');

        expect($byCode['id'])->toBe($world['accounts']['39900']->id)
            ->and($anyVersion['id'])->toBe($legacy['39900']->id);
    });

    it('reports unknown accounts and null control accounts when no COA version exists', function () {
        $world = cdryWorld();
        CoaVersion::query()->delete();
        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [cdryValidPayload(MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES)], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');

        expect($data['coa_version_id'])->toBeNull()
            ->and($data['clearing_account'])->toBeNull()
            ->and($data['control_accounts'])->each->toBeNull()
            ->and(collect($data['batches'][0]['errors'])->pluck('code')->all())->toBe(['unknown_account'])
            ->and($data['commit_ready'])->toBeFalse();
    });
});

describe('dry-run batch selection and cutover date', function () {
    it('requires batch ULIDs or a cutover date', function () {
        $world = cdryWorld();
        Sanctum::actingAs($world['user']);

        postJson('/api/data-migration/reconcile-dry-run', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors('cutover_date');

        expect(fn () => app(CutoverDryRunReconciliationService::class)->reconcile($world['company']->id))
            ->toThrow(ValidationException::class);
    });

    it('rejects unknown, locked and foreign-company batches without touching them', function () {
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        $locked = cdryBatch($world, $entityType, [cdryValidPayload($entityType)], ['status' => MigrationBatch::STATUS_COMMITTED]);
        $foreign = MigrationBatch::query()->create([
            'company_id' => Company::factory()->create()->id,
            'created_by' => $world['user']->id,
            'name' => 'Cutover perusahaan lain',
            'status' => MigrationBatch::STATUS_STAGED,
            'source_system' => 'excel_standard',
            'entity_type' => $entityType,
            'total_rows' => 0,
            'valid_rows' => 0,
            'invalid_rows' => 0,
            'metadata' => [],
        ]);
        Sanctum::actingAs($world['user']);

        postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('batch_ulids');
        postJson("/api/data-migration/batches/{$locked->ulid}/dry-run")
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
        postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => [$locked->ulid]])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');
        postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => [$foreign->ulid]])->assertForbidden();
        postJson("/api/data-migration/batches/{$foreign->ulid}/dry-run")->assertForbidden();

        expect($locked->fresh()->dry_run_report)->toBeNull()
            ->and($locked->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED)
            ->and($foreign->fresh()->dry_run_report)->toBeNull()
            ->and($foreign->fresh()->status)->toBe(MigrationBatch::STATUS_STAGED);
    });

    it('discovers staged financial batches for a cutover date by metadata, row date or no date', function () {
        $world = cdryWorld();
        $gl = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        $ar = MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES;

        $included = [
            cdryBatch($world, $gl, [
                cdryValidPayload($gl),
                cdryValidPayload($gl, ['account_code' => '31000', 'debit' => '0.00', 'credit' => '100.00']),
            ], ['cutover_date' => '2026-01-01', 'name' => 'GL metadata']),
            cdryBatch($world, MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS, [
                cdryValidPayload(MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS, ['opening_date' => '2026-01-01']),
            ], ['name' => 'AP row date']),
            cdryBatch($world, MigrationPresetRegistry::ENTITY_FIXED_ASSETS, [cdryValidPayload(MigrationPresetRegistry::ENTITY_FIXED_ASSETS)], ['name' => 'FA no date']),
        ];
        $excluded = [
            'metadata mismatch' => cdryBatch($world, $ar, [cdryValidPayload($ar)], ['cutover_date' => '2026-02-01']),
            'row date mismatch' => cdryBatch($world, MigrationPresetRegistry::ENTITY_OPENING_INVENTORY, [
                cdryValidPayload(MigrationPresetRegistry::ENTITY_OPENING_INVENTORY, ['opening_date' => '2026-03-01']),
            ]),
            'empty' => cdryBatch($world, $ar, [], ['cutover_date' => '2026-01-01']),
            'committed' => cdryBatch($world, $gl, [cdryValidPayload($gl)], ['cutover_date' => '2026-01-01', 'status' => MigrationBatch::STATUS_COMMITTED]),
            'master' => cdryBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [cdryValidPayload(MigrationPresetRegistry::ENTITY_CUSTOMERS)], ['cutover_date' => '2026-01-01']),
        ];
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');

        expect(collect($data['batches'])->pluck('batch_ulid')->all())
            ->toBe(array_map(static fn (MigrationBatch $batch): string => $batch->ulid, $included))
            ->and(collect($included)->map(fn (MigrationBatch $batch): string => $batch->fresh()->status)->unique()->values()->all())
            ->toBe([MigrationBatch::STATUS_DRY_RUN_FAILED])
            ->and(collect($excluded)->map(fn (MigrationBatch $batch): string => $batch->fresh()->status)->all())
            ->toBe([
                'metadata mismatch' => MigrationBatch::STATUS_STAGED,
                'row date mismatch' => MigrationBatch::STATUS_STAGED,
                'empty' => MigrationBatch::STATUS_STAGED,
                'committed' => MigrationBatch::STATUS_COMMITTED,
                'master' => MigrationBatch::STATUS_STAGED,
            ]);
    });

    it('blocks a reconcile run when no staged financial batch matches the cutover date', function () {
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        cdryBatch($world, $entityType, [cdryValidPayload($entityType)], ['cutover_date' => '2026-02-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');

        expect($data['batches'])->toBe([])
            ->and($data['clearing_39900_summary'])->toBe([])
            ->and($data['blocking_reason_codes'])->toBe(['no_staged_batches'])
            ->and($data['commit_ready'])->toBeFalse();
    });

    it('resolves the cutover date from input, batch metadata, row opening dates, then today', function () {
        Carbon::setTestNow('2026-02-15 09:00:00');
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        Sanctum::actingAs($world['user']);

        $cases = [
            'explicit input wins over metadata' => [['cutover_date' => '2026-01-01'], [], ['cutover_date' => '2026-06-30'], '2026-06-30'],
            'batch metadata' => [['cutover_date' => '2026-03-31'], [], [], '2026-03-31'],
            'row opening date' => [[], ['opening_date' => '2026-04-30'], [], '2026-04-30'],
            'unparseable metadata falls through to the row date' => [['metadata' => ['cutover_date' => 'bukan-tanggal']], ['opening_date' => '2026-05-31'], [], '2026-05-31'],
            'blank metadata and no row date fall back to today' => [['metadata' => ['cutover_date' => '']], [], [], '2026-02-15'],
            'no date at all falls back to today' => [[], [], [], '2026-02-15'],
        ];

        $actual = [];
        $expected = [];

        foreach ($cases as $label => [$options, $rowExtra, $body, $expectedDate]) {
            $batch = cdryBatch($world, $entityType, [cdryValidPayload($entityType, $rowExtra)], $options);
            $actual[$label] = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", $body)
                ->assertOk()
                ->json('data.cutover_date');
            $expected[$label] = $expectedDate;
        }

        expect($actual)->toBe($expected);
    });

    it('blocks a cutover date outside every fiscal year and falls back to the latest COA version', function () {
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        $batch = cdryBatch($world, $entityType, [cdryValidPayload($entityType)], ['cutover_date' => '2030-06-30']);
        $draft = CoaVersion::query()->create(['name' => 'COA Draft 2030', 'fiscal_year_id' => null, 'status' => 'draft']);
        Sanctum::actingAs($world['user']);

        $withActive = postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => [$batch->ulid]])
            ->assertOk()
            ->json('data');

        $world['coaVersion']->update(['status' => 'archived']);

        $withoutActive = postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => [$batch->ulid]])
            ->assertOk()
            ->json('data');

        expect($withActive['cutover_date'])->toBe('2030-06-30')
            ->and($withActive['coa_version_id'])->toBe($world['coaVersion']->id)
            ->and($withActive['period_check']['code'])->toBe('fiscal_year_missing')
            ->and($withActive['period_check']['ok'])->toBeFalse()
            ->and($withActive['blocking_reason_codes'])->toContain('fiscal_year_missing')
            ->and($withActive['commit_ready'])->toBeFalse()
            ->and($withoutActive['coa_version_id'])->toBe($draft->id);
    });

    it('flags unsupported entity types and empty batches as structural errors', function () {
        $world = cdryWorld();
        $unsupported = cdryBatch($world, 'employees', [['employee_code' => 'EMP-001', 'name' => 'Budi Santoso']], ['cutover_date' => '2026-01-01']);
        $empty = cdryBatch($world, MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES, [], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson('/api/data-migration/reconcile-dry-run', ['batch_ulids' => [$unsupported->ulid, $empty->ulid]])
            ->assertOk()
            ->json('data');
        [$unsupportedPreview, $emptyPreview] = $data['batches'];

        expect(collect($unsupportedPreview['errors'])->pluck('code')->all())->toBe(['unsupported_entity_type'])
            ->and($unsupportedPreview['errors'][0]['row_number'])->toBeNull()
            ->and($unsupportedPreview['error_rows'])->toBe(1)
            ->and(collect($emptyPreview['errors'])->pluck('code')->all())->toBe(['empty_batch'])
            ->and($emptyPreview['error_rows'])->toBe(1)
            ->and($data['blocking_reason_codes'])->toContain('unsupported_entity_type', 'empty_batch', 'batch_validation_failed')
            ->and($data['commit_ready'])->toBeFalse();
    });

    it('skips the fiscal period requirement for a master-only dry-run without a cutover date', function () {
        $world = cdryWorld();
        $batch = cdryBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [cdryValidPayload(MigrationPresetRegistry::ENTITY_CUSTOMERS)]);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", [])
            ->assertOk()
            ->json('data');

        expect($data['period_check']['required'])->toBeFalse()
            ->and($data['period_check']['ok'])->toBeTrue()
            ->and($data['commit_ready'])->toBeTrue()
            ->and($batch->fresh()->status)->toBe(MigrationBatch::STATUS_VALIDATED);
    });

    it('blocks an unbalanced general ledger batch per branch and overall', function () {
        $world = cdryWorld();
        $entityType = MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES;
        $batch = cdryBatch($world, $entityType, [
            cdryValidPayload($entityType),
            cdryValidPayload($entityType, ['account_code' => '31000', 'debit' => '0.00', 'credit' => '60.00']),
        ], ['cutover_date' => '2026-01-01']);
        Sanctum::actingAs($world['user']);

        $data = postJson("/api/data-migration/batches/{$batch->ulid}/dry-run", ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');
        $preview = $data['batches'][0];

        expect($data['is_balanced'])->toBeFalse()
            ->and($data['total_debit'])->toBe('100.00')
            ->and($data['total_credit'])->toBe('60.00')
            ->and($data['blocking_reason_codes'])->toContain('unbalanced', 'unbalanced_branch')
            ->and($preview['trial_balance'][0]['is_balanced'])->toBeFalse()
            ->and(collect($preview['errors'])->pluck('code')->all())->toBe(['unbalanced_branch'])
            ->and($preview['errors'][0]['row_number'])->toBeNull()
            ->and($preview['error_rows'])->toBe(1)
            ->and($data['commit_ready'])->toBeFalse();
    });
});
