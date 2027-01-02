<?php

namespace App\Console\Commands;

use App\Services\SupportTickets\SupportTicketSlaEscalationService;
use Illuminate\Console\Command;

class EscalateSupportTicketSlaCommand extends Command
{
    protected $signature = 'support-tickets:escalate-sla
        {--company= : Limit evaluation to a single company ID}
        {--dry-run : Preview escalations without writing records or notifications}';

    protected $description = 'Evaluate support ticket SLA deadlines and create warning/breach escalations';

    public function handle(SupportTicketSlaEscalationService $service): int
    {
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
        $summary = $service->execute($companyId, $dryRun);

        $this->info(sprintf(
            'Support ticket SLA escalations: scanned %d, warnings %d, breaches %d, created %d, skipped %d%s.',
            $summary['processed'],
            $summary['warnings'],
            $summary['breaches'],
            $summary['created'],
            $summary['skipped'],
            $dryRun ? ' (dry run)' : '',
        ));

        return self::SUCCESS;
    }
}
