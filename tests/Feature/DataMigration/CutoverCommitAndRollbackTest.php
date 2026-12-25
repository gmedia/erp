<?php

use App\Models\Account;
use App\Models\ArReceipt;
use App\Models\ArReceiptAllocation;
use App\Models\Asset;
use App\Models\AssetMovement;
use App\Models\Branch;
use App\Models\CoaVersion;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerInvoice;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\MigrationBatch;
use App\Models\MigrationBatchRecord;
use App\Models\MigrationStagingRow;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\PurchaseOrderItem;
use App\Models\Setting;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplierBill;
use App\Models\SupplierBillItem;
use App\Models\TaxDocumentLine;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Services\DataMigration\Commit\AbstractCutoverCommitter;
use App\Services\DataMigration\Commit\CutoverBatchRecorder;
use App\Services\DataMigration\Commit\CutoverCommitContext;
use App\Services\DataMigration\Commit\CutoverPartnerProvisioner;
use App\Services\DataMigration\Commit\FixedAssetCommitter;
use App\Services\DataMigration\Commit\OpeningJournalPoster;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Services\DataMigration\CutoverCommitService;
use App\Services\DataMigration\MigrationPresetRegistry;
use App\Services\FinancialReportService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Traits\CreatesBranchScopedUser;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class)->group('data-migration');

beforeEach(function (): void {
    Carbon::setTestNow('2026-01-10 09:00:00');
});

afterEach(function (): void {
    Carbon::setTestNow();
});

/**
 * @return array<string, mixed>
 */
function ccrbWorld(): array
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
        'name' => 'COA Cutover Commit 2026',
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
    $user = CreatesBranchScopedUser::make(
        $branchA->id,
        ['data_migration'],
        ['data_migration.create', 'data_migration.commit', 'data_migration.rollback'],
    );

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
 */
function ccrbBatch(array $world, string $entityType, array $rows, ?string $cutoverDate = '2026-01-01'): MigrationBatch
{
    $batch = MigrationBatch::query()->create([
        'company_id' => $world['company']->id,
        'created_by' => $world['user']->id,
        'name' => 'Cutover ' . $entityType,
        'status' => MigrationBatch::STATUS_STAGED,
        'source_system' => 'excel_standard',
        'entity_type' => $entityType,
        'total_rows' => count($rows),
        'valid_rows' => count($rows),
        'invalid_rows' => 0,
        'metadata' => $cutoverDate !== null ? ['cutover_date' => $cutoverDate] : [],
    ]);

    foreach ($rows as $index => $payload) {
        MigrationStagingRow::query()->create([
            'migration_batch_id' => $batch->id,
            'company_id' => $batch->company_id,
            'row_number' => $index + 2,
            'entity_type' => $entityType,
            'status' => MigrationStagingRow::STATUS_VALID,
            'payload' => $payload,
            'normalized_payload' => $payload,
            'errors' => [],
            'validation_errors' => [],
            'validated_at' => now(),
        ]);
    }

    return $batch;
}

/**
 * @return array<string, list<array<string, mixed>>>
 */
function ccrbFinancialRows(array $world): array
{
    $a = (string) $world['branchA']->id;
    $b = (string) $world['branchB']->id;

    return [
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => [
            ['account_code' => '11110', 'debit' => '1000000.00', 'credit' => '0.00', 'branch_code' => $a],
            ['account_code' => '11200', 'debit' => '500000.00', 'credit' => '0.00', 'branch_code' => $a],
            ['account_code' => '11300', 'debit' => '300000.00', 'credit' => '0.00', 'branch_code' => $a],
            ['account_code' => '12100', 'debit' => '200000.00', 'credit' => '0.00', 'branch_code' => $a],
            ['account_code' => '12200', 'debit' => '0.00', 'credit' => '50000.00', 'branch_code' => $a],
            ['account_code' => '21100', 'debit' => '0.00', 'credit' => '200000.00', 'branch_code' => $a],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '1750000.00', 'branch_code' => $a],
            ['account_code' => '11110', 'debit' => '400000.00', 'credit' => '0.00', 'branch_code' => $b],
            ['account_code' => '11200', 'debit' => '100000.00', 'credit' => '0.00', 'branch_code' => $b],
            ['account_code' => '21100', 'debit' => '0.00', 'credit' => '150000.00', 'branch_code' => $b],
            ['account_code' => '31000', 'debit' => '0.00', 'credit' => '350000.00', 'branch_code' => $b],
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => [
            ['invoice_number' => 'INV-USD-001', 'customer_code' => 'CUST-001', 'customer_name' => 'PT Pelanggan Satu', 'invoice_date' => '2025-12-15', 'due_date' => '2026-01-15', 'total_amount' => '25.00', 'outstanding_amount' => '25.00', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'branch_code' => $a],
            ['invoice_number' => 'INV-IDR-001', 'customer_code' => 'CUST-002', 'invoice_date' => '2025-12-20', 'due_date' => '2026-01-05', 'total_amount' => '100000.00', 'outstanding_amount' => '100000.00', 'currency_code' => 'IDR', 'exchange_rate' => '1', 'branch_code' => $a],
            ['invoice_number' => 'INV-B-001', 'customer_code' => 'CUST-003', 'invoice_date' => '2025-12-22', 'due_date' => '2026-01-22', 'total_amount' => '100000.00', 'outstanding_amount' => '100000.00', 'currency_code' => 'IDR', 'exchange_rate' => '1', 'branch_code' => $b],
        ],
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => [
            ['bill_number' => 'BILL-USD-001', 'supplier_code' => 'SUP-001', 'supplier_name' => 'PT Pemasok Satu', 'bill_date' => '2025-12-15', 'due_date' => '2026-01-15', 'total_amount' => '10.00', 'outstanding_amount' => '10.00', 'currency_code' => 'USD', 'exchange_rate' => '16000', 'branch_code' => $a],
            ['bill_number' => 'BILL-IDR-001', 'supplier_code' => 'SUP-002', 'bill_date' => '2025-12-20', 'due_date' => '2026-01-20', 'total_amount' => '40000.00', 'outstanding_amount' => '40000.00', 'currency_code' => 'IDR', 'exchange_rate' => '1', 'branch_code' => $a],
            ['bill_number' => 'BILL-B-001', 'supplier_code' => 'SUP-003', 'bill_date' => '2025-12-22', 'due_date' => '2026-01-22', 'total_amount' => '150000.00', 'outstanding_amount' => '150000.00', 'currency_code' => 'IDR', 'exchange_rate' => '1', 'branch_code' => $b],
        ],
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY => [
            ['product_code' => 'PRD-001', 'warehouse_code' => 'WH-A', 'quantity' => '30', 'unit_cost' => '10000', 'branch_code' => $a],
        ],
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS => [
            ['asset_code' => 'FA-001', 'name' => 'Mesin Produksi', 'acquisition_date' => '2024-06-01', 'acquisition_cost' => '200000.00', 'accumulated_depreciation' => '50000.00', 'useful_life_months' => '60', 'branch_code' => $a],
        ],
    ];
}

