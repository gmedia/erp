<?php

namespace App\Console\Commands;

use App\Actions\Reports\CreateDraftReplenishmentFromForecastAction;
use App\Exceptions\ApiErrorException;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Concerns\AssignsCompanyId;
use App\Models\DemandForecastReplenishmentRun;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRfq;
use App\Models\Warehouse;
use App\Services\Inventory\DemandForecastService;
use App\Support\Accounting\BcMath;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Opt-in CLI for generating draft replenishment documents from demand forecast suggestions (#2355).
 * Never scheduled automatically and never approves or converts documents to purchase orders.
 */
class GenerateDemandForecastReplenishmentsCommand extends Command
{
    protected $signature = 'demand-forecast:generate-draft-replenishments
        {--company= : Company ID (required)}
        {--branch= : Branch ID (required)}
        {--target= : Target draft type: purchase_request or purchase_rfq (required)}
        {--warehouse= : Optional warehouse ID filter}
        {--days= : Forecast horizon in days: 30, 60, or 90 (default 30)}
        {--min-qty= : Minimum suggested reorder quantity (default 0.01)}
        {--dry-run : Preview without creating draft documents}';

    protected $description = 'Generate opt-in draft purchase requests or RFQs from demand forecast reorder suggestions';

    public function handle(
        DemandForecastService $forecast,
        CreateDraftReplenishmentFromForecastAction $action,
    ): int {
        $companyId = $this->requiredPositiveIntOption('company');

        if ($companyId === null) {
            return self::FAILURE;
        }

        $branchId = $this->requiredPositiveIntOption('branch');

        if ($branchId === null) {
            return self::FAILURE;
        }

        $target = $this->targetOption();

        if ($target === null) {
            return self::FAILURE;
        }

        $days = $this->daysOption();

        if ($days === null) {
            return self::FAILURE;
        }

        $minQty = $this->minQtyOption();

        if ($minQty === null) {
            return self::FAILURE;
        }

        $warehouseId = $this->optionalPositiveIntOption('warehouse');

        if ($warehouseId === false) {
            return self::FAILURE;
        }

        if (! Company::query()->whereKey($companyId)->exists()) {
            $this->error("Company [{$companyId}] was not found.");

            return self::FAILURE;
        }

        $branch = Branch::query()->whereKey($branchId)->first(['id', 'company_id', 'name']);

        if ($branch === null) {
            $this->error("Branch [{$branchId}] was not found.");

            return self::FAILURE;
        }

        $branchCompanyId = $branch->company_id !== null
            ? (int) $branch->company_id
            : AssignsCompanyId::defaultCompanyId();

        if ($branchCompanyId !== null && $branchCompanyId !== $companyId) {
            $this->error("Branch [{$branchId}] does not belong to company [{$companyId}].");

            return self::FAILURE;
        }

        if ($warehouseId !== null) {
            $warehouse = Warehouse::query()->whereKey($warehouseId)->first(['id', 'branch_id']);

            if ($warehouse === null || (int) $warehouse->branch_id !== $branchId) {
                $this->error("Warehouse [{$warehouseId}] was not found in branch [{$branchId}].");

                return self::FAILURE;
            }
        }

        $report = $forecast->forecast([
            'company_id' => $companyId,
            'branch_id' => $branchId,
            'warehouse_id' => $warehouseId,
            'horizon_days' => $days,
            'lookback_days' => DemandForecastService::DEFAULT_LOOKBACK_DAYS,
            'only_reorder' => true,
            'as_of_date' => Carbon::today()->toDateString(),
        ]);

        $rows = array_values(array_filter(
            $report['rows'],
            static function (array $row) use ($minQty): bool {
                $suggested = (string) ($row['suggested_reorder_qty'] ?? '0');

                return bccomp($suggested, '0', 4) > 0 && bccomp($suggested, $minQty, 4) >= 0;
            },
        ));

        if ($rows === []) {
            $this->info('No demand forecast replenishment items matched the selected options.');

            return self::SUCCESS;
        }

        $items = [];
        $totalSuggested = '0.0000';

        foreach ($rows as $row) {
            $quantity = (string) $row['suggested_reorder_qty'];
            $items[] = [
                'product_id' => (int) data_get($row, 'product.id'),
                'quantity' => $quantity,
            ];
            $totalSuggested = bcadd($totalSuggested, $quantity, 4);
        }

        $idempotencyKey = $this->idempotencyKey($companyId, $branchId, $target, $warehouseId, $days, $minQty);

        if ((bool) $this->option('dry-run')) {
            $existing = DemandForecastReplenishmentRun::query()
                ->where('company_id', $companyId)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            $this->info(sprintf(
                'Dry run: %d item(s), total suggested qty %s; %s draft %s (idempotency key %s).',
                count($items),
                $totalSuggested,
                $existing !== null ? 'would replay existing' : 'would create',
                $target,
                $idempotencyKey,
            ));

            return self::SUCCESS;
        }

        try {
            $result = $action->execute([
                'target_type' => $target,
                'branch_id' => $branchId,
                'warehouse_id' => $warehouseId,
                'idempotency_key' => $idempotencyKey,
                'horizon_days' => $days,
                'lookback_days' => DemandForecastService::DEFAULT_LOOKBACK_DAYS,
                'min_qty' => $minQty,
                'items' => $items,
            ], $companyId);
        } catch (ApiErrorException|ValidationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $run = $result['run'];
        $document = $result['document'];
        $number = $document instanceof PurchaseRequest
            ? (string) ($document->pr_number ?? $run->ulid)
            : ($document instanceof PurchaseRfq ? $document->number : $run->ulid);

        $this->info(sprintf(
            'Demand forecast replenishment %s: %s %s (%d item(s), total qty %s).',
            $result['idempotent_replay'] ? 'replayed' : 'created',
            $run->target_type,
            $number,
            $run->item_count,
            (string) $run->total_requested_qty,
        ));

        return self::SUCCESS;
    }

    private function requiredPositiveIntOption(string $name): ?int
    {
        $raw = $this->option($name);

        if ($raw === null || $raw === '') {
            $this->error("The --{$name} option is required.");

            return null;
        }

        $value = $this->positiveIntOptionValue($raw);

        if ($value === null) {
            $this->error("Invalid --{$name} value [" . $this->optionString($raw) . ']. Expected a positive integer.');

            return null;
        }

        return $value;
    }

    /**
     * @return int|false|null null = option absent, false = invalid
     */
    private function optionalPositiveIntOption(string $name): int|false|null
    {
        $raw = $this->option($name);

        if ($raw === null || $raw === '') {
            return null;
        }

        $value = $this->positiveIntOptionValue($raw);

        if ($value === null) {
            $this->error("Invalid --{$name} value [" . $this->optionString($raw) . ']. Expected a positive integer.');

            return false;
        }

        return $value;
    }

    private function targetOption(): ?string
    {
        $raw = $this->option('target');

        if (! is_string($raw) || trim($raw) === '') {
            $this->error('The --target option is required.');

            return null;
        }

        $target = trim($raw);

        if (! in_array($target, DemandForecastReplenishmentRun::TARGETS, true)) {
            $this->error("Invalid --target value [{$raw}]. Expected purchase_request or purchase_rfq.");

            return null;
        }

        return $target;
    }

    private function daysOption(): ?int
    {
        $raw = $this->option('days');

        if ($raw === null || $raw === '') {
            return DemandForecastService::DEFAULT_HORIZON_DAYS;
        }

        $days = $this->positiveIntOptionValue($raw);

        if ($days === null || ! in_array($days, DemandForecastService::HORIZONS, true)) {
            $this->error('Invalid --days value [' . $this->optionString($raw) . ']. Expected one of 30, 60, 90.');

            return null;
        }

        return $days;
    }

    private function minQtyOption(): ?string
    {
        $raw = $this->option('min-qty');

        if ($raw === null || $raw === '') {
            return '0.0100';
        }

        $normalized = BcMath::normalizeDecimalString($raw);

        if ($normalized === null || bccomp($normalized, '0', 4) < 0) {
            $this->error('Invalid --min-qty value [' . $this->optionString($raw) . ']. Expected a non-negative decimal.');

            return null;
        }

        return bcadd($normalized, '0', 4);
    }

    private function positiveIntOptionValue(mixed $raw): ?int
    {
        if (is_int($raw)) {
            return $raw > 0 ? $raw : null;
        }

        if (! is_string($raw)) {
            return null;
        }

        $trimmed = trim($raw);

        if (preg_match('/\A[1-9]\d{0,17}\z/', $trimmed) !== 1) {
            return null;
        }

        return (int) $trimmed;
    }

    private function optionString(mixed $raw): string
    {
        return is_scalar($raw) ? (string) $raw : '';
    }

    private function idempotencyKey(
        int $companyId,
        int $branchId,
        string $target,
        ?int $warehouseId,
        int $days,
        string $minQty,
    ): string {
        $key = sprintf(
            'demand-forecast:%d:%d:%s:%s:%d:%s:%s',
            $companyId,
            $branchId,
            $target,
            $warehouseId !== null ? (string) $warehouseId : 'all',
            $days,
            $minQty,
            Carbon::today()->toDateString(),
        );

        return strlen($key) > 191 ? substr($key, 0, 191) : $key;
    }
}
