<?php

namespace App\Console\Commands;

use App\Actions\AssetMaintenances\GenerateScheduledAssetMaintenancesAction;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;

class GenerateScheduledAssetMaintenancesCommand extends Command
{
    protected $signature = 'asset-maintenance:generate-scheduled
        {--date= : Reference date (YYYY-MM-DD)}
        {--company= : Limit generation to a single company ID}
        {--dry-run : Preview due schedules without creating records}';

    protected $description = 'Generate scheduled asset maintenance records from active preventive maintenance schedules';

    public function handle(GenerateScheduledAssetMaintenancesAction $action): int
    {
        $asOfDate = CarbonImmutable::today();
        $rawDate = $this->option('date');

        if (is_string($rawDate) && $rawDate !== '') {
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $rawDate) !== 1) {
                $this->error("Invalid --date value [{$rawDate}]. Expected YYYY-MM-DD.");

                return self::FAILURE;
            }

            $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $rawDate);

            if ($parsed === null || $parsed->toDateString() !== $rawDate) {
                $this->error("Invalid --date value [{$rawDate}]. Expected YYYY-MM-DD.");

                return self::FAILURE;
            }

            $asOfDate = $parsed;
        }

        $companyId = null;
        $rawCompany = $this->option('company');

        if (is_string($rawCompany) && $rawCompany !== '') {
            if (! ctype_digit($rawCompany) || (int) $rawCompany <= 0) {
                $this->error("Invalid --company value [{$rawCompany}]. Expected a positive integer.");

                return self::FAILURE;
            }

            $companyId = (int) $rawCompany;
        }

        $dryRun = (bool) $this->option('dry-run');
        $summary = $action->execute($asOfDate, $companyId, $dryRun);

        $this->info(sprintf(
            'Asset maintenance schedules (%s): processed %d, %s %d, skipped %d%s.',
            $summary['date'],
            $summary['processed'],
            $dryRun ? 'would generate' : 'generated',
            $summary['generated'],
            $summary['skipped'],
            $dryRun ? ' (dry run)' : '',
        ));

        return self::SUCCESS;
    }
}