/**
 * @param  array<string, list<array<string, mixed>>>  $overrides
 * @return array<string, MigrationBatch>
 */
function ccrbStage(array $world, array $overrides = []): array
{
    $batches = [];

    foreach (array_replace(ccrbFinancialRows($world), $overrides) as $entityType => $rows) {
        if ($rows !== []) {
            $batches[$entityType] = ccrbBatch($world, $entityType, $rows);
        }
    }

    return $batches;
}

/**
 * @param  array<string, MigrationBatch>  $batches
 * @return list<string>
 */
function ccrbUlids(array $batches): array
{
    return array_values(array_map(static fn (MigrationBatch $batch): string => $batch->ulid, $batches));
}

/**
 * Saldo 39900 (debit - kredit) per cabang pada jurnal terposting CUTOVER-OB-*.
 *
 * @return array<int, string>
 */
function ccrbClearingNet(): array
{
    $rows = JournalEntryLine::query()
        ->toBase()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('accounts.code', '39900')
        ->where('journal_entries.status', 'posted')
        ->where('journal_entries.reference', 'like', 'CUTOVER-OB-%')
        ->groupBy('journal_entry_lines.branch_id')
        ->orderBy('journal_entry_lines.branch_id')
        ->selectRaw('journal_entry_lines.branch_id as branch_id, SUM(journal_entry_lines.debit - journal_entry_lines.credit) as net')
        ->get();

    $net = [];

    foreach ($rows as $row) {
        $net[(int) $row->branch_id] = bcadd((string) $row->net, '0', 2);
    }

    return $net;
}

/**
 * Saldo bersih (debit - kredit) seluruh jurnal terposting untuk satu kode akun.
 */
function ccrbAccountNet(string $code, ?int $branchId = null): string
{
    $net = JournalEntryLine::query()
        ->toBase()
        ->join('journal_entries', 'journal_entries.id', '=', 'journal_entry_lines.journal_entry_id')
        ->join('accounts', 'accounts.id', '=', 'journal_entry_lines.account_id')
        ->where('accounts.code', $code)
        ->where('journal_entries.status', 'posted')
        ->when($branchId !== null, static fn ($query) => $query->where('journal_entry_lines.branch_id', $branchId))
        ->selectRaw('COALESCE(SUM(journal_entry_lines.debit - journal_entry_lines.credit), 0) as net')
        ->value('net');

    return bcadd((string) $net, '0', 2);
}

/**
 * @param  array<string, MigrationBatch>  $batches
 */
function ccrbCommit(array $batches, string $uri = '/api/data-migration/commit'): TestResponse
{
    return postJson($uri, ['batch_ulids' => ccrbUlids($batches)]);
}

/**
 * @return array{world: array<string, mixed>, batches: array<string, MigrationBatch>}
 */
function ccrbCommittedCutover(): array
{
    $world = ccrbWorld();
    $batches = ccrbStage($world);
    Sanctum::actingAs($world['user']);

    ccrbCommit($batches)->assertOk();

    return ['world' => $world, 'batches' => $batches];
}

