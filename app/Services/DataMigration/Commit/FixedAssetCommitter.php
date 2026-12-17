<?php

namespace App\Services\DataMigration\Commit;

use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\MigrationBatch;
use App\Models\MigrationStagingRow;
use App\Services\DataMigration\CutoverAccountResolver;
use App\Services\DataMigration\MigrationPresetRegistry;
use Illuminate\Support\Collection;

/**
 * Aset tetap (`fixed_assets`) — T7A-PR4, #1600.
 *
 * Per baris dibuat satu `Asset` (harga perolehan, akumulasi penyusutan, nilai buku) dan satu jurnal `opening` per
 * cabang: `Dr Aset Tetap 12100 (harga perolehan) / Cr Akumulasi Penyusutan 12200 + Cr 39900 (nilai buku)`.
 * Penyusutan berikutnya berlanjut dari tanggal cutover (`depreciation_start_date`).
 */
final class FixedAssetCommitter extends AbstractCutoverCommitter
{
    private const DEFAULT_CATEGORY_CODE = 'CUTOVER';

    private const ASSET_STATUSES = ['draft', 'active', 'maintenance', 'disposed', 'lost'];

    public function commit(MigrationBatch $batch, Collection $rows, CutoverCommitContext $context): void
    {
        $cost = (int) $context->role(CutoverAccountResolver::ROLE_FIXED_ASSET_COST)->id;
        $accumulated = (int) $context->role(CutoverAccountResolver::ROLE_ACCUMULATED_DEPRECIATION)->id;
        $clearing = (int) $context->clearing()->id;

        /** @var array<int, list<array{account_id: int, debit: string, credit: string, memo: string}>> $linesByBranch */
        $linesByBranch = [];

        foreach ($rows as $row) {
            $payload = $this->rowPayload($row);
            $branchId = (int) $this->branchFor($payload, $context, $row)->id;
            $figures = $this->figures($payload, $row);
            $asset = $this->createAsset($batch, $context, $row, $payload, $branchId, $figures);
            $memo = __('data_migration.dry_run.fixed_asset_line_memo', ['asset' => $asset->asset_code]);

            if (bccomp($figures['cost'], '0.00', 2) > 0) {
                $linesByBranch[$branchId][] = [
                    'account_id' => $cost,
                    'debit' => $figures['cost'],
                    'credit' => '0.00',
                    'memo' => $memo,
                ];
            }

            if (bccomp($figures['accumulated'], '0.00', 2) > 0) {
                $linesByBranch[$branchId][] = [
                    'account_id' => $accumulated,
                    'debit' => '0.00',
                    'credit' => $figures['accumulated'],
                    'memo' => $memo,
                ];
            }

            if (bccomp($figures['nbv'], '0.00', 2) > 0) {
                $linesByBranch[$branchId][] = [
                    'account_id' => $clearing,
                    'debit' => '0.00',
                    'credit' => $figures['nbv'],
                    'memo' => $memo,
                ];
            }
        }

        ksort($linesByBranch, SORT_NUMERIC);

        foreach ($linesByBranch as $branchId => $lines) {
            $this->journals->post(
                $batch,
                $context,
                (int) $branchId,
                OpeningJournalPoster::batchReference($batch),
                __('data_migration.commit.journal_description', [
                    'type' => MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
                ]),
                $lines,
                recordMetadata: ['entity_type' => MigrationPresetRegistry::ENTITY_FIXED_ASSETS],
            );
        }

        $this->markCommitted($rows);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{cost: string, accumulated: string, nbv: string}
     */
    private function figures(array $payload, MigrationStagingRow $row): array
    {
        $cost = $this->parseDecimal($payload['acquisition_cost'] ?? null);

        if ($cost === null || bccomp($cost, '0', 2) < 0) {
            throw $this->invalidRow($row, 'dry_run.invalid_acquisition_cost');
        }

        $accumulated = $this->parseDecimal($payload['accumulated_depreciation'] ?? null) ?? '0';

        if (bccomp($accumulated, '0', 2) < 0) {
            throw $this->invalidRow($row, 'dry_run.invalid_accumulated_depreciation');
        }

        $cost = $this->money($cost);
        $accumulated = $this->money($accumulated);
        $nbv = $this->money(bcsub($cost, $accumulated, 2));

        if (bccomp($nbv, '0.00', 2) < 0) {
            throw $this->invalidRow($row, 'dry_run.negative_net_book_value');
        }

        return ['cost' => $cost, 'accumulated' => $accumulated, 'nbv' => $nbv];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array{cost: string, accumulated: string, nbv: string}  $figures
     */
    private function createAsset(
        MigrationBatch $batch,
        CutoverCommitContext $context,
        MigrationStagingRow $row,
        array $payload,
        int $branchId,
        array $figures,
    ): Asset {
        $category = $this->categoryFor($batch, $context, $payload);
        $usefulLife = $this->parseDecimal($payload['useful_life_months'] ?? null);
        $usefulLifeMonths = $usefulLife !== null && bccomp($usefulLife, '0', 0) > 0
            ? (int) round((float) $usefulLife)
            : $category->useful_life_months_default;
        $salvage = $this->parseDecimal($payload['salvage_value'] ?? null);
        $location = $this->stringValue($payload['location'] ?? null);
        $status = strtolower($this->stringValue($payload['status'] ?? null) ?? 'active');

        $asset = Asset::query()->create([
            'company_id' => $context->companyId,
            'asset_code' => $this->requiredString($payload, 'asset_code', $row),
            'name' => $this->requiredString($payload, 'name', $row),
            'asset_category_id' => $category->id,
            'branch_id' => $branchId,
            'purchase_date' => $this->requiredDate($payload, 'acquisition_date', $row),
            'purchase_cost' => $figures['cost'],
            'currency' => 'IDR',
            'exchange_rate' => '1.000000',
            'base_purchase_cost' => $figures['cost'],
            'status' => in_array($status, self::ASSET_STATUSES, true) ? $status : 'active',
            'notes' => $location === null
                ? null
                : __('data_migration.commit.asset_location_note', ['location' => $location]),
            'depreciation_method' => 'straight_line',
            'depreciation_start_date' => $context->cutoverDate,
            'useful_life_months' => $usefulLifeMonths,
            'salvage_value' => $salvage !== null ? $this->money($salvage) : '0.00',
            'accumulated_depreciation' => $figures['accumulated'],
            'book_value' => $figures['nbv'],
        ]);

        $this->recorder->record($batch, $asset, $context->userId, metadata: [
            'entity_type' => MigrationPresetRegistry::ENTITY_FIXED_ASSETS,
            'asset_code' => $asset->asset_code,
            'row_number' => (int) $row->row_number,
            'branch_id' => $branchId,
            'acquisition_cost' => $figures['cost'],
            'accumulated_depreciation' => $figures['accumulated'],
            'net_book_value' => $figures['nbv'],
        ]);

        return $asset;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function categoryFor(MigrationBatch $batch, CutoverCommitContext $context, array $payload): AssetCategory
    {
        $name = $this->stringValue($payload['category_name'] ?? null);
        $named = $name === null ? null : AssetCategory::query()->where('name', $name)->orderBy('id')->first();

        if ($named !== null) {
            return $named;
        }

        $default = AssetCategory::query()->firstOrCreate(
            ['code' => self::DEFAULT_CATEGORY_CODE],
            ['name' => __('data_migration.commit.default_asset_category')],
        );

        if ($default->wasRecentlyCreated) {
            $this->recorder->record(
                $batch,
                $default,
                $context->userId,
                metadata: ['code' => self::DEFAULT_CATEGORY_CODE],
            );
        }

        return $default;
    }
}
