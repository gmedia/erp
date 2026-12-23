<?php

namespace App\Services\DataMigration;

use App\Exceptions\ApiErrorException;
use App\Models\Account;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\FiscalYear;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Models\PeriodClosing;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ProductSerial;
use App\Models\Supplier;
use App\Models\Unit;
use App\Models\Warehouse;
use App\Models\WarehouseBin;
use App\Services\DataMigration\Concerns\ReadsCutoverPayload;
use App\Support\Company\CompanyQueryScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Mesin dry-run cutover & gerbang rekonsiliasi 39900 (T7A-PR3, #1589).
 *
 * Deterministik dan bebas efek samping: tidak menulis journal_entries,
 * journal_entry_lines, customer_invoices, supplier_bills, tax_document_lines,
 * maupun master/subledger. Satu-satunya tulisan adalah snapshot
 * `dry_run_report`/`dry_run_at` dan transisi status pada migration_batches.
 *
 * @phpstan-type BranchedRow array{
 *     payload: array<string, mixed>,
 *     branch: Branch,
 *     branch_id: int,
 *     branch_code: string
 * }
 * @phpstan-type OpenDocumentRow array{
 *     payload: array<string, mixed>,
 *     branch: Branch,
 *     branch_id: int,
 *     branch_code: string,
 *     amount: string,
 *     rate: string,
 *     base_amount: string
 * }
 * @phpstan-type OpenDocumentProfile array{
 *     role: string,
 *     entity_type: string,
 *     number_field: string,
 *     party_field: string,
 *     date_field: string,
 *     subledger_key: string,
 *     total_key: string,
 *     memo_key: string,
 *     control_is_debit: bool
 * }
 */
final class CutoverDryRunReconciliationService
{
    use ReadsCutoverPayload;

    public const CLEARING_CODE = CutoverAccountResolver::CLEARING_CODE;

    public const CLEARING_SETTING_KEY = CutoverAccountResolver::CLEARING_SETTING_KEY;

    public const ROLE_AR = CutoverAccountResolver::ROLE_AR;

    public const ROLE_AP = CutoverAccountResolver::ROLE_AP;

    public const ROLE_INVENTORY = CutoverAccountResolver::ROLE_INVENTORY;

    public const ROLE_FIXED_ASSET_COST = CutoverAccountResolver::ROLE_FIXED_ASSET_COST;

    public const ROLE_ACCUMULATED_DEPRECIATION = CutoverAccountResolver::ROLE_ACCUMULATED_DEPRECIATION;

    /**
     * @var list<string>
     */
    public const FINANCIAL_ENTITY_TYPES = [
        MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
        MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
        MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
        MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
        MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
    ];

    /**
     * Kolom wajib baris saldo awal persediaan.
     *
     * @var list<string>
     */
    private const INVENTORY_REQUIRED_FIELDS = ['product_code', 'warehouse_code', 'quantity', 'unit_cost'];

    /**
     * Kolom wajib baris saldo awal aset tetap.
     *
     * @var list<string>
     */
    private const FIXED_ASSET_REQUIRED_FIELDS = ['asset_code', 'name', 'acquisition_date', 'acquisition_cost'];

    public function __construct(private readonly CutoverAccountResolver $accounts) {}

    /**
     * @return array<string, mixed>
     */
    public function dryRunBatch(MigrationBatch $batch, ?string $cutoverDate = null): array
    {
        $this->assertDryRunnable($batch);

        $rows = $this->loadRows($batch);
        $rowsByBatchId = [$batch->id => $rows];
        $resolvedDate = $this->resolveCutoverDate($cutoverDate, [$batch], $rowsByBatchId);
        $requirePeriod = $cutoverDate !== null
            || in_array((string) $batch->entity_type, self::FINANCIAL_ENTITY_TYPES, true);

        $report = $this->buildReport(
            (int) $batch->company_id,
            [$batch],
            $resolvedDate,
            $rowsByBatchId,
            $requirePeriod,
        );

        $this->persistReport([$batch], $report);

        return $report;
    }

    /**
     * @param  list<string>|null  $batchUlids
     * @return array<string, mixed>
     */
    public function reconcile(int $companyId, ?array $batchUlids = null, ?string $cutoverDate = null): array
    {
        if ($batchUlids !== null && $batchUlids !== []) {
            $batches = $this->loadBatchesByUlids($companyId, $batchUlids);
        } elseif ($cutoverDate !== null) {
            $batches = $this->findStagedFinancialBatches($companyId, $cutoverDate);
        } else {
            throw ValidationException::withMessages([
                'cutover_date' => [__('data_migration.dry_run.cutover_date_required')],
            ]);
        }

        $rowsByBatchId = [];

        foreach ($batches as $batch) {
            $rowsByBatchId[$batch->id] = $this->loadRows($batch);
        }

        $resolvedDate = $this->resolveCutoverDate($cutoverDate, $batches, $rowsByBatchId);
        $requirePeriod = $cutoverDate !== null || $batches !== [];

        $report = $this->buildReport(
            $companyId,
            $batches,
            $resolvedDate,
            $rowsByBatchId,
            $requirePeriod,
        );

        if ($batches !== []) {
            $this->persistReport($batches, $report);
        }

        return $report;
    }

    private function assertDryRunnable(MigrationBatch $batch): void
    {
        if (! $batch->isPreCommit() || $batch->committed_at !== null || $batch->rolled_back_at !== null) {
            throw ValidationException::withMessages([
                'status' => [__('data_migration.batch_locked')],
            ]);
        }
    }

    /**
     * @param  list<string>  $batchUlids
     * @return list<MigrationBatch>
     */
    private function loadBatchesByUlids(int $companyId, array $batchUlids): array
    {
        $unique = array_values(array_unique($batchUlids));
        $found = MigrationBatch::query()
            ->whereIn('ulid', $unique)
            ->get()
            ->keyBy('ulid');

        $missing = array_values(array_filter(
            $unique,
            static fn (string $ulid): bool => ! $found->has($ulid),
        ));

        if ($missing !== []) {
            throw ValidationException::withMessages([
                'batch_ulids' => [__('data_migration.dry_run.batch_not_found', ['ulids' => implode(', ', $missing)])],
            ]);
        }

        $ordered = [];

        foreach ($unique as $ulid) {
            /** @var MigrationBatch $batch */
            $batch = $found->get($ulid);

            if ((int) $batch->company_id !== $companyId) {
                throw ApiErrorException::translated(403, 'company.scope_forbidden', 'company.scope_forbidden');
            }

            $this->assertDryRunnable($batch);
            $ordered[] = $batch;
        }

        return $ordered;
    }

    /**
     * @return list<MigrationBatch>
     */
    private function findStagedFinancialBatches(int $companyId, string $cutoverDate): array
    {
        $batches = MigrationBatch::query()
            ->where('company_id', $companyId)
            ->whereIn('entity_type', self::FINANCIAL_ENTITY_TYPES)
            ->whereIn('status', MigrationBatch::PRE_COMMIT_STATUSES)
            ->whereNull('committed_at')
            ->whereNull('rolled_back_at')
            ->orderBy('id')
            ->get();

        $matched = [];

        foreach ($batches as $batch) {
            $rows = $this->loadRows($batch);

            if ($rows->isEmpty()) {
                continue;
            }

            if ($this->batchMatchesCutoverDate($batch, $rows, $cutoverDate)) {
                $matched[] = $batch;
            }
        }

        return $matched;
    }

    private function batchMatchesCutoverDate(MigrationBatch $batch, Collection $rows, string $cutoverDate): bool
    {
        $metadata = is_array($batch->metadata) ? $batch->metadata : [];
        $metaDate = $this->normalizeDate($metadata['cutover_date'] ?? null);

        if ($metaDate !== null) {
            return $metaDate === $cutoverDate;
        }

        $rowDates = [];

        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);
            $date = $this->normalizeDate($payload['opening_date'] ?? null);

            if ($date !== null) {
                $rowDates[] = $date;
            }
        }

        if ($rowDates !== []) {
            return in_array($cutoverDate, $rowDates, true);
        }

        return true;
    }

    /**
     * @return Collection<int, MigrationStagingRow>
     */
    private function loadRows(MigrationBatch $batch): Collection
    {
        return MigrationStagingRow::query()
            ->where('migration_batch_id', $batch->id)
            ->orderBy('row_number')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @param  array<int, Collection<int, MigrationStagingRow>>  $rowsByBatchId
     */
    private function resolveCutoverDate(?string $explicit, array $batches, array $rowsByBatchId): string
    {
        $normalizedExplicit = $this->normalizeDate($explicit);

        if ($normalizedExplicit !== null) {
            return $normalizedExplicit;
        }

        foreach ($batches as $batch) {
            $metadata = is_array($batch->metadata) ? $batch->metadata : [];
            $metaDate = $this->normalizeDate($metadata['cutover_date'] ?? null);

            if ($metaDate !== null) {
                return $metaDate;
            }
        }

        foreach ($batches as $batch) {
            foreach ($rowsByBatchId[$batch->id] ?? [] as $row) {
                $payload = $this->rowPayload($row);
                $date = $this->normalizeDate($payload['opening_date'] ?? null);

                if ($date !== null) {
                    return $date;
                }
            }
        }

        return now()->toDateString();
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @param  array<int, Collection<int, MigrationStagingRow>>  $rowsByBatchId
     * @return array<string, mixed>
     */
    private function buildReport(
        int $companyId,
        array $batches,
        string $cutoverDate,
        array $rowsByBatchId,
        bool $requirePeriod,
    ): array {
        $context = $this->accounts->context($cutoverDate);
        $branches = $this->loadBranches($companyId);

        $branchContributions = [];
        $batchPreviews = [];
        $totalErrors = 0;
        $blockingReasons = [];
        $allSimulatedJournals = [];
        $allDivertedLines = [];
        $totalDebit = '0.00';
        $totalCredit = '0.00';

        foreach ($batches as $batch) {
            $rows = $rowsByBatchId[$batch->id] ?? collect();
            $result = $this->previewBatch($batch, $rows, $context, $companyId, $cutoverDate, $branches);

            foreach ($result['branch_contributions'] as $branchId => $contribution) {
                $branchId = (int) $branchId;

                if (! isset($branchContributions[$branchId])) {
                    $branchContributions[$branchId] = $contribution;

                    continue;
                }

                $branchContributions[$branchId] = $this->mergeBranchContribution(
                    $branchContributions[$branchId],
                    $contribution,
                );
            }

            foreach ($result['preview']['simulated_journal_entries'] as $entry) {
                $allSimulatedJournals[] = $entry;

                foreach ($entry['lines'] as $line) {
                    $totalDebit = bcadd($totalDebit, (string) $line['debit'], 2);
                    $totalCredit = bcadd($totalCredit, (string) $line['credit'], 2);

                    if ($context['clearing'] === null || (int) $line['account_id'] !== (int) $context['clearing']->id) {
                        continue;
                    }

                    $branchId = (int) $line['branch_id'];

                    if (! isset($branchContributions[$branchId])) {
                        $branch = $branches[$branchId] ?? null;

                        if ($branch === null) {
                            continue;
                        }

                        $branchContributions[$branchId] = $this->emptyBranchContribution(
                            $branchId,
                            (string) $branchId,
                            (string) $branch->name,
                        );
                    }

                    $branchContributions[$branchId]['net_39900_balance'] = bcadd(
                        (string) $branchContributions[$branchId]['net_39900_balance'],
                        bcsub((string) $line['debit'], (string) $line['credit'], 2),
                        2,
                    );
                }
            }

            $batchPreviews[] = $result['preview'];
            $totalErrors += (int) $result['preview']['error_rows'];
            $blockingReasons = [...$blockingReasons, ...$result['blocking_reasons']];
            $allDivertedLines = [...$allDivertedLines, ...$result['preview']['diverted_lines']];
        }

        if ($batches === []) {
            $this->addBlockingReason($blockingReasons, 'no_staged_batches');
        }

        $clearingSummary = [];
        $branchTieOut = [];
        $allBranchesZero = true;
        $allTieOutZero = true;

        ksort($branchContributions, SORT_NUMERIC);

        $sumGlAr = '0.00';
        $sumOpenAr = '0.00';
        $sumGlAp = '0.00';
        $sumOpenAp = '0.00';
        $sumGlInventory = '0.00';
        $sumOpeningInventory = '0.00';
        $sumGlFixedAssetCost = '0.00';
        $sumGlAccumulatedDep = '0.00';
        $sumFixedAssetRegisterNbv = '0.00';

        foreach ($branchContributions as $branchId => $contribution) {
            $net39900 = $this->money((string) $contribution['net_39900_balance']);
            $isZero = bccomp($net39900, '0.00', 2) === 0;

            if (! $isZero) {
                $allBranchesZero = false;
                $this->addBlockingReason($blockingReasons, 'clearing_39900_nonzero', [
                    'branch' => (string) $contribution['branch_name'],
                    'amount' => $net39900,
                ], [
                    'branch_id' => (int) $branchId,
                    'net_39900_balance' => $net39900,
                ]);
            }

            $clearingSummary[] = [
                'branch_id' => (int) $branchId,
                'branch_code' => (string) $contribution['branch_code'],
                'branch_name' => (string) $contribution['branch_name'],
                'gl_diverted_debit' => $this->money((string) $contribution['gl_diverted_debit']),
                'gl_diverted_credit' => $this->money((string) $contribution['gl_diverted_credit']),
                'subledger_ar_credit' => $this->money((string) $contribution['subledger_ar_credit']),
                'subledger_ap_debit' => $this->money((string) $contribution['subledger_ap_debit']),
                'subledger_inventory_credit' => $this->money((string) $contribution['subledger_inventory_credit']),
                'subledger_assets_credit' => $this->money((string) $contribution['subledger_assets_credit']),
                'net_39900_balance' => $net39900,
                'is_zero' => $isZero,
            ];

            $glAr = $this->money((string) $contribution['gl_ar_net']);
            $openAr = $this->money((string) $contribution['open_ar_total']);
            $glAp = $this->money((string) $contribution['gl_ap_net']);
            $openAp = $this->money((string) $contribution['open_ap_total']);
            $glInventory = $this->money((string) $contribution['gl_inventory_net']);
            $openingInventory = $this->money((string) $contribution['opening_inventory_total']);
            $glFixedAssetCost = $this->money((string) $contribution['gl_fixed_asset_cost_net']);
            $glAccumulatedDep = $this->money((string) $contribution['gl_accumulated_dep_net']);
            $glFixedAssetNbv = $this->money(bcsub($glFixedAssetCost, $glAccumulatedDep, 2));
            $fixedAssetRegisterNbv = $this->money((string) $contribution['fixed_asset_register_nbv']);

            $varAr = $this->money(bcsub($glAr, $openAr, 2));
            $varAp = $this->money(bcsub($glAp, $openAp, 2));
            $varInventory = $this->money(bcsub($glInventory, $openingInventory, 2));
            $varFixedAsset = $this->money(bcsub($glFixedAssetNbv, $fixedAssetRegisterNbv, 2));

            $branchTieOut[] = [
                'branch_id' => (int) $branchId,
                'branch_code' => (string) $contribution['branch_code'],
                'branch_name' => (string) $contribution['branch_name'],
                'gl_ar_balance' => $glAr,
                'open_ar_total' => $openAr,
                'gl_ar_vs_open_ar_variance' => $varAr,
                'gl_ap_balance' => $glAp,
                'open_ap_total' => $openAp,
                'gl_ap_vs_open_ap_variance' => $varAp,
                'gl_inventory_balance' => $glInventory,
                'opening_inventory_total' => $openingInventory,
                'gl_inventory_vs_stock_variance' => $varInventory,
                'gl_fixed_asset_nbv' => $glFixedAssetNbv,
                'fixed_asset_register_nbv' => $fixedAssetRegisterNbv,
                'gl_fixed_asset_nbv_vs_register_variance' => $varFixedAsset,
            ];

            if (bccomp($varAr, '0.00', 2) !== 0
                || bccomp($varAp, '0.00', 2) !== 0
                || bccomp($varInventory, '0.00', 2) !== 0
                || bccomp($varFixedAsset, '0.00', 2) !== 0) {
                $allTieOutZero = false;
                $this->addBlockingReason($blockingReasons, 'subledger_tie_out_mismatch', [
                    'branch' => (string) $contribution['branch_name'],
                ], [
                    'branch_id' => (int) $branchId,
                    'gl_ar_vs_open_ar_variance' => $varAr,
                    'gl_ap_vs_open_ap_variance' => $varAp,
                    'gl_inventory_vs_stock_variance' => $varInventory,
                    'gl_fixed_asset_nbv_vs_register_variance' => $varFixedAsset,
                ]);
            }

            $sumGlAr = bcadd($sumGlAr, $glAr, 2);
            $sumOpenAr = bcadd($sumOpenAr, $openAr, 2);
            $sumGlAp = bcadd($sumGlAp, $glAp, 2);
            $sumOpenAp = bcadd($sumOpenAp, $openAp, 2);
            $sumGlInventory = bcadd($sumGlInventory, $glInventory, 2);
            $sumOpeningInventory = bcadd($sumOpeningInventory, $openingInventory, 2);
            $sumGlFixedAssetCost = bcadd($sumGlFixedAssetCost, $glFixedAssetCost, 2);
            $sumGlAccumulatedDep = bcadd($sumGlAccumulatedDep, $glAccumulatedDep, 2);
            $sumFixedAssetRegisterNbv = bcadd($sumFixedAssetRegisterNbv, $fixedAssetRegisterNbv, 2);
        }

        $glFixedAssetNbvTotal = $this->money(bcsub($sumGlFixedAssetCost, $sumGlAccumulatedDep, 2));
        $varianceAr = $this->money(bcsub($sumGlAr, $sumOpenAr, 2));
        $varianceAp = $this->money(bcsub($sumGlAp, $sumOpenAp, 2));
        $varianceInventory = $this->money(bcsub($sumGlInventory, $sumOpeningInventory, 2));
        $varianceFixedAsset = $this->money(bcsub($glFixedAssetNbvTotal, $sumFixedAssetRegisterNbv, 2));

        $totalDebit = $this->money($totalDebit);
        $totalCredit = $this->money($totalCredit);
        $isBalanced = bccomp($totalDebit, $totalCredit, 2) === 0;

        if (! $isBalanced) {
            $this->addBlockingReason($blockingReasons, 'unbalanced', [
                'debit' => $totalDebit,
                'credit' => $totalCredit,
            ]);
        }

        if (bccomp($varianceAr, '0.00', 2) !== 0
            || bccomp($varianceAp, '0.00', 2) !== 0
            || bccomp($varianceInventory, '0.00', 2) !== 0
            || bccomp($varianceFixedAsset, '0.00', 2) !== 0) {
            $allTieOutZero = false;
            $this->addBlockingReason($blockingReasons, 'subledger_tie_out_mismatch', [
                'branch' => __('data_migration.dry_run.all_branches'),
            ], [
                'gl_ar_vs_open_ar_variance' => $varianceAr,
                'gl_ap_vs_open_ap_variance' => $varianceAp,
                'gl_inventory_vs_stock_variance' => $varianceInventory,
                'gl_fixed_asset_nbv_vs_register_variance' => $varianceFixedAsset,
            ]);
        }

        $periodCheck = $requirePeriod
            ? $this->periodCheck($companyId, $cutoverDate)
            : [
                'cutover_date' => $cutoverDate,
                'required' => false,
                'fiscal_year_id' => null,
                'fiscal_year_name' => null,
                'fiscal_year_status' => null,
                'fiscal_year_open' => true,
                'period_locked' => false,
                'locked_by_period_closing_id' => null,
                'ok' => true,
                'code' => null,
            ];

        if ($periodCheck['required'] && ! $periodCheck['ok']) {
            $code = is_string($periodCheck['code']) ? $periodCheck['code'] : 'period_locked';
            $this->addBlockingReason($blockingReasons, $code, ['date' => $cutoverDate], [
                'cutover_date' => $cutoverDate,
                'fiscal_year_id' => $periodCheck['fiscal_year_id'],
            ]);
        }

        $commitReady = $totalErrors === 0
            && (bool) $periodCheck['ok']
            && $isBalanced
            && $allBranchesZero
            && $allTieOutZero
            && $blockingReasons === [];

        $statusAfter = $commitReady
            ? MigrationBatch::STATUS_VALIDATED
            : MigrationBatch::STATUS_DRY_RUN_FAILED;

        foreach ($batchPreviews as &$preview) {
            $preview['status_after'] = $statusAfter;
        }
        unset($preview);

        return [
            'company_id' => $companyId,
            'cutover_date' => $cutoverDate,
            'dry_run_at' => now()->toIso8601String(),
            'coa_version_id' => $context['coa_version_id'],
            'clearing_account' => $context['clearing'] !== null
                ? [
                    'id' => (int) $context['clearing']->id,
                    'code' => (string) $context['clearing']->code,
                    'name' => (string) $context['clearing']->name,
                ]
                : null,
            'control_accounts' => $this->serializeControlAccounts($context['roles']),
            'batches' => $batchPreviews,
            'total_debit' => $totalDebit,
            'total_credit' => $totalCredit,
            'is_balanced' => $isBalanced,
            'clearing_39900_summary' => $clearingSummary,
            'gl_ar_vs_open_ar_variance' => $varianceAr,
            'gl_ap_vs_open_ap_variance' => $varianceAp,
            'gl_inventory_vs_stock_variance' => $varianceInventory,
            'gl_fixed_asset_nbv_vs_register_variance' => $varianceFixedAsset,
            'tie_out' => [
                'gl_ar_vs_open_ar_variance' => $varianceAr,
                'gl_ap_vs_open_ap_variance' => $varianceAp,
                'gl_inventory_vs_stock_variance' => $varianceInventory,
                'gl_fixed_asset_nbv_vs_register_variance' => $varianceFixedAsset,
            ],
            'branch_tie_out' => $branchTieOut,
            'period_check' => $periodCheck,
            'error_rows' => $totalErrors,
            'blocking_reasons' => array_values($blockingReasons),
            'blocking_reason_codes' => array_values(array_unique(array_map(
                static fn (array $reason): string => (string) $reason['code'],
                $blockingReasons,
            ))),
            'commit_ready' => $commitReady,
            'simulated_journal_entries' => $allSimulatedJournals,
            'diverted_lines' => $allDivertedLines,
        ];
    }

    /**
     * @param  list<MigrationBatch>  $batches
     * @param  array<string, mixed>  $report
     */
    private function persistReport(array $batches, array $report): void
    {
        $status = (bool) $report['commit_ready']
            ? MigrationBatch::STATUS_VALIDATED
            : MigrationBatch::STATUS_DRY_RUN_FAILED;
        $now = now();

        DB::transaction(function () use ($batches, $report, $status, $now): void {
            foreach ($batches as $batch) {
                $batch->update([
                    'status' => $status,
                    'dry_run_report' => $report,
                    'dry_run_at' => $now,
                ]);
            }
        });
    }

    /**
     * @param  array<string, Account|null>  $roles
     * @return array<string, array{id: int, code: string, name: string}|null>
     */
    private function serializeControlAccounts(array $roles): array
    {
        $result = [];

        foreach ($roles as $role => $account) {
            $result[$role] = $account !== null
                ? [
                    'id' => (int) $account->id,
                    'code' => (string) $account->code,
                    'name' => (string) $account->name,
                ]
                : null;
        }

        return $result;
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewBatch(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        int $companyId,
        string $cutoverDate,
        array $branches,
    ): array {
        $entityType = (string) ($batch->entity_type ?? '');

        if ($rows->isEmpty()) {
            $state = $this->newPreviewState();
            $this->addStructuralError($state['errors'], $state['structural_errors'], 'empty_batch');
            $this->addBlockingReason($state['blocking_reasons'], 'empty_batch', [], [
                'batch_ulid' => $batch->ulid,
            ]);
        } else {
            $state = match ($entityType) {
                MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES => $this->previewGlOpeningBalances(
                    $batch,
                    $rows,
                    $context,
                    $branches,
                    $cutoverDate,
                ),
                MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES => $this->previewOpenArInvoices(
                    $batch,
                    $rows,
                    $context,
                    $branches,
                    $cutoverDate,
                ),
                MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS => $this->previewOpenApBills(
                    $batch,
                    $rows,
                    $context,
                    $branches,
                    $cutoverDate,
                ),
                MigrationPresetRegistry::ENTITY_OPENING_INVENTORY => $this->previewOpeningInventory(
                    $batch,
                    $rows,
                    $context,
                    $companyId,
                    $branches,
                    $cutoverDate,
                ),
                MigrationPresetRegistry::ENTITY_FIXED_ASSETS => $this->previewFixedAssets(
                    $batch,
                    $rows,
                    $context,
                    $branches,
                    $cutoverDate,
                ),
                MigrationPresetRegistry::ENTITY_CUSTOMERS,
                MigrationPresetRegistry::ENTITY_SUPPLIERS,
                MigrationPresetRegistry::ENTITY_PRODUCTS => $this->previewMasterBatch(
                    $batch,
                    $rows,
                    $companyId,
                    $branches,
                ),
                default => $this->unsupportedEntityState($entityType, $batch),
            };
        }

        $errorRows = count($state['error_row_numbers']) + (int) $state['structural_errors'];

        if ($errorRows > 0) {
            $this->addBlockingReason($state['blocking_reasons'], 'batch_validation_failed', [], [
                'batch_ulid' => $batch->ulid,
                'error_rows' => $errorRows,
            ]);
        }

        $preview = [
            'batch_id' => (int) $batch->id,
            'batch_ulid' => (string) $batch->ulid,
            'name' => $batch->name,
            'entity_type' => $entityType,
            'status_before' => (string) $batch->status,
            'status_after' => (string) $batch->status,
            'row_count' => $rows->count(),
            'valid_rows' => max(0, $rows->count() - count($state['error_row_numbers'])),
            'error_rows' => $errorRows,
            'errors' => $state['errors'],
            'gl_impact' => (bool) $state['gl_impact'],
            'simulated_journal_entries' => $state['simulated_journal_entries'],
            'documents' => $state['documents'],
            'diverted_lines' => $state['diverted_lines'],
            'trial_balance' => $state['trial_balance'],
            'master_readiness' => $state['master_readiness'],
            'blocking_reasons' => $state['blocking_reasons'],
        ];

        return [
            'preview' => $preview,
            'branch_contributions' => $state['branch_contributions'],
            'blocking_reasons' => $state['blocking_reasons'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function newPreviewState(): array
    {
        return [
            'errors' => [],
            'error_row_numbers' => [],
            'structural_errors' => 0,
            'simulated_journal_entries' => [],
            'documents' => [],
            'diverted_lines' => [],
            'branch_contributions' => [],
            'blocking_reasons' => [],
            'trial_balance' => [],
            'master_readiness' => null,
            'gl_impact' => false,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function unsupportedEntityState(string $entityType, MigrationBatch $batch): array
    {
        $state = $this->newPreviewState();
        $this->addStructuralError($state['errors'], $state['structural_errors'], 'unsupported_entity_type', [
            'type' => $entityType,
        ]);
        $this->addBlockingReason($state['blocking_reasons'], 'unsupported_entity_type', [
            'type' => $entityType,
        ], ['batch_ulid' => $batch->ulid]);

        return $state;
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewGlOpeningBalances(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        array $branches,
        string $cutoverDate,
    ): array {
        $state = $this->newPreviewState();
        $state['gl_impact'] = true;

        $lines = [];
        $trialBalanceAccumulator = [];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->row_number;

            if ($this->recordInvalidStagingRow($state, $rowNumber, $row)) {
                continue;
            }

            $payload = $this->rowPayload($row);
            $accountCode = $this->stringValue($payload['account_code'] ?? null);

            if ($accountCode === null) {
                $this->addRowError($state, $rowNumber, 'account_code', 'required_field', ['field' => 'account_code']);

                continue;
            }

            $account = $this->accounts->accountByCode($accountCode, $context['coa_version_id']);

            if ($account === null) {
                $this->addRowError($state, $rowNumber, 'account_code', 'unknown_account', ['code' => $accountCode]);

                continue;
            }

            $debitResult = $this->decimalOrZero($payload['debit'] ?? null);
            $creditResult = $this->decimalOrZero($payload['credit'] ?? null);

            if (! $debitResult[0] || ! $creditResult[0]) {
                $this->addRowError($state, $rowNumber, 'debit', 'invalid_amount');

                continue;
            }

            $debit = $debitResult[1];
            $credit = $creditResult[1];

            if (bccomp($debit, '0.00', 2) > 0 && bccomp($credit, '0.00', 2) > 0) {
                $this->addRowError($state, $rowNumber, 'debit', 'invalid_amount');

                continue;
            }

            $branchResult = $this->resolveBranch($payload, $branches);

            if (! $branchResult['ok']) {
                $this->addRowError($state, $rowNumber, 'branch_code', (string) $branchResult['error']);

                continue;
            }

            /** @var Branch $branch */
            $branch = $branchResult['branch'];
            $branchId = (int) $branch->id;
            $branchCode = (string) $branchResult['code'];

            $this->ensureBranchContribution($state['branch_contributions'], $branch, $branchCode);

            $role = $context['role_by_account_id'][(int) $account->id] ?? null;
            $targetAccount = $account;
            $diverted = false;

            if ($role !== null) {
                if ($context['clearing'] === null) {
                    $this->addRowError($state, $rowNumber, 'account_code', 'clearing_account_missing');

                    continue;
                }

                $targetAccount = $context['clearing'];
                $diverted = true;

                $this->recordGlControlBalance(
                    $state['branch_contributions'],
                    $branchId,
                    (string) $role,
                    $debit,
                    $credit,
                );
                $this->addContribution($state['branch_contributions'], $branchId, 'gl_diverted_debit', $debit);
                $this->addContribution($state['branch_contributions'], $branchId, 'gl_diverted_credit', $credit);

                $state['diverted_lines'][] = [
                    'row_number' => $rowNumber,
                    'branch_id' => $branchId,
                    'branch_code' => $branchCode,
                    'diverted_from_account_id' => (int) $account->id,
                    'diverted_from_account_code' => (string) $account->code,
                    'diverted_to_account_id' => (int) $targetAccount->id,
                    'diverted_to_account_code' => (string) $targetAccount->code,
                    'debit' => $this->money($debit),
                    'credit' => $this->money($credit),
                ];
            }

            if (bccomp($debit, '0.00', 2) === 0 && bccomp($credit, '0.00', 2) === 0) {
                continue;
            }

            $trialBalanceAccumulator[$branchId] ??= ['debit' => '0.00', 'credit' => '0.00'];
            $trialBalanceAccumulator[$branchId]['debit'] = bcadd(
                $trialBalanceAccumulator[$branchId]['debit'],
                $debit,
                2,
            );
            $trialBalanceAccumulator[$branchId]['credit'] = bcadd(
                $trialBalanceAccumulator[$branchId]['credit'],
                $credit,
                2,
            );

            $lines[] = [
                'account_id' => (int) $targetAccount->id,
                'account_code' => (string) $targetAccount->code,
                'account_name' => (string) $targetAccount->name,
                'branch_id' => $branchId,
                'debit' => $this->money($debit),
                'credit' => $this->money($credit),
                'memo' => __('data_migration.dry_run.gl_line_memo', ['account' => $accountCode]),
                'diverted_from_account_code' => $diverted ? (string) $account->code : null,
                'diverted_from_account_id' => $diverted ? (int) $account->id : null,
            ];
        }

        ksort($trialBalanceAccumulator, SORT_NUMERIC);

        foreach ($trialBalanceAccumulator as $branchId => $totals) {
            $debit = $this->money($totals['debit']);
            $credit = $this->money($totals['credit']);
            $balanced = bccomp($debit, $credit, 2) === 0;
            $contribution = $state['branch_contributions'][$branchId] ?? null;
            $branchCode = is_array($contribution) ? (string) $contribution['branch_code'] : (string) $branchId;
            $branchName = is_array($contribution) ? (string) $contribution['branch_name'] : (string) $branchId;

            $state['trial_balance'][] = [
                'branch_id' => (int) $branchId,
                'branch_code' => $branchCode,
                'branch_name' => $branchName,
                'debit' => $debit,
                'credit' => $credit,
                'is_balanced' => $balanced,
            ];

            if (! $balanced) {
                $this->addStructuralError($state['errors'], $state['structural_errors'], 'unbalanced_branch', [
                    'branch' => $branchName,
                    'debit' => $debit,
                    'credit' => $credit,
                ]);
                $this->addBlockingReason($state['blocking_reasons'], 'unbalanced_branch', [
                    'branch' => $branchName,
                    'debit' => $debit,
                    'credit' => $credit,
                ], [
                    'branch_id' => (int) $branchId,
                    'debit' => $debit,
                    'credit' => $credit,
                ]);
            }
        }

        $this->appendBatchJournalEntry(
            $state,
            $batch,
            MigrationPresetRegistry::ENTITY_GL_OPENING_BALANCES,
            $cutoverDate,
            $lines,
        );

        return $state;
    }

    /**
     * @param  array<int, array<string, mixed>>  $contributions
     */
    private function recordGlControlBalance(
        array &$contributions,
        int $branchId,
        string $role,
        string $debit,
        string $credit,
    ): void {
        if ($role === self::ROLE_AR) {
            $this->addContribution($contributions, $branchId, 'gl_ar_net', bcsub($debit, $credit, 2));
        } elseif ($role === self::ROLE_AP) {
            $this->addContribution($contributions, $branchId, 'gl_ap_net', bcsub($credit, $debit, 2));
        } elseif ($role === self::ROLE_INVENTORY) {
            $this->addContribution($contributions, $branchId, 'gl_inventory_net', bcsub($debit, $credit, 2));
        } elseif ($role === self::ROLE_FIXED_ASSET_COST) {
            $this->addContribution($contributions, $branchId, 'gl_fixed_asset_cost_net', bcsub($debit, $credit, 2));
        } elseif ($role === self::ROLE_ACCUMULATED_DEPRECIATION) {
            $this->addContribution($contributions, $branchId, 'gl_accumulated_dep_net', bcsub($credit, $debit, 2));
        }
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewOpenArInvoices(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        array $branches,
        string $cutoverDate,
    ): array {
        return $this->previewOpenDocuments($batch, $rows, $context, $branches, $cutoverDate, [
            'role' => self::ROLE_AR,
            'entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AR_INVOICES,
            'number_field' => 'invoice_number',
            'party_field' => 'customer_code',
            'date_field' => 'invoice_date',
            'subledger_key' => 'subledger_ar_credit',
            'total_key' => 'open_ar_total',
            'memo_key' => 'data_migration.dry_run.ar_line_memo',
            'control_is_debit' => true,
        ]);
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewOpenApBills(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        array $branches,
        string $cutoverDate,
    ): array {
        return $this->previewOpenDocuments($batch, $rows, $context, $branches, $cutoverDate, [
            'role' => self::ROLE_AP,
            'entity_type' => MigrationPresetRegistry::ENTITY_OPEN_AP_BILLS,
            'number_field' => 'bill_number',
            'party_field' => 'supplier_code',
            'date_field' => 'bill_date',
            'subledger_key' => 'subledger_ap_debit',
            'total_key' => 'open_ap_total',
            'memo_key' => 'data_migration.dry_run.ap_line_memo',
            'control_is_debit' => false,
        ]);
    }

    /**
     * Pratinjau bersama dokumen terbuka AR/AP: validasi baris, kontribusi cabang, dokumen, dan jurnal pembuka.
     * Profil menentukan akun kontrol, kolom dokumen, kunci kontribusi, kunci memo, dan sisi debit akun kontrol.
     *
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @param  OpenDocumentProfile  $profile
     * @return array<string, mixed>
     */
    private function previewOpenDocuments(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        array $branches,
        string $cutoverDate,
        array $profile,
    ): array {
        $state = $this->newPreviewState();
        $state['gl_impact'] = true;
        $controlAccount = $context['roles'][$profile['role']] ?? null;

        if ($controlAccount === null || $context['clearing'] === null) {
            $this->recordMissingControlAccounts(
                $state,
                $controlAccount === null ? [$profile['role']] : [],
                $context['clearing'] === null,
            );

            return $state;
        }

        $clearing = $context['clearing'];
        $lines = [];
        $requiredFields = [
            $profile['number_field'],
            $profile['party_field'],
            $profile['date_field'],
            'due_date',
            'total_amount',
        ];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->row_number;
            $document = $this->resolveOpenDocument($state, $row, $requiredFields, $branches);

            if ($document === null) {
                continue;
            }

            $payload = $document['payload'];
            $branchId = $document['branch_id'];
            $baseAmount = $document['base_amount'];
            $documentNumber = $this->stringValue($payload[$profile['number_field']] ?? null) ?? (string) $rowNumber;

            $this->ensureBranchContribution(
                $state['branch_contributions'],
                $document['branch'],
                $document['branch_code'],
            );
            $this->addContribution($state['branch_contributions'], $branchId, $profile['subledger_key'], $baseAmount);
            $this->addContribution($state['branch_contributions'], $branchId, $profile['total_key'], $baseAmount);

            $state['documents'][] = [
                'row_number' => $rowNumber,
                'document_number' => $documentNumber,
                $profile['party_field'] => $this->stringValue($payload[$profile['party_field']] ?? null),
                $profile['date_field'] => $this->stringValue($payload[$profile['date_field']] ?? null),
                ...$this->openDocumentFields($payload, $document, $batch),
            ];

            if (bccomp($baseAmount, '0.00', 2) === 0) {
                continue;
            }

            // Sisi debit ditulis lebih dulu: AR mendebit akun kontrol, AP mendebit akun kliring.
            [$debitAccount, $creditAccount] = $profile['control_is_debit']
                ? [$controlAccount, $clearing]
                : [$clearing, $controlAccount];
            $memo = __($profile['memo_key'], ['document' => $documentNumber]);
            $lines[] = $this->simulatedLine($debitAccount, $branchId, $baseAmount, '0.00', $memo);
            $lines[] = $this->simulatedLine($creditAccount, $branchId, '0.00', $baseAmount, $memo);
        }

        $this->appendBatchJournalEntry($state, $batch, $profile['entity_type'], $cutoverDate, $lines);

        return $state;
    }

    /**
     * Prelude bersama baris cutover bercabang: lewati baris staging invalid, wajibkan kolom, resolusi cabang.
     * Mencatat error baris lalu mengembalikan null bila salah satunya tidak valid.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $requiredFields
     * @param  array<int, Branch>  $branches
     * @return BranchedRow|null
     */
    private function resolveBranchedRow(
        array &$state,
        MigrationStagingRow $row,
        array $requiredFields,
        array $branches,
    ): ?array {
        $rowNumber = (int) $row->row_number;

        if ($this->recordInvalidStagingRow($state, $rowNumber, $row)) {
            return null;
        }

        $payload = $this->rowPayload($row);

        if (! $this->requireFields($state, $rowNumber, $payload, $requiredFields)) {
            return null;
        }

        $branchResult = $this->resolveBranch($payload, $branches);

        if (! $branchResult['ok']) {
            $this->addRowError($state, $rowNumber, 'branch_code', (string) $branchResult['error']);

            return null;
        }

        /** @var Branch $branch */
        $branch = $branchResult['branch'];

        return [
            'payload' => $payload,
            'branch' => $branch,
            'branch_id' => (int) $branch->id,
            'branch_code' => (string) $branchResult['code'],
        ];
    }

    /**
     * Resolusi bersama baris dokumen terbuka (AR/AP): prelude baris, cabang, nominal sisa, dan kurs.
     * Mencatat error baris lalu mengembalikan null bila salah satunya tidak valid.
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $requiredFields
     * @param  array<int, Branch>  $branches
     * @return OpenDocumentRow|null
     */
    private function resolveOpenDocument(
        array &$state,
        MigrationStagingRow $row,
        array $requiredFields,
        array $branches,
    ): ?array {
        $resolved = $this->resolveBranchedRow($state, $row, $requiredFields, $branches);

        if ($resolved === null) {
            return null;
        }

        $rowNumber = (int) $row->row_number;
        $amount = $this->resolveOpenDocumentAmount($resolved['payload']);

        if ($amount === null) {
            $this->addRowError($state, $rowNumber, 'outstanding_amount', 'invalid_amount');

            return null;
        }

        $rate = $this->resolveExchangeRate($resolved['payload']);

        if ($rate === null) {
            $this->addRowError($state, $rowNumber, 'exchange_rate', 'invalid_exchange_rate');

            return null;
        }

        return [
            ...$resolved,
            'amount' => $amount,
            'rate' => $rate,
            'base_amount' => $this->money(bcmul($amount, $rate, 6)),
        ];
    }

    /**
     * Kolom dokumen terbuka (AR/AP) yang identik; ditaruh setelah kolom khusus AR/AP.
     *
     * @param  array<string, mixed>  $payload
     * @param  OpenDocumentRow  $resolved
     * @return array<string, mixed>
     */
    private function openDocumentFields(array $payload, array $resolved, MigrationBatch $batch): array
    {
        return [
            'due_date' => $this->stringValue($payload['due_date'] ?? null),
            'currency_code' => $this->stringValue($payload['currency_code'] ?? null) ?? 'IDR',
            'amount' => $this->money($resolved['amount']),
            'exchange_rate' => $resolved['rate'],
            'base_amount' => $resolved['base_amount'],
            'branch_id' => $resolved['branch_id'],
            'branch_code' => $resolved['branch_code'],
            'is_opening_balance' => true,
            'journal_type' => 'opening',
            'reference' => 'CUTOVER-OB-' . $batch->ulid,
            'tax_document_lines' => [],
            'tax_document_line_count' => 0,
        ];
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewOpeningInventory(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        int $companyId,
        array $branches,
        string $cutoverDate,
    ): array {
        $state = $this->newPreviewState();
        $state['gl_impact'] = true;
        $inventoryAccount = $context['roles'][self::ROLE_INVENTORY] ?? null;

        if ($inventoryAccount === null || $context['clearing'] === null) {
            $this->recordMissingControlAccounts(
                $state,
                $inventoryAccount === null ? [self::ROLE_INVENTORY] : [],
                $context['clearing'] === null,
            );

            return $state;
        }

        $clearing = $context['clearing'];
        $lines = [];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->row_number;
            $resolved = $this->resolveBranchedRow($state, $row, self::INVENTORY_REQUIRED_FIELDS, $branches);

            if ($resolved === null) {
                continue;
            }

            $payload = $resolved['payload'];
            $branch = $resolved['branch'];
            $branchId = $resolved['branch_id'];
            $branchCode = $resolved['branch_code'];

            $productCode = $this->stringValue($payload['product_code'] ?? null) ?? '';
            $product = Product::query()
                ->visibleToCompany($companyId)
                ->where('code', $productCode)
                ->first();

            if ($product === null) {
                $this->addRowError(
                    $state,
                    $rowNumber,
                    'product_code',
                    'invalid_product_reference',
                    ['code' => $productCode],
                );

                continue;
            }

            $warehouseCode = $this->stringValue($payload['warehouse_code'] ?? null) ?? '';
            $warehouseQuery = Warehouse::query()->where('code', $warehouseCode)->orderBy('id');
            CompanyQueryScope::apply($warehouseQuery, $companyId);
            $warehouseCandidates = $warehouseQuery->get();
            $warehouse = $warehouseCandidates->first(
                static fn (Warehouse $candidate): bool => (int) $candidate->branch_id === $branchId,
            ) ?? $warehouseCandidates->first();

            if ($warehouse === null) {
                $this->addRowError(
                    $state,
                    $rowNumber,
                    'warehouse_code',
                    'invalid_warehouse_reference',
                    ['code' => $warehouseCode],
                );

                continue;
            }

            $binCode = $this->stringValue($payload['bin_code'] ?? null);

            if ($binCode !== null) {
                $bin = WarehouseBin::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('code', $binCode)
                    ->first();

                if ($bin === null) {
                    $this->addRowError($state, $rowNumber, 'bin_code', 'invalid_bin_reference', ['code' => $binCode]);

                    continue;
                }
            }

            $lotNumber = $this->stringValue($payload['lot_number'] ?? null);

            if ($lotNumber !== null) {
                $lot = ProductLot::query()
                    ->where('product_id', $product->id)
                    ->where('warehouse_id', $warehouse->id)
                    ->where('lot_number', $lotNumber)
                    ->first();

                if ($lot === null) {
                    $this->addRowError(
                        $state,
                        $rowNumber,
                        'lot_number',
                        'invalid_lot_reference',
                        ['code' => $lotNumber],
                    );

                    continue;
                }
            }

            $serialNumber = $this->stringValue($payload['serial_number'] ?? null);

            if ($serialNumber !== null) {
                $serial = ProductSerial::query()
                    ->where('product_id', $product->id)
                    ->where('serial_number', $serialNumber)
                    ->first();

                if ($serial === null) {
                    $this->addRowError(
                        $state,
                        $rowNumber,
                        'serial_number',
                        'invalid_serial_reference',
                        ['code' => $serialNumber],
                    );

                    continue;
                }
            }

            $quantity = $this->parseDecimal($payload['quantity'] ?? null);
            $unitCost = $this->parseDecimal($payload['unit_cost'] ?? null);

            if ($quantity === null || bccomp($quantity, '0', 2) <= 0) {
                $this->addRowError($state, $rowNumber, 'quantity', 'invalid_quantity');

                continue;
            }

            if ($unitCost === null || bccomp($unitCost, '0', 2) < 0) {
                $this->addRowError($state, $rowNumber, 'unit_cost', 'invalid_unit_cost');

                continue;
            }

            $totalCost = $this->money(bcmul($quantity, $unitCost, 6));
            $reference = 'CUTOVER-OB-' . $batch->ulid;

            $this->ensureBranchContribution($state['branch_contributions'], $branch, $branchCode);
            $this->addContribution($state['branch_contributions'], $branchId, 'subledger_inventory_credit', $totalCost);
            $this->addContribution($state['branch_contributions'], $branchId, 'opening_inventory_total', $totalCost);

            $state['documents'][] = [
                'row_number' => $rowNumber,
                'product_code' => $productCode,
                'warehouse_code' => $warehouseCode,
                'bin_code' => $binCode,
                'lot_number' => $lotNumber,
                'serial_number' => $serialNumber,
                'quantity' => $this->money($quantity),
                'unit_cost' => $this->money($unitCost),
                'total_cost' => $totalCost,
                'branch_id' => $branchId,
                'branch_code' => $branchCode,
                'is_opening_balance' => true,
                'journal_type' => 'opening',
                'reference' => $reference,
                'tax_document_lines' => [],
                'tax_document_line_count' => 0,
            ];

            if (bccomp($totalCost, '0.00', 2) === 0) {
                continue;
            }

            $memo = __('data_migration.dry_run.inventory_line_memo', ['product' => $productCode]);
            $lines[] = $this->simulatedLine($inventoryAccount, $branchId, $totalCost, '0.00', $memo);
            $lines[] = $this->simulatedLine($clearing, $branchId, '0.00', $totalCost, $memo);
        }

        $this->appendBatchJournalEntry(
            $state,
            $batch,
            MigrationPresetRegistry::ENTITY_OPENING_INVENTORY,
            $cutoverDate,
            $lines,
        );

        return $state;
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<string, mixed>  $context
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewFixedAssets(
        MigrationBatch $batch,
        Collection $rows,
        array $context,
        array $branches,
        string $cutoverDate,
    ): array {
        $state = $this->newPreviewState();
        $state['gl_impact'] = true;
        $costAccount = $context['roles'][self::ROLE_FIXED_ASSET_COST] ?? null;
        $accumulatedAccount = $context['roles'][self::ROLE_ACCUMULATED_DEPRECIATION] ?? null;

        $missingRoles = [];

        if ($costAccount === null) {
            $missingRoles[] = self::ROLE_FIXED_ASSET_COST;
        }

        if ($accumulatedAccount === null) {
            $missingRoles[] = self::ROLE_ACCUMULATED_DEPRECIATION;
        }

        if ($missingRoles !== [] || $context['clearing'] === null) {
            $this->recordMissingControlAccounts($state, $missingRoles, $context['clearing'] === null);

            return $state;
        }

        $clearing = $context['clearing'];
        $lines = [];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->row_number;
            $resolved = $this->resolveBranchedRow($state, $row, self::FIXED_ASSET_REQUIRED_FIELDS, $branches);

            if ($resolved === null) {
                continue;
            }

            $payload = $resolved['payload'];
            $branch = $resolved['branch'];
            $branchId = $resolved['branch_id'];
            $branchCode = $resolved['branch_code'];

            $acquisitionCost = $this->parseDecimal($payload['acquisition_cost'] ?? null);

            if ($acquisitionCost === null || bccomp($acquisitionCost, '0', 2) < 0) {
                $this->addRowError($state, $rowNumber, 'acquisition_cost', 'invalid_acquisition_cost');

                continue;
            }

            $accumulatedRaw = $payload['accumulated_depreciation'] ?? null;
            $accumulatedDepreciation = $this->parseDecimal($accumulatedRaw);

            if ($accumulatedDepreciation === null) {
                if ($accumulatedRaw === null || (is_string($accumulatedRaw) && trim($accumulatedRaw) === '')) {
                    $accumulatedDepreciation = '0';
                } else {
                    $this->addRowError(
                        $state,
                        $rowNumber,
                        'accumulated_depreciation',
                        'invalid_accumulated_depreciation',
                    );

                    continue;
                }
            }

            if (bccomp($accumulatedDepreciation, '0', 2) < 0) {
                $this->addRowError($state, $rowNumber, 'accumulated_depreciation', 'invalid_accumulated_depreciation');

                continue;
            }

            $acquisitionCost = $this->money($acquisitionCost);
            $accumulatedDepreciation = $this->money($accumulatedDepreciation);
            $netBookValue = $this->money(bcsub($acquisitionCost, $accumulatedDepreciation, 2));

            if (bccomp($netBookValue, '0.00', 2) < 0) {
                $this->addRowError($state, $rowNumber, 'accumulated_depreciation', 'negative_net_book_value');

                continue;
            }

            $assetCode = $this->stringValue($payload['asset_code'] ?? null) ?? (string) $rowNumber;
            $reference = 'CUTOVER-OB-' . $batch->ulid;

            $this->ensureBranchContribution($state['branch_contributions'], $branch, $branchCode);
            $this->addContribution($state['branch_contributions'], $branchId, 'subledger_assets_credit', $netBookValue);
            $this->addContribution(
                $state['branch_contributions'],
                $branchId,
                'fixed_asset_register_nbv',
                $netBookValue,
            );

            $state['documents'][] = [
                'row_number' => $rowNumber,
                'document_number' => $assetCode,
                'asset_code' => $assetCode,
                'acquisition_date' => $this->stringValue($payload['acquisition_date'] ?? null),
                'acquisition_cost' => $acquisitionCost,
                'accumulated_depreciation' => $accumulatedDepreciation,
                'net_book_value' => $netBookValue,
                'branch_id' => $branchId,
                'branch_code' => $branchCode,
                'is_opening_balance' => true,
                'journal_type' => 'opening',
                'reference' => $reference,
                'tax_document_lines' => [],
                'tax_document_line_count' => 0,
            ];

            $memo = __('data_migration.dry_run.fixed_asset_line_memo', ['asset' => $assetCode]);

            if (bccomp($acquisitionCost, '0.00', 2) > 0) {
                $lines[] = $this->simulatedLine($costAccount, $branchId, $acquisitionCost, '0.00', $memo);
                $lines[] = $this->simulatedLine(
                    $accumulatedAccount,
                    $branchId,
                    '0.00',
                    $accumulatedDepreciation,
                    $memo,
                );
            }

            if (bccomp($netBookValue, '0.00', 2) > 0) {
                $lines[] = $this->simulatedLine($clearing, $branchId, '0.00', $netBookValue, $memo);
            }
        }

        $this->appendBatchJournalEntry(
            $state,
            $batch,
            MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
            $cutoverDate,
            $lines,
        );

        return $state;
    }

    /**
     * @param  Collection<int, MigrationStagingRow>  $rows
     * @param  array<int, Branch>  $branches
     * @return array<string, mixed>
     */
    private function previewMasterBatch(
        MigrationBatch $batch,
        Collection $rows,
        int $companyId,
        array $branches,
    ): array {
        $state = $this->newPreviewState();
        $entityType = (string) $batch->entity_type;
        $codeField = match ($entityType) {
            MigrationPresetRegistry::ENTITY_CUSTOMERS => 'customer_code',
            MigrationPresetRegistry::ENTITY_SUPPLIERS => 'supplier_code',
            default => 'product_code',
        };

        $seenCodes = [];
        $seenEmails = [];
        $duplicateCodes = [];

        foreach ($rows as $row) {
            $rowNumber = (int) $row->row_number;

            if ($this->recordInvalidStagingRow($state, $rowNumber, $row)) {
                continue;
            }

            $payload = $this->rowPayload($row);

            if (! $this->requireFields($state, $rowNumber, $payload, [$codeField, 'name'])) {
                continue;
            }

            $code = $this->stringValue($payload[$codeField] ?? null) ?? '';
            $codeKey = mb_strtolower($code, 'UTF-8');

            if (isset($seenCodes[$codeKey])) {
                $duplicateCodes[] = $code;
                $this->addRowError($state, $rowNumber, $codeField, 'duplicate_code', ['code' => $code]);

                continue;
            }

            $seenCodes[$codeKey] = $rowNumber;

            $branchCode = $this->stringValue($payload['branch_code'] ?? null);

            if ($branchCode !== null) {
                $branchResult = $this->resolveBranch($payload, $branches);

                if (! $branchResult['ok']) {
                    $this->addRowError($state, $rowNumber, 'branch_code', (string) $branchResult['error']);

                    continue;
                }
            }

            if ($entityType === MigrationPresetRegistry::ENTITY_PRODUCTS) {
                // Produk bersama dipakai semua perusahaan, jadi kodenya juga tidak boleh dipakai lagi.
                $codeTaken = Product::query()
                    ->where('code', $code)
                    ->where(fn (Builder $query) => $query->where('company_id', $companyId)->orWhereNull('company_id'))
                    ->exists();

                if ($codeTaken) {
                    $duplicateCodes[] = $code;
                    $this->addRowError($state, $rowNumber, $codeField, 'duplicate_code', ['code' => $code]);

                    continue;
                }

                $categoryName = $this->stringValue($payload['category_name'] ?? null);

                if ($categoryName !== null && ! ProductCategory::query()->where('name', $categoryName)->exists()) {
                    $this->addRowError(
                        $state,
                        $rowNumber,
                        'category_name',
                        'invalid_category_reference',
                        ['name' => $categoryName],
                    );

                    continue;
                }

                $unitName = $this->stringValue($payload['unit_name'] ?? null);

                if ($unitName !== null && ! Unit::query()->where('name', $unitName)->exists()) {
                    $this->addRowError(
                        $state,
                        $rowNumber,
                        'unit_name',
                        'invalid_unit_reference',
                        ['name' => $unitName],
                    );

                    continue;
                }
            } else {
                $email = $this->stringValue($payload['email'] ?? null);

                if ($email !== null) {
                    $emailKey = mb_strtolower($email, 'UTF-8');
                    $partnerClass = $entityType === MigrationPresetRegistry::ENTITY_CUSTOMERS ? Customer::class : Supplier::class;

                    /** @var Builder<Customer|Supplier> $partners */
                    $partners = $partnerClass::query()->where('email', $email);
                    CompanyQueryScope::apply($partners, $companyId);

                    if (isset($seenEmails[$emailKey]) || $partners->exists()) {
                        $this->addRowError($state, $rowNumber, 'email', 'duplicate_email', ['email' => $email]);

                        continue;
                    }

                    $seenEmails[$emailKey] = $rowNumber;
                }
            }
        }

        $errorRows = count($state['error_row_numbers']) + (int) $state['structural_errors'];
        $state['master_readiness'] = [
            'valid_rows' => max(0, $rows->count() - count($state['error_row_numbers'])),
            'error_rows' => $errorRows,
            'duplicate_codes' => array_values(array_unique($duplicateCodes)),
            'ready' => $errorRows === 0,
            'company_id' => $companyId,
        ];

        return $state;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array<string, mixed>>  $lines
     */
    private function appendBatchJournalEntry(
        array &$state,
        MigrationBatch $batch,
        string $entityType,
        string $cutoverDate,
        array $lines,
    ): void {
        if ($lines === []) {
            return;
        }

        $branchIds = array_values(array_unique(array_map(
            static fn (array $line): int => (int) $line['branch_id'],
            $lines,
        )));

        $state['simulated_journal_entries'][] = [
            'source_batch_ulid' => (string) $batch->ulid,
            'entity_type' => $entityType,
            'reference' => 'CUTOVER-OB-' . $batch->ulid,
            'journal_type' => 'opening',
            'is_opening_balance' => true,
            'entry_date' => $cutoverDate,
            'branch_id' => count($branchIds) === 1 ? $branchIds[0] : null,
            'description' => __('data_migration.dry_run.journal_description', ['type' => $entityType]),
            'lines' => $lines,
            'tax_document_lines' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function simulatedLine(
        Account $account,
        int $branchId,
        string $debit,
        string $credit,
        string $memo,
    ): array {
        return [
            'account_id' => (int) $account->id,
            'account_code' => (string) $account->code,
            'account_name' => (string) $account->name,
            'branch_id' => $branchId,
            'debit' => $this->money($debit),
            'credit' => $this->money($credit),
            'memo' => $memo,
            'diverted_from_account_code' => null,
            'diverted_from_account_id' => null,
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $contributions
     */
    private function ensureBranchContribution(array &$contributions, Branch $branch, string $branchCode): void
    {
        $branchId = (int) $branch->id;

        if (! isset($contributions[$branchId])) {
            $contributions[$branchId] = $this->emptyBranchContribution(
                $branchId,
                $branchCode,
                (string) $branch->name,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyBranchContribution(int $branchId, string $branchCode, string $branchName): array
    {
        return [
            'branch_id' => $branchId,
            'branch_code' => $branchCode,
            'branch_name' => $branchName,
            'gl_diverted_debit' => '0.00',
            'gl_diverted_credit' => '0.00',
            'subledger_ar_credit' => '0.00',
            'subledger_ap_debit' => '0.00',
            'subledger_inventory_credit' => '0.00',
            'subledger_assets_credit' => '0.00',
            'net_39900_balance' => '0.00',
            'gl_ar_net' => '0.00',
            'gl_ap_net' => '0.00',
            'gl_inventory_net' => '0.00',
            'gl_fixed_asset_cost_net' => '0.00',
            'gl_accumulated_dep_net' => '0.00',
            'open_ar_total' => '0.00',
            'open_ap_total' => '0.00',
            'opening_inventory_total' => '0.00',
            'fixed_asset_register_nbv' => '0.00',
        ];
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $addition
     * @return array<string, mixed>
     */
    private function mergeBranchContribution(array $base, array $addition): array
    {
        foreach ($addition as $key => $value) {
            if (in_array($key, ['branch_id', 'branch_code', 'branch_name'], true)) {
                continue;
            }

            $base[$key] = bcadd((string) ($base[$key] ?? '0.00'), (string) $value, 2);
        }

        return $base;
    }

    /**
     * @param  array<int, array<string, mixed>>  $contributions
     */
    private function addContribution(array &$contributions, int $branchId, string $key, string $amount): void
    {
        if (! isset($contributions[$branchId])) {
            return;
        }

        $contributions[$branchId][$key] = bcadd(
            (string) ($contributions[$branchId][$key] ?? '0.00'),
            $this->money($amount),
            2,
        );
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $fields
     */
    private function requireFields(array &$state, int $rowNumber, array $payload, array $fields): bool
    {
        $valid = true;

        foreach ($fields as $field) {
            if ($this->stringValue($payload[$field] ?? null) === null) {
                $this->addRowError($state, $rowNumber, $field, 'required_field', ['field' => $field]);
                $valid = false;
            }
        }

        return $valid;
    }

    /**
     * @return list<array{0: string|null, 1: string}>
     */
    private function existingRowErrors(MigrationStagingRow $row): array
    {
        $raw = $row->validation_errors;

        if (! is_array($raw) || $raw === []) {
            $raw = $row->errors;
        }

        if (! is_array($raw) || $raw === []) {
            return [];
        }

        $result = [];

        foreach ($raw as $field => $messages) {
            $fieldName = ctype_digit($field) ? null : $field;

            if (is_string($messages)) {
                $result[] = [$fieldName, $messages];

                continue;
            }

            if (is_array($messages)) {
                foreach ($messages as $message) {
                    if (is_string($message)) {
                        $result[] = [$fieldName, $message];
                    }
                }
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<array{0: string|null, 1: string}>  $existing
     */
    private function recordExistingRowErrors(array &$state, int $rowNumber, array $existing): void
    {
        if ($existing === []) {
            $existing = [[null, __('data_migration.dry_run.staging_invalid')]];
        }

        foreach ($existing as $error) {
            $state['errors'][] = [
                'row_number' => $rowNumber,
                'field' => $error[0],
                'code' => 'staging_invalid',
                'message' => $error[1],
            ];
        }

        $state['error_row_numbers'][$rowNumber] = true;
    }

    /**
     * Catat error staging bawaan baris; true berarti baris tidak valid dan dilewati oleh pemanggil.
     *
     * @param  array<string, mixed>  $state
     */
    private function recordInvalidStagingRow(array &$state, int $rowNumber, MigrationStagingRow $row): bool
    {
        $existing = $this->existingRowErrors($row);

        if ($existing === [] && $row->status !== MigrationStagingRow::STATUS_INVALID) {
            return false;
        }

        $this->recordExistingRowErrors($state, $rowNumber, $existing);

        return true;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $replace
     */
    private function addRowError(array &$state, int $rowNumber, ?string $field, string $code, array $replace = []): void
    {
        $state['errors'][] = [
            'row_number' => $rowNumber,
            'field' => $field,
            'code' => $code,
            'message' => __('data_migration.dry_run.' . $code, $replace),
        ];
        $state['error_row_numbers'][$rowNumber] = true;
    }

    /**
     * @param  list<array<string, mixed>>  $errors
     * @param  array<string, mixed>  $replace
     */
    private function addStructuralError(array &$errors, int &$structuralErrors, string $code, array $replace = []): void
    {
        $errors[] = [
            'row_number' => null,
            'field' => null,
            'code' => $code,
            'message' => __('data_migration.dry_run.' . $code, $replace),
        ];
        $structuralErrors++;
    }

    /**
     * @param  list<array<string, mixed>>  $reasons
     * @param  array<string, mixed>  $replace
     * @param  array<string, mixed>  $extra
     */
    private function addBlockingReason(array &$reasons, string $code, array $replace = [], array $extra = []): void
    {
        $reasons[] = [
            'code' => $code,
            'message' => __('data_migration.dry_run.' . $code, $replace),
            ...$extra,
        ];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $missingRoles
     */
    private function recordMissingControlAccounts(array &$state, array $missingRoles, bool $missingClearing): void
    {
        foreach ($missingRoles as $role) {
            $code = CutoverAccountResolver::CONTROL_ACCOUNT_CODES[$role] ?? $role;
            $this->addStructuralError($state['errors'], $state['structural_errors'], 'control_account_missing', [
                'role' => $role,
                'code' => $code,
            ]);
            $this->addBlockingReason($state['blocking_reasons'], 'control_account_missing', [
                'role' => $role,
                'code' => $code,
            ], ['role' => $role]);
        }

        if ($missingClearing) {
            $this->addStructuralError($state['errors'], $state['structural_errors'], 'clearing_account_missing');
            $this->addBlockingReason($state['blocking_reasons'], 'clearing_account_missing');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function periodCheck(int $companyId, string $cutoverDate): array
    {
        $fiscalYear = FiscalYear::query()
            ->where('start_date', '<=', $cutoverDate)
            ->where('end_date', '>=', $cutoverDate)
            ->orderBy('start_date')
            ->orderBy('id')
            ->first();

        if ($fiscalYear === null) {
            return [
                'cutover_date' => $cutoverDate,
                'required' => true,
                'fiscal_year_id' => null,
                'fiscal_year_name' => null,
                'fiscal_year_status' => null,
                'fiscal_year_open' => false,
                'period_locked' => false,
                'locked_by_period_closing_id' => null,
                'ok' => false,
                'code' => 'fiscal_year_missing',
            ];
        }

        $date = Carbon::parse($cutoverDate);
        $closing = PeriodClosing::query()
            ->where('fiscal_year_id', $fiscalYear->id)
            ->where('status', 'closed')
            ->where(function ($query) use ($companyId): void {
                $query->where('company_id', $companyId)->orWhereNull('company_id');
            })
            ->where(function ($query) use ($date): void {
                $query->where(function ($monthly) use ($date): void {
                    $monthly->where('closing_type', 'monthly')
                        ->where('period_year', $date->year)
                        ->where('period_month', $date->month);
                })->orWhere('closing_type', 'annual');
            })
            ->orderBy('id')
            ->first();

        $isOpen = $fiscalYear->isOpen();
        $locked = $closing !== null;
        $code = null;

        if (! $isOpen) {
            $code = 'fiscal_year_closed';
        } elseif ($locked) {
            $code = 'period_locked';
        }

        return [
            'cutover_date' => $cutoverDate,
            'required' => true,
            'fiscal_year_id' => (int) $fiscalYear->id,
            'fiscal_year_name' => (string) $fiscalYear->name,
            'fiscal_year_status' => (string) $fiscalYear->status,
            'fiscal_year_open' => $isOpen,
            'period_locked' => $locked,
            'locked_by_period_closing_id' => $closing !== null ? (int) $closing->id : null,
            'ok' => $isOpen && ! $locked,
            'code' => $code,
        ];
    }
}