describe('commit cutover via Bus::batch', function () {
    it('commits a full cutover chunked through Bus::batch with 39900 netting to zero per branch', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);
        $a = (int) $world['branchA']->id;
        $b = (int) $world['branchB']->id;

        $data = postJson('/api/data-migration/commit', ['cutover_date' => '2026-01-01'])
            ->assertOk()
            ->json('data');

        expect($data['status'])->toBe('committed')
            ->and($data['completed'])->toBeTrue()
            ->and($data['group_ulid'])->toHaveLength(26)
            ->and($data['job_batch_id'])->not->toBeNull()
            ->and($data['batches'])->toHaveCount(5);

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();

            expect($fresh->status)->toBe(MigrationBatch::STATUS_COMMITTED)
                ->and($fresh->committed_at)->not->toBeNull()
                ->and($fresh->metadata['commit']['group_ulid'])->toBe($data['group_ulid'])
                ->and($fresh->metadata['commit']['clearing_39900_net_by_branch'])->toBe([$a => '0.00', $b => '0.00']);
        }

        // 39900 per cabang dan saldo akun hasil subledger (kontrol AR/AP lahir dari dokumen, bukan dari TB).
        expect(ccrbClearingNet())->toBe([$a => '0.00', $b => '0.00'])
            ->and(ccrbAccountNet('11110', $a))->toBe('1000000.00')
            ->and(ccrbAccountNet('11110', $b))->toBe('400000.00')
            ->and(ccrbAccountNet('11200', $a))->toBe('500000.00')
            ->and(ccrbAccountNet('11200', $b))->toBe('100000.00')
            ->and(ccrbAccountNet('11300', $a))->toBe('300000.00')
            ->and(ccrbAccountNet('12100', $a))->toBe('200000.00')
            ->and(ccrbAccountNet('12200', $a))->toBe('-50000.00')
            ->and(ccrbAccountNet('21100', $a))->toBe('-200000.00')
            ->and(ccrbAccountNet('21100', $b))->toBe('-150000.00')
            ->and(ccrbAccountNet('31000', $a))->toBe('-1750000.00')
            ->and(ccrbAccountNet('31000', $b))->toBe('-350000.00');

        $journals = JournalEntry::query()->where('reference', 'like', 'CUTOVER-OB-%')->with('lines')->get();

        expect($journals)->toHaveCount(10)
            ->and($journals->pluck('status')->unique()->values()->all())->toBe(['posted'])
            ->and($journals->pluck('journal_type')->unique()->values()->all())->toBe(['opening'])
            ->and($journals->every(fn (JournalEntry $journal): bool => $journal->branch_id !== null))->toBeTrue()
            ->and($journals->every(fn (JournalEntry $journal): bool => bccomp((string) $journal->lines->sum('debit'), (string) $journal->lines->sum('credit'), 2) === 0))->toBeTrue()
            ->and($journals->flatMap->lines->every(fn (JournalEntryLine $line): bool => $line->branch_id !== null))->toBeTrue()
            ->and($journals->where('reference', 'CUTOVER-OB-' . $batches[MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES]->ulid))->toHaveCount(2);

        // Faktur terbuka: kurs historis, tanpa pajak, jurnal Dr AR / Cr 39900 bernilai dasar.
        $usd = CustomerInvoice::query()->where('invoice_number', 'INV-USD-001')->firstOrFail();
        $idr = CustomerInvoice::query()->where('invoice_number', 'INV-IDR-001')->firstOrFail();
        $arJournal = JournalEntry::query()->with('lines')->findOrFail($usd->journal_entry_id);
        $arBatch = $batches[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES];
        $usdRowId = MigrationStagingRow::query()->where('migration_batch_id', $arBatch->id)->where('row_number', 2)->value('id');

        expect(CustomerInvoice::query()->count())->toBe(3)
            ->and($usd->is_opening_balance)->toBeTrue()
            ->and($usd->currency)->toBe('USD')
            ->and((string) $usd->exchange_rate)->toBe('16000.000000')
            ->and((string) $usd->grand_total)->toBe('25.00')
            ->and((string) $usd->base_grand_total)->toBe('400000.00')
            ->and((string) $usd->amount_due)->toBe('25.00')
            ->and((string) $usd->amount_received)->toBe('0.00')
            ->and($usd->status)->toBe('sent')
            ->and((int) $usd->branch_id)->toBe($a)
            ->and($idr->status)->toBe('overdue')
            ->and($arJournal->reference)->toBe('CUTOVER-OB-' . $arBatch->ulid . '-' . $usdRowId)
            ->and($arJournal->source_type)->toBe(CustomerInvoice::class)
            ->and((int) $arJournal->source_id)->toBe((int) $usd->id)
            ->and((string) $arJournal->lines->firstWhere('account_id', $world['accounts']['11200']->id)->debit)->toBe('400000.00')
            ->and((string) $arJournal->lines->firstWhere('account_id', $world['accounts']['39900']->id)->credit)->toBe('400000.00')
            ->and($usd->items()->count())->toBe(1);

        // Tagihan terbuka: baris saldo awal tidak ikut 3-way match.
        $bill = SupplierBill::query()->with('items')->where('bill_number', 'BILL-USD-001')->firstOrFail();

        expect(SupplierBill::query()->count())->toBe(3)
            ->and($bill->is_opening_balance)->toBeTrue()
            ->and($bill->status)->toBe('confirmed')
            ->and((string) $bill->base_grand_total)->toBe('160000.00')
            ->and($bill->items)->toHaveCount(1)
            ->and($bill->items[0]->is_opening_balance)->toBeTrue()
            ->and($bill->items[0]->match_status)->toBe('not_required')
            ->and($bill->items[0]->purchase_order_item_id)->toBeNull()
            ->and((int) $bill->items[0]->account_id)->toBe((int) $world['accounts']['39900']->id)
            ->and(SupplierBillItem::query()->where('is_opening_balance', false)->count())->toBe(0)
            ->and(TaxDocumentLine::query()->count())->toBe(0);

        // Persediaan: movement masuk bertanggal cutover + jurnal Dr 11300 / Cr 39900.
        $movement = StockMovement::query()->firstOrFail();

        expect(StockMovement::query()->count())->toBe(1)
            ->and($movement->movement_type)->toBe('adjustment_in')
            ->and($movement->reference_type)->toBe(MigrationBatch::class)
            ->and($movement->reference_number)->toBe('CUTOVER-OB-' . $batches[MigrationPresetRegistry::ENTITY_OPENING_INVENTORY]->ulid)
            ->and((string) $movement->quantity_in)->toBe('30.00')
            ->and((string) $movement->unit_cost)->toBe('10000.00')
            ->and((string) $movement->balance_after)->toBe('30.00')
            ->and($movement->moved_at->toDateString())->toBe('2026-01-01');

        // Aset tetap.
        $asset = Asset::query()->firstOrFail();

        expect(Asset::query()->count())->toBe(1)
            ->and($asset->asset_code)->toBe('FA-001')
            ->and((string) $asset->purchase_cost)->toBe('200000.00')
            ->and((string) $asset->accumulated_depreciation)->toBe('50000.00')
            ->and((string) $asset->book_value)->toBe('150000.00')
            ->and((int) $asset->branch_id)->toBe($a)
            ->and($asset->status)->toBe('active')
            ->and($asset->depreciation_start_date->toDateString())->toBe('2026-01-01');

        // Jejak batch: setiap record yang dibuat tercatat (polimorfik) beserta pihak lawan yang disediakan.
        $arRecords = MigrationBatchRecord::query()
            ->where('migration_batch_id', $batches[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES]->id)
            ->get()
            ->countBy('record_type')
            ->all();

        expect($arRecords)->toBe([
            Customer::class => 3,
            CustomerInvoice::class => 3,
            JournalEntry::class => 3,
        ])
            ->and(Customer::query()->count())->toBe(3)
            ->and(Supplier::query()->count())->toBe(3)
            ->and(Customer::query()->where('name', 'PT Pelanggan Satu')->count())->toBe(1)
            ->and(MigrationStagingRow::query()->where('status', '!=', MigrationStagingRow::STATUS_COMMITTED)->count())->toBe(0);

        // Neraca & arus kas: saldo kas cutover adalah saldo awal, bukan arus kas periode.
        $service = app(FinancialReportService::class);
        $fiscalYearId = $world['fiscalYear']->id;
        $companyId = $world['company']->id;
        $totals = $service->getTrialBalanceTotals($fiscalYearId, null, $companyId);
        $sheet = $service->getBalanceSheet($fiscalYearId, null, null, $companyId)['totals'];

        expect($service->getOpeningCashBalance($fiscalYearId, null, $companyId))->toBe(1400000.0)
            ->and($service->getOpeningCashBalance($fiscalYearId, $a, $companyId))->toBe(1000000.0)
            ->and($service->getOpeningCashBalance($fiscalYearId, $b, $companyId))->toBe(400000.0)
            ->and($service->getCashNetChange($fiscalYearId, null, $companyId))->toBe(0.0)
            ->and($totals['total_debit'])->toBe($totals['total_credit'])
            ->and((float) $sheet['assets'])->toBe(2450000.0)
            ->and((float) $sheet['liabilities'])->toBe(350000.0)
            ->and((float) $sheet['equity'])->toBe(2100000.0)
            ->and(round((float) $sheet['assets'] - (float) $sheet['liabilities'] - (float) $sheet['equity'], 2))->toBe(0.0);
    });

    it('releases the company lock and refuses a second commit of the same batches', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);

        ccrbCommit($batches)->assertOk();

        $lock = Cache::lock('cutover:' . $world['company']->id, 10);

        expect($lock->get())->toBeTrue();
        $lock->release();

        ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.commit_invalid_status');

        expect(JournalEntry::query()->count())->toBe(10);
    });

    it('rejects a commit while another cutover holds the company lock', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);

        $lock = Cache::lock('cutover:' . $world['company']->id, 60);
        expect($lock->get())->toBeTrue();

        ccrbCommit($batches)
            ->assertStatus(409)
            ->assertJsonPath('error_code', 'data_migration.cutover_in_progress');

        $lock->release();

        expect(JournalEntry::query()->count())->toBe(0)
            ->and(MigrationBatch::query()->where('status', '!=', MigrationBatch::STATUS_STAGED)->count())->toBe(0);
    });

    it('refuses to commit or roll back batches that belong to another company', function () {
        $world = ccrbWorld();
        $foreign = MigrationBatch::query()->create([
            'company_id' => Company::factory()->create()->id,
            'name' => 'Cutover perusahaan lain',
            'status' => MigrationBatch::STATUS_STAGED,
            'entity_type' => MigrationPresetRegistry::ENTITY_CUSTOMERS,
        ]);
        Sanctum::actingAs($world['user']);

        postJson('/api/data-migration/commit', ['batch_ulids' => [$foreign->ulid]])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson('/api/data-migration/rollback', ['batch_ulids' => [$foreign->ulid]])
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'company.scope_forbidden');
        postJson("/api/data-migration/batches/{$foreign->ulid}/commit")->assertStatus(403);
        postJson("/api/data-migration/batches/{$foreign->ulid}/rollback")->assertStatus(403);

        expect($foreign->fresh()->status)->toBe(MigrationBatch::STATUS_STAGED)
            ->and(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();
    });

    it('requires the commit permission', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        $reader = CreatesBranchScopedUser::make($world['branchA']->id, ['data_migration'], ['data_migration.create']);
        Sanctum::actingAs($reader);

        ccrbCommit($batches)->assertForbidden();
        postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])->assertForbidden();

        expect(JournalEntry::query()->count())->toBe(0);
    });
});

