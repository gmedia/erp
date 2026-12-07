<?php

namespace App\Actions\Projects;

use App\Actions\DocumentSequences\GenerateDefaultDocumentNumberAction;
use App\Models\ProjectTimesheet;
use Illuminate\Support\Carbon;

/**
 * Nomor timesheet proyek `TS-YYYY-NNNNNN` (yearly, padding 6) dari DocumentSequence (T4C-PR2, #1083).
 */
class GenerateProjectTimesheetNumberAction
{
    public function __construct(
        private readonly GenerateDefaultDocumentNumberAction $numbers,
    ) {}

    public function execute(?int $branchId, Carbon $date, ?int $companyId = null): string
    {
        return $this->numbers->execute(
            ProjectTimesheet::DOCUMENT_TYPE,
            ProjectTimesheet::DOCUMENT_PREFIX,
            $branchId,
            $date,
            $companyId,
            ProjectTimesheet::class,
            'timesheet_number',
        );
    }
}