describe('pre-commit gate', function () {
    it('blocks the commit with 422 when 39900 is not zero for a branch and posts nothing', function () {
        $world = ccrbWorld();
        $rows = ccrbFinancialRows($world);
        $rows[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES][1]['total_amount'] = '600000.00';
        $rows[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES][1]['outstanding_amount'] = '600000.00';
        $batches = ccrbStage($world, [MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => $rows[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES]]);
        Sanctum::actingAs($world['user']);

        $response = ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.not_commit_ready');

        expect($response->json('data.blocking_reason_codes'))->toContain('clearing_39900_nonzero')
            ->and($response->json('data.non_zero_39900_branches.0.branch_id'))->toBe($world['branchA']->id)
            ->and(JournalEntry::query()->count())->toBe(0)
            ->and(CustomerInvoice::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0)
            ->and(StockMovement::query()->count())->toBe(0)
            ->and(Asset::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0);

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_DRY_RUN_FAILED);
        }

        expect(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();
    });

    it('blocks the commit when the fiscal period is locked or the fiscal year is closed', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);

        PeriodClosing::query()->create([
            'company_id' => $world['company']->id,
            'fiscal_year_id' => $world['fiscalYear']->id,
            'period_month' => 1,
            'period_year' => 2026,
            'closing_type' => 'monthly',
            'status' => 'closed',
            'closed_at' => now(),
        ]);

        $locked = ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.not_commit_ready');

        expect($locked->json('data.period_check.code'))->toBe('period_locked')
            ->and(JournalEntry::query()->count())->toBe(0);

        PeriodClosing::query()->delete();
        $world['fiscalYear']->update(['status' => 'closed']);

        $closed = ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.not_commit_ready');

        expect($closed->json('data.period_check.code'))->toBe('fiscal_year_closed')
            ->and(JournalEntry::query()->count())->toBe(0);
    });

    it('blocks the commit when a staged row has validation errors', function () {
        $world = ccrbWorld();
        $rows = ccrbFinancialRows($world);
        $rows[MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES][0]['branch_code'] = 'CABANG-TIDAK-ADA';
        $batches = ccrbStage($world, [MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => $rows[MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES]]);
        Sanctum::actingAs($world['user']);

        $response = ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.not_commit_ready');

        expect($response->json('data.error_rows'))->toBeGreaterThanOrEqual(1)
            ->and(JournalEntry::query()->count())->toBe(0);
    });

    it('rejects invoice numbers that already exist before posting anything', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        CustomerInvoice::factory()->create(['invoice_number' => 'INV-IDR-001']);
        Sanctum::actingAs($world['user']);

        $response = ccrbCommit($batches)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.commit_duplicate_documents');

        expect($response->json('data.collisions.0.value'))->toBe('INV-IDR-001')
            ->and($response->json('data.collisions.0.reason'))->toBe('already_exists')
            ->and(JournalEntry::query()->where('reference', 'like', 'CUTOVER-OB-%')->count())->toBe(0)
            ->and($batches[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES]->fresh()->status)->toBe(MigrationBatch::STATUS_VALIDATED);
    });

    it('rejects an asset code of the same company but accepts one used by another company', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        $foreign = Asset::factory()->create(['asset_code' => 'FA-001', 'company_id' => Company::factory()->create()->id]);
        $own = Asset::factory()->create(['asset_code' => 'FA-001', 'company_id' => $world['company']->id]);
        $own->delete();
        Sanctum::actingAs($world['user']);

        $response = ccrbCommit($batches)->assertStatus(422)->assertJsonPath('error_code', 'data_migration.commit_duplicate_documents');
        expect($response->json('data.collisions'))->toBe([['column' => 'assets.asset_code', 'value' => 'FA-001', 'reason' => 'already_exists']]);

        $own->forceDelete();
        ccrbCommit($batches)->assertOk();
        expect(Asset::query()->where('asset_code', 'FA-001')->orderBy('id')->pluck('company_id')->all())
            ->toBe([$foreign->company_id, $world['company']->id]);
    });
});

describe('failed commit compensation', function () {
    it('aborts atomically on the sync queue, marks batches failed, and releases the company lock', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);

        app()->bind(FixedAssetCommitter::class, fn () => new class(app(OpeningJournalPoster::class), app(CutoverBatchRecorder::class), app(CutoverPartnerProvisioner::class), app(CutoverAccountResolver::class)) extends AbstractCutoverCommitter
        {
            public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
            {
                throw new RuntimeException('forced chunk failure');
            }
        });

        ccrbCommit($batches)
            ->assertStatus(500)
            ->assertJsonPath('error_code', 'data_migration.commit_failed');

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();

            expect($fresh->status)->toBe(MigrationBatch::STATUS_FAILED)
                ->and($fresh->committed_at)->toBeNull()
                ->and($fresh->metadata['commit_failure']['compensated'])->toBeTrue()
                ->and($fresh->metadata['commit_failure']['message'])->toContain('forced chunk failure');
        }

        // Antrean sync menjalankan seluruh potongan di dalam satu transaksi dispatch: kegagalan membatalkan semuanya.
        expect(JournalEntry::query()->count())->toBe(0)
            ->and(CustomerInvoice::query()->count())->toBe(0)
            ->and(SupplierBill::query()->count())->toBe(0)
            ->and(StockMovement::query()->count())->toBe(0)
            ->and(Asset::query()->count())->toBe(0)
            ->and(Customer::query()->count())->toBe(0)
            ->and(MigrationBatchRecord::query()->count())->toBe(0)
            ->and(MigrationStagingRow::query()->where('status', MigrationStagingRow::STATUS_COMMITTED)->count())->toBe(0)
            ->and(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();
    });

    it('reverses the journals of chunks that committed before the failure when compensating', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $ids = array_values(array_map(static fn (MigrationBatch $batch): int => (int) $batch->id, $batches));

        // Antrean nyata: potongan sudah commit sendiri-sendiri, lalu worker gagal sebelum finalisasi.
        MigrationBatch::query()->whereIn('id', $ids)->update(['status' => MigrationBatch::STATUS_COMMITTING, 'committed_at' => null]);

        app(CutoverCommitService::class)->compensate((int) $world['company']->id, $ids, $world['user']->id, new RuntimeException('simulated worker crash'));

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();

            expect($fresh->status)->toBe(MigrationBatch::STATUS_FAILED)
                ->and($fresh->metadata['commit_failure']['compensated'])->toBeTrue()
                ->and($fresh->metadata['commit_failure']['message'])->toContain('simulated worker crash');
        }

        // Jurnal sempat terposting lalu dibalik: tidak ada saldo tersisa di akun mana pun, tidak ada hard delete.
        expect(JournalEntry::query()->count())->toBe(20)
            ->and(JournalEntry::query()->where('description', 'like', 'Reversal%')->count())->toBe(10)
            ->and(CustomerInvoice::query()->where('status', 'void')->count())->toBe(3)
            ->and(SupplierBill::query()->where('status', 'void')->count())->toBe(3)
            ->and(Asset::query()->count())->toBe(0)
            ->and(StockMovement::query()->where('movement_type', 'adjustment_reversal')->count())->toBe(1)
            ->and(MigrationStagingRow::query()->where('status', MigrationStagingRow::STATUS_ROLLED_BACK)->count())->toBe(MigrationStagingRow::query()->count())
            ->and(ccrbClearingNet())->toBe([(int) $world['branchA']->id => '0.00', (int) $world['branchB']->id => '0.00']);

        foreach (array_keys($world['accounts']) as $code) {
            expect(ccrbAccountNet($code))->toBe('0.00');
        }

        // Batch gagal terkompensasi tidak dapat di-rollback lagi (bukan committed).
        postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_not_committed');
    });
});

describe('queued execution on a real queue connection', function () {
    /**
     * Menjalankan worker antrean di proses yang sama (koneksi `database`), seperti worker produksi: setiap
     * potongan berjalan sebagai job terpisah dan callback batch dideserialisasi dari payload.
     */
    function ccrbUseDatabaseQueue(): void
    {
        config(['queue.default' => 'database']);
        app('queue')->setDefaultDriver('database');
    }

    function ccrbRunWorker(): void
    {
        $worker = app('queue.worker');
        $worker->shouldQuit = false;
        $worker->paused = false;

        Artisan::call('queue:work', [
            '--stop-when-empty' => true,
            '--sleep' => 0,
            '--tries' => 1,
            '--queue' => 'default',
            '--memory' => 4096,
            '--force' => true,
        ]);

        expect(DB::table('jobs')->count())->toBe(0);
    }

    it('holds the company lock until the batch finishes and commits chunk jobs run by a worker', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);
        ccrbUseDatabaseQueue();

        $response = ccrbCommit($batches)->assertStatus(202);

        expect($response->json('data.status'))->toBe('committing')
            ->and($response->json('data.completed'))->toBeFalse()
            ->and($response->json('data.job_batch_id'))->not->toBeNull()
            ->and(JournalEntry::query()->count())->toBe(0);

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTING);
        }

        // Kunci perusahaan tetap dipegang selama job belum selesai: commit/rollback lain ditolak 409.
        ccrbCommit($batches)->assertStatus(409)->assertJsonPath('error_code', 'data_migration.cutover_in_progress');
        postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])->assertStatus(409);

        ccrbRunWorker();

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED);
        }

        expect(JournalEntry::query()->count())->toBe(10)
            ->and(ccrbClearingNet())->toBe([(int) $world['branchA']->id => '0.00', (int) $world['branchB']->id => '0.00'])
            ->and(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();
    });

    it('compensates a queued commit whose chunk fails with reversal journals and releases the lock', function () {
        $world = ccrbWorld();
        $batches = ccrbStage($world);
        Sanctum::actingAs($world['user']);
        ccrbUseDatabaseQueue();

        app()->bind(FixedAssetCommitter::class, fn () => new class(app(OpeningJournalPoster::class), app(CutoverBatchRecorder::class), app(CutoverPartnerProvisioner::class), app(CutoverAccountResolver::class)) extends AbstractCutoverCommitter
        {
            public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
            {
                throw new RuntimeException('queued chunk failure');
            }
        });

        ccrbCommit($batches)->assertStatus(202);
        ccrbRunWorker();

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();

            expect($fresh->status)->toBe(MigrationBatch::STATUS_FAILED)
                ->and($fresh->metadata['commit_failure']['compensated'])->toBeTrue()
                ->and($fresh->metadata['commit_failure']['message'])->toContain('queued chunk failure');
        }

        // Potongan GL/AR/AP/persediaan sempat commit sendiri-sendiri lalu dibalik (tanpa hard delete).
        expect(JournalEntry::query()->count())->toBe(18)
            ->and(JournalEntry::query()->where('description', 'like', 'Reversal%')->count())->toBe(9)
            ->and(CustomerInvoice::query()->where('status', 'void')->count())->toBe(3)
            ->and(SupplierBill::query()->where('status', 'void')->count())->toBe(3)
            ->and(Asset::query()->count())->toBe(0)
            ->and(ccrbClearingNet())->toBe([(int) $world['branchA']->id => '0.00', (int) $world['branchB']->id => '0.00'])
            ->and(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();

        foreach (array_keys($world['accounts']) as $code) {
            expect(ccrbAccountNet($code))->toBe('0.00');
        }
    });
});

describe('master batches', function () {
    it('commits and rolls back master batches per batch while financial batches require the group commit', function () {
        $world = ccrbWorld();
        $a = (string) $world['branchA']->id;
        $customers = ccrbBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [
            ['customer_code' => 'CUST-M01', 'name' => 'Toko Maju Jaya', 'email' => 'maju@example.com', 'phone' => '0215550101', 'address' => 'Jl. Merdeka 1', 'city' => 'Jakarta', 'tax_id' => '1234567890123456', 'branch_code' => $a, 'credit_limit' => '5000000'],
            ['customer_code' => 'CUST-M02', 'name' => 'Toko Sentosa'],
        ], null);
        $suppliers = ccrbBatch($world, MigrationPresetRegistry::ENTITY_SUPPLIERS, [
            ['supplier_code' => 'SUP-M01', 'name' => 'CV Bahan Baku', 'email' => 'bahan@example.com', 'branch_code' => $a],
        ], null);
        $products = ccrbBatch($world, MigrationPresetRegistry::ENTITY_PRODUCTS, [
            ['product_code' => 'PRD-M01', 'name' => 'Produk Baru', 'category_name' => $world['category']->name, 'unit_name' => $world['unit']->name, 'cost_price' => '1500', 'selling_price' => '2500', 'branch_code' => $a],
        ], null);
        Sanctum::actingAs($world['user']);

        foreach ([$customers, $suppliers, $products] as $batch) {
            $response = postJson("/api/data-migration/batches/{$batch->ulid}/commit")->assertOk();

            expect($response->json('data.status'))->toBe('committed')
                ->and($batch->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED);
        }

        $customer = Customer::query()->where('name', 'Toko Maju Jaya')->firstOrFail();
        $product = Product::query()->where('code', 'PRD-M01')->firstOrFail();

        expect(Customer::query()->count())->toBe(2)
            ->and($customer->email)->toBe('maju@example.com')
            ->and((int) $customer->company_id)->toBe((int) $world['company']->id)
            ->and((int) $customer->branch_id)->toBe((int) $world['branchA']->id)
            ->and((string) $customer->credit_limit)->toBe('5000000.00')
            ->and($customer->npwp_16)->toBe('1234567890123456')
            ->and(Customer::query()->where('name', 'Toko Sentosa')->value('email'))->toEndWith('@cutover.invalid')
            ->and(Supplier::query()->where('name', 'CV Bahan Baku')->count())->toBe(1)
            ->and((string) $product->cost)->toBe('1500.00')
            ->and((int) $product->product_category_id)->toBe((int) $world['category']->id)
            ->and(MigrationBatchRecord::query()->where('migration_batch_id', $customers->id)->where('metadata->external_code', 'CUST-M01')->exists())->toBeTrue()
            ->and(JournalEntry::query()->count())->toBe(0);

        $financial = ccrbBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, ccrbFinancialRows($world)[MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES]);

        postJson("/api/data-migration/batches/{$financial->ulid}/commit")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.commit_requires_group');

        $rollback = postJson("/api/data-migration/batches/{$customers->ulid}/rollback")->assertOk();

        expect($rollback->json('data.status'))->toBe('rolled_back')
            ->and($customers->fresh()->status)->toBe(MigrationBatch::STATUS_ROLLED_BACK)
            ->and($customers->fresh()->rolled_back_at)->not->toBeNull()
            ->and(Customer::query()->count())->toBe(0)
            ->and(Supplier::query()->count())->toBe(1);

        postJson("/api/data-migration/batches/{$customers->ulid}/rollback")
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_not_committed');
    });

    it('links open AR invoices to customers created by a committed master batch through the external code trail', function () {
        $world = ccrbWorld();
        $a = (string) $world['branchA']->id;
        $customers = ccrbBatch($world, MigrationPresetRegistry::ENTITY_CUSTOMERS, [
            ['customer_code' => 'CUST-M01', 'name' => 'Toko Maju Jaya', 'email' => 'maju@example.com', 'branch_code' => $a],
        ], null);
        Sanctum::actingAs($world['user']);

        postJson("/api/data-migration/batches/{$customers->ulid}/commit")->assertOk();

        $customer = Customer::query()->firstOrFail();
        $group = [
            ccrbBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
                ['account_code' => '11200', 'debit' => '100000.00', 'credit' => '0.00', 'branch_code' => $a],
                ['account_code' => '31000', 'debit' => '0.00', 'credit' => '100000.00', 'branch_code' => $a],
            ]),
            ccrbBatch($world, MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES, [
                ['invoice_number' => 'INV-M-001', 'customer_code' => 'CUST-M01', 'invoice_date' => '2025-12-20', 'due_date' => '2026-02-01', 'total_amount' => '100000.00', 'outstanding_amount' => '100000.00', 'currency_code' => 'IDR', 'exchange_rate' => '1', 'branch_code' => $a],
            ]),
        ];

        ccrbCommit($group)->assertOk();

        expect(Customer::query()->count())->toBe(1)
            ->and((int) CustomerInvoice::query()->where('invoice_number', 'INV-M-001')->value('customer_id'))->toBe((int) $customer->id)
            ->and(ccrbClearingNet())->toBe([(int) $world['branchA']->id => '0.00']);
    });
});

describe('two-tier compensating rollback', function () {
    it('posts compensating reversal journals and nets trial balance and opening cash back to zero', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $a = (int) $world['branchA']->id;
        $b = (int) $world['branchB']->id;
        $originalIds = JournalEntry::query()->orderBy('id')->pluck('id')->all();
        $service = app(FinancialReportService::class);
        $fiscalYearId = $world['fiscalYear']->id;
        $companyId = $world['company']->id;

        expect($originalIds)->toHaveCount(10)
            ->and($service->getOpeningCashBalance($fiscalYearId, null, $companyId))->toBe(1400000.0);

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])->assertOk();

        // Tidak ada jurnal yang dihapus keras; setiap jurnal asli punya satu pembalik bertipe opening.
        $reversals = JournalEntry::query()->whereNotIn('id', $originalIds)->orderBy('id')->get();

        expect(JournalEntry::query()->whereIn('id', $originalIds)->count())->toBe(10)
            ->and($reversals)->toHaveCount(10)
            ->and($reversals->pluck('journal_type')->unique()->values()->all())->toBe(['opening'])
            ->and($reversals->pluck('status')->unique()->values()->all())->toBe(['posted'])
            ->and($reversals->every(fn (JournalEntry $journal): bool => str_starts_with((string) $journal->reference, 'CUTOVER-OB-') && str_starts_with($journal->description, 'Reversal')))->toBeTrue()
            ->and($response->json('data.reversal_journals'))->toHaveCount(10)
            ->and($response->json('data.status'))->toBe('rolled_back')
            ->and($response->json('data.clearing_39900_net_by_branch'))->toBe([$a => '0.00', $b => '0.00']);

        // Buku besar: setiap akun kembali nol per cabang; saldo kas awal dan arus kas ikut nol bersih.
        foreach (array_keys($world['accounts']) as $code) {
            expect(ccrbAccountNet($code))->toBe('0.00')
                ->and(ccrbAccountNet($code, $a))->toBe('0.00')
                ->and(ccrbAccountNet($code, $b))->toBe('0.00');
        }

        $trialBalance = $service->getTrialBalance($fiscalYearId, null, $companyId);

        expect((float) array_sum(array_column($trialBalance, 'debit')))->toBe(0.0)
            ->and((float) array_sum(array_column($trialBalance, 'credit')))->toBe(0.0)
            ->and($service->getOpeningCashBalance($fiscalYearId, null, $companyId))->toBe(0.0)
            ->and($service->getOpeningCashBalance($fiscalYearId, $a, $companyId))->toBe(0.0)
            ->and($service->getOpeningCashBalance($fiscalYearId, $b, $companyId))->toBe(0.0)
            ->and($service->getCashNetChange($fiscalYearId, null, $companyId))->toBe(0.0);

        // Dokumen subledger: void (amount_due 0), stok dibalik, aset dibersihkan, master dinonaktifkan karena masih dirujuk.
        $stock = StockMovement::query()->orderBy('id')->get();

        expect(CustomerInvoice::query()->where('status', 'void')->count())->toBe(3)
            ->and(CustomerInvoice::query()->where('amount_due', '!=', 0)->count())->toBe(0)
            ->and(SupplierBill::query()->where('status', 'void')->count())->toBe(3)
            ->and(SupplierBill::query()->where('amount_due', '!=', 0)->count())->toBe(0)
            ->and($stock)->toHaveCount(2)
            ->and($stock[1]->movement_type)->toBe('adjustment_reversal')
            ->and((string) $stock[1]->quantity_out)->toBe('30.00')
            ->and((string) $stock[1]->balance_after)->toBe('0.00')
            ->and(Asset::withTrashed()->count())->toBe(0)
            ->and(Customer::query()->where('status', 'inactive')->count())->toBe(3)
            ->and(Supplier::query()->where('status', 'inactive')->count())->toBe(3);

        foreach ($batches as $batch) {
            $fresh = $batch->fresh();

            expect($fresh->status)->toBe(MigrationBatch::STATUS_ROLLED_BACK)
                ->and($fresh->rolled_back_at)->not->toBeNull();
        }

        expect(MigrationStagingRow::query()->where('status', MigrationStagingRow::STATUS_ROLLED_BACK)->count())->toBe(MigrationStagingRow::query()->count());

        postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_not_committed');
    });

    it('rolls back a single financial batch through the batch endpoint and reports the resulting 39900 imbalance', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $a = (int) $world['branchA']->id;
        $assets = $batches[MigrationPresetRegistry::ENTITY_FIXED_ASSETS];

        $response = postJson("/api/data-migration/batches/{$assets->ulid}/rollback")->assertOk();

        expect($assets->fresh()->status)->toBe(MigrationBatch::STATUS_ROLLED_BACK)
            ->and(Asset::query()->count())->toBe(0)
            ->and($response->json('data.reversal_journals'))->toHaveCount(1)
            ->and($response->json('data.clearing_39900_net_by_branch'))->toBe([$a => '150000.00', (int) $world['branchB']->id => '0.00'])
            ->and($batches[MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES]->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED);
    });

    it('rejects the rollback with 422 when a migrated invoice has an AR receipt allocation and reverses nothing', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $invoice = CustomerInvoice::query()->where('invoice_number', 'INV-IDR-001')->firstOrFail();
        $receipt = ArReceipt::factory()->create([
            'customer_id' => $invoice->customer_id,
            'branch_id' => $invoice->branch_id,
            'fiscal_year_id' => $invoice->fiscal_year_id,
            'status' => 'confirmed',
            'total_amount' => '1000.00',
            'total_allocated' => '1000.00',
            'total_unallocated' => '0.00',
        ]);
        ArReceiptAllocation::factory()->create([
            'ar_receipt_id' => $receipt->id,
            'customer_invoice_id' => $invoice->id,
            'allocated_amount' => '1000.00',
        ]);
        $invoice->forceFill(['amount_received' => '1000.00'])->save();
        $invoice->updatePaymentStatus();
        $journalCount = JournalEntry::query()->count();

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_downstream_activity');

        $problem = collect($response->json('data.blocking_records'))->firstWhere('number', 'INV-IDR-001');

        expect($problem['record_type'])->toBe('customer_invoice')
            ->and($problem['reasons'])->toContain('ar_receipt_allocation')
            ->and($problem['reasons'])->toContain('amount_received')
            ->and(JournalEntry::query()->count())->toBe($journalCount)
            ->and(CustomerInvoice::query()->where('status', 'void')->count())->toBe(0)
            ->and(Asset::query()->count())->toBe(1);

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED);
        }

        expect(Cache::lock('cutover:' . $world['company']->id, 10)->get())->toBeTrue();
    });

    it('rejects the rollback with 422 while a migrated invoice has an active down payment', function () {
        ['batches' => $batches] = ccrbCommittedCutover();
        $invoice = CustomerInvoice::query()->where('invoice_number', 'INV-IDR-001')->firstOrFail();
        $invoice->updateBalance(['down_payment_applied' => '1000.00']);

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_downstream_activity');

        expect(collect($response->json('data.blocking_records'))->firstWhere('number', 'INV-IDR-001')['reasons'])->toContain('down_payment_applied')
            ->and($invoice->fresh()->status)->toBe('partially_paid');
    });

    it('rejects the rollback with 422 when a fiscal period of the opening journals is now closed', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $journalCount = JournalEntry::query()->count();

        PeriodClosing::query()->create([
            'company_id' => $world['company']->id,
            'fiscal_year_id' => $world['fiscalYear']->id,
            'period_month' => 1,
            'period_year' => 2026,
            'closing_type' => 'monthly',
            'status' => 'closed',
            'closed_at' => now(),
        ]);

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_period_closed');

        expect($response->json('data.closed_periods.0.reason'))->toBe('period_locked')
            ->and(JournalEntry::query()->count())->toBe($journalCount)
            ->and(CustomerInvoice::query()->where('status', 'void')->count())->toBe(0);

        foreach ($batches as $batch) {
            expect($batch->fresh()->status)->toBe(MigrationBatch::STATUS_COMMITTED);
        }
    });

    it('rejects the rollback when opening stock was already consumed downstream', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $journalCount = JournalEntry::query()->count();

        StockMovement::query()->create([
            'company_id' => $world['company']->id,
            'product_id' => $world['product']->id,
            'warehouse_id' => $world['warehouse']->id,
            'movement_type' => 'sales',
            'quantity_in' => 0,
            'quantity_out' => '25.00',
            'balance_after' => '5.00',
            'unit_cost' => '10000.00',
            'reference_type' => 'test',
            'reference_id' => 1,
            'reference_number' => 'DO-0001',
            'moved_at' => '2026-01-05 10:00:00',
        ]);

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_downstream_activity');

        expect(collect($response->json('data.blocking_records'))->pluck('reasons')->flatten()->all())->toContain('stock_would_go_negative')
            ->and(JournalEntry::query()->count())->toBe($journalCount)
            ->and(StockMovement::query()->where('movement_type', 'adjustment_reversal')->count())->toBe(0);
    });

    it('rejects the rollback when a migrated asset already has activity', function () {
        ['world' => $world, 'batches' => $batches] = ccrbCommittedCutover();
        $journalCount = JournalEntry::query()->count();

        AssetMovement::factory()->create(['asset_id' => Asset::query()->firstOrFail()->id]);

        $response = postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'data_migration.rollback_downstream_activity');

        expect(collect($response->json('data.blocking_records'))->firstWhere('record_type', 'asset')['reasons'])->toContain('asset_movement')
            ->and(JournalEntry::query()->count())->toBe($journalCount)
            ->and(Asset::query()->count())->toBe(1);
    });
});

describe('lot tracked opening inventory', function () {
    it('increments the existing lot on commit and restores it on rollback', function () {
        $world = ccrbWorld();
        $a = (string) $world['branchA']->id;
        $lotProduct = Product::factory()->create([
            'code' => 'PRD-LOT',
            'name' => 'Bahan Berlot',
            'company_id' => $world['company']->id,
            'branch_id' => $world['branchA']->id,
            'product_category_id' => $world['category']->id,
            'unit_id' => $world['unit']->id,
            'tracking_mode' => Product::TRACKING_LOT,
        ]);
        $lot = ProductLot::query()->create([
            'branch_id' => $world['branchA']->id,
            'company_id' => $world['company']->id,
            'product_id' => $lotProduct->id,
            'warehouse_id' => $world['warehouse']->id,
            'lot_number' => 'LOT-A',
            'qty_on_hand' => '0.00',
            'qty_reserved' => '0.00',
            'unit_cost' => '0.00',
            'status' => 'active',
        ]);
        $batches = [
            ccrbBatch($world, MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES, [
                ['account_code' => '11300', 'debit' => '300000.00', 'credit' => '0.00', 'branch_code' => $a],
                ['account_code' => '31000', 'debit' => '0.00', 'credit' => '300000.00', 'branch_code' => $a],
            ]),
            ccrbBatch($world, MigrationPresetRegistry::ENTITY_OPENING_INVENTORY, [
                ['product_code' => 'PRD-LOT', 'warehouse_code' => 'WH-A', 'lot_number' => 'LOT-A', 'expiry_date' => '2027-01-01', 'quantity' => '30', 'unit_cost' => '10000', 'branch_code' => $a],
            ]),
        ];
        Sanctum::actingAs($world['user']);

        ccrbCommit($batches)->assertOk();

        $lotRecord = MigrationBatchRecord::query()->where('record_type', ProductLot::class)->firstOrFail();

        expect((string) $lot->fresh()->qty_on_hand)->toBe('30.00')
            ->and($lotRecord->action)->toBe('updated')
            ->and((int) $lotRecord->record_id)->toBe((int) $lot->id);

        postJson('/api/data-migration/rollback', ['batch_ulids' => ccrbUlids($batches)])->assertOk();

        expect((string) $lot->fresh()->qty_on_hand)->toBe('0.00')
            ->and($lot->fresh()->status)->toBe(ProductLot::STATUS_DEPLETED)
            ->and(StockMovement::query()->where('movement_type', 'adjustment_reversal')->count())->toBe(1);
    });
});

describe('additive supplier bill hooks', function () {
    it('adds opening balance flags, match_status, and a restricting purchase order item foreign key', function () {
        foreach (['customer_invoices', 'supplier_bills', 'supplier_bill_items'] as $table) {
            expect(Schema::hasColumn($table, 'is_opening_balance'))->toBeTrue();
        }

        expect(Schema::hasColumn('supplier_bill_items', 'match_status'))->toBeTrue()
            ->and(Schema::hasColumn('supplier_bill_items', 'purchase_order_item_id'))->toBeTrue();

        $foreignKey = collect(Schema::getForeignKeys('supplier_bill_items'))
            ->first(static fn (array $key): bool => $key['columns'] === ['purchase_order_item_id']);

        expect($foreignKey)->not->toBeNull()
            ->and($foreignKey['foreign_table'])->toBe('purchase_order_items')
            ->and(strtolower((string) $foreignKey['on_delete']))->toBe('restrict');

        $item = SupplierBillItem::factory()->create();

        expect($item->fresh()->is_opening_balance)->toBeFalse()
            ->and($item->fresh()->match_status)->toBeNull()
            ->and(SupplierBill::query()->findOrFail($item->supplier_bill_id)->is_opening_balance)->toBeFalse()
            ->and(CustomerInvoice::factory()->create()->fresh()->is_opening_balance)->toBeFalse();

        $poItem = PurchaseOrderItem::factory()->create();
        $item->forceFill(['purchase_order_item_id' => $poItem->id])->save();

        expect(fn () => $poItem->delete())->toThrow(QueryException::class);
        expect(PurchaseOrderItem::query()->whereKey($poItem->id)->exists())->toBeTrue();
    });

    it('keeps the migration idempotent when the hooks already exist', function () {
        $migration = require database_path('migrations/2027_03_09_000001_add_opening_balance_and_match_hooks_to_ar_ap_tables.php');

        $migration->up();
        $migration->up();

        $foreignKey = collect(Schema::getForeignKeys('supplier_bill_items'))
            ->first(static fn (array $key): bool => $key['columns'] === ['purchase_order_item_id']);

        expect(strtolower((string) $foreignKey['on_delete']))->toBe('restrict');
    });
});
